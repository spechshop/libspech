<?php

declare(strict_types=1);

use libspech\Network\MonotonicPacingClock;
use Swoole\Coroutine;
use Swoole\Event;
use Swoole\Timer;

require $argv[1] ?? dirname(__DIR__, 2) . '/plugins/Utils/network/MonotonicPacingClock.php';

function assertClock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function waitForCase(string $mode): array
{
    $cancelOnReadable = null;
    $signalBeforeCancel = null;
    $clock = new MonotonicPacingClock(static function () use (&$clock, &$cancelOnReadable, &$signalBeforeCancel): void {
        if ($cancelOnReadable === null) {
            return;
        }
        $cid = $cancelOnReadable;
        $cancelOnReadable = null;
        $pending = (new ReflectionProperty($clock, 'pending'))->getValue($clock);
        foreach ($pending as [, $queuedCid, $signal]) {
            if ($queuedCid === $cid) {
                $signalBeforeCancel = $signal->errCode;
                break;
            }
        }
        $clock->cancel($cid);
    });
    $start = hrtime(true);
    $now = $start + 30_000_000;
    $events = [];
    $task = static function (string $name, int $deadline) use ($clock, &$events): int {
        return go(static function () use ($name, $deadline, $clock, &$events): void {
            try {
                $ready = $clock->waitUntil($deadline);
                $events[] = ['name' => $name, 'ready' => $ready, 'no_early' => hrtime(true) >= $deadline];
            } catch (RuntimeException $error) {
                $events[] = [
                    'name' => $name, 'error' => $error->getMessage(),
                    'cause' => $error->getPrevious()?->getMessage(),
                ];
            }
        });
    };
    $task('A', $now);
    $task('B', $now);
    $cancelled = $task('C', $now + 10_000_000);
    if ($mode === 'missing_watch') {
        $task('future', $start + 430_000_000);
        assertClock(Event::del($clock->stats()['fd']), 'Could not inject absent reactor watch');
        Timer::after(10, static fn() => $clock->cancel($cancelled));
    }
    if ($mode === 'cancel_after_timeout') {
        $cancelOnReadable = $task('expired_then_cancelled', $start + 10_000_000);
        assertClock(Event::del($clock->stats()['fd']), 'Could not inject absent reactor watch');
    }
    if ($mode === 'driver_loses_deadline') {
        (new ReflectionProperty($clock, 'timer'))->getValue($clock)->disarm();
    }
    if ($mode === 'reactor_stall') {
        Timer::after(2, static fn() => usleep(425_000));
    }
    if ($mode === 'close') {
        Timer::after(10, static fn() => $clock->close());
    }
    Coroutine::sleep($mode === 'reactor_stall' ? .6 : .55);
    $stats = $clock->stats();
    $clock->close();
    return ['events' => $events, 'stats' => $stats, 'signal_before_cancel' => $signalBeforeCancel];
}

Swoole\Runtime::setHookFlags(0);
$failure = false;
Swoole\Coroutine\run(static function () use (&$failure): void {
    $cases = ['missing_watch', 'cancel_after_timeout', 'driver_loses_deadline', 'reactor_stall', 'close'];
    foreach ($cases as $case) {
        $result = null;
        try {
            $result = waitForCase($case);
            $events = $result['events'];
            $stats = $result['stats'];
            assertClock($stats['pending'] === 0 && $stats['watching'] === false, 'Clock left waiters or watcher behind');
            if ($case === 'missing_watch') {
                assertClock(array_column($events, 'name') === ['C', 'A', 'B', 'future'], 'Recovered dispatch order changed');
                assertClock(array_column($events, 'ready') === [false, true, true, true], 'Missing watcher failed to recover');
                assertClock(array_column(array_slice($events, 1), 'no_early') === [true, true, true], 'Recovered wait released before native deadline');
                assertClock($stats['open'] && $stats['watchdog_checks'] === 1, 'Native timer not reusable after exactly one probe');
            } elseif ($case === 'cancel_after_timeout') {
                assertClock($result['signal_before_cancel'] === SWOOLE_CHANNEL_TIMEOUT, 'Did not cancel a waiter with stale timeout status');
                assertClock(array_column($events, 'name') === ['expired_then_cancelled', 'A', 'B', 'C'], 'Cancellation during recovery changed dispatch order');
                assertClock(array_column($events, 'ready') === [false, true, true, true], 'Cancellation during recovery closed the clock or approved a cancelled wait');
                assertClock($stats['open'] && $stats['watchdog_checks'] === 1, 'Cancellation during recovery prevented continued use');
            } elseif ($case === 'driver_loses_deadline') {
                assertClock(count($events) === 3 && array_column($events, 'ready') === [], 'Disarmed timer granted an unproven deadline');
                assertClock(!$stats['open'] && $stats['fd'] === null && $stats['watchdog_checks'] === 1, 'Hard failure did not close descriptor after one check');
                assertClock($stats['failure'] === 'The native pacing timer watchdog expired', 'Hard failure lost root cause');
                foreach ($events as $event) {
                    assertClock(str_contains($event['error'], $stats['failure']) && $event['cause'] === $stats['failure'], 'Root cause did not reach error log text and previous exception');
                }
            } elseif ($case === 'reactor_stall') {
                assertClock(array_column($events, 'name') === ['A', 'B', 'C'], 'Reactor stall approval order changed');
                assertClock(array_column($events, 'ready') === [true, true, true], 'Reactor stall closed a working timer');
                assertClock(array_column($events, 'no_early') === [true, true, true], 'Reactor stall released early');
                assertClock($stats['open'], 'Clock closed after stall');
            } else {
                assertClock(count($events) === 3 && array_column($events, 'ready') === [], 'Closing clock resumed a send as ready');
                assertClock(!$stats['open'] && $stats['fd'] === null && $stats['failure'] === null, 'Explicit close became a backend failure');
            }
            echo json_encode(['case' => $case, 'passed' => true, 'proof' => $result], JSON_THROW_ON_ERROR), PHP_EOL;
        } catch (RuntimeException $error) {
            $failure = true;
            echo json_encode(['case' => $case, 'passed' => false, 'reason' => $error->getMessage(), 'proof' => $result ?? null], JSON_THROW_ON_ERROR), PHP_EOL;
        }
    }
});
exit($failure ? 1 : 0);
