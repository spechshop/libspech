<?php

declare(strict_types=1);

namespace libspech\Network;

use Closure;
use MonotonicTimerFd;
use RuntimeException;
use SplPriorityQueue;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Event;
use Throwable;
use WeakReference;

/** One native timer per worker reactor. The timer owns its descriptor. */
final class MonotonicPacingClock
{
    private const WATCHDOG_CHECK_GRACE_SECONDS = 0.05;

    private MonotonicTimerFd $timer;
    private bool $watching = false;
    private bool $open = false;
    private bool $dispatching = false;
    private ?Throwable $failure = null;
    private int $nextToken = 0;
    private int $armedDeadlineNs = 0;
    private int $arms = 0;
    private int $wakeups = 0;
    private int $staleWakeups = 0;
    private bool $watchdogCheckPending = false;
    private int $watchdogChecks = 0;
    private int $watchdogCheckedArm = -1;
    /** @var SplPriorityQueue<array{int,int},int> */
    private SplPriorityQueue $queue;
    /** @var array<int,array{int,int,Channel}> */
    private array $pending = [];
    /** @var array<int,int> */
    private array $byCoroutine = [];

    /** @param (Closure(array{deadline:int,phpObserved:int,phpReadCompleted:int}): void)|null $observer */
    public function __construct(private readonly ?Closure $observer = null)
    {
        if (!class_exists(MonotonicTimerFd::class, false)) {
            throw new RuntimeException('The psampler MonotonicTimerFd class is not available');
        }
        $this->queue = new SplPriorityQueue();
        $this->timer = new MonotonicTimerFd();
        $this->open = true;
    }

    /** Returns false for an explicitly cancelled wait, throws on clock failure. */
    public function waitUntil(int $deadlineNs): bool
    {
        $this->requireOpen();
        $cid = Coroutine::getCid();
        if ($cid < 0 || isset($this->byCoroutine[$cid])) {
            throw new RuntimeException('Expected one pacing wait in an active coroutine');
        }
        if (hrtime(true) >= $deadlineNs && !$this->hasDueWaiters()) {
            return true;
        }

        $token = ++$this->nextToken;
        $signal = new Channel(1);
        $this->pending[$token] = [$deadlineNs, $cid, $signal];
        $this->byCoroutine[$cid] = $token;
        // Bitwise complement reverses deadlines without overflowing PHP_INT_MIN.
        $this->queue->insert($token, [~$deadlineNs, -$token]);
        try {
            // Arm before suspending. Dispatch from the reactor so a caller
            // cannot buffer its own grant and let later waiters run first.
            $this->reconcile();
            // The deadline is timerfd-driven. This only bounds a broken watch.
            $watchdog = max(0.1, ($deadlineNs - hrtime(true)) / 1_000_000_000 + 0.25);
            $ready = $signal->pop($watchdog);
            if ($ready === false && $signal->errCode === SWOOLE_CHANNEL_TIMEOUT && $this->open) {
                $this->scheduleWatchdogCheck();
                if ($this->open) {
                    $ready = $signal->pop(self::WATCHDOG_CHECK_GRACE_SECONDS);
                    if ($ready === false && $signal->errCode === SWOOLE_CHANNEL_TIMEOUT && $this->open) {
                        $this->fail(new RuntimeException('The native pacing timer watchdog expired'));
                    }
                }
            }
            $this->requireOpen();
            // A successful second pop can retain the first pop's errCode.
            if ($ready === null) {
                return false;
            }
            if ($ready !== true || hrtime(true) < $deadlineNs) {
                throw new RuntimeException('The native pacing timer did not reach its deadline');
            }
            return true;
        } finally {
            if (isset($this->pending[$token])) {
                unset($this->pending[$token], $this->byCoroutine[$cid]);
                $this->compact();
                $this->reconcile();
            }
        }
    }

    public function cancel(int $coroutineId): void
    {
        $token = $this->byCoroutine[$coroutineId] ?? null;
        if ($token === null) {
            return;
        }
        $signal = $this->pending[$token][2];
        unset($this->pending[$token], $this->byCoroutine[$coroutineId]);
        $this->compact();
        $this->reconcile();
        $signal->push(null);
    }

    public function stats(): array
    {
        return [
            'open' => $this->open,
            'watching' => $this->watching,
            'fd' => $this->open ? $this->timer->fd() : null,
            'arms' => $this->arms,
            'wakeups' => $this->wakeups,
            'stale_wakeups' => $this->staleWakeups,
            'watchdog_checks' => $this->watchdogChecks,
            'pending' => count($this->pending),
            'failure' => $this->failure?->getMessage(),
        ];
    }

    public function close(): void
    {
        $this->open = false;
        $this->detachWatcher();
        $this->timer->close();
        $pending = $this->pending;
        $this->pending = $this->byCoroutine = [];
        $this->queue = new SplPriorityQueue();
        $this->armedDeadlineNs = 0;
        foreach ($pending as [, , $signal]) {
            $signal->push(false);
        }
    }

    public function __destruct()
    {
        if (isset($this->timer)) {
            $this->close();
        }
    }

    private function onReadable(): void
    {
        if (!$this->open) {
            return;
        }
        try {
            $observedNs = hrtime(true);
            if (!$this->timer->consume()) {
                ++$this->staleWakeups;
                return;
            }

            $deadlineNs = $this->armedDeadlineNs;
            $consumedNs = hrtime(true);
            $this->armedDeadlineNs = 0;
            if ($deadlineNs === 0 || $consumedNs < $deadlineNs) {
                ++$this->staleWakeups;
            } else {
                ++$this->wakeups;
                if ($this->observer !== null) {
                    ($this->observer)([
                        'deadline' => $deadlineNs,
                        'phpObserved' => $observedNs,
                        'phpReadCompleted' => $consumedNs,
                    ]);
                }
            }
            $this->reconcile(releaseDue: true);
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function scheduleWatchdogCheck(): void
    {
        if ($this->watchdogCheckPending || $this->watchdogCheckedArm === $this->arms) {
            return;
        }

        $this->watchdogCheckPending = true;
        $this->watchdogCheckedArm = $this->arms;
        // Run from the reactor after the timed-out caller has returned to its
        // channel. Dispatching here could buffer its grant ahead of other waiters.
        if (!Event::defer($this->checkWatchdog(...))) {
            $this->watchdogCheckPending = false;
            $this->fail(new RuntimeException('Could not schedule the native pacing timer watchdog check'));
        }
    }

    private function checkWatchdog(): void
    {
        $this->watchdogCheckPending = false;
        if (!$this->open || $this->firstPendingToken() === null) {
            return;
        }

        ++$this->watchdogChecks;
        try {
            if ($this->watching && !Event::isset($this->timer->fd(), SWOOLE_EVENT_READ)) {
                $this->watching = false;
            }
            $this->onReadable();
            if ($this->open && !$this->watching && $this->firstPendingToken() !== null) {
                $this->attachWatcher();
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function reconcile(bool $releaseDue = false): void
    {
        if (!$this->open || $this->dispatching) {
            return;
        }

        $this->dispatching = $releaseDue;
        try {
            while ($this->open) {
                $token = $this->firstPendingToken();
                $deadlineNs = $token === null ? 0 : $this->pending[$token][0];
                if ($releaseDue && $token !== null && $deadlineNs <= hrtime(true)) {
                    $this->dispatchReady($token);
                    continue;
                }

                // Zero disarms timerfd. A queued past deadline still needs a wake.
                $this->setTimerDeadline($token === null ? 0 : max(1, $deadlineNs));
                break;
            }
        } catch (Throwable $error) {
            $this->fail($error);
        } finally {
            $this->dispatching = false;
        }
    }

    private function firstPendingToken(): ?int
    {
        while (!$this->queue->isEmpty()) {
            $token = $this->queue->top();
            if (isset($this->pending[$token])) {
                return $token;
            }
            $this->queue->extract();
        }
        return null;
    }

    private function hasDueWaiters(): bool
    {
        $token = $this->firstPendingToken();
        return $token !== null && $this->pending[$token][0] <= hrtime(true);
    }

    private function dispatchReady(int $token): void
    {
        $this->queue->extract();
        [, $cid, $signal] = $this->pending[$token];
        unset($this->pending[$token], $this->byCoroutine[$cid]);
        // Channel::push resumes the consumer synchronously. Nested waits only
        // enqueue; this dispatcher still owns the ordered pending heap.
        $signal->push(true);
    }

    private function setTimerDeadline(int $deadlineNs): void
    {
        if ($deadlineNs !== $this->armedDeadlineNs) {
            if ($deadlineNs === 0) {
                $this->timer->disarm();
            } else {
                $this->attachWatcher();
                $this->timer->armAbsoluteNs($deadlineNs);
                ++$this->arms;
            }
            $this->armedDeadlineNs = $deadlineNs;
        }
        if ($deadlineNs === 0) {
            $this->detachWatcher();
        }
    }

    private function attachWatcher(): void
    {
        if ($this->watching) {
            return;
        }
        $clock = WeakReference::create($this);
        $this->watching = Event::add($this->timer->fd(), static function () use ($clock): void {
            $clock->get()?->onReadable();
        }) !== false;
        if (!$this->watching) {
            throw new RuntimeException('Could not register the pacing timer in the reactor');
        }
    }

    private function detachWatcher(): void
    {
        if ($this->watching) {
            Event::del($this->timer->fd());
            $this->watching = false;
        }
    }

    private function compact(): void
    {
        if ($this->queue->count() <= 2 * count($this->pending) + 64) {
            return;
        }
        $queue = new SplPriorityQueue();
        foreach ($this->pending as $token => [$deadline]) {
            $queue->insert($token, [~$deadline, -$token]);
        }
        $this->queue = $queue;
    }

    private function requireOpen(): void
    {
        if (!$this->open) {
            $message = 'The native pacing clock is closed';
            if ($this->failure !== null) {
                $message .= ': ' . $this->failure->getMessage();
            }
            throw new RuntimeException($message, 0, $this->failure);
        }
    }

    private function fail(Throwable $error): void
    {
        $this->failure ??= $error;
        $this->close();
    }
}
