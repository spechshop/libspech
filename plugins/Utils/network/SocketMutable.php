<?php
class SocketMutable extends \Swoole\Coroutine\Socket
{
    private ?array $lastSockname = null;
    private bool $closed = false;
    private static ?\libspech\Network\MonotonicPacingClock $pacingClock = null;

    /** Install this once in the owning worker's reactor. */
    public static function setPacingClock(?\libspech\Network\MonotonicPacingClock $clock): void
    {
        self::$pacingClock = $clock;
    }

    public static function hasPacingClock(): bool
    {
        return self::$pacingClock !== null;
    }

    /** Wait for the last packet's playout deadline on the owning worker's clock. */
    public static function awaitPacingDeadline(int $deadlineNs): bool
    {
        return self::$pacingClock?->waitUntil($deadlineNs) ?? false;
    }

    public static function cancelPacingWait(int $coroutineId): void
    {
        self::$pacingClock?->cancel($coroutineId);
    }

    public function destroy(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        try {
            parent::close();
        } catch (\Throwable $e) {
            // fd já pode estar inválido
        }
    }

    public function safeRecvfrom(&$peername, mixed $length)
    {
        if ($this->closed) {
            return false;
        }

        $data = parent::recvfrom($peername, $length);

        if ($data === false && ((int)$this->errCode === 9)) {
            $this->destroy();
            return false;
        }

        return $data;
    }

    /**
     * @param Closure(): (array{string,int,string}|null) $buildDatagram
     * @return array{
     *     bytes:int|false, started_at_ns:int, completed_at_ns:int,
     *     wait_entered_at_ns:int, requested_wake_at_ns:int, wait_completed_at_ns:int
     * }|null
     */
    public function sendPacedTo(int $deadlineNs, Closure $buildDatagram): ?array
    {
        $waitEnteredAtNs = hrtime(true);
        $waitCompletedAtNs = $waitEnteredAtNs;
        // Work completed before the wait is not a delayed scheduler wake.
        $requestedWakeAtNs = max($deadlineNs, $waitEnteredAtNs);
        $clock = self::$pacingClock;
        if ($clock !== null) {
            if (!$clock->waitUntil($deadlineNs)) {
                return null;
            }
            $waitCompletedAtNs = hrtime(true);
            if ($waitCompletedAtNs < $deadlineNs) {
                throw new RuntimeException('The native pacing clock returned before the deadline');
            }
        } else {
            while (($remainingNs = $deadlineNs - $waitCompletedAtNs) > 0) {
                // Swoole works with integer milliseconds. Round up once and avoid
                // floating-point truncation back into the preceding timer tick.
                $sleepMs = intdiv($remainingNs + 999_999, 1_000_000);
                $requestedWakeAtNs = hrtime(true) + $sleepMs * 1_000_000;
                \Swoole\Coroutine::sleep(($sleepMs + .000001) / 1_000);
                $waitCompletedAtNs = hrtime(true);
            }
        }
        $datagram = $buildDatagram();
        if ($datagram === null) {
            return null;
        }

        [$address, $port, $packet] = $datagram;
        $startedAtNs = hrtime(true);
        $sent = parent::sendto($address, $port, $packet);
        return [
            'bytes' => $sent,
            'started_at_ns' => $startedAtNs,
            'completed_at_ns' => hrtime(true),
            'wait_entered_at_ns' => $waitEnteredAtNs,
            'requested_wake_at_ns' => $requestedWakeAtNs,
            'wait_completed_at_ns' => $waitCompletedAtNs,
        ];
    }

    public function __destruct()
    {
        $this->destroy();
    }
}