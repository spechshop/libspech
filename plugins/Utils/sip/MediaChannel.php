<?php

namespace libspech\Rtp;

use bcg729Channel;
use ByteBuffer;
use Closure;
use gsmChannel;
use InvalidArgumentException;
use libspech\Cache\cache;
use libspech\Cli\cli;
use libspech\Network\network;
use opusChannel;
use RuntimeException;
use SocketMutable;
use Swoole\Buffer;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;
use Throwable;
use function libspech\Sip\volumeAverage;
use function psampler_binary_slice;


class MediaChannel
{
    public const DEFAULT_PACKET_TIME_MS = 20;
    private const GSM_PCM_BYTES_PER_FRAME = 320;
    private const GSM_BYTES_PER_FRAME = 33;
    private const GSM_FRAME_DURATION_MS = 20;
    private const MAX_RELAY_BACKLOG_MS = 200;

    /** @var array<int,string> */
    private const RTP_AVP_STATIC_CODECS = [
        0 => 'PCMU/8000/1',
        // Historical libspech raw PCM binding retained for compatibility.
        1 => 'PCM/8000/1',
        3 => 'GSM/8000/1',
        8 => 'PCMA/8000/1',
        10 => 'L16/44100/2',
        11 => 'L16/44100/1',
        18 => 'G729/8000/1',
        // PT 101 is not static RTP/AVP, but remains a legacy libspech fallback.
        101 => 'telephone-event/8000/1',
    ];

    public bool $active = true;

    public int $connectTimeout = 30;
    public bool $debugEnabled = false;
    public SocketMutable $socket;
    /**
     * Array de membros com estrutura:
     * [
     *     'address' => string,
     *     'port' => int,
     *     'channels' => int,
     *     'codec' => string,
     *     'pt' => int, // alias legado de txPt
     *     'txPt' => int,
     *     'rxPt' => int,
     *     'ptime' => int,
     *     'samplesPerPacket' => int,
     *     'pcmAccumulator' => string,
     *     'relayPcmBuffer' => ByteBuffer,
     *     'relayFrameBytes' => int,
     *     'relayWake' => \Swoole\Coroutine\Channel,
     *     'config' => array,
     *     'opusEncoder' => ?opusChannel,
     *     'opusDecoder' => ?opusChannel,
     *     'gsmEncoder' => ?gsmChannel,
     *     'gsmDecoder' => ?gsmChannel,
     *     'frequency' => int,
     *     'rtpChannel' => rtpChannel // owner de PT, sequence, timestamp e SSRC
     * ]
     *
     * @var array<string, array<string,mixed>>
     */
    public array $members = [];
    public int $defaultCodec = 8;
    public bcg729Channel $channelEncode;
    public bcg729Channel $channelDecode;
    public array $ptCodecs = [
        0 => 'PCMU',
        1 => 'PCM',
        3 => 'GSM',
        8 => 'PCMA',
        18 => 'G729', // G729
        101 => 'telephone-event', // DTMF
    ];
    public array $ptCodecsFrequency = [
        'PCMU' => 8000,
        'PCM' => 8000,
        'GSM' => 8000,
        'PCMA' => 8000,
        'L16' => 44100,
        'G729' => 8000, // G729
        'telephone-event' => 8000, // DTMF
    ];
    /** @var array<int,int> RTP payload type => clock rate negotiated */
    public array $ptFrequencies = [];
    public ?opusChannel $opusChannel = null;
    public string $callId;
    public array $codecMapper = [];
    /** @var array<int,string> Explicit SDP mappings used for packets sent by libspech. */
    public array $txCodecMapper = [];
    /** @var array<int,string> Explicit SDP mappings used for packets received by libspech. */
    public array $rxCodecMapper = [];
    public $onReceiveCallable = null;
    public $onDtmfCallable = null;
    public $onVadChangeCallable = null;
    public $onRecordingCallable = null;
    public bool $vadEnabled = false;
    public bool $isVoiceActive = false;
    public bool $recordingEnabled = false;
    public array $audioMetrics = [
        'total_packets' => 0,
        'lost_packets' => 0,
        'avg_energy' => 0.0,
        'voice_time' => 0.0,
        'silence_time' => 0.0,
        'rtcp_packets' => 0,
        'dtmf_events' => 0,
        'bytes_received' => 0,
        'jitter' => 0.0,
        'first_arrival' => 0.0,
        'last_arrival' => 0.0,
        'max_seq_gap' => 0,
        'codecs' => [],
    ];
    public array $registeredIds = [];
    public float $silenceProbeInterval = 0.5;
    public array $rtpChans = [];
    public Socket $eventSock;
    public int $listenPort = 0;
    public array $openChannels = [];
    public int $portList = 0;
    public array $options = [];
    public int $retrys = 0;
    public mixed $ssrc = 0;
    public mixed $onStartCallable = false;
    public bool $dtmfInUse = false;
    public array $ptCodecsChannels = [];
    public mixed $packetOnTimeoutCallable = false;
    private int $packetTimeMs = self::DEFAULT_PACKET_TIME_MS;
    private bool $receiveOnlyMode = false;
    private bool $receiveCallbackEnabled = true;
    private ?Closure $injectedRtpObserver = null;
    private int $lastReceivedAudioAt = 0;
    private mixed $unknownEndpointCallable = null;
    private ?EarlyMediaAcousticTap $earlyMediaAcousticTap = null;
    private string|false|null $receivedPcmForAcoustics = null;
    private bool $nativeRtpReceive = false;
    private array $settings = [];
    /** @var array<string,array{mapping:string,codec:?string,frequency:?int}> Parsed by mapping content, never by mutable PT/member identity. */
    private array $parsedCodecMappings = [];
    /** @var array<string,array{codec:string,frequency:int,channels:int,format:array{frequency:int,channels:int}}> */
    private array $memberPcmFormats = [];
    /** @var array<string,true> Explicitly replaced transports cannot autojoin. */
    private array $retiredMemberEndpoints = [];
    private $lastVoiceActivity = 0;
    private ?Channel $blockChannel = null;
    private float $vadThreshold = 2.0;
    private int $vadHangoverFrames = 20;
    private int $vadCurrentHangover = 0;
    private string $recordingPath = '';
        private array $dtmfLastEvent = []; // Cache para detectar retransmissões RFC 4733
        private int $dtmfDebounceMs = 100; // Guard temporal por (ssrc) para evitar disparo múltiplo do mesmo dígito
private array $dtmfPacketCache = [];
private array $dtmfFiredGuard = [];
    // Estado por ssrc para cálculo barato de perda/jitter (RFC 3550), sem funções pesadas
    private bool $audioMetricsEnabled = false;
    private bool $endpointMetricsEnabled = false;
    private const ENDPOINT_METRICS_LIMIT = 32;
    private const ENDPOINT_STREAM_LIMIT = 8;
    private array $endpointMetrics = [];
    private array $endpointRejected = [];
    private int $endpointOverflow = 0;
    private int $endpointStreamOverflow = 0;
    private int $endpointRejectedOverflow = 0;
    private array $rtpStats = [];
    private int $metricJitterFrequency = 0;
    private bool $adaptationEnabled = false;
    private array $qualityReports = [];
    private int $adaptationCheckInterval = 50;
    private int $packetsProcessed = 0;
    private array $lastVadActivity = [];
    private int $vadTimeoutSeconds = 10;
    private float $vadRegistrationThreshold = 2.0;
    private float $lastSilenceProbeAt = 0.0;
    /** @var array<string,bool> legs currently driven by an internal media source */
    private array $injectedLegs = [];
    /** @var array<string,PcmStreamConverter> Logical source leg/member to target leg/member. */
    private array $relayPcmStreams = [];
    /** @var array<string,PcmStreamConverter> One active injection stream per leg. */
    private array $injectionPcmStreams = [];
    /** @var array<string,bool> members whose relayed PCM is being drained by a pacer */
    private array $relayPacerRunning = [];
    /** @var array<string,int> next monotonic send deadline per destination member */
    private array $relayNextSendAtNs = [];
    /** @var array<string,array<string,int|float|string>> */
    private array $relayMetrics = [];
    /** @var array<int,string> source SSRC => member id */
    private array $rtpChanMemberIds = [];
    /** @var array<string,string> */
    private array $legMemberIds = ['a' => '', 'b' => ''];
    private Closure $onDestructCallable;
    private array $cacheKeys = [];

    public function __construct(Socket|SocketMutable &$socket, string $callId)
    {
        // A non-static closure created here is bound to $this and makes the
        // MediaChannel retain itself. That delays destruction of closed RTP
        // sockets until cyclic GC happens to run.
        $this->onDestructCallable = static function (): void {
        };

        $this->settings = [
            'sendSilenceProbeToMembers' => true,
        ];
        $this->socket = $socket;
        $this->callId = $callId;


        $this->channelEncode = new bcg729Channel();
        $this->channelDecode = new bcg729Channel();

        $this->blockChannel = new Channel(1);


        $this->adaptationEnabled = false;
        $this->qualityReports = [];
        $this->adaptationCheckInterval = 50;
        $this->packetsProcessed = 0;
        $this->eventSock = new SocketMutable(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->rtpChans = [];
        $this->listenPort = $this->socket->getsockname()['port'];
    }

    public function setSettings(array $settings): void
    {
        $this->settings = $settings;
    }

    /** Opt in before start(); unavailable native APIs fall back to recvfrom(). */
    public function setNativeRtpReceive(bool $enabled): void
    {
        $this->nativeRtpReceive = $enabled;
    }

    /**
     * Define o ptime default do MediaChannel.
     *
     * Membros que não informaram ptime continuam acompanhando este valor. Membros
     * com ptime explícito preservam sua configuração individual.
     */
    public function setPacketTime(int $ptimeMs): void
    {
        if ($ptimeMs <= 0) {
            throw new InvalidArgumentException('Packet time deve ser maior que 0');
        }

        foreach ($this->members as $member) {
            if (($member['ptimeExplicit'] ?? false) === true) {
                continue;
            }
            $this->validatePacketTimeForCodec($ptimeMs, (string)($member['codec'] ?? ''));
        }

        $this->packetTimeMs = $ptimeMs;

        foreach ($this->rtpChans as $ssrc => $channel) {
            $memberId = $this->rtpChanMemberIds[$ssrc] ?? null;
            if ($memberId !== null && ($this->members[$memberId]['ptimeExplicit'] ?? false) === true) {
                continue;
            }
            if ($channel instanceof rtpChannel) {
                $channel->setPacketTime($ptimeMs);
            }
        }

        foreach ($this->members as $id => $member) {
            if (($member['ptimeExplicit'] ?? false) === true) {
                continue;
            }
            if (($member['rtpChannel'] ?? null) instanceof rtpChannel) {
                $this->members[$id]['rtpChannel']->setPacketTime($ptimeMs);
                $this->members[$id]['ptime'] = $ptimeMs;
                $this->members[$id]['samplesPerPacket'] = $this->members[$id]['rtpChannel']->samplesPerPacket;
                $this->members[$id]['relayFrameBytes'] = $this->members[$id]['samplesPerPacket'] * $this->members[$id]['channels'] * 2;
                // Um residual criado com o frame anterior não pode ser reinterpretado
                // com outro tamanho de packetização.
                $this->members[$id]['pcmAccumulator'] = '';
                $this->clearRelayBufferForMember($id);
                unset($this->relayNextSendAtNs[$id]);
            }
        }
    }

    private function validatePacketTimeForCodec(int $ptimeMs, string $codec): void
    {
        if (strtoupper(trim($codec)) === 'GSM' && ($ptimeMs % self::GSM_FRAME_DURATION_MS) !== 0) {
            throw new InvalidArgumentException('Packet time de GSM deve ser múltiplo de 20 ms');
        }
    }

    private function clearRelayBufferForMember(string $id): void
    {
        $buffer = $this->members[$id]['relayPcmBuffer'] ?? null;
        if ($buffer instanceof ByteBuffer) {
            $buffer->clear();
        }
        unset($this->members[$id]['relayPcmAccumulator']);
    }

    public function getPacketTime(): int
    {
        return $this->packetTimeMs;
    }

    public function onReceive(callable $callback): void
    {
        $this->onReceiveCallable = $callback;
    }

    /** Observe successfully sent unpaced PCM injection, not forwarded peer RTP.
     * The observer must not block or perform network I/O. */
    public function setInjectedRtpObserver(?Closure $observer): void
    {
        $this->injectedRtpObserver = $observer;
    }

    /** Opt-in admission: bind a trusted endpoint synchronously, or its packet is dropped. */
    public function onUnknownEndpoint(callable $callback): void
    {
        $this->unknownEndpointCallable = $callback;
    }

    /** Controls subsequent callback invocations without removing the registered callable. */
    public function setReceiveCallbackEnabled(bool $enabled): void
    {
        $this->receiveCallbackEnabled = $enabled;
    }

    /** Last admitted audio arrival, including packets whose callback was disabled. */
    public function getLastReceivedAudioAt(): int
    {
        return $this->lastReceivedAudioAt;
    }

    /** Independent opt-in observer; existing callbacks and members are untouched. */
    public function setEarlyMediaAcousticTap(?EarlyMediaAcousticTap $tap): void
    {
        $this->earlyMediaAcousticTap?->close('tap_replaced');
        $this->earlyMediaAcousticTap = $tap;
    }

    public function close(): void
    {
        $this->earlyMediaAcousticTap?->close('channel_closed');
        $this->earlyMediaAcousticTap = null;
        $this->receivedPcmForAcoustics = null;
        $this->active = false;
        // Wake the coroutine that owns recvfrom so it can close its socket.
        // This keeps the longer idle timeout without delaying port release.
        $this->socket->cancel(SWOOLE_EVENT_READ);
        // cancel() resumes a suspended receiver synchronously. If no receiver
        // exists (close before start, or close from its callback), close here.
        if (!$this->socket->isClosed()) {
            $this->socket->destroy();
        }
        foreach ($this->members as $member) {
            $member['relayWake']->close();
        }
        // Teardown discards DSP history and residual PCM; it must never emit a FIR tail.
        $this->relayPcmStreams = [];
        $this->injectionPcmStreams = [];
        $this->parsedCodecMappings = [];
        $this->memberPcmFormats = [];

        // RtpSession installs closures that capture itself. Clear them
        // explicitly so MediaChannel -> callback -> RtpSession -> socket does
        // not retain closed kernel FDs until an eventual cyclic-GC pass.
        $this->onReceiveCallable = null;
        $this->injectedRtpObserver = null;
        $this->unknownEndpointCallable = null;
        $this->onDtmfCallable = null;
        $this->onVadChangeCallable = null;
        $this->onRecordingCallable = null;
        $this->onStartCallable = false;
        $this->packetOnTimeoutCallable = false;

        try {
            if (!$this->eventSock->isClosed()) {
                $this->eventSock->close();
            }
        } catch (Throwable $e) {
        }

        // Limpa o blockChannel
        if ($this->blockChannel) {
            try {
                // Consumir dados pendentes
                while (!$this->blockChannel->isEmpty()) {
                    $this->blockChannel->pop(0.001);
                }
                // Fechar o channel
                $this->blockChannel->close();
            } catch (Throwable $e) {
            }
        }

        // Limpa os canais opus
        foreach ($this->openChannels as $channel) {
            try {
                if (is_a($channel, opusChannel::class)) {
                    if (method_exists($channel, 'destroy')) {
                        $channel->destroy();
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // Limpa os rtpChans
        foreach ($this->rtpChans as $channel) {
            try {
                if (is_a($channel, rtpChannel::class)) {
                    if (property_exists($channel, 'bcg729Channel')) {
                        $channel->bcg729Channel->close();
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // Política de fechamento: PCM residual é descartado. Completar com silêncio
        // enviaria áudio novo durante teardown e poderia atrasar/ultrapassar o BYE.
        foreach ($this->members as $id => $member) {
            try {
                $destroyedOpus = [];
                foreach (['opusEncoder', 'opusDecoder', 'opus'] as $opusKey) {
                    $opus = $member[$opusKey] ?? null;
                    if (!$opus instanceof opusChannel) {
                        continue;
                    }
                    $objectId = spl_object_id($opus);
                    if (!isset($destroyedOpus[$objectId]) && method_exists($opus, 'destroy')) {
                        $opus->destroy();
                        $destroyedOpus[$objectId] = true;
                    }
                }
                if (($member['bcg729Channel'] ?? null) instanceof bcg729Channel) {
                    $member['bcg729Channel']->close();
                }
                foreach (['gsmEncoder', 'gsmDecoder'] as $gsmKey) {
                    $gsm = $member[$gsmKey] ?? null;
                    if ($gsm instanceof gsmChannel) {
                        $gsm->close();
                    }
                }
                $this->members[$id]['pcmAccumulator'] = '';
                $this->clearRelayBufferForMember($id);
                if (isset($member['rtpChannel'])) {
                    unset($member['rtpChannel']);
                }
            } catch (Throwable $e) {
            }
        }

        // Limpa arrays
        $this->members = [];
        $this->injectedLegs = [];
        $this->relayPacerRunning = [];
        $this->relayNextSendAtNs = [];
        $this->relayMetrics = [];
        $this->rtpChans = [];
        $this->rtpChanMemberIds = [];
        $this->openChannels = [];

//        cli::pcl("MediaChannel fechado Call-ID: {$this->callId}", 'green');
    }

    /** The receiveOnly trunk callback can lend its already decoded PCM synchronously. */
    public function shareReceivedPcmForAcoustics(string $pcm): void
    {
        if ($this->earlyMediaAcousticTap) $this->receivedPcmForAcoustics = $pcm;
    }

    /** Keep RTP/member bookkeeping and callbacks, without forwarding received media. */
    public function setReceiveOnlyMode(bool $enabled): void
    {
        $this->receiveOnlyMode = $enabled;
    }

    public function onDtmf(callable $callback): void
    {
        $this->onDtmfCallable = $callback;
    }

    public function onVadChange(callable $callback): void
    {
        $this->onVadChangeCallable = $callback;
    }

    public function block($callback = null): void
    {
        if ($callback) {
            $callback($this);
        }
        $this->blockChannel->pop();
    }

    public function onDestruct(callable $callback): void
    {
        $this->onDestructCallable = $callback;
    }

    public function __destruct()
    {
        ($this->onDestructCallable)(...)();
    }

    public function enableVAD(float $threshold = 2.0): void
    {
        $this->vadEnabled = true;
        $this->vadThreshold = $threshold;
    }

    /**
     * Define o valor mínimo de energia para registrar um ID pelo VAD
     */
    public function setVadRegistrationThreshold(float $threshold): void
    {
        $this->vadRegistrationThreshold = $threshold;
    }

    /**
     * Define o timeout em segundos para IDs registrados pelo VAD
     */
    public function setVadTimeout(int $timeoutSeconds): void
    {
        $this->vadTimeoutSeconds = $timeoutSeconds;
    }

    public function onStart(callable $callable): void
    {
        $this->onStartCallable = $callable;
    }

    public function start(): void
    {
        Coroutine::create(function () {
            try {
                $this->active = true;

                $nativeBuffer = null;
                if ($this->nativeRtpReceive
                    && function_exists('psampler_binary_slice')
                    && class_exists(Buffer::class, false)
                    && method_exists($this->socket, 'recvfromInto')
                    && method_exists(ByteBuffer::class, 'supportsNativeBuffer')) {
                    $candidate = new Buffer(65536);
                    if (ByteBuffer::supportsNativeBuffer($candidate)) {
                        $nativeBuffer = $candidate;
                    }
                    unset($candidate);
                }

                if (is_callable($this->onStartCallable)) go($this->onStartCallable, $this->callId);


                $lastPacketTime = microtime(true);
                $lastDebug = $lastPacketTime;

                while (true) {
                    if (!$this->active) {
                        // close() is normally called by the RTP control coroutine
                        // while recvfrom() belongs to this coroutine. Swoole may
                        // reject a cross-coroutine close, so the owner performs the
                        // definitive close after cancellation or receive timeout.
                        try {
                            if (method_exists($this->socket, 'destroy')) {
                                $this->socket->destroy();
                            } elseif (!$this->socket->isClosed()) {
                                $this->socket->close();
                            }
                        } catch (Throwable) {
                        }
                        try {
                            if (method_exists($this->eventSock, 'destroy')) {
                                $this->eventSock->destroy();
                            } elseif (!$this->eventSock->isClosed()) {
                                $this->eventSock->close();
                            }
                        } catch (Throwable) {
                        }
                        return;
                    }
                    $peer = ['address' => '0.0.0.0', 'port' => 0];
                    // Sleep until existing maintenance is due; close() cancels the read.
                    $now = microtime(true);
                    $receiveTimeout = max(0.001, $this->connectTimeout - ($now - $lastPacketTime));
                    if (!$this->receiveOnlyMode && $this->members !== [] && $this->settings['sendSilenceProbeToMembers']) {
                        $receiveTimeout = min($receiveTimeout, max(0.001,
                            $this->silenceProbeInterval - ($now - max($lastPacketTime, $this->lastSilenceProbeAt))));
                    }
                    if ($nativeBuffer !== null) {
                        $bytes = $this->socket->recvfromInto($nativeBuffer, $peer, $receiveTimeout);
                        $packetLength = $bytes === false ? 0 : $bytes;
                        $packet = $packetLength > 0;
                        // recvfrom's falsey string "0" also follows the idle path.
                        if ($packetLength === 1 && psampler_binary_slice($nativeBuffer, 0, 1) === '0') {
                            $packet = false;
                        }
                    } else {
                        $packet = $this->socket->recvfrom($peer, $receiveTimeout);
                        $packetLength = $packet === false ? 0 : strlen($packet);
                    }
                    $currentTime = microtime(true);


                    if (!$packet) {
                        $now = $currentTime;
                        $elapsed = $now - $lastPacketTime;


                        $errCode = (int)($this->socket->errCode ?? 0);
                        if ($nativeBuffer !== null && ($bytes === 0
                                || ($bytes === false && defined('SOCKET_EMSGSIZE') && $errCode === SOCKET_EMSGSIZE))) {
                            // Empty/oversized datagrams are not fatal and do not
                            // refresh inactivity. Run the existing idle policy.
                            $errCode = 0;
                        }

                        if ($errCode !== 0 && !in_array($errCode, [110, 11, 35], true)) {
                            $this->unblock();
                            $this->socket->close();
                            $this->eventSock->close();

                            if ($this->active)
                                if (is_callable($this->packetOnTimeoutCallable)) {
                                    call_user_func($this->packetOnTimeoutCallable, $this->callId);
                                }
                            return;
                        }

                        // Enquanto ainda não passou o timeout final, tenta acordar os members.
                        if ($elapsed < $this->connectTimeout) {


                            // disabled

//                        if ($this->socket->getsockname()['port'] == $this->listenPort) {
//                            $try = $this->socket->getsockname()['port']-1;
//                            if (network::isPortAvailable($try, 'udp')) {
//                                cli::pcl("PORTA: $try disponivel", 'bold_green');
//                            } else {
//                                cli::pcl("PORTA: $try indisponivel", 'bold_red');
//                            }
//                            $this->socket->close();
//                            $this->socket = new \SocketMutable(AF_INET, SOCK_DGRAM, 0);
//                            if (!$this->socket->bind('0.0.0.0', (int)$try)) {
//                                cli::pcl("SOCKET ERROR: {$this->socket->errCode} {$this->socket->errMsg} PORTA: $try", 'bold_red');
//                            } else {
//                                cli::pcl("SOCKET BIND: {$this->socket->errCode} {$this->socket->errMsg} PORTA: " . $this->socket->getsockname()['port'], 'bold_green');
//                            }
//                        }

                            if (!$this->receiveOnlyMode && $this->settings['sendSilenceProbeToMembers']) $this->sendSilenceProbeToMembers($now);
                            continue;
                        }
                        if ($elapsed >= $this->connectTimeout) {
                            // Agora sim: timeout real da chamada.
                            cli::pcl(
                                "TIMEOUT: no packets received for {$elapsed} seconds, exceed: {$this->connectTimeout}",
                                'bold_red'
                            );
                        }


                        $this->unblock();
                        $this->socket->close();
                        $this->eventSock->close();

                        if (is_callable($this->packetOnTimeoutCallable)) {
                            call_user_func($this->packetOnTimeoutCallable, $this->callId);
                        }

                        return;
                    } else {
                        if ($peer['port'] === 5060) continue;
                    }


                    $idFrom = "{$peer['address']}:{$peer['port']}";
                    if ($this->retiredMemberEndpoints !== [] && isset($this->retiredMemberEndpoints[$idFrom])
                        && $this->unknownEndpointCallable === null) {
                        // Without an explicit admission callback retired transports
                        // remain blocked. With one, parse RTP and delegate to that
                        // callback; the endpoint must still be explicitly rebound
                        // before the packet can enter the media or relay pipeline.
                        continue;
                    }
                    // Read the native header once: RTCP classification and RTP parsing
                    // share it. Short datagrams keep their previous RTCP policy.
                    $nativeHeader = $nativeBuffer === null
                        ? null
                        : psampler_binary_slice($nativeBuffer, 0, min(12, $packetLength));
                    if ($this->isRtcpPacket($nativeHeader ?? $packet)) {
                        if ($this->audioMetricsEnabled) {
                            $this->audioMetrics['rtcp_packets']++;
                        }
                        continue;
                    }


                    $rtpc = $nativeBuffer === null
                        ? new rtpc($packet)
                        : rtpc::fromNativeBuffer($nativeBuffer, $packetLength, $nativeHeader);

                    if (!$rtpc->isValidRtpPacket()) {
                        if ($this->endpointMetricsEnabled) $this->countEndpointRejected($idFrom, 'invalid_rtp');
                        continue;
                    }


                    // The parser keeps its permissive public payload contract. Strip
                    // validated RTP padding only at the media admission boundary.
                    if ($rtpc->padding) {
                        $rtpc->payloadRaw = substr($rtpc->payloadRaw, 0, -ord($rtpc->payloadRaw[-1]));
                    }
                    $sourceMember = $this->members[$idFrom] ?? null;
                    if ($sourceMember === null && $this->unknownEndpointCallable !== null) {
                        // Do not create a provisional relay recipient, codec or
                        // activity record before the session authorizes the peer.
                        ($this->unknownEndpointCallable)($rtpc, $peer, $this);
                        $sourceMember = $this->members[$idFrom] ?? null;
                        if (!$this->active || $sourceMember === null) {
                            if ($this->endpointMetricsEnabled) $this->countEndpointRejected($idFrom, 'unknown_endpoint');
                            continue;
                        }
                    }
                    $lastPacketTime = $currentTime;
                    $this->packetsProcessed++;

                    $pt = $rtpc->getCodec();


                    $ssrcOrigin = $this->generateDeterministicSsrc($idFrom);
                    $ssrc = $ssrcOrigin;


                    $codec = $this->resolveRxCodecNameForMember($pt, $sourceMember);
                    if ($codec === null) {
                        // PT sem rtpmap explícito e sem binding RTP/AVP conhecido.
                        if ($this->endpointMetricsEnabled) $this->countEndpointRejected($idFrom, 'unsupported_payload');
                        continue;
                    }
                    $sourceCodec = strtoupper($codec);
                    // Reuse only until a callback or socket send can change public
                    // negotiation state. Resolve again after onReceive below.
                    $sourceFrequency = null;


                    $endpointSample = null;
                    if ($this->endpointMetricsEnabled) {
                        $sourceFrequency = $this->resolveRxFrequencyForMember($pt, $sourceMember);
                        $endpointSample = $this->recordEndpointRx($idFrom, (string)($sourceMember['leg'] ?? ''),
                            $packetLength, $currentTime, $rtpc, $sourceFrequency, $sourceCodec === 'TELEPHONE-EVENT');
                    }
                    if ($this->audioMetricsEnabled) {
                        // Contagem, bytes e chegada cobrem somente RTP válido e mapeado; RTCP fica separado.
                        $this->audioMetrics['total_packets']++;
                        $this->audioMetrics['bytes_received'] += $packetLength;
                        if ($this->audioMetrics['first_arrival'] === 0.0) {
                            $this->audioMetrics['first_arrival'] = $currentTime;
                        }
                        $this->audioMetrics['last_arrival'] = $currentTime;

                        // Contagem por codec, perda estimada e jitter (RFC 3550).
                        $this->audioMetrics['codecs'][$codec] = ($this->audioMetrics['codecs'][$codec] ?? 0) + 1;

                        $freqStat = $sourceFrequency ??= $this->resolveRxFrequencyForMember($pt, $sourceMember);
                        if ($this->endpointMetricsEnabled) {
                            // Reuse the per-endpoint estimator; never mix SSRCs from different peers.
                            if ($endpointSample !== null) {
                                [$gap, $jitter] = $endpointSample;
                                $this->audioMetrics['lost_packets'] += $gap;
                                $this->audioMetrics['max_seq_gap'] = max($this->audioMetrics['max_seq_gap'], $gap);
                                $this->audioMetrics['jitter'] = $jitter;
                                $this->metricJitterFrequency = $freqStat;
                            }
                        } else {
                        $arrivalTs = $currentTime * $freqStat;
                        $statsSsrc = $rtpc->ssrc;
                        if (isset($this->rtpStats[$statsSsrc])) {
                            // No yield in this block: update in place without
                            // keeping a snapshot that forces copy-on-write.
                            $stats = &$this->rtpStats[$statsSsrc];

                            // Conta lacunas somente ao avançar; atrasados/duplicados não movem a sequência.
                            $seqDelta = ($rtpc->sequence - $stats['seq']) & 0xFFFF;
                            if ($seqDelta > 0 && $seqDelta < 0x8000) {
                                $seqGap = $seqDelta - 1;
                                if ($seqGap > 0 && $seqGap < 1000) {
                                    // Estimativa cumulativa: sem histórico, pacote tardio não corrige lacuna anterior.
                                    $this->audioMetrics['lost_packets'] += $seqGap;
                                    if ($seqGap > $this->audioMetrics['max_seq_gap']) {
                                        $this->audioMetrics['max_seq_gap'] = $seqGap;
                                    }
                                }
                                $stats['seq'] = $rtpc->sequence;
                            }

                            // Mudança de clock inicia uma série de jitter independente.
                            if ($stats['frequency'] !== $freqStat) {
                                $stats['frequency'] = $freqStat;
                                $stats['transit'] = $arrivalTs - $rtpc->timestamp;
                                $stats['jitter'] = 0.0;
                            } else {
                                // Jitter interarrival (RFC 3550): J += (|D| - J) / 16
                                $transit = $arrivalTs - $rtpc->timestamp;
                                $d = $transit - $stats['transit'];
                                if ($d < 0) $d = -$d;
                                $stats['jitter'] += ($d - $stats['jitter']) / 16;
                                $stats['transit'] = $transit;
                            }
                            $this->audioMetrics['jitter'] = $stats['jitter'];
                            unset($stats);
                        } else {
                            $this->rtpStats[$statsSsrc] = [
                                'seq' => $rtpc->sequence,
                                'transit' => $arrivalTs - $rtpc->timestamp,
                                'jitter' => 0.0,
                                'frequency' => $freqStat,
                            ];
                            $this->audioMetrics['jitter'] = 0.0;
                        }
                        $this->metricJitterFrequency = $freqStat;
                        }
                    }


                    if (!array_key_exists($ssrc, $this->rtpChans)) {
                        $sourcePtime = ($sourceMember['rtpChannel'] ?? null) instanceof rtpChannel
                            ? $sourceMember['rtpChannel']->packetTimeMs
                            : (int)($sourceMember['ptime'] ?? $this->packetTimeMs);
                        $sourceFrequency ??= $this->resolveRxFrequencyForMember($pt, $sourceMember);
                        $this->rtpChans[$ssrc] = new rtpChannel($pt, $sourceFrequency, $sourcePtime, $ssrc);
                        $this->rtpChanMemberIds[$ssrc] = $idFrom;
                        $this->rtpChans[$ssrc]->sequenceNumber = $rtpc->sequence;
                        $this->rtpChans[$ssrc]->timestamp = $rtpc->timestamp;
                    }

                    if (!$this->isMember($idFrom)) {
                        $this->addMember([
                            'address' => $peer['address'],
                            'port' => $peer['port'],
                            'codec' => $codec,
                            'pt' => $pt,
                            'txPt' => $pt,
                            'rxPt' => $pt,
                            'ssrc' => $ssrcOrigin,
                            'ssrcReceived' => $rtpc->ssrc,
                            'timestamp' => $rtpc->timestamp,
                            'config' => $this->options['config'] ?? [],
                            'opus' => $this->members[$idFrom]['opus'] ?? null,
                            'frequency' => $sourceFrequency ??= $this->resolveRxFrequencyForMember($pt, $sourceMember),
                        ]);
                    }


                    if ($sourceCodec === 'TELEPHONE-EVENT') {
                        $this->earlyMediaAcousticTap?->receive($rtpc, $sourceMember ?? [], $sourceCodec,
                            $sourceFrequency ??= $this->resolveRxFrequencyForMember($pt, $sourceMember), 1);
                        if ($this->audioMetricsEnabled) {
                            $this->audioMetrics['dtmf_events']++;
                        }
                        if (!$this->receiveOnlyMode) {
                            $this->forwardDtmfToMembers($rtpc, $peer, $idFrom);
                        }
                        $this->processDtmf($rtpc, $peer);
                        continue;
                    }


                    // Reuse the receive timestamp; activity must not depend on
                    // the optional observer or add another clock read per packet.
                    $this->lastReceivedAudioAt = (int)$currentTime;
                    if ($this->unknownEndpointCallable !== null
                        && ($sourceMember['ssrcReceived'] ?? null) !== $rtpc->ssrc) {
                        // Remember identity from an admitted audio endpoint even
                        // when the periodic observer is disabled. Write on change.
                        $this->members[$idFrom]['ssrcReceived'] = $rtpc->ssrc;
                    }
                    if ($this->receiveCallbackEnabled && $this->onReceiveCallable) {
                        // Run inline to avoid creating a coroutine for each packet.
                        ($this->onReceiveCallable)($rtpc, $peer, $this, $this->rtpChans[$ssrc]);
                    }

                    // Member registration above creates the GSM/Opus decoders;
                    // the trunk callback owns decoding, recording, VAD and PCM.
                    // Nothing below this boundary is required by that callback.
                    if ($this->receiveOnlyMode) {
                        if ($this->earlyMediaAcousticTap) {
                            $member = $this->members[$idFrom] ?? [];
                            $this->earlyMediaAcousticTap->receive($rtpc, $member, $sourceCodec,
                                $this->resolveRxFrequencyForMember($pt, $member),
                                (int)($member['channels'] ?? 1), $this->receivedPcmForAcoustics);
                            $this->receivedPcmForAcoustics = null;
                        }
                        continue;
                    }


                    $sourceMember = $this->members[$idFrom] ?? [];
                    $sourceFrequency = $this->resolveRxFrequencyForMember($pt, $sourceMember);
                    if ($sourceFrequency <= 0) $sourceFrequency = 8000;

                    $sourceChannels = (int)($sourceMember['channels'] ?? $this->ptCodecsChannels[$pt] ?? 1);
                    if ($sourceChannels <= 0) $sourceChannels = 1;


                    $pcmData = false;
                    $convertedPcm = [];
                    $isG711 = $sourceCodec === 'PCMA' || $sourceCodec === 'PCMU';

                    foreach (array_keys($this->members) as $targetId) {
                        if ($targetId === $idFrom) continue;
                        if ($this->dtmfInUse) continue;

                        $targetChannel = $this->members[$targetId]['rtpChannel'];
                        // G.711 has one byte per sample/channel: trust the actual
                        // payload duration, not the source's configured ptime.
                        if ($sourceCodec === $this->members[$targetId]['codec']
                            && $sourceFrequency === (int)$this->members[$targetId]['frequency']
                            && $sourceChannels === (int)($this->members[$targetId]['channels'] ?? 1)
                            && ($isG711
                                ? strlen($rtpc->payloadRaw) === $targetChannel->samplesPerPacket * $sourceChannels
                                : $this->rtpChans[$ssrc]->packetTimeMs === $targetChannel->packetTimeMs)
                            && $this->members[$targetId]['relayPcmBuffer']->length() === 0
                            && !isset($this->relayPacerRunning[$targetId])) {
                            $packet = $targetChannel->buildAudioPacket($rtpc->payloadRaw);
                            if (($this->endpointMetricsEnabled ? $this->sendEndpointPacket($targetId, (string)$this->members[$targetId]['address'], (int)$this->members[$targetId]['port'], $packet) : $this->socket->sendto((string)$this->members[$targetId]['address'], (int)$this->members[$targetId]['port'], $packet))) {
                                $this->relayMetrics[$targetId]['packets_sent']++;
                                if ($this->audioMetricsEnabled) $this->recordRelayInterval($targetId, hrtime(true), $this->members[$targetId]['rtpChannel']->packetTimeMs);
                            }
                            continue;
                        }


                        $targetIdChannels = (int)($this->members[$targetId]['channels'] ?? $this->ptCodecsChannels[$pt] ?? 1);
                        if ($targetIdChannels <= 0) $targetIdChannels = 1;
                        $targetIdFrequency = (int)($this->members[$targetId]['frequency'] ?? $this->ptCodecsFrequency[$pt] ?? 8000);


                        if (!$pcmData) {
                            try {
                                $pcmData = match ($sourceCodec) {
                                    'G729' => $this->rtpChans[$ssrc]->bcg729Channel->decode($rtpc->payloadRaw),
                                    'PCMU' => decodePcmuToPcm($rtpc->payloadRaw),
                                    'PCMA' => decodePcmaToPcm($rtpc->payloadRaw),
                                    'OPUS' => $this->members[$idFrom]['opusDecoder']->decode($rtpc->payloadRaw),
                                    'L16' => decodeL16ToPcm($rtpc->payloadRaw),
                                    'GSM' => $this->decodeGsmPayloadForMember($idFrom, $rtpc->payloadRaw),
                                    default => false
                                };
                            } catch (Throwable $e) {
                                continue;
                            }
                        }
                        if (!$pcmData) continue;
                        try {
                            $pcmForTarget = $pcmData;
                            if ($sourceChannels !== $targetIdChannels || $sourceFrequency !== $targetIdFrequency) {
                                // These one-shot transforms own no stream history.
                                // Share PCM only within this packet; encoders and
                                // PcmStreamConverter instances remain independent.
                                $pcmForTarget = $convertedPcm[$targetIdChannels][$targetIdFrequency] ?? null;
                                if ($pcmForTarget === null) {
                                    $pcmForTarget = $pcmData;
                                    if ($sourceChannels !== $targetIdChannels) {
                                        $pcmForTarget = $sourceChannels > $targetIdChannels
                                            ? stereoToMono($pcmForTarget)
                                            : monoToStereo($pcmForTarget);
                                    }
                                    if ($sourceFrequency !== $targetIdFrequency) {
                                        $pcmForTarget = resampler($pcmForTarget, $sourceFrequency, $targetIdFrequency);
                                    }
                                    $convertedPcm[$targetIdChannels][$targetIdFrequency] = $pcmForTarget;
                                }
                            }

                            $this->queueRelayedPcmForMember($targetId, $pcmForTarget);
                        } catch (Throwable $e) {
                            if ($this->debugEnabled) {
                                $targetCodec = strtoupper((string)($this->members[$targetId]['codec'] ?? ''));
                                cli::pcl("{$this->callId} MediaChannel transcode {$sourceCodec}->{$targetCodec}: {$e->getMessage()}", 'red');
                            }
                        }
                    }
                    if ($this->earlyMediaAcousticTap) {
                        $this->earlyMediaAcousticTap->receive($rtpc, $sourceMember, $sourceCodec,
                            $sourceFrequency, $sourceChannels, $pcmData ?: $this->receivedPcmForAcoustics);
                        $this->receivedPcmForAcoustics = null;
                    }
                    if ($sourceCodec === 'GSM') {
                        unset($this->members[$idFrom]['gsmDecodedPcm']);
                    }
                    if ($this->debugEnabled) {
                        $debugTime = microtime(true);
                        if ($debugTime - $lastDebug >= 0.160) {


                            $timeMS = round(($debugTime - $lastPacketTime) * 1000, 2);
                            cli::pcl("$this->callId MediaChannel: " . $timeMS . "ms com " . count($this->members) . " membros",
                                !empty($packet) ? 'bold_green' : 'bold_red'
                            );
                            $lastDebug = $debugTime;

                        }
                    }
                }
            } finally {
                $this->active = false;
                foreach ($this->members as $member) {
                    $member['relayWake']->close();
                }
                try {
                    if (method_exists($this->socket, 'destroy')) {
                        $this->socket->destroy();
                    } elseif (!$this->socket->isClosed()) {
                        $this->socket->close();
                    }
                } catch (Throwable) {
                }
                try {
                    if (method_exists($this->eventSock, 'destroy')) {
                        $this->eventSock->destroy();
                    } elseif (!$this->eventSock->isClosed()) {
                        $this->eventSock->close();
                    }
                } catch (Throwable) {
                }
            }
        });
    }

    public function unblock(): void
    {
        $this->active = false;
        foreach ($this->members as $member) {
            $member['relayWake']->close();
        }
        if ($this->blockChannel->length() === 0) {
            $this->blockChannel->push(true);
        }
        $this->blockChannel->close();
    }

    private function sendSilenceProbeToMembers(float $currentTime): void
    {
        if (empty($this->members)) {
            return;
        }

        if (($currentTime - $this->lastSilenceProbeAt) < $this->silenceProbeInterval) {
            return;
        }

        $this->lastSilenceProbeAt = $currentTime;

        foreach ($this->members as $idMember => $member) {
            $memberLeg = strtolower((string)($member['leg'] ?? ''));
            if ($memberLeg !== '' && isset($this->injectedLegs[$memberLeg])) {
                continue;
            }
            if (empty($member['address']) || empty($member['port'])) {
                continue;
            }

            if (!isset($member['rtpChannel'])) {
                continue;
            }

            try {
                $this->queuePcmForMember($idMember, $this->makeSilencePcmForMember($idMember), false);
            } catch (Throwable $e) {
            }
        }
    }

    /**
     * Internal silence probes can skip metadata; public injection keeps the
     * default list of metadata for every emitted frame.
     *
     * @return list<array{codec:string,payload_type:int,frequency:int,sequence:int,timestamp:int,ssrc:int}>
     */
    private function queuePcmForMember(
        string $id,
        string $pcm,
        bool $withMetadata = true,
        ?Closure $pacedSend = null,
    ): array
    {
        if (!isset($this->members[$id]) || !is_array($this->members[$id])) {
            throw new RuntimeException('playback_rtp_channel_not_found');
        }
        $channel = $this->members[$id]['rtpChannel'] ?? null;
        if (!$channel instanceof rtpChannel) {
            throw new RuntimeException('playback_rtp_channel_not_found');
        }

        $format = $this->pcmFormatForMember($id);
        $frameBytes = $channel->samplesPerPacket * $format['channels'] * 2;
        if ($frameBytes <= 0) {
            throw new RuntimeException('playback_frame_size_invalid');
        }

        $this->members[$id]['ptime'] = $channel->packetTimeMs;
        $this->members[$id]['samplesPerPacket'] = $channel->samplesPerPacket;
        $this->members[$id]['pcmAccumulator'] = (string)($this->members[$id]['pcmAccumulator'] ?? '');
        $this->members[$id]['pcmAccumulator'] .= $pcm;

        $sent = [];
        while (($availableBytes = strlen((string)($this->members[$id]['pcmAccumulator'] ?? ''))) >= $frameBytes) {
            if ($availableBytes === $frameBytes) {
                $frame = $this->members[$id]['pcmAccumulator'];
                $this->members[$id]['pcmAccumulator'] = '';
            } else {
                $frame = substr($this->members[$id]['pcmAccumulator'], 0, $frameBytes);
                $this->members[$id]['pcmAccumulator'] = substr($this->members[$id]['pcmAccumulator'], $frameBytes);
            }

            // Publish consumption before sendto(), which can yield or throw.
            $metadata = $this->sendPcmFrameForMember($id, $channel, $frame, $withMetadata, $pacedSend);
            if ($withMetadata && $metadata !== null) {
                $sent[] = $metadata;
            }
            if ($pacedSend !== null && ($metadata === null || !isset($this->members[$id]))) {
                // Cancellation and rebind may occur during the wait. Any residual
                // already follows the member if it moved to a new endpoint.
                break;
            }
        }

        return $sent;
    }

    /** @return array{frequency:int,channels:int} */
    private function pcmFormatForMember(string $id): array
    {
        $member = $this->members[$id] ?? null;
        if (!is_array($member)) {
            throw new RuntimeException('playback_member_not_found');
        }

        $codec = (string)($member['codec'] ?? '');
        $frequency = (int)($member['frequency'] ?? 8000);
        $channels = (int)($member['channels'] ?? 1);
        $cached = $this->memberPcmFormats[$id] ?? null;
        // Members are public: validate all inputs even when changed directly,
        // rather than relying only on addMember()/setPacketTime() invalidation.
        // Ptime/frame size are deliberately not cached here: callers use the
        // current rtpChannel samplesPerPacket when calculating frame bytes.
        if ($cached !== null && $cached['codec'] === $codec
            && $cached['frequency'] === $frequency && $cached['channels'] === $channels) {
            return $cached['format'];
        }

        $format = in_array(strtoupper($codec), ['PCMA', 'PCMU', 'G729', 'GSM'], true)
            ? ['frequency' => 8000, 'channels' => 1]
            : ['frequency' => max(1, $frequency), 'channels' => max(1, $channels)];
        $this->memberPcmFormats[$id] = [
            'codec' => $codec,
            'frequency' => $frequency,
            'channels' => $channels,
            'format' => $format,
        ];
        return $format;
    }

    /**
     * @return array{codec:string,payload_type:int,frequency:int,sequence:int,timestamp:int,ssrc:int}|null
     */
    private function sendPcmFrameForMember(
        string $id,
        rtpChannel $channel,
        string $frame,
        bool $withMetadata = true,
        ?Closure $pacedSend = null,
    ): ?array
    {
        $payload = $this->encodePcmFrameForMember($id, $frame);
        if ($payload === '') {
            throw new RuntimeException('playback_encode_failed');
        }

        if ($pacedSend !== null) {
            return $this->sendPacedPcmFrame($id, $channel->packetTimeMs, $frame, $payload, $pacedSend);
        }

        if ($withMetadata) {
            $sequence = (int)$channel->sequenceNumber;
            $timestamp = (int)$channel->timestamp;
        }
        $packet = $channel->buildAudioPacket($payload);
        $observer = $withMetadata ? $this->injectedRtpObserver : null;
        if ($observer !== null) {
            $leg = (string)($this->members[$id]['leg'] ?? '');
            $codec = strtoupper((string)($this->members[$id]['codec'] ?? ''));
            $frequency = (int)$channel->sampleRate;
        }
        $sentBytes = ($this->endpointMetricsEnabled ? $this->sendEndpointPacket($id, (string)$this->members[$id]['address'], (int)$this->members[$id]['port'], $packet) : $this->socket->sendto((string)$this->members[$id]['address'], (int)$this->members[$id]['port'], $packet));
        if ($observer !== null && $sentBytes === strlen($packet)
            && $observer === $this->injectedRtpObserver) {
            try {
                $observer($packet, $leg, $codec, $frequency);
            } catch (Throwable) {
                // Monitoring must never interrupt media playback.
            }
        }

        if (!$withMetadata) {
            return null;
        }
        return [
            'codec' => strtoupper((string)($this->members[$id]['codec'] ?? '')),
            'payload_type' => (int)$channel->payloadType,
            'frequency' => (int)$channel->sampleRate,
            'sequence' => $sequence,
            'timestamp' => $timestamp,
            'ssrc' => (int)$channel->ssrc,
        ];
    }

    private function sendPacedPcmFrame(string $id, int $packetTime, string $pcm, string $payload, Closure $send): ?array
    {
        $member = $this->members[$id];
        $leg = (string)$member['leg'];
        $codec = (string)$member['codec'];
        $pcmFormat = $this->pcmFormatForMember($id);
        return $this->sendPacedMemberPacket(
            $leg,
            $packetTime,
            $send,
            function (string $currentId) use ($codec, $pcmFormat, $pcm, $payload): string {
                if ($this->pcmFormatForMember($currentId) !== $pcmFormat) {
                    throw new RuntimeException('playback_rtp_format_changed');
                }
                return $this->members[$currentId]['codec'] === $codec
                    ? $payload
                    : $this->encodePcmFrameForMember($currentId, $pcm);
            },
        );
    }

    /**
     * Wait before running the native converter or stateful encoder so a
     * replacement cannot inherit samples consumed by a cancelled playback.
     */
    private function queuePacedStatefulPcm(
        string $leg,
        int $packetTime,
        string $pcm,
        int $sourceFrequency,
        int $sourceChannels,
        Closure $send,
    ): array {
        $inputPending = true;
        $hasCompleteFrame = false;
        $getPayload = function (string $id, rtpChannel $channel) use (
            $leg, $pcm, $sourceFrequency, $sourceChannels, &$inputPending, &$hasCompleteFrame,
        ): ?string {
            $member = &$this->members[$id];
            $format = $this->pcmFormatForMember($id);
            $frameBytes = $channel->samplesPerPacket * $format['channels'] * 2;
            if ($frameBytes <= 0) {
                throw new RuntimeException('playback_frame_size_invalid');
            }
            if ($inputPending) {
                $converted = $this->convertPcmForMember($id, $pcm, $sourceFrequency, $sourceChannels, $leg, true);
                $member['ptime'] = $channel->packetTimeMs;
                $member['samplesPerPacket'] = $channel->samplesPerPacket;
                $member['pcmAccumulator'] = (string)($member['pcmAccumulator'] ?? '') . $converted;
                $inputPending = false;
            }

            $buffer = (string)($member['pcmAccumulator'] ?? '');
            $availableBytes = strlen($buffer);
            $hasCompleteFrame = $availableBytes >= 2 * $frameBytes;
            if ($availableBytes < $frameBytes) {
                return null;
            }
            $member['pcmAccumulator'] = substr($buffer, $frameBytes);
            return $this->encodePcmFrameForMember($id, substr($buffer, 0, $frameBytes));
        };

        $sent = [];
        do {
            $metadata = $this->sendPacedMemberPacket($leg, $packetTime, $send, $getPayload);
            if ($metadata === null) {
                break;
            }
            $sent[] = $metadata;
        } while ($hasCompleteFrame);
        return $sent;
    }

    /**
     * Resolve the transport and shared RTP state after the sender's wait.
     * A null payload means conversion buffered an incomplete frame.
     *
     * @param Closure(string, rtpChannel): ?string $getPayload
     */
    private function sendPacedMemberPacket(string $leg, int $packetTime, Closure $send, Closure $getPayload): ?array
    {
        $metadata = null;
        $tracked = false;
        $currentId = null;
        $packetBytes = 0;

        $buildDatagram = function () use (
            $leg, $packetTime, $getPayload, &$metadata, &$tracked, &$currentId, &$packetBytes,
        ): ?array {
            $currentId = $this->readyMemberIdForLeg($leg);
            $member = $currentId === null ? null : $this->members[$currentId];
            $channel = $member['rtpChannel'] ?? null;
            if (!$channel instanceof rtpChannel || $channel->packetTimeMs !== $packetTime) {
                throw new RuntimeException('playback_rtp_format_changed');
            }
            $payload = $getPayload($currentId, $channel);
            if ($payload === null) {
                return null;
            }
            if ($payload === '') {
                throw new RuntimeException('playback_encode_failed');
            }

            $metadata = [
                'codec' => strtoupper((string)$member['codec']),
                'payload_type' => $channel->payloadType,
                'frequency' => $channel->sampleRate,
                'sequence' => $channel->sequenceNumber,
                'timestamp' => $channel->timestamp,
                'ssrc' => $channel->ssrc,
            ];
            $packet = $channel->buildAudioPacket($payload);
            $packetBytes = strlen($packet);
            if ($this->endpointMetricsEnabled) {
                $tracked = $this->ensureEndpointMetrics($currentId, $leg);
            }
            return [(string)$member['address'], (int)$member['port'], $packet];
        };

        try {
            $sent = $send($packetTime, $buildDatagram);
        } catch (Throwable $e) {
            if ($packetBytes > 0 && $this->endpointMetricsEnabled) {
                $this->recordEndpointSend($currentId, $tracked, $packetBytes, false);
            }
            throw $e;
        }
        if ($sent === null) {
            return null;
        }
        if ($currentId === null || $metadata === null) {
            throw new RuntimeException('playback_rtp_datagram_not_built');
        }
        if ($this->endpointMetricsEnabled) {
            $this->recordEndpointSend($currentId, $tracked, $packetBytes, $sent);
        }
        if ($sent === false) {
            throw new RuntimeException('playback_rtp_send_failed');
        }
        return $metadata;
    }

    private function encodePcmFrameForMember(string $id, string $pcmFrame): string
    {
        $codec = strtoupper((string)($this->members[$id]['codec'] ?? ''));

        return match ($codec) {
            'PCMA' => encodePcmToPcma($pcmFrame),
            'PCMU' => encodePcmToPcmu($pcmFrame),
            'L16' => encodePcmToL16($pcmFrame),
            'PCM' => $pcmFrame,
            'OPUS' => $this->encodeOpusFrameForMember($id, $pcmFrame),
            'G729' => $this->encodeG729FrameForMember($id, $pcmFrame),
            'GSM' => $this->encodeGsmFrameForMember($id, $pcmFrame),
            default => throw new RuntimeException('playback_codec_not_supported'),
        };
    }

    private function encodeOpusFrameForMember(string $id, string $pcmFrame): string
    {
        $encoder = $this->members[$id]['opusEncoder'] ?? $this->members[$id]['opus'] ?? null;
        if (!$encoder instanceof opusChannel) {
            throw new RuntimeException('playback_opus_encoder_not_found');
        }
        return $encoder->encode($pcmFrame);
    }

    private function encodeG729FrameForMember(string $id, string $pcmFrame): string
    {
        if (!isset($this->members[$id]['bcg729Channel']) || !$this->members[$id]['bcg729Channel'] instanceof bcg729Channel) {
            $this->members[$id]['bcg729Channel'] = new bcg729Channel();
        }
        $pcmBytes = strlen($pcmFrame);
        if (($pcmBytes % 160) !== 0) {
            throw new RuntimeException('playback_g729_frame_invalid');
        }

        $payload = '';
        $encoder = $this->members[$id]['bcg729Channel'];
        for ($offset = 0; $offset < $pcmBytes; $offset += 160) {
            $payload .= $encoder->encode(substr($pcmFrame, $offset, 160));
        }
        return $payload;
    }

    private function encodeGsmFrameForMember(string $id, string $pcmFrame): string
    {
        $encoder = $this->members[$id]['gsmEncoder'] ?? null;
        $pcmBytes = strlen($pcmFrame);
        if (!$encoder instanceof gsmChannel) {
            throw new RuntimeException('playback_gsm_encoder_not_found');
        }
        if ($pcmBytes === 0 || ($pcmBytes % self::GSM_PCM_BYTES_PER_FRAME) !== 0) {
            throw new RuntimeException('playback_gsm_frame_invalid');
        }

        $payload = $encoder->encode($pcmFrame);
        $expectedBytes = intdiv($pcmBytes, self::GSM_PCM_BYTES_PER_FRAME) * self::GSM_BYTES_PER_FRAME;
        if ($payload === false || strlen($payload) !== $expectedBytes) {
            throw new RuntimeException('playback_gsm_encode_failed');
        }
        return $payload;
    }

    private function makeSilencePcmForMember(string $id): string
    {
        $member = $this->members[$id] ?? null;
        $channel = $member['rtpChannel'] ?? null;
        if (!is_array($member) || !$channel instanceof rtpChannel) {
            throw new RuntimeException('silence_member_not_found');
        }
        $format = $this->pcmFormatForMember($id);
        return str_repeat("\x00\x00", $channel->samplesPerPacket * $format['channels']);
    }

    private function isRtcpPacket(string $packet): bool
    {
        if (strlen($packet) < 4) {
            return false;
        }

        $version = (ord($packet[0]) >> 6) & 0x03;

        if ($version !== 2) {
            return false;
        }

        $type = ord($packet[1]);

        return $type >= 200 && $type <= 207;
    }

    public function generateDeterministicSsrc(string $ipPort): int
    {
        if (isset($this->cacheKeys[$ipPort])) {
            return $this->cacheKeys[$ipPort];
        }
        if (!cache::get('local_ip')) {
            try {
                $localIp = network::getLocalIpv6();
            } catch (\RuntimeException) {
                $localIp = network::getLocalIpv4();
            }
            cache::set('local_ip', $localIp);
        }


        // Hash SHA-1 da string IP:porta (gera 40 caracteres hex)
        $hash = sha1($ipPort . cache::get('local_ip'));

        // Pegar os primeiros 8 caracteres hex (32 bits)
        $hex = substr($hash, 0, 8);

        // Converter para inteiro (0 a 0xFFFFFFFF)
        $ssrc = (int)hexdec($hex);

        // Garantir que está dentro do range de 32 bits
        $result = $ssrc & 0xFFFFFFFF;
        if (!cache::exists('ssrcs')) cache::set('ssrcs', []);
        if (!in_array($result, cache::get('ssrcs'))) {
            cache::join('ssrcs', $result);
        }

        $this->cacheKeys[$ipPort] = $result;
        return $result;
    }

    /** @param array<string,mixed>|null $member */
    private function resolveRxCodecNameForMember(int $pt, ?array $member): ?string
    {
        if (is_array($member)) {
            $mapped = $this->codecNameFromMapper((array)($member['rxCodecMapper'] ?? []), $pt);
            if ($mapped !== null) {
                return $mapped;
            }
        }
        return $this->resolveCodecNameFromPt($pt);
    }

    /** @param array<int,string> $mapper */
    private function codecNameFromMapper(array $mapper, int $pt): ?string
    {
        if (!array_key_exists($pt, $mapper)) {
            return null;
        }
        return $this->parseCodecMapping((string)$mapper[$pt])['codec'];
    }

    /** @return array{mapping:string,codec:?string,frequency:?int} */
    private function parseCodecMapping(string $mapping): array
    {
        // Read the current mapper entry on every lookup, then cache only its
        // immutable string value. Direct edits, removals and member replacement
        // cannot reuse a result from a different mapping or bypass fallbacks.
        if (isset($this->parsedCodecMappings[$mapping])) {
            return $this->parsedCodecMappings[$mapping];
        }

        $separator = strpos($mapping, '/');
        $codec = trim($separator === false ? $mapping : substr($mapping, 0, $separator));
        $frequency = 0;
        if ($separator !== false) {
            $start = $separator + 1;
            $end = strpos($mapping, '/', $start);
            $frequency = (int)($end === false
                ? substr($mapping, $start)
                : substr($mapping, $start, $end - $start));
        }

        return $this->parsedCodecMappings[$mapping] = [
            'mapping' => $mapping,
            'codec' => $codec === '' ? null : $codec,
            'frequency' => $frequency > 0 ? $frequency : null,
        ];
    }

    /** @internal Explicit global receive mapping. Each missing field still uses its own fallback.
     * @return array{mapping:string,codec:?string,frequency:?int}|null
     */
    public function getExplicitRxMapping(int $pt): ?array
    {
        $mapper = $this->rxCodecMapper !== [] ? $this->rxCodecMapper : $this->codecMapper;
        $entry = $mapper[$pt] ?? null;
        return is_string($entry) ? $this->parseCodecMapping($entry) : null;
    }

    public function resolveCodecNameFromPt(int $pt): ?string
    {
        $mapper = $this->rxCodecMapper !== [] ? $this->rxCodecMapper : $this->codecMapper;
        $mapped = $this->codecNameFromMapper($mapper, $pt);
        if ($mapped !== null) {
            return $mapped;
        }

        // `ptCodecs` remains a legacy registry. Directional SDP maps take
        // precedence whenever present, including for static PT numbers.
        if ($this->rxCodecMapper === [] && isset($this->ptCodecs[$pt])) {
            return $this->ptCodecs[$pt];
        }

        return $this->codecNameFromMapper(self::RTP_AVP_STATIC_CODECS, $pt);
    }

    /** @param array<string,mixed>|null $member */
    private function resolveRxFrequencyForMember(int $pt, ?array $member): int
    {
        if (is_array($member)) {
            $mapped = $this->frequencyFromMapper((array)($member['rxCodecMapper'] ?? []), $pt);
            if ($mapped !== null) {
                return $mapped;
            }
        }
        return $this->resolveFrequencyFromPt($pt);
    }

    /** @param array<int,string> $mapper */
    private function frequencyFromMapper(array $mapper, int $pt): ?int
    {
        if (!array_key_exists($pt, $mapper)) {
            return null;
        }
        return $this->parseCodecMapping((string)$mapper[$pt])['frequency'];
    }

    public function resolveFrequencyFromPt(int $pt): int
    {
        $mapper = $this->rxCodecMapper !== [] ? $this->rxCodecMapper : $this->codecMapper;
        $mapped = $this->frequencyFromMapper($mapper, $pt);
        if ($mapped !== null) {
            return $mapped;
        }

        if ($this->rxCodecMapper === [] && isset($this->ptFrequencies[$pt])) {
            return $this->ptFrequencies[$pt];
        }

        return $this->frequencyFromMapper(self::RTP_AVP_STATIC_CODECS, $pt) ?? 8000;
    }

    public function isMember(string $id): bool
    {
        return isset($this->members[$id]);
    }

    public function addMember(array $peer): void
    {
        $txPt = (int)($peer['txPt'] ?? $peer['pt']);
        $rxPt = (int)($peer['rxPt'] ?? $peer['pt']);
        // `pt` has always represented the payload emitted by this member's
        // rtpChannel. Keep that contract while exposing both directions.
        $peer['pt'] = $txPt;
        $peer['txPt'] = $txPt;
        $peer['rxPt'] = $rxPt;
        $peer['config'] = is_array($peer['config'] ?? null) ? $peer['config'] : [];
        if (isset($peer['channels'])) {
            $nc = max(1, (int)$peer['channels']);
        } else {
            $stereo = $peer['config']['stereo'] ?? $this->options['stereo'] ?? false;
            $nc = $stereo ? 2 : 1;
        }
        $codec = strtoupper((string)($peer['codec'] ?? ''));
        if (in_array($codec, ['PCMA', 'PCMU', 'G729', 'GSM'], true)) {
            $peer['frequency'] = 8000;
            $nc = 1;
        }

        $ptimeExplicit = array_key_exists('ptime', $peer) && $peer['ptime'] !== null;
        $ptimeMs = $ptimeExplicit ? (int)$peer['ptime'] : $this->packetTimeMs;
        if ($ptimeMs <= 0) {
            throw new InvalidArgumentException('Packet time do membro deve ser maior que 0');
        }
        $this->validatePacketTimeForCodec($ptimeMs, $codec);

        $mapping = $codec . '/' . (int)$peer['frequency'] . '/' . $nc;
        $peer['txCodecMapper'] = is_array($peer['txCodecMapper'] ?? null)
            ? $peer['txCodecMapper']
            : ($this->txCodecMapper !== [] ? $this->txCodecMapper : [$txPt => $mapping]);
        $peer['rxCodecMapper'] = is_array($peer['rxCodecMapper'] ?? null)
            ? $peer['rxCodecMapper']
            : ($this->rxCodecMapper !== [] ? $this->rxCodecMapper : [$rxPt => $mapping]);

        if ($codec === 'OPUS') {
            // Encoder e decoder Opus separados evitam compartilhar estado entre as duas
            // direções do mesmo membro. `opus` permanece como alias legado do decoder.
            $peer['opusEncoder'] = new opusChannel(48000, $nc);
            $peer['opusDecoder'] = new opusChannel(48000, $nc);
            $peer['opus'] = $peer['opusDecoder'];
        }
        if ($codec === 'GSM') {
            $peer['gsmEncoder'] = new gsmChannel();
            $peer['gsmDecoder'] = new gsmChannel();
        }
        $id = "{$peer['address']}:{$peer['port']}";
        if ($codec === 'OPUS') {
            /** @var opusChannel $opus */
            foreach ([$peer['opusEncoder'], $peer['opusDecoder']] as $opus) {
                //$opus->setComplexity(8);
                //$opus->setSignalVoice(false);
                $opus->setDTX(true);
                //$opus->setVBR(true);
                //$opus->setBitrate(24000);
            }
        }


        $peer['rtpChannel'] = new rtpChannel($txPt, (int)$peer['frequency'], $ptimeMs, $this->generateDeterministicSsrc($id));
        $peer['ptime'] = $ptimeMs;
        $peer['ptimeExplicit'] = $ptimeExplicit;
        $peer['samplesPerPacket'] = $peer['rtpChannel']->samplesPerPacket;
        $peer['pcmAccumulator'] = '';
        $peer['relayPcmBuffer'] = new ByteBuffer(4096);
        $peer['relayFrameBytes'] = $peer['rtpChannel']->samplesPerPacket * $nc * 2;
        $peer['relayWake'] = new Channel(1);
        $peer['channels'] = $nc;
        if ($codec === 'G729') {
            $peer['bcg729Channel'] = new bcg729Channel();
        }
        $this->ptCodecsChannels[$txPt] = $nc;
        $this->ptFrequencies[$txPt] = (int)$peer['frequency'];
        if (isset($this->members[$id])) {
            $wake = $this->members[$id]['relayWake'];
            unset($this->members[$id], $this->relayPacerRunning[$id]);
            $wake->close();
        }
        $this->members[$id] = $peer;
        unset($this->memberPcmFormats[$id]);
        $this->initializeRelayMetrics($id, $peer['rtpChannel']);
        if ($this->endpointMetricsEnabled) $this->ensureEndpointMetrics($id, (string)($peer['leg'] ?? ''));
        if (in_array((string)($peer['leg'] ?? ''), ['a', 'b'], true)) {
            $this->legMemberIds[(string)$peer['leg']] = $id;
        }
    }

    private function initializeRelayMetrics(string $id, rtpChannel $channel): void
    {
        if (!isset($this->relayMetrics[$id])) {
            $this->relayMetrics[$id] = [
                'leg' => strtolower((string)($this->members[$id]['leg'] ?? '')),
                'codec' => strtoupper((string)($this->members[$id]['codec'] ?? '')),
                'ptime_ms' => $channel->packetTimeMs,
                'packets_sent' => 0,
                'dropped_frames' => 0,
                'late_packets' => 0,
                'max_late_ms' => 0.0,
                'max_queue_frames' => 0,
                'interval_samples' => 0,
                'interval_error_ms_sum' => 0.0,
                'min_interval_ms' => 0.0,
                'max_interval_ms' => 0.0,
                'last_send_at_ns' => 0,
            ];
            return;
        }
        $this->relayMetrics[$id]['ptime_ms'] = $channel->packetTimeMs;
        $this->relayMetrics[$id]['leg'] = strtolower((string)($this->members[$id]['leg'] ?? ''));
        $this->relayMetrics[$id]['codec'] = strtoupper((string)($this->members[$id]['codec'] ?? ''));
    }

    /**
     * Faz forward de pacotes DTMF (telephone-event) para todos os membros
     * Mantém o timestamp original do evento DTMF e ajusta o PT conforme necessário
     *
     * @param rtpc $rtpc Pacote RTP original com evento DTMF
     * @param array $peer Informações do peer de origem ['address' => string, 'port' => int]
     * @param string $idFrom Identificador do membro de origem (address:port)
     * @param array $destinationChannels Array de canais RTP por destino (passado por referência)
     */
    private function forwardDtmfToMembers(rtpc $rtpc, array $peer, string $idFrom): void
    {
        $payload = $rtpc->payloadRaw;

        if (strlen($payload) >= 4) {
            $event = ord($payload[0]);
            $e_r_volume = ord($payload[1]);
            $end = ($e_r_volume & 0x80) >> 7;
            $volume = $e_r_volume & 0x3F;

            $duration = (ord($payload[2]) << 8) | ord($payload[3]);
        } else {
            cli::pcl("Invalid DTMF payload length: " . strlen($payload), 'red');
            return;
        }


        foreach ($this->members as $targetId => $info) {
            if ($targetId === $idFrom) {
                continue;
            }
            $isFirstPacket = ($rtpc->marker === 1);
            //if ($isFirstPacket) cli::pcl("DTMF: {$event} {$volume} {$duration} {$end} {$targetId}", 'bold_green');


            //


            $frequencyMember = $this->ptCodecsFrequency[$info['codec']] ?? 8000;

            // Encontrar o PT correto do telephone-event para este destino
            $telephoneEventPt = $this->findTelephoneEventPt($frequencyMember);

            // Configurar o PT do telephone-event no canal de destino
            $this->members[$targetId]['rtpChannel']->setNewPtDTMF($telephoneEventPt);


            // Construir e enviar pacote DTMF mantendo a timeline própria do canal de destino.
            // Usar o timestamp do remetente quebra a continuidade RTP no destino, gerando
            // "Jitter buffer empty / lost frames". Aqui o timestamp do evento é congelado na
            // timeline de áudio atual do canal e avançado pela duração ao final do evento.
            $this->relayDtmfPayloadForMember(
                $targetId,
                $rtpc,
                $event,
                $volume,
                $duration,
                $isFirstPacket,
                $end === 1
            );
        }
    }

    /**
     * Encontra o PT correto do telephone-event para uma frequência específica
     * Busca primeiro na configuração registrada, depois usa fallback
     *
     * @param int $frequency Frequência do codec de áudio (8000, 16000, 48000, etc)
     * @return int PT do telephone-event (geralmente 101)
     */
    private function findTelephoneEventPt(int $frequency): int
    {
        $matchFrequency = isset($this->ptCodecsFrequency['telephone-event_' . $frequency]);
        $fallback = null;
        foreach ($this->ptCodecs as $pt => $codecName) {
            if (strtolower($codecName) === 'telephone-event') {
                if (!$matchFrequency || (int)($this->ptFrequencies[$pt] ?? 0) === $frequency) {
                    return $pt;
                }
                $fallback ??= $pt;
            }
        }

        return $fallback ?? 101;
    }

    private function relayDtmfPayloadForMember(
        string $targetId,
        rtpc   $sourcePacket,
        int    $event,
        int    $volume,
        int    $duration,
        bool   $isFirstPacket,
        bool   $isEnd
    ): void
    {
        $member = $this->members[$targetId] ?? null;
        $channel = $member['rtpChannel'] ?? null;
        if (!is_array($member) || !$channel instanceof rtpChannel) {
            return;
        }

        $eventKey = $sourcePacket->ssrc . ':' . $sourcePacket->timestamp . ':' . $event;
        $state = $member['dtmfRelay'] ?? null;
        if ($isFirstPacket || !is_array($state) || ($state['eventKey'] ?? '') !== $eventKey) {
            $state = [
                'eventKey' => $eventKey,
                'lastProgressDuration' => 0,
                'emitted' => false,
                'endForwarded' => false,
            ];
        }

        // O campo duration recebido está no clock RFC4733. Para decidir quantos
        // pacotes o destino precisa, usamos o ptime individual dele nesse mesmo clock.
        $eventClockRate = max(1, $this->resolveFrequencyFromPt($sourcePacket->getCodec()));
        $durationStep = max(1, (int)round(($eventClockRate * $channel->packetTimeMs) / 1000));
        $nextDuration = (int)$state['lastProgressDuration'] + $durationStep;

        while ($nextDuration <= $duration) {
            $payload = pack('CCn', $event, $volume & 0x3F, $nextDuration);
            $packet = $channel->buildRelayedDtmfPacket($payload, !$state['emitted'], false, $nextDuration);
            ($this->endpointMetricsEnabled ? $this->sendEndpointPacket($targetId, (string)$member['address'], (int)$member['port'], $packet) : $this->socket->sendto((string)$member['address'], (int)$member['port'], $packet));
            $state['emitted'] = true;
            $state['lastProgressDuration'] = $nextDuration;
            $nextDuration += $durationStep;
        }

        if ($isEnd) {
            // Retransmissões E recebidas continuam sendo encaminhadas, mas nunca
            // avançam novamente a timeline do destino.
            $payload = pack('CCn', $event, 0x80 | ($volume & 0x3F), $duration);
            $packet = $channel->buildRelayedDtmfPacket($payload, !$state['emitted'], true, $duration);
            ($this->endpointMetricsEnabled ? $this->sendEndpointPacket($targetId, (string)$member['address'], (int)$member['port'], $packet) : $this->socket->sendto((string)$member['address'], (int)$member['port'], $packet));
            $state['emitted'] = true;
            if (!$state['endForwarded'] && $duration > $state['lastProgressDuration']) {
                $residualDuration = $duration - $state['lastProgressDuration'];
                $residualSamples = (int)round(($residualDuration * $channel->sampleRate) / $eventClockRate);
                $channel->advanceTimestampBySamples($residualSamples);
            }
            $state['endForwarded'] = true;
        }

        $this->members[$targetId]['dtmfRelay'] = $state;
    }

    /**
     * Processa eventos telephone-event (RFC 4733/2833)
     * Implementa tratamento correto de DTMF com:
     * - Detecção de retransmissões (RFC requer 3 pacotes finais)
     * - Validação de flag E (End)
     * - Debouncing baseado em timestamp + sequence
     * - Forward correto para outros membros
     * A closure opcional atende consumidores legados; start() já fez o relay.
     */
    private function processDtmf(rtpc $rtpc, mixed $peer, ?Closure $closure = null): void
    {
        Coroutine::create(function () use ($rtpc, $peer, $closure) {
            $ssrc = $rtpc->ssrc;
            $payload = $rtpc->payloadRaw;
            $sequence = $rtpc->sequence;
            $timestamp = $rtpc->timestamp;

            // RFC 4733: payload mínimo = 4 bytes
            if (strlen($payload) < 4) {
                return;
            }

            // RFC 4733 Section 2.3: Event Payload Format
            // 0                   1                   2                   3
            // 0 1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7 8 9 0 1
            // +-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+
            // |     event     |E|R| volume    |          duration             |
            // +-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+-+
            $event = ord($payload[0]);
            $flags = ord($payload[1]);
            $isEnd = ($flags & 0x80) !== 0; // Flag E (End of Event)
            $volume = $flags & 0x3F; // 6 bits de volume
            $duration = (ord($payload[2]) << 8) | ord($payload[3]);


            // Criar chave única para este evento específico
            $cacheKey = "{$ssrc}:{$timestamp}:{$event}";

            // RFC 4733 Section 2.5.1.4: Detectar retransmissões
            // O timestamp permanece o mesmo durante todo o evento
            // Sequence number incrementa a cada pacote
            if (isset($this->dtmfPacketCache[$cacheKey])) {
                // Se já processamos um pacote END para este evento, ignorar retransmissões
                if ($this->dtmfPacketCache[$cacheKey]['processed'] && $isEnd) {
                    // RFC: últimos 3 pacotes são idênticos com flag E set
                    if ($closure !== null) $closure(); // Forward também das retransmissões
                    return;
                }

                // Atualizar informações do evento em andamento
                $this->dtmfPacketCache[$cacheKey]['sequence'] = $sequence;
                $this->dtmfPacketCache[$cacheKey]['duration'] = $duration;
                $this->dtmfPacketCache[$cacheKey]['lastSeen'] = microtime(true);
            } else {
                // Novo evento DTMF iniciado
                $firstSeen = microtime(true);
                $this->dtmfPacketCache[$cacheKey] = [
                    'event' => $event,
                    'timestamp' => $timestamp,
                    'sequence' => $sequence,
                    'duration' => $duration,
                    'volume' => $volume,
                    'firstSeen' => $firstSeen,
                    'lastSeen' => $firstSeen,
                    'processed' => false,
                ];
            }


            // Forward para outros membros (sempre, para manter sincronização)
            if ($closure !== null) $closure();

            // Processar apenas quando flag E (End) está setada
            if (!$isEnd) {

                return;
            }

            // Verificar se já processamos este evento
            if ($this->dtmfPacketCache[$cacheKey]['processed']) {

                return;
            }

            // Validação de debounce entre eventos diferentes
            // RFC 4733: eventos diferentes devem ter timestamps diferentes
            if (isset($this->dtmfLastEvent[$ssrc])) {
                $last = $this->dtmfLastEvent[$ssrc];

                // Se for o mesmo evento com timestamp muito próximo, ignorar
                if ($last['event'] === $event && $timestamp === $last['timestamp']) {
                    return;
                }

                // Debounce adicional: mínimo 50ms entre eventos (400 samples @ 8kHz)
                $timeDiffSamples = abs($timestamp - $last['timestamp']);
                $timeDiffMs = ($timeDiffSamples / 8); // 8000Hz = 8 samples/ms

                if ($timeDiffMs < 50 && $last['event'] === $event) {
                    return;
                }
            }

            // Marcar como processado
            $this->dtmfPacketCache[$cacheKey]['processed'] = true;

            // Atualizar último evento processado
            $this->dtmfLastEvent[$ssrc] = [
                'event' => $event,
                'timestamp' => $timestamp,
                'sequence' => $sequence,
                'duration' => $duration,
                'time' => microtime(true),
            ];

            // Guard temporal contra disparo múltiplo do mesmo dígito.
            // O RFC 4733 retransmite o pacote final (flag E) 3x; se essas retransmissões
            // chegarem com timestamp/SSRC variando, o cacheKey muda e o dedup acima não
            // as captura, causando o callback disparar 3x para uma única tecla pressionada.
            // Aqui garantimos um único disparo por (ssrc, event) dentro da janela de debounce.
            $nowMs = microtime(true) * 1000;
            $lastFired = $this->dtmfFiredGuard[$ssrc] ?? null;
            if (
                $lastFired !== null &&
                $lastFired['event'] === $event &&
                ($nowMs - $lastFired['time']) < $this->dtmfDebounceMs
            ) {
                return;
            }
            $this->dtmfFiredGuard[$ssrc] = ['event' => $event, 'time' => $nowMs];


            $callback = $this->onDtmfCallable;
            if (is_callable($callback)) {
                go($callback, $event, $peer, $event, $this);
            }

            // Limpar cache antigo (> 5 segundos)
            $currentTime = microtime(true);
            foreach ($this->dtmfPacketCache as $key => $cache) {
                if ($currentTime - $cache['lastSeen'] > 5.0) {
                    unset($this->dtmfPacketCache[$key]);
                }
            }
        });
    }

    private function recordRelayInterval(string $id, int $sentAtNs, int $ptimeMs): void
    {
        $metrics = &$this->relayMetrics[$id];
        $lastSentAtNs = (int)($metrics['last_send_at_ns'] ?? 0);
        if ($lastSentAtNs > 0) {
            $intervalMs = ($sentAtNs - $lastSentAtNs) / 1_000_000;
            $metrics['interval_samples']++;
            $metrics['interval_error_ms_sum'] += abs($intervalMs - $ptimeMs);
            $minimum = (float)$metrics['min_interval_ms'];
            $metrics['min_interval_ms'] = $minimum === 0.0
                ? $intervalMs
                : min($minimum, $intervalMs);
            $metrics['max_interval_ms'] = max(
                (float)$metrics['max_interval_ms'],
                $intervalMs,
            );
        }
        $metrics['last_send_at_ns'] = $sentAtNs;
    }

    private function decodeGsmPayloadForMember(string $id, string $payload): string|false
    {
        $decoder = $this->members[$id]['gsmDecoder'] ?? null;
        if (!$decoder instanceof gsmChannel || $payload === '' || (strlen($payload) % self::GSM_BYTES_PER_FRAME) !== 0) {
            return false;
        }

        $pcm = $decoder->decode($payload);
        $expectedBytes = intdiv(strlen($payload), self::GSM_BYTES_PER_FRAME) * self::GSM_PCM_BYTES_PER_FRAME;
        if ($pcm === false || strlen($pcm) !== $expectedBytes) {
            return false;
        }
        return $pcm;
    }

    private static function nextRelayDeadlineNs(int $deadlineNs, int $completedAtNs, int $intervalNs): int
    {
        // Keep the phase for small jitter. Encoding or a yielding send can also consume the slot.
        if ($completedAtNs - $deadlineNs > intdiv($intervalNs, 2)) {
            return $completedAtNs + $intervalNs;
        }
        return $deadlineNs + $intervalNs;
    }

    /**
     * Repacketized bridge audio must leave at the destination ptime. A source RTP
     * carrying 40/60 ms can produce two or three 20 ms destination frames; sending
     * those frames in the receive callback creates a burst followed by an equally
     * long gap and repeatedly starves endpoint jitter buffers.
     */
    private function queueRelayedPcmForMember(string $id, string $pcm): void
    {
        if (!isset($this->members[$id])) {
            return;
        }
        $member = &$this->members[$id];
        $channel = $member['rtpChannel'] ?? null;
        if (!$channel instanceof rtpChannel) {
            throw new RuntimeException('relay_rtp_channel_not_found');
        }

        $format = $this->pcmFormatForMember($id);
        $frameBytes = $channel->samplesPerPacket * $format['channels'] * 2;
        if ($frameBytes <= 0) {
            throw new RuntimeException('relay_frame_size_invalid');
        }
        $member['relayFrameBytes'] = $frameBytes;

        /** @var ByteBuffer $buffer */
        $buffer = $member['relayPcmBuffer'];
        /** @var Channel $wake */
        $wake = $member['relayWake'];
        if ($pcm !== '') {
            $buffer->append($pcm);
        }

        $maxFrames = max(2, (int)ceil(self::MAX_RELAY_BACKLOG_MS / $channel->packetTimeMs));
        $bufferBytes = $buffer->length();
        $excessBytes = $bufferBytes - $frameBytes * $maxFrames;
        if ($excessBytes > 0) {
            // Match the old whole-frame discard, including a partial excess.
            $droppedFrames = intdiv($excessBytes - 1, $frameBytes) + 1;
            $droppedBytes = $droppedFrames * $frameBytes;
            $buffer->discard($droppedBytes);
            $bufferBytes -= $droppedBytes;
            $this->relayMetrics[$id]['dropped_frames'] += $droppedFrames;
        }
        $this->relayMetrics[$id]['max_queue_frames'] = max($this->relayMetrics[$id]['max_queue_frames'], intdiv($bufferBytes, $frameBytes));
        if (isset($this->relayPacerRunning[$id])) {
            // Um único sinal pendente basta para retomar o consumo do buffer.
            if (!$wake->isFull()) {
                $wake->push(true, 0.0);
            }
            return;
        }

        if (!$this->active || !isset($this->members[$id]) || isset($this->relayPacerRunning[$id])) {
            return;
        }

        $this->relayPacerRunning[$id] = true;
        Coroutine::create(function () use ($id, $channel, $buffer, $wake): void {
            $nextSendAtNs = hrtime(true);
            try {
                while ($this->active && ($this->members[$id]['relayWake'] ?? null) === $wake) {
                    $frameBytes = $this->members[$id]['relayFrameBytes'];
                    // Sem um frame completo, aguarda PCM sem encerrar o pacer.
                    while (!$buffer->has($frameBytes)) {
                        if ($wake->pop() === false
                            || !$this->active
                            || ($this->members[$id]['relayWake'] ?? null) !== $wake) {
                            return;
                        }
                        $frameBytes = $this->members[$id]['relayFrameBytes'];
                    }

                    $intervalNs = $channel->packetTimeMs * 1_000_000;
                    $nowNs = hrtime(true);
                    // Idle time waiting for PCM is excluded from the existing lateness metric.
                    $expectedAtNs = $nextSendAtNs < $nowNs - $intervalNs ? $nowNs : $nextSendAtNs;
                    $remainingNs = $nextSendAtNs - $nowNs;
                    while ($remainingNs > 0) {
                        Coroutine::sleep(max(0.001, $remainingNs / 1_000_000_000));
                        $remainingNs = $nextSendAtNs - hrtime(true);
                    }

                    if (!$this->active || ($this->members[$id]['relayWake'] ?? null) !== $wake) {
                        return;
                    }
                    if ($frameBytes !== $this->members[$id]['relayFrameBytes'] || !$buffer->has($frameBytes)) {
                        continue;
                    }
                    $frame = $buffer->pop($frameBytes);
                    $lateNs = max(0, hrtime(true) - $expectedAtNs);
                    if ($lateNs >= 2_000_000) $this->relayMetrics[$id]['late_packets']++;
                    $this->relayMetrics[$id]['max_late_ms'] = max($this->relayMetrics[$id]['max_late_ms'], $lateNs / 1_000_000);
                    $this->sendPcmFrameForMember($id, $channel, $frame, false);
                    $completedAtNs = hrtime(true);
                    $this->recordRelayInterval($id, $completedAtNs, $channel->packetTimeMs);
                    $this->relayMetrics[$id]['packets_sent']++;
                    $nextSendAtNs = self::nextRelayDeadlineNs($nextSendAtNs, $completedAtNs, $intervalNs);
                }
            } catch (Throwable $e) {
                if ($this->debugEnabled) {
                    cli::pcl("{$this->callId} MediaChannel relay pacer {$id}: {$e->getMessage()}", 'red');
                }
            } finally {
                if (!isset($this->members[$id]) || $this->members[$id]['relayWake'] === $wake) {
                    unset($this->relayPacerRunning[$id]);
                }
            }
        });
    }

    /**
     * Habilita ou desabilita a coleta de métricas de áudio.
     *
     * Ao desabilitar, os valores já coletados são preservados e o estado
     * temporário de perda/jitter é liberado. Ao reabilitar, perda e jitter
     * voltam a ser calculados a partir do próximo pacote RTP.
     */
    public function setAudioMetricsEnabled(bool $enabled): void
    {
        if ($this->audioMetricsEnabled === $enabled) {
            return;
        }

        $this->audioMetricsEnabled = $enabled;
        $this->rtpStats = [];
    }

    /** Optional bounded transport diagnostics; enable before start. */
    public function setEndpointMetricsEnabled(bool $enabled): void
    {
        if ($this->endpointMetricsEnabled === $enabled) return;
        $this->endpointMetricsEnabled = $enabled;
        $this->endpointMetrics = $this->endpointRejected = [];
        $this->endpointOverflow = $this->endpointStreamOverflow = $this->endpointRejectedOverflow = 0;
        $this->rtpStats = [];
        if ($enabled) {
            foreach ($this->members as $id => $member) {
                $this->ensureEndpointMetrics($id, (string)($member['leg'] ?? ''));
            }
        }
    }

    private static function emptyEndpointDirection(): array
    {
        return ['packets' => 0, 'bytes' => 0, 'first_at' => null, 'last_at' => null,
            'interval_samples' => 0, 'interval_sum_ms' => 0.0, 'min_interval_ms' => null,
            'max_interval_ms' => null, 'over_40ms' => 0, 'over_100ms' => 0, 'over_500ms' => 0];
    }

    private function ensureEndpointMetrics(string $id, string $leg): bool
    {
        if (isset($this->endpointMetrics[$id])) {
            if ($leg !== '' && $this->endpointMetrics[$id]['leg'] === '') $this->endpointMetrics[$id]['leg'] = $leg;
            return true;
        }
        if (count($this->endpointMetrics) >= self::ENDPOINT_METRICS_LIMIT) return false;
        $this->endpointMetrics[$id] = [
            'leg' => $leg,
            'rx' => self::emptyEndpointDirection() + ['lost_packets' => 0, 'max_seq_gap' => 0,
                'duplicate_last_sequence' => 0, 'out_of_order' => 0, 'sequence_discontinuities' => 0,
                'dtmf_packets' => 0, 'last_ssrc' => null, 'jitter_ms' => null, 'jitter_max_ms' => null,
                'jitter_sum_ms' => 0.0, 'jitter_samples' => 0],
            'tx' => self::emptyEndpointDirection() + ['send_errors' => 0],
            'streams' => [],
        ];
        return true;
    }

    private static function countEndpointPacket(array &$m, int $bytes, float $at): void
    {
        if ($m['last_at'] !== null) {
            $ms = max(0.0, ($at - $m['last_at']) * 1000);
            $m['interval_samples']++;
            $m['interval_sum_ms'] += $ms;
            $m['min_interval_ms'] = $m['min_interval_ms'] === null ? $ms : min($m['min_interval_ms'], $ms);
            $m['max_interval_ms'] = max($m['max_interval_ms'] ?? 0.0, $ms);
            if ($ms > 40) $m['over_40ms']++;
            if ($ms > 100) $m['over_100ms']++;
            if ($ms > 500) $m['over_500ms']++;
        } else {
            $m['first_at'] = $at;
        }
        $m['last_at'] = $at;
        $m['packets']++;
        $m['bytes'] += $bytes;
    }

    private function countEndpointRejected(string $id, string $reason): void
    {
        if (!isset($this->endpointRejected[$id])) {
            if (count($this->endpointRejected) >= self::ENDPOINT_METRICS_LIMIT) {
                $this->endpointRejectedOverflow++;
                return;
            }
            $this->endpointRejected[$id] = [];
        }
        $this->endpointRejected[$id][$reason] = ($this->endpointRejected[$id][$reason] ?? 0) + 1;
    }

    /** @return array{int,float}|null Estimated gap and jitter in RTP clock units. */
    private function recordEndpointRx(string $id, string $leg, int $bytes, float $at, rtpc $packet, int $frequency, bool $dtmf): ?array
    {
        if (!$this->ensureEndpointMetrics($id, $leg)) {
            $this->endpointOverflow++;
            return null;
        }
        $entry = &$this->endpointMetrics[$id];
        $rx = &$entry['rx'];
        self::countEndpointPacket($rx, $bytes, $at);
        if ($dtmf) $rx['dtmf_packets']++;
        $ssrc = (int)$packet->ssrc;
        $rx['last_ssrc'] = $ssrc;
        if (!isset($entry['streams'][$ssrc])) {
            if (count($entry['streams']) >= self::ENDPOINT_STREAM_LIMIT) {
                $this->endpointStreamOverflow++;
                return null;
            }
            $entry['streams'][$ssrc] = ['sequence' => (int)$packet->sequence,
                'timestamp' => (int)$packet->timestamp, 'at' => $at, 'frequency' => $frequency, 'jitter' => 0.0];
            return [0, 0.0];
        }
        $stream = &$entry['streams'][$ssrc];
        $delta = ((int)$packet->sequence - $stream['sequence']) & 0xffff;
        if ($delta === 0) {
            $rx['duplicate_last_sequence']++;
            return [0, (float)$stream['jitter']];
        }
        if ($delta >= 0x8000) {
            $rx['out_of_order']++;
            return [0, (float)$stream['jitter']];
        }
        $gap = $delta - 1;
        if ($gap >= 1000) {
            $rx['sequence_discontinuities']++;
            $gap = 0;
            $stream['jitter'] = 0.0;
        } elseif ($frequency > 0 && $frequency === $stream['frequency']) {
            $tsDelta = ((int)$packet->timestamp - $stream['timestamp']) & 0xffffffff;
            if ($tsDelta < 0x80000000) {
                $d = abs(($at - $stream['at']) * $frequency - $tsDelta);
                $stream['jitter'] += ($d - $stream['jitter']) / 16;
            } else {
                $stream['jitter'] = 0.0;
            }
        } else {
            $stream['jitter'] = 0.0;
        }
        $stream['sequence'] = (int)$packet->sequence;
        $stream['timestamp'] = (int)$packet->timestamp;
        $stream['at'] = $at;
        $stream['frequency'] = $frequency;
        $rx['lost_packets'] += $gap;
        $rx['max_seq_gap'] = max($rx['max_seq_gap'], $gap);
        if ($frequency > 0) {
            $ms = $stream['jitter'] * 1000 / $frequency;
            $rx['jitter_ms'] = $ms;
            $rx['jitter_max_ms'] = max($rx['jitter_max_ms'] ?? 0.0, $ms);
            $rx['jitter_sum_ms'] += $ms;
            $rx['jitter_samples']++;
        }
        return [$gap, (float)$stream['jitter']];
    }

    private function sendEndpointPacket(string $id, string $ip, int $port, string $packet): mixed
    {
        $leg = (string)($this->members[$id]['leg'] ?? '');
        // Capture the destination before sendto can yield; preserve its return and exception.
        $tracked = $this->ensureEndpointMetrics($id, $leg);
        try {
            $result = $this->socket->sendto($ip, $port, $packet);
        } catch (Throwable $e) {
            $this->recordEndpointSend($id, $tracked, strlen($packet), false);
            throw $e;
        }
        $this->recordEndpointSend($id, $tracked, strlen($packet), $result);
        return $result;
    }

    private function recordEndpointSend(string $id, bool $tracked, int $bytes, int|false $result): void
    {
        if (!$this->endpointMetricsEnabled) {
            return;
        }
        if (!$tracked) {
            $this->endpointOverflow++;
        } elseif (!isset($this->endpointMetrics[$id])) {
            // Metrics can be reset while the native socket yields.
            return;
        } elseif ($result) {
            self::countEndpointPacket($this->endpointMetrics[$id]['tx'], $bytes, microtime(true));
        } else {
            $this->endpointMetrics[$id]['tx']['send_errors']++;
        }
    }

    /** Read only on demand/close, no per-packet serialization. */
    public function getEndpointMetrics(): array
    {
        $endpoints = $this->endpointMetrics;
        foreach ($endpoints as &$entry) {
            $entry['ssrc_count'] = count($entry['streams']);
            unset($entry['streams']);
            foreach (['rx', 'tx'] as $direction) {
                $m = &$entry[$direction];
                $m['avg_interval_ms'] = $m['interval_samples'] ? round($m['interval_sum_ms'] / $m['interval_samples'], 3) : null;
                unset($m['interval_sum_ms']);
                foreach (['min_interval_ms', 'max_interval_ms'] as $key) {
                    if ($m[$key] !== null) $m[$key] = round($m[$key], 3);
                }
                unset($m);
            }
            $rx = &$entry['rx'];
            $rx['jitter_avg_ms'] = $rx['jitter_samples'] ? round($rx['jitter_sum_ms'] / $rx['jitter_samples'], 3) : null;
            unset($rx['jitter_sum_ms']);
            unset($rx);
        }
        unset($entry);
        return ['enabled' => $this->endpointMetricsEnabled, 'endpoints' => $endpoints,
            'rejected_endpoints' => $this->endpointRejected, 'overflow_packets' => $this->endpointOverflow,
            'overflow_stream_packets' => $this->endpointStreamOverflow, 'overflow_rejected_packets' => $this->endpointRejectedOverflow];
    }

    public function getAudioMetrics(): array
    {
        $metrics = $this->audioMetrics;
        if ($this->metricJitterFrequency > 0) {
            $metrics['jitter_ms'] = $metrics['jitter'] * (1000.0 / $this->metricJitterFrequency);
        }
        return $metrics;
    }

    public function send2833(string $digit): void
    {
        if ($this->socket->isClosed()) {
            return;
        }

        if (empty($this->members)) {
            return;
        }

        $event = match (strtoupper($digit)) {
            '0' => 0,
            '1' => 1,
            '2' => 2,
            '3' => 3,
            '4' => 4,
            '5' => 5,
            '6' => 6,
            '7' => 7,
            '8' => 8,
            '9' => 9,
            '*' => 10,
            '#' => 11,
            'A' => 12,
            'B' => 13,
            'C' => 14,
            'D' => 15,
            default => null,
        };

        if ($event === null) {
            cli::pcl("[DTMF] Dígito inválido: {$digit}", "bold_red");
            return;
        }

        // Snapshot das chaves dos membros para iterar de forma estável.
        $memberKeys = array_keys($this->members);

        // Envio SÍNCRONO (sem coroutine separada): garante que múltiplos dígitos
        // enviados em sequência cheguem na ORDEM correta. Os Coroutine::sleep()
        // abaixo apenas cedem o controle para o agendador (o loop de mídia roda
        // em outra coroutine), portanto não bloqueiam o áudio. Enquanto o tom é
        // transmitido, a flag dtmfInUse suspende o relay de áudio para não
        // sobrepor pacotes na mesma SSRC (causa de chiado e perda de pacotes).
        try {
            $this->dtmfInUse = true;

            // RFC 4733: volume=10 e duração total de 160ms (1280 samples@8kHz).
            // O intervalo e o avanço por pacote seguem o ptime de cada destino.
            // 160ms é mais compatível com a maioria dos endpoints SIP/PJSIP e evita
            // que o evento se arraste por tempo demais em relação a outros clientes.
            $volume = 10;
            $endRetransmits = 3;
            $durationMs = 160;

            foreach ($memberKeys as $key) {
                $member = $this->members[$key] ?? null;
                if ($member === null) {
                    continue;
                }

                $ip = $member['address'] ?? null;
                $port = $member['port'] ?? null;
                if (empty($ip) || empty($port)) {
                    continue;
                }

                $rtpChannel = $member['rtpChannel'] ?? null;
                if (!$rtpChannel instanceof rtpChannel) {
                    continue;
                }

                $ptimeMs = $rtpChannel->packetTimeMs;
                $memberFrequency = max(1, (int)($member['frequency'] ?? $rtpChannel->sampleRate));
                $ptTelephoneEvent = $this->findTelephoneEventPt($memberFrequency);
                $eventClockRate = (int)($this->ptFrequencies[$ptTelephoneEvent] ?? 8000);
                $finalDurationSamples = max(1, (int)round(($eventClockRate * $durationMs) / 1000));
                $stepSamples = max(1, (int)round(($eventClockRate * $ptimeMs) / 1000));
                $steps = max(1, (int)ceil($finalDurationSamples / $stepSamples));
                $rtpChannel->setNewPtDTMF($ptTelephoneEvent);

                // Timestamp do evento fixo em todos os pacotes do mesmo dígito (RFC 4733)
                $eventTs = (int)$rtpChannel->timestamp;

                // Pacotes de progresso do evento
                for ($i = 1; $i <= $steps; $i++) {
                    if ($this->socket->isClosed()) {
                        return;
                    }

                    $duration = $i * $stepSamples;
                    if ($duration > $finalDurationSamples) {
                        $duration = $finalDurationSamples;
                    }

                    $isFirst = ($i === 1);
                    $isLast = ($duration >= $finalDurationSamples);

                    // Byte 2 do payload: bit 7 = E (não setar aqui); bits 0..5 = volume
                    $payload = pack('CCn', $event, $volume & 0x3F, $duration);

                    $packet = $rtpChannel->buildDtmfForwardPacket($payload, $eventTs, $isFirst);
                    ($this->endpointMetricsEnabled ? $this->sendEndpointPacket($key, $ip, $port, $packet) : $this->socket->sendto($ip, $port, $packet));

                    // Dorme entre os pacotes, exceto depois do último "progresso"
                    if (!$isLast) {
                        Coroutine::sleep($ptimeMs / 1000);
                    }
                }

                // Retransmite o último pacote com E-bit 3 vezes
                $payloadEnd = pack('CCn', $event, 0x80 | ($volume & 0x3F), $finalDurationSamples);

                for ($r = 0; $r < $endRetransmits; $r++) {
                    if ($this->socket->isClosed()) {
                        return;
                    }

                    $packet = $rtpChannel->buildDtmfForwardPacket($payloadEnd, $eventTs, false);
                    ($this->endpointMetricsEnabled ? $this->sendEndpointPacket($key, $ip, $port, $packet) : $this->socket->sendto($ip, $port, $packet));

                    if ($r < $endRetransmits - 1) {
                        Coroutine::sleep($ptimeMs / 1000);
                    }
                }

                // Mantém a timeline de áudio contínua após o evento DTMF
                $audioDurationSamples = (int)round(($rtpChannel->sampleRate * $durationMs) / 1000);
                $rtpChannel->advanceTimestampBySamples($audioDurationSamples);
            }
        } catch (Throwable $e) {
            // silencioso: não interrompe o fluxo de áudio da chamada
        } finally {
            $this->dtmfInUse = false;
        }
    }

    public function setLegInjectionActive(string $leg, bool $active): void
    {
        $leg = strtolower(trim($leg));
        if (!in_array($leg, ['a', 'b'], true)) {
            return;
        }
        if ($active) {
            $this->injectedLegs[$leg] = true;
            foreach ($this->members as $member) {
                if (strtolower((string)($member['leg'] ?? '')) === $leg && isset($member['rtpChannel'])) {
                    $member['rtpChannel']->setMarkerBit(true);
                }
            }
        } else {
            unset($this->injectedLegs[$leg]);
        }
    }

    /**
     * Injects arbitrary signed 16-bit little-endian PCM into a negotiated leg.
     * The caller does not need to slice frames: incomplete PCM is accumulated and
     * oversized PCM emits every complete RTP allowed by the member's ptime.
     * Encoding and RTP state stay owned by the member's existing rtpChannel.
     *
     * @return array{codec:string,payload_type:int,frequency:int,sequence:int,timestamp:int,ssrc:int}|null
     */
    public function sendPcmToLeg(string $leg, string $pcm, int $sourceFrequency, int $sourceChannels = 1): ?array
    {
        $sent = $this->pushPcmToLeg($leg, $pcm, $sourceFrequency, $sourceChannels);
        return $sent === null || $sent === [] ? null : $sent[array_key_last($sent)];
    }

    /** @return list<array<string,int|string>>|null Null means the leg is unavailable; [] means accepted and buffered. */
    public function pushPcmToLeg(string $leg, string $pcm, int $sourceFrequency, int $sourceChannels = 1): ?array
    {
        return $this->injectPcmToLeg($leg, $pcm, $sourceFrequency, $sourceChannels);
    }

    /**
     * Encode before the sender waits, and build each RTP datagram when it is
     * admissible. The sender returns null on cancellation.
     *
     * @param Closure(int, Closure(): (?array{string,int,string})): (int|false|null) $send
     * @return array{codec:string,payload_type:int,frequency:int,sequence:int,timestamp:int,ssrc:int}|null
     */
    public function sendPacedPcmToLeg(
        string $leg,
        string $pcm,
        int $sourceFrequency,
        int $sourceChannels,
        Closure $send,
    ): ?array {
        $sent = $this->injectPcmToLeg($leg, $pcm, $sourceFrequency, $sourceChannels, $send);
        return $sent === null || $sent === [] ? null : $sent[array_key_last($sent)];
    }

    private function injectPcmToLeg(
        string $leg,
        string $pcm,
        int $sourceFrequency,
        int $sourceChannels,
        ?Closure $pacedSend = null,
    ): ?array {
        $leg = strtolower(trim($leg));
        if (!$this->active || !in_array($leg, ['a', 'b'], true) || $sourceFrequency <= 0
            || !in_array($sourceChannels, [1, 2], true)) {
            return null;
        }
        $id = $this->readyMemberIdForLeg($leg);
        if ($id === null) return null;
        if ($pacedSend !== null) {
            $member = $this->members[$id];
            $format = $this->pcmFormatForMember($id);
            $canPreparePayload = in_array(strtoupper((string)$member['codec']), ['PCMA', 'PCMU', 'L16', 'PCM'], true)
                && $sourceFrequency === $format['frequency'] && $sourceChannels === $format['channels'];
            if (!$canPreparePayload) {
                return $this->queuePacedStatefulPcm(
                    $leg, $member['rtpChannel']->packetTimeMs, $pcm, $sourceFrequency, $sourceChannels, $pacedSend,
                );
            }
        }
        $converted = $this->convertPcmForMember($id, $pcm, $sourceFrequency, $sourceChannels, $leg, true);
        return $this->queuePcmForMember($id, $converted, pacedSend: $pacedSend);
    }

    private function readyMemberIdForLeg(string $leg): ?string
    {
        if (!in_array($leg, ['a', 'b'], true)) return null;
        $id = $this->legMemberIds[$leg] ?? '';
        if ($id !== '' && ($this->members[$id]['rtpChannel'] ?? null) instanceof rtpChannel) return $id;
        foreach ($this->members as $id => $member) {
            if (strtolower((string)($member['leg'] ?? '')) === $leg
                && ($member['rtpChannel'] ?? null) instanceof rtpChannel) return $id;
        }
        return null;
    }

    private function convertPcmForMember(string $id, string $pcm, int $sourceFrequency, int $sourceChannels,
                                         string $sourceKey, bool $injection): string
    {
        if ($sourceFrequency <= 0 || $sourceChannels <= 0) {
            throw new RuntimeException('playback_pcm_invalid');
        }
        if ((strlen($pcm) % (2 * $sourceChannels)) !== 0) {
            throw new RuntimeException('playback_pcm_alignment_invalid');
        }

        $format = $this->pcmFormatForMember($id);
        if ($sourceFrequency === $format['frequency'] && $sourceChannels === $format['channels']) {
            if ($injection) unset($this->injectionPcmStreams[$sourceKey]);
            elseif ($this->relayPcmStreams !== []) {
                unset($this->relayPcmStreams[$sourceKey . '>' . $this->logicalMemberKey($id)]);
            }
            return $pcm;
        }


        $key = $injection ? $sourceKey : $sourceKey . '>' . $this->logicalMemberKey($id);
        $streams = &$this->{$injection ? 'injectionPcmStreams' : 'relayPcmStreams'};
        $stream = $streams[$key] ?? null;
        if (!$stream instanceof PcmStreamConverter
            || $stream->sourceRate !== $sourceFrequency || $stream->sourceChannels !== $sourceChannels
            || $stream->targetRate !== $format['frequency'] || $stream->targetChannels !== $format['channels']) {
            $stream = new PcmStreamConverter($sourceFrequency, $sourceChannels, $format['frequency'], $format['channels']);
            $streams[$key] = $stream;
        }
        return $stream->push($pcm);
    }

    private function logicalMemberKey(string $id): string
    {
        $leg = strtolower((string)($this->members[$id]['leg'] ?? ''));
        return in_array($leg, ['a', 'b'], true) ? $leg : $id;
    }

    /** Finish a normal injection. A final partial ptime is padded with silence. */
    public function finishPcmToLeg(string $leg): ?array
    {
        $leg = strtolower(trim($leg));
        $converter = $this->injectionPcmStreams[$leg] ?? null;
        unset($this->injectionPcmStreams[$leg]);
        $id = $this->readyMemberIdForLeg($leg);
        if ($id === null) return null;
        $tail = $converter?->finish() ?? '';
        $sent = $this->queuePcmForMember($id, $tail);
        $channel = $this->members[$id]['rtpChannel'];
        $format = $this->pcmFormatForMember($id);
        $frameBytes = $channel->samplesPerPacket * $format['channels'] * 2;
        $residual = (string)($this->members[$id]['pcmAccumulator'] ?? '');
        if ($residual !== '') {
            $sent = array_merge($sent, $this->queuePcmForMember($id,
                str_repeat("\0", $frameBytes - strlen($residual))));
        }
        return $sent;
    }

    public function cancelPcmToLeg(string $leg): void
    {
        $leg = strtolower(trim($leg));
        unset($this->injectionPcmStreams[$leg]);
        $id = $this->readyMemberIdForLeg($leg);
        if ($id !== null) $this->members[$id]['pcmAccumulator'] = '';
    }

    /** @return array<string,array<string,int|float|string>> */
    public function getRelayMetrics(): array
    {
        $result = [];
        foreach ($this->relayMetrics as $id => $metrics) {
            $samples = (int)$metrics['interval_samples'];
            $metrics['avg_interval_error_ms'] = $samples > 0
                ? round((float)$metrics['interval_error_ms_sum'] / $samples, 3)
                : 0.0;
            $metrics['max_late_ms'] = round((float)$metrics['max_late_ms'], 3);
            $metrics['min_interval_ms'] = round((float)$metrics['min_interval_ms'], 3);
            $metrics['max_interval_ms'] = round((float)$metrics['max_interval_ms'], 3);
            unset($metrics['interval_error_ms_sum'], $metrics['last_send_at_ns']);
            $leg = (string)($metrics['leg'] ?: $id);
            $result[$leg] = $metrics;
        }
        return $result;
    }

    public function rebindMemberTransport(string $leg, string $address, int $port): bool
    {
        $leg = strtolower(trim($leg));
        $address = trim($address);
        if (!in_array($leg, ['a', 'b'], true) || $address === '' || $port <= 0) {
            return false;
        }

        $current = $this->memberByLeg($leg);
        if (!is_array($current)) {
            return false;
        }

        $currentId = $this->legMemberIds[$leg] ?? '';
        $newId = $address . ':' . $port;
        if ($currentId === $newId && (string)($current['address'] ?? '') === $address && (int)($current['port'] ?? 0) === $port) {
            return false;
        }

        $current['address'] = $address;
        $current['port'] = $port;
        $current['leg'] = $leg;

        if ($currentId !== '' && isset($this->members[$currentId])) {
            $this->retiredMemberEndpoints[$currentId] = true;
            unset($this->members[$currentId]);
            $current['relayWake']->close();
        }
        $current['relayWake'] = new Channel(1);
        $this->members[$newId] = $current;
        unset($this->memberPcmFormats[$currentId], $this->memberPcmFormats[$newId]);
        unset($this->retiredMemberEndpoints[$newId]);
        if ($currentId !== '' && isset($this->relayMetrics[$currentId])) {
            $this->relayMetrics[$newId] = $this->relayMetrics[$currentId];
            unset($this->relayMetrics[$currentId]);
        }
        $this->legMemberIds[$leg] = $newId;
        if ($this->endpointMetricsEnabled) $this->ensureEndpointMetrics($newId, $leg);
        foreach ($this->rtpChanMemberIds as $ssrc => $memberId) {
            if ($memberId === $currentId) {
                $this->rtpChanMemberIds[$ssrc] = $newId;
            }
        }

        return true;
    }

    /** @return array<string,mixed>|null */
    public function memberByLeg(string $leg): ?array
    {
        $leg = strtolower(trim($leg));
        if (!in_array($leg, ['a', 'b'], true)) {
            return null;
        }

        $canonicalId = $this->legMemberIds[$leg] ?? '';
        if ($canonicalId !== '' && isset($this->members[$canonicalId])) {
            return $this->members[$canonicalId];
        }

        foreach ($this->members as $id => $member) {
            if (strtolower((string)($member['leg'] ?? '')) === $leg) {
                $this->legMemberIds[$leg] = $id;
                return $member;
            }
        }

        return null;
    }

    public function registerPtCodecs(array $ptCodecs): void
    {
        $preRender = [
            0 => 'PCMU/8000',
            1 => 'PCM/8000',
            3 => 'GSM/8000',
            8 => 'PCMA/8000',
            10 => 'L16/44100/2',
            11 => 'L16/44100/1',
            18 => 'G729/8000',
            101 => 'telephone-event/8000',
        ];

        // Registrar codecs padrão primeiro
        foreach ($preRender as $pt => $codec) {
            $parts = explode('/', $codec);
            $codecName = $parts[0] ?? $pt;
            $frequency = (int)($parts[1] ?? 8000);

            $this->ptCodecs[$pt] = $codecName;
            $this->ptFrequencies[$pt] = $frequency;

            // Para telephone-event, usar chave composta para suportar múltiplas frequências
            if (strtolower($codecName) === 'telephone-event') {
                $this->ptCodecsFrequency[$codecName . '_' . $frequency] = $frequency;
            } else {
                $this->ptCodecsFrequency[$codecName] = $frequency;
            }
        }

        // Sobrescrever com codecs fornecidos pelo SDP
        foreach ($ptCodecs as $pt => $codec) {
            $parts = explode('/', $codec);
            $codecName = $parts[0] ?? $pt;
            $frequency = (int)($parts[1] ?? 8000);
            $channels = (int)($parts[2] ?? 1);
            $this->ptCodecsChannels[$pt] = $channels;

            $this->ptCodecs[$pt] = $codecName;
            $this->ptFrequencies[$pt] = $frequency;

            // Para telephone-event, usar chave composta para suportar múltiplas frequências
            if (strtolower($codecName) === 'telephone-event') {
                $this->ptCodecsFrequency[$codecName . '_' . $frequency] = $frequency;
            } else {
                $this->ptCodecsFrequency[$codecName] = $frequency;
            }
        }
    }

    public function packetOnTimeout(callable $param): void
    {
        $this->packetOnTimeoutCallable = $param;
    }

    public function getFrequencyFromPtCodec(int $pt)
    {
        return $this->resolveFrequencyFromPt($pt);
    }

    private function processVAD(string $pcmData, ...$extra): void
    {
        if (!$this->vadEnabled) {
            return;
        }
        $energy = volumeAverage($pcmData);
        $idFrom = $extra[0] ?? $this->callId;
        $frequency = (int)($extra[1] ?? $this->members[$idFrom]['frequency'] ?? 0);
        $channels = (int)($extra[2] ?? $this->members[$idFrom]['channels'] ?? 0);
        $frameDuration = $this->packetTimeMs / 1000;
        if ($frequency > 0 && $channels > 0 && (strlen($pcmData) % (2 * $channels)) === 0) {
            $frameDuration = (strlen($pcmData) / (2 * $channels)) / $frequency;
        }
        if ($this->audioMetricsEnabled) {
            $this->audioMetrics['avg_energy'] = $this->audioMetrics['avg_energy'] * 0.9 + $energy * 0.1;
        }
        $wasActive = $this->isVoiceActive;
        if ($energy > $this->vadRegistrationThreshold) {
            if (!isset($this->registeredIds[$idFrom])) {
                $this->registeredIds[$idFrom] = true;
            }
            $this->lastVadActivity[$idFrom] = microtime(true);
        }
        if ($energy > $this->vadThreshold) {
            $this->isVoiceActive = true;
            // Mantém os 400 ms legados (20 frames de 20 ms) mesmo quando a
            // origem usa outro ptime ou entrega PCM com duração diferente.
            $legacyHangoverSeconds = ($this->vadHangoverFrames * self::DEFAULT_PACKET_TIME_MS) / 1000;
            $this->vadCurrentHangover = max(1, (int)ceil($legacyHangoverSeconds / $frameDuration));
        } else if ($this->vadCurrentHangover > 0) {
            $this->vadCurrentHangover--;
            $this->isVoiceActive = true;
        } else {
            $this->isVoiceActive = false;
        }
        if ($wasActive !== $this->isVoiceActive) {
            if (is_callable($this->onVadChangeCallable)) {
                go($this->onVadChangeCallable, $this->isVoiceActive, $energy, $extra[0]);
            }
        }
        if ($this->audioMetricsEnabled) {
            if ($this->isVoiceActive) {
                $this->audioMetrics['voice_time'] += $frameDuration;
            } else {
                $this->audioMetrics['silence_time'] += $frameDuration;
            }
        }
    }

    private function checkVadTimeouts(): bool
    {
        $currentTime = microtime(true);
        foreach ($this->registeredIds as $idFrom => $registered) {
            if (!$registered) {
                continue;
            }
            $lastActivity = $this->lastVadActivity[$idFrom] ?? 0;
            if ($currentTime - $lastActivity > $this->vadTimeoutSeconds) {
                return true;
            }
        }
        return false;
    }

    private function startRelayPacerForMember(string $id): void
    {
        if (!$this->active || !isset($this->members[$id]) || isset($this->relayPacerRunning[$id])) {
            return;
        }

        $this->relayPacerRunning[$id] = true;
        Coroutine::create(function () use ($id): void {
            try {
                while ($this->active && isset($this->members[$id])) {
                    $channel = $this->members[$id]['rtpChannel'] ?? null;
                    if (!$channel instanceof rtpChannel) {
                        return;
                    }
                    $format = $this->pcmFormatForMember($id);
                    $frameBytes = $channel->samplesPerPacket * $format['channels'] * 2;
                    $buffer = $this->relayBufferForMember($id);
                    if ($frameBytes <= 0 || !$buffer->has($frameBytes)) {
                        return;
                    }

                    $intervalNs = $channel->packetTimeMs * 1_000_000;
                    $nowNs = hrtime(true);
                    $nextSendAtNs = $this->relayNextSendAtNs[$id] ?? $nowNs;
                    if ($nextSendAtNs < ($nowNs - $intervalNs)) {
                        // Atraso maior que um ptime nunca é compensado com rajada.
                        $nextSendAtNs = $nowNs;
                    }
                    $remainingNs = $nextSendAtNs - $nowNs;
                    if ($remainingNs > 0) {
                        Coroutine::sleep(max(0.001, $remainingNs / 1_000_000_000));
                    }

                    if (!$this->active || !isset($this->members[$id]) || !$buffer->has($frameBytes)) {
                        return;
                    }
                    $actualSendAtNs = hrtime(true);
                    $lateNs = max(0, $actualSendAtNs - $nextSendAtNs);
                    if ($lateNs >= 2_000_000) {
                        $this->relayMetrics[$id]['late_packets']++;
                    }
                    $this->relayMetrics[$id]['max_late_ms'] = max(
                        (float)$this->relayMetrics[$id]['max_late_ms'],
                        $lateNs / 1_000_000,
                    );

                    $frame = $buffer->pop($frameBytes);
                    $this->recordRelayInterval($id, $actualSendAtNs, $channel->packetTimeMs);
                    $this->sendPcmFrameForMember($id, $channel, $frame, false);
                    $this->relayMetrics[$id]['packets_sent']++;
                    $completedAtNs = hrtime(true);
                    // Compensa apenas o jitter pequeno do scheduler. Um atraso
                    // relevante, inclusive dentro do envio, reinicia a cadência.
                    $this->relayNextSendAtNs[$id] = $lateNs <= intdiv($intervalNs, 2)
                    && ($completedAtNs - $actualSendAtNs) <= intdiv($intervalNs, 2)
                        ? $nextSendAtNs + $intervalNs
                        : $completedAtNs + $intervalNs;
                }
            } catch (Throwable $e) {
                if ($this->debugEnabled) {
                    cli::pcl("{$this->callId} MediaChannel relay pacer {$id}: {$e->getMessage()}", 'red');
                }
            } finally {
                unset($this->relayPacerRunning[$id]);
            }
        });
    }

    private function relayBufferForMember(string $id): ByteBuffer
    {
        $buffer = $this->members[$id]['relayPcmBuffer'] ?? null;
        if ($buffer instanceof ByteBuffer) {
            return $buffer;
        }

        $buffer = new ByteBuffer(4096);
        $legacy = (string)($this->members[$id]['relayPcmAccumulator'] ?? '');
        if ($legacy !== '') {
            $buffer->append($legacy);
        }
        $this->members[$id]['relayPcmBuffer'] = $buffer;
        unset($this->members[$id]['relayPcmAccumulator']);
        return $buffer;
    }

    private function makeSilencePayloadForMember(array $member): ?string
    {
        $codec = strtoupper($member['codec'] ?? 'PCMA');
        $frequency = (int)($member['frequency'] ?? 8000);
        $samplesPerPacket = ($member['rtpChannel'] ?? null) instanceof rtpChannel
            ? $member['rtpChannel']->samplesPerPacket
            : $this->samplesForPacket($frequency, (int)($member['ptime'] ?? $this->packetTimeMs));

        switch ($codec) {
            case 'PCMA':
                return str_repeat("\xD5", $samplesPerPacket);

            case 'PCMU':
                return str_repeat("\xFF", $samplesPerPacket);

            case 'L16':
            case 'PCM':
                $channels = $member['channels'] ?? 1;
                $samples = $samplesPerPacket * $channels;
                return str_repeat("\x00\x00", $samples);

            case 'OPUS':
                $opus = $member['opusEncoder'] ?? $member['opus'] ?? null;
                if (!$opus instanceof opusChannel) {
                    return null;
                }
                $channels = max(1, (int)($member['channels'] ?? 1));
                $pcm = str_repeat("\x00\x00", $samplesPerPacket * $channels);
                return $opus->encode($pcm);

            case 'G729':
                if (!isset($member['bcg729Channel'])) {
                    return null;
                }
                // G.729 trabalha com frames indivisíveis de 10ms (80 samples @ 8kHz).
                if ($samplesPerPacket % 80 !== 0) {
                    return null;
                }
                $pcm10ms = str_repeat("\x00\x00", 80);
                $payload = '';
                for ($frame = 0; $frame < intdiv($samplesPerPacket, 80); $frame++) {
                    $payload .= $member['bcg729Channel']->encode($pcm10ms);
                }
                return $payload;

            case 'GSM':
                $encoder = $member['gsmEncoder'] ?? null;
                if (!$encoder instanceof gsmChannel || $samplesPerPacket % 160 !== 0) {
                    return null;
                }
                $pcm = str_repeat("\x00\x00", $samplesPerPacket);
                $payload = $encoder->encode($pcm);
                $expectedBytes = intdiv($samplesPerPacket, 160) * self::GSM_BYTES_PER_FRAME;
                return $payload !== false && strlen($payload) === $expectedBytes ? $payload : null;

            default:
                return null;
        }
    }

    private function samplesForPacket(int $frequency, ?int $ptimeMs = null): int
    {
        return max(1, (int)round(($frequency * ($ptimeMs ?? $this->packetTimeMs)) / 1000));
    }

    private function translateDigit(mixed $event): string
    {
        $mapa = [
            0 => '0',
            1 => '1',
            2 => '2',
            3 => '3',
            4 => '4',
            5 => '5',
            6 => '6',
            7 => '7',
            8 => '8',
            9 => '9',
            10 => '*',
            11 => '#',
        ];
        return $mapa[$event] ?? '';
    }
}
