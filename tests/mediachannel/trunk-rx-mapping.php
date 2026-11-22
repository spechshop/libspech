<?php

declare(strict_types=1);

use libspech\Rtp\MediaChannel;
use libspech\Sip\trunkController;
use Swoole\Coroutine;

require realpath($argv[1]) . '/plugins/autoloader.php';

final class RemappingChannel extends MediaChannel
{
    public function shareReceivedPcmForAcoustics(string $pcm): void
    {
        parent::shareReceivedPcmForAcoustics($pcm);
        $this->rxCodecMapper[8] = 'PCMA/24000';
    }
}

Coroutine\run(static function (): void {
    foreach ([MediaChannel::class, RemappingChannel::class] as $type) {
        $socket = new SocketMutable(AF_INET, SOCK_DGRAM, SOL_UDP);
        $socket->bind('127.0.0.1', 0);
        $sender = new SocketMutable(AF_INET, SOCK_DGRAM, SOL_UDP);
        $sender->bind('127.0.0.1', 0);
        $media = new $type($socket, 'recording-mapping');
        $phone = (new ReflectionClass(trunkController::class))->newInstanceWithoutConstructor();
        $phone->mediaChannel = $media;
        $phone->socketInUse = false;
        $phone->ssrc = 42;
        $phone->onDtmfCallable = null;
        $phone->audioReceivePort = $socket->getsockname()['port'];
        $phone->audioRemoteIp = '127.0.0.1';
        $phone->audioRemotePort = $sender->getsockname()['port'];
        $phone->setupForIncoming(8, 'PCMA', 8000);
        $phone->enableAudioRecording();
        $received = new Coroutine\Channel(1);
        $phone->onReceivePcm(static function ($pcm, $peer, $phone, $codec, $rate) use ($received): void {
            $received->push([$pcm, $codec, $rate]);
        });
        $phone->receiveMedia();
        try {
            $payload = str_repeat("\x82", 160);
            $cases = [
                [[8 => 'pcma/11025'], 'pcma', 11025],
                [[8 => 'PCMA'], 'PCMA', 8000],
                [[8 => '/16000'], 'PCMA', 16000],
                [[], 'PCMA', 8000],
                [[8 => 'PCMU/8000'], 'PCMU', 8000],
            ];
            $expectedBuffers = [];
            foreach ($cases as $i => [$map, $codec, $rate]) {
                // The member retains PCMA/8000 for admission. The trunk uses its live global map.
                $media->rxCodecMapper = $map;
                $sender->sendto('127.0.0.1', $phone->audioReceivePort,
                    pack('CCnNN', 128, 8, $i, $i * 160, 42) . $payload);
                $pcm = $codec === 'PCMU' ? decodePcmuToPcm($payload) : decodePcmaToPcm($payload);
                $expectedRate = $type === RemappingChannel::class ? 24000 : $rate;
                if ($received->pop(1) !== [$pcm, $codec, $expectedRate]) {
                    throw new RuntimeException("Wrong RX callback for $type at packet $i");
                }
                $expectedBuffers[$expectedRate][1] = ($expectedBuffers[$expectedRate][1] ?? '') . $pcm;
            }
            if ($phone->getBufferWriteSoundBySsrc(42) !== $expectedBuffers) {
                throw new RuntimeException("Wrong recorded PCM buckets for $type");
            }
            if ($type === MediaChannel::class) {
                // is_callable() can autoload a nominal callback between codec selection and decoding.
                $loader = static function (string $class) use ($media): void {
                    if ($class === 'DeferredRecordingCallback') {
                        $media->rxCodecMapper[8] = 'PCMA/32000';
                    }
                };
                spl_autoload_register($loader);
                try {
                    $media->rxCodecMapper[8] = 'PCMA/8000';
                    $phone->onReceivePcmCallback = 'DeferredRecordingCallback::handle';
                    $sender->sendto('127.0.0.1', $phone->audioReceivePort,
                        pack('CCnNN', 128, 8, 6, 960, 43) . $payload);
                    $deadline = hrtime(true) + 1_000_000_000;
                    while (!isset($phone->bufferWriteSound[43]) && hrtime(true) < $deadline) {
                        Coroutine::sleep(.001);
                    }
                    if (($phone->bufferWriteSound[43] ?? []) !== [32000 => [1 => decodePcmaToPcm($payload)]]) {
                        throw new RuntimeException('Recording used the map from before callback autoload');
                    }
                } finally {
                    spl_autoload_unregister($loader);
                }
            }
        } finally {
            $media->close();
            $sender->close();
        }
    }
    echo "PASS trunk RX mapping, fallback, live remap and recording\n";
});
