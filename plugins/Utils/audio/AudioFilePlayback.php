<?php

namespace libspech\Audio;

use Closure;
use libspech\Rtp\PcmStreamConverter;
use Throwable;

/**
 * Prepare at consumption: native frame conversion needs no producer coroutine,
 * channel or polling timer. Only stateless, unresampled payloads are cached;
 * FIR history and predictive encoders remain continuous across file loops.
 */
final class AudioFilePlayback
{
    private const CACHE_FRAMES = 4096;
    private const CACHE_BYTES = 1_048_576;

    private bool $statefulConversion = false;
    private array $targetInfo = [];
    private bool $cacheable = false;
    private int $cachedBytes = 0;
    private ?string $cacheKey = null;
    private array $context = [];
    private array $frames = [];
    private ?array $pending = null;
    private ?string $silenceFrame = null;
    private int $position = 0;
    private int $generation = 0;
    private bool $closed = false;
    private mixed $encoder = null;
    private array $encoderContext = [];
    private ?PcmStreamConverter $pcmConverter = null;
    private ?\ByteBuffer $convertedPcm = null;
    private int $converterReadPosition = 0;
    private bool $converterFlushed = false;
    private int $converterTargetRate = 0;
    private int $converterTargetChannels = 0;
    private int $converterBufferLimit = 0;

    public function __construct(
        private string $audioData,
        private array $info,
        private string $fileIdentity,
        private Closure $prepare
    ) {
    }

    public function nextPayload(array $context, ?Closure $canConsume = null): ?string
    {
        if ($this->closed) {
            return null;
        }
        if ($context !== $this->context) {
            $this->generation++;
            $keepPcmConverter = $this->canKeepPcmConverter($context);
            if ($keepPcmConverter) {
                $keepPcmConverter = $this->restorePendingPcm();
            }
            $this->frames = [];
            $this->pending = null;
            $this->silenceFrame = null;
            if (!$keepPcmConverter) {
                $this->resetPcmConverter();
            }
            $encoderContext = [$context['codec'], $context['frequency'], $context['channels'], $context['config']];
            if ($encoderContext !== $this->encoderContext) {
                $this->encoder = match ($context['codec']) {
                    'G729' => new \bcg729Channel(),
                    'GSM' => new \gsmChannel(),
                    'OPUS' => new \opusChannel(48000, $context['channels']),
                    default => null,
                };
                if ($context['codec'] == 'OPUS') {
                    $this->encoder->setVBR(true);
                }
                $this->encoderContext = $encoderContext;
            }
            $this->context = $context;
            $this->statefulConversion = $this->usesStatefulConversion($context);
            [$targetRate, $targetChannels] = $this->targetFormat($context);
            $this->targetInfo = array_replace($this->info, [
                'rate' => $targetRate, 'numChannels' => $targetChannels, 'bitDepth' => 16,
            ]);
            $this->initializeCache($context);
        }
        // The common cached send path allocates neither a PCM slice nor a
        // temporary frame tuple and invokes no preparation callback.
        if ($canConsume === null && $this->pending === null && $this->frames !== []) {
            $length = strlen($this->audioData);
            $position = $this->position >= $length && $context['loop'] ? 0 : $this->position;
            $chunkSize = $context['chunkSize'];
            if ($position < $length && $position % $chunkSize === 0
                && isset($this->frames[$index = intdiv($position, $chunkSize)])) {
                $this->position = min($length, $position + $chunkSize);
                return $this->frames[$index];
            }
        }
        $generation = $this->generation;
        $frame = $this->pending ?? $this->prepareAt($this->position, $context);
        // A user-supplied preparer can yield, replace or close this playback.
        if ($this->closed || $generation !== $this->generation) {
            return null;
        }

        if ($canConsume !== null && !$canConsume($context, $this)) {
            $this->pending = $frame;
            return null;
        }
        $this->pending = null;

        [$data, $nextPosition] = $frame;
        if ($frame[2] ?? false) {
            $data = ($this->prepare)($data, $this->targetInfo, $context);
            if (!is_string($data) || $data === '') {
                throw new \RuntimeException('Audio file preparation returned an empty converted frame');
            }
        }
        if ($this->encoder !== null) {
            $payload = $this->encoder->encode($data);
            if (!is_string($payload) || $payload === '') {
                $this->close();
                throw new \RuntimeException('Audio file encoder returned an empty payload');
            }
            if ($context['codec'] === 'GSM' && strlen($payload) !== intdiv(strlen($data), 320) * 33) {
                $this->close();
                throw new \RuntimeException('Invalid GSM audio file payload');
            }
        } else {
            $payload = $data;
        }
        $this->position = $nextPosition;
        return $payload;
    }

    private function initializeCache(array $context): void
    {
        $this->cachedBytes = 0;
        $this->cacheKey = null;
        $this->cacheable = $this->encoder === null && !$this->statefulConversion
            && (int)ceil(strlen($this->audioData) / $context['chunkSize']) <= self::CACHE_FRAMES;
        if (!$this->cacheable || !$context['sharing']) {
            return;
        }
        $cacheContext = $context;
        unset($cacheContext['endpoint'], $cacheContext['loop'], $cacheContext['sharing']);
        $this->cacheKey = hash('sha256', $this->fileIdentity . serialize($cacheContext));
        try {
            $cached = AudioCache::getEncoded($this->cacheKey);
            if (!empty($cached['complete'])) {
                $this->frames = $cached['chunks'];
                AudioCache::touchEncoded($this->cacheKey);
            }
        } catch (Throwable) {
            // Cache availability must never interrupt media.
        }
    }

    private function prepareAt(int $position, array $context): array
    {
        $length = strlen($this->audioData);
        if ($position >= $length && $context['loop'] && $length > 0) {
            $position = 0;
        }
        $chunkSize = $context['chunkSize'];
        if ($position >= $length && $this->silenceFrame !== null) {
            return [$this->silenceFrame, $length];
        }
        if ($this->statefulConversion) {
            return $this->prepareConvertedAt($position, $context);
        }
        $aligned = ($position % $chunkSize) === 0;
        $index = intdiv($position, $chunkSize);
        $data = $aligned && $position < $length ? ($this->frames[$index] ?? null) : null;
        if ($data === null) {
            $pcm = str_pad(substr($this->audioData, $position, $chunkSize), $chunkSize, "\x00");
            $data = ($this->prepare)($pcm, $this->info, $context);
            if (!is_string($data) || $data === '') {
                throw new \RuntimeException('Audio file preparation returned an empty frame');
            }
            if ($position >= $length) {
                $this->silenceFrame = $data;
            } elseif ($aligned && $this->cacheable) {
                $this->cachedBytes += strlen($data);
                if ($this->cachedBytes > self::CACHE_BYTES) {
                    $this->frames = [];
                    $this->cacheable = false;
                } else {
                    $this->frames[$index] = $data;
                    if ($this->cacheKey !== null && count($this->frames) === (int)ceil($length / $chunkSize)) {
                        try {
                            AudioCache::setEncoded($this->cacheKey, [
                                'chunks' => $this->frames, 'complete' => true, 'frameCount' => count($this->frames),
                            ]);
                        } catch (Throwable) {
                        }
                    }
                }
            }
        }
        return [$data, min($length, $position + $chunkSize)];
    }

    private function usesStatefulConversion(array $context): bool
    {
        if (($this->info['bitDepth'] ?? $this->info['bitsPerSample'] ?? 16) !== 16) {
            return false;
        }
        [$targetRate, $targetChannels] = $this->targetFormat($context);
        return $targetRate !== (int)$this->info['rate']
            || $targetChannels !== (int)$this->info['numChannels'];
    }

    private function targetFormat(array $context): array
    {
        $codec = strtoupper($context['codec']);
        $rate = match ($codec) {
            'PCMA', 'PCMU', 'G729', 'GSM' => 8000,
            'OPUS' => 48000,
            default => (int)$context['frequency'],
        };
        return [$rate, $codec === 'GSM' ? 1 : (int)$context['channels']];
    }

    private function canKeepPcmConverter(array $context): bool
    {
        if ($this->pcmConverter === null || $this->converterFlushed
            || (bool)($context['loop'] ?? false) !== (bool)($this->context['loop'] ?? false)) {
            return false;
        }
        [$targetRate, $targetChannels] = $this->targetFormat($context);
        return $targetRate === $this->converterTargetRate
            && $targetChannels === $this->converterTargetChannels;
    }

    /** Convert sequential source blocks, then release only complete RTP PCM frames. */
    private function prepareConvertedAt(int $position, array $context): array
    {
        $length = strlen($this->audioData);
        if ($position >= $length && !$context['loop']) {
            $this->silenceFrame ??= $this->prepareSilenceFrame($context);
            return [$this->silenceFrame, $length];
        }

        [$targetRate, $targetChannels] = $this->targetFormat($context);
        $frameBytes = max(1, (int)round($targetRate * $context['ptime'] / 1000)) * $targetChannels * 2;
        $sourceChannels = (int)$this->info['numChannels'];
        $chunkSize = (int)$context['chunkSize'];
        if ($chunkSize <= 0 || $chunkSize % ($sourceChannels * 2) !== 0) {
            throw new \RuntimeException('Invalid source PCM frame size for stateful resampling');
        }
        $this->converterBufferLimit = max($this->converterBufferLimit, $frameBytes * 3);
        $bufferLimit = $this->converterBufferLimit;

        if ($this->pcmConverter === null) {
            $this->pcmConverter = new PcmStreamConverter(
                (int)$this->info['rate'], $sourceChannels, $targetRate, $targetChannels
            );
            $this->convertedPcm = new \ByteBuffer(max(4096, min($bufferLimit, $frameBytes * 2)));
            $this->converterReadPosition = $position;
            $this->converterTargetRate = $targetRate;
            $this->converterTargetChannels = $targetChannels;
            $this->converterBufferLimit = $bufferLimit;
            $this->primePcmConverter($position, $context);
        }

        if ($this->converterTargetRate !== $targetRate || $this->converterTargetChannels !== $targetChannels) {
            throw new \LogicException('PCM converter format changed without resetting playback state');
        }

        $this->fillConvertedFrame($context, $frameBytes, $bufferLimit);
        $buffer = $this->convertedPcm;
        if ($buffer === null || !$buffer->has($frameBytes)) {
            if ($buffer !== null && $buffer->length() > 0) {
                // The source duration can end between target packet boundaries.
                // Complete this final packet once, then switch to normal silence.
                $available = $buffer->length();
                $pcm = $buffer->pop($available) . str_repeat("\x00", $frameBytes - $available);
            } else {
                $this->silenceFrame ??= $this->prepareSilenceFrame($context);
                return [$this->silenceFrame, $length];
            }
        } else {
            $pcm = $buffer->pop($frameBytes);
        }

        if ($context['loop'] && $length > 0 && $position + $chunkSize >= $length) {
            $nextPosition = 0;
        } else {
            $nextPosition = min($length, $position + $chunkSize);
        }
        return [$pcm, $nextPosition, true];
    }

    private function fillConvertedFrame(array $context, int $frameBytes, int $bufferLimit): void
    {
        $buffer = $this->convertedPcm;
        $length = strlen($this->audioData);
        $chunkSize = (int)$context['chunkSize'];
        while ($buffer !== null && $buffer->length() < $frameBytes) {
            if ($this->converterReadPosition >= $length) {
                if ($context['loop'] && $length > 0) {
                    $this->converterReadPosition = 0;
                } else {
                    if (!$this->converterFlushed && $this->pcmConverter !== null) {
                        $tail = $this->pcmConverter->finish();
                        $this->appendConverted($tail, $bufferLimit);
                        $this->converterFlushed = true;
                    }
                    break;
                }
            }

            $pcm = substr($this->audioData, $this->converterReadPosition, $chunkSize);
            if (strlen($pcm) < $chunkSize) {
                $pcm = str_pad($pcm, $chunkSize, "\x00");
            }
            if ($this->pcmConverter === null) {
                throw new \LogicException('PCM converter was not initialized');
            }
            $this->appendConverted($this->pcmConverter->push($pcm), $bufferLimit);
            $this->converterReadPosition += $chunkSize;
        }
    }

    private function appendConverted(string $pcm, int $bufferLimit): void
    {
        if ($pcm === '') {
            return;
        }
        $buffer = $this->convertedPcm;
        if ($buffer === null || $buffer->length() + strlen($pcm) > $bufferLimit) {
            throw new \RuntimeException('Converted PCM lookahead exceeded its bounded buffer');
        }
        $buffer->append($pcm);
    }

    private function primePcmConverter(int $position, array $context): void
    {
        if ($this->pcmConverter === null || $position <= 0 || $this->audioData === '') {
            return;
        }
        $channels = (int)$this->info['numChannels'];
        $frameBytes = $channels * 2;
        $historyBytes = min(32 * $frameBytes, strlen($this->audioData));
        $historyBytes -= $historyBytes % $frameBytes;
        $start = max(0, $position - $historyBytes);
        $history = substr($this->audioData, $start, $position - $start);
        if ($context['loop'] && $start === 0 && $position < 32 * $frameBytes) {
            $missing = 32 * $frameBytes - strlen($history);
            $fromEnd = substr($this->audioData, -min($missing, strlen($this->audioData)));
            $fromEnd = substr($fromEnd, strlen($fromEnd) % $frameBytes);
            $history = $fromEnd . $history;
        }
        if ($history !== '') {
            // Seed only the FIR/DC history; priming output belongs before the
            // current source position and must never enter an RTP packet.
            $this->pcmConverter->push($history);
        }
    }

    private function prepareSilenceFrame(array $context): string
    {
        [$targetRate, $targetChannels] = $this->targetFormat($context);
        $silence = str_repeat("\x00", max(1, (int)round($targetRate * $context['ptime'] / 1000)) * $targetChannels * 2);
        $targetInfo = $this->info;
        $targetInfo['rate'] = $targetRate;
        $targetInfo['numChannels'] = $targetChannels;
        $targetInfo['bitDepth'] = 16;
        $data = ($this->prepare)($silence, $targetInfo, $context);
        if (!is_string($data) || $data === '') {
            throw new \RuntimeException('Audio silence frame preparation returned an empty frame');
        }
        return $data;
    }

    /** Recover a paused PCM frame before changing packet duration. */
    private function restorePendingPcm(): bool
    {
        $queued = '';
        if ($this->pending !== null) {
            if (!($this->pending[2] ?? false)) {
                return false;
            }
            $queued .= $this->pending[0];
        }
        if ($queued === '') {
            return true;
        }

        $buffer = $this->convertedPcm;
        if ($buffer === null) {
            return false;
        }
        $remaining = $buffer->length() > 0 ? $buffer->pop($buffer->length()) : '';
        $buffer->clear();
        if (strlen($queued) + strlen($remaining) > $this->converterBufferLimit) {
            return false;
        }
        $buffer->append($queued . $remaining);
        return true;
    }

    private function resetPcmConverter(): void
    {
        $this->pcmConverter = null;
        $this->convertedPcm = null;
        $this->converterReadPosition = 0;
        $this->converterFlushed = false;
        $this->converterTargetRate = 0;
        $this->converterTargetChannels = 0;
        $this->converterBufferLimit = 0;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->generation++;
        $this->frames = [];
        $this->pending = null;
        $this->silenceFrame = null;
        $this->encoder = null;
        $this->audioData = '';
        $this->resetPcmConverter();
    }
}
