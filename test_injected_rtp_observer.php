<?php
declare(strict_types=1);
ini_set('memory_limit', '256M');
require 'plugins/autoloader.php';
use libspech\Rtp\MediaChannel;

final class InjectionObserverSocket extends SocketMutable
{
    public array $packets = [];
    public bool $fail = false;
    public function __construct() {}
    public function __destruct() {}
    public function isClosed(): bool { return false; }
    public function sendto(mixed $addr, mixed $port, mixed $data): int|false
    {
        if ($this->fail) return false;
        $this->packets[] = $data;
        return strlen($data);
    }
}
function observerAssert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$socket = new InjectionObserverSocket();
$reflection = new ReflectionClass(MediaChannel::class);
$media = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('onDestructCallable')->setValue($media, static function (): void {});
$media->socket = $socket;
$media->addMember(['address' => '127.0.0.1', 'port' => 20000, 'leg' => 'a',
    'codec' => 'PCMA', 'pt' => 110, 'frequency' => 8000, 'channels' => 1, 'ptime' => 20, 'config' => []]);
$pcm = str_repeat(pack('v', 12000), 160);
$heard = [];
$before = $media->pushPcmToLeg('a', $pcm, 8000);
observerAssert(count($socket->packets) === 1 && count($before) === 1, 'observer disabled changes injection');
$media->setInjectedRtpObserver(static function (string $wire, string $leg, string $codec, int $frequency) use (&$heard): void {
    $heard[] = [$wire, $leg, $codec, $frequency];
});
$sent = $media->pushPcmToLeg('a', $pcm . $pcm, 8000);
observerAssert(count($sent) === 2 && count($heard) === 2, 'one observation per datagram');
foreach ($heard as $i => $frame) {
    observerAssert($frame === [$socket->packets[$i + 1], 'a', 'PCMA', 8000], 'wire metadata mismatch');
    observerAssert(!array_key_exists('raw_packet', $sent[$i]), 'legacy metadata unexpectedly changed');
}
$socket->fail = true;
$media->pushPcmToLeg('a', $pcm, 8000);
observerAssert(count($heard) === 2, 'failed sends must not be observed');
$socket->fail = false;
$media->setInjectedRtpObserver(static function (): void { throw new RuntimeException('monitor failure'); });
observerAssert(count($media->pushPcmToLeg('a', $pcm, 8000)) === 1, 'observer error escaped playback');
$media->setInjectedRtpObserver(null);
observerAssert(count($media->pushPcmToLeg('a', $pcm, 8000)) === 1, 'disabling observer changes playback');
echo "PASS observer disabled/enabled, exact RTP, multiple frames, failed send, exception isolation, disable\n";
