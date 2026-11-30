<?php

declare(strict_types=1);

namespace libspech\Network {
    // The fixture advances logical time and invokes the readiness dispatcher
    // explicitly. It never waits for a real deadline or opens a network socket.
    function hrtime(bool $asNumber = false): int
    {
        return $GLOBALS['pacingClockFixtureNow'];
    }
}

namespace {
    use libspech\Network\MonotonicPacingClock;

    $clockFile = $argv[1] ?? dirname(__DIR__, 2) . '/plugins/Utils/network/MonotonicPacingClock.php';
    require $clockFile;

    function fixtureDeadline(): int
    {
        return $GLOBALS['pacingClockFixtureNow'] + 1_000_000;
    }

    function advanceFixtureClock(int $now): void
    {
        $GLOBALS['pacingClockFixtureNow'] = $now;
    }

    function dispatchAt(MonotonicPacingClock $clock, int $now): void
    {
        advanceFixtureClock($now);
        $reconcile = new ReflectionMethod($clock, 'reconcile');
        // Allow the same fixture to reveal the failures of the previous versions.
        if ($reconcile->getNumberOfParameters() === 0) {
            $reconcile->invoke($clock);
        } else {
            $reconcile->invoke($clock, true);
        }
    }

    function waitAs(
        MonotonicPacingClock $clock,
        int $deadline,
        string $name,
        array &$trace,
        ?Closure $afterRelease = null,
    ): int {
        return go(static function () use ($clock, $deadline, $name, &$trace, $afterRelease): void {
            try {
                $released = $clock->waitUntil($deadline);
            } catch (RuntimeException $error) {
                $trace[] = $name . ':' . ($error->getPrevious()?->getMessage() ?? $error->getMessage());
                return;
            }
            if (!$released) {
                $trace[] = $name . ':cancelled';
                return;
            }
            $trace[] = $name;
            $afterRelease?->__invoke();
        });
    }

    function drained(MonotonicPacingClock $clock): array
    {
        $stats = $clock->stats();
        return [$stats['pending'], $stats['watching']];
    }

    $GLOBALS['pacingClockFixtureNow'] = hrtime(true) + 60_000_000_000;
    $actual = [];
    \Swoole\Coroutine\run(static function () use (&$actual): void {
        $clock = new MonotonicPacingClock();
        $due = fixtureDeadline();
        $trace = [];
        waitAs($clock, $due, 'A', $trace, static function () use ($clock, $due, &$trace): void {
            advanceFixtureClock($due + 2);
            $future = waitAs($clock, $due + 10, 'future', $trace);
            $clock->cancel($future);
        });
        waitAs($clock, $due + 1, 'B', $trace);
        waitAs($clock, $due + 1, 'C', $trace);
        waitAs($clock, $due + 2, 'D', $trace);
        dispatchAt($clock, $due + 1);
        $actual['reentrant-peer-that-just-became-due'] = [$trace, drained($clock)];
        $clock->close();

        $clock = new MonotonicPacingClock();
        $due = fixtureDeadline();
        $trace = [];
        waitAs($clock, $due, 'A', $trace, static function () use ($clock, $due, &$trace): void {
            waitAs($clock, $due - 2, 'D', $trace);
            waitAs($clock, $due + 1, 'E', $trace);
        });
        waitAs($clock, $due + 1, 'B', $trace);
        waitAs($clock, $due + 1, 'C', $trace);
        dispatchAt($clock, $due + 2);
        $actual['reentrant-earlier-deadline-and-ties'] = [$trace, drained($clock)];
        $clock->close();

        foreach (['earlier' => -2, 'between' => 1, 'tied' => 2, 'later' => 3] as $label => $offset) {
            $clock = new MonotonicPacingClock();
            $due = fixtureDeadline();
            $trace = [];
            waitAs($clock, $due, 'B', $trace);
            waitAs($clock, $due + 2, 'C', $trace);
            advanceFixtureClock($due + 3);
            // The timer may be readable, but the reactor has not dispatched it.
            // The new request is made from another coroutine in that window.
            waitAs($clock, $due + $offset, 'A', $trace);
            $beforeDispatch = $trace;
            dispatchAt($clock, $due + 3);
            $actual['always-due-' . $label] = [$beforeDispatch, $trace, drained($clock)];
            $clock->close();
        }

        $clock = new MonotonicPacingClock();
        $due = fixtureDeadline();
        $trace = [];
        waitAs($clock, $due, 'B', $trace);
        advanceFixtureClock($due);
        waitAs($clock, PHP_INT_MIN + 1, 'second', $trace);
        waitAs($clock, PHP_INT_MIN, 'first', $trace);
        dispatchAt($clock, $due);
        $actual['past-integer-deadline-order'] = [$trace, drained($clock)];
        $clock->close();

        $clock = new MonotonicPacingClock();
        $due = fixtureDeadline();
        $trace = [];
        $cancelledCid = null;
        waitAs($clock, $due, 'A', $trace, static function () use ($clock, &$cancelledCid): void {
            $clock->cancel($cancelledCid);
        });
        $cancelledCid = waitAs($clock, $due + 1, 'B', $trace);
        waitAs($clock, $due + 1, 'C', $trace);
        dispatchAt($clock, $due + 1);
        $actual['cancel-already-due-peer'] = [$trace, drained($clock)];
        $clock->close();

        foreach ([false, true] as $fail) {
            $clock = new MonotonicPacingClock();
            $due = fixtureDeadline();
            $trace = [];
            waitAs($clock, $due, 'A', $trace, static function () use ($clock, $fail): void {
                if ($fail) {
                    (new ReflectionMethod($clock, 'fail'))->invoke($clock, new RuntimeException('fixture-clock-failure'));
                } else {
                    $clock->close();
                }
            });
            waitAs($clock, $due + 1, 'B', $trace);
            waitAs($clock, $due + 10, 'future', $trace);
            dispatchAt($clock, $due + 1);
            $stats = $clock->stats();
            // Closure order is immaterial. Every outstanding waiter must fail closed.
            sort($trace);
            $actual[$fail ? 'failure-drains-waiters' : 'close-drains-waiters'] = [
                $trace, drained($clock), $stats['fd'], $stats['failure'],
            ];
        }

        $clock = new MonotonicPacingClock();
        $due = fixtureDeadline();
        $trace = [];
        waitAs($clock, $GLOBALS['pacingClockFixtureNow'], 'expired', $trace);
        $initialArms = $clock->stats()['arms'];
        waitAs($clock, $due, 'future', $trace);
        dispatchAt($clock, $due);
        $actual['singleton'] = [$trace, $initialArms, $clock->stats()['arms'], drained($clock)];
        $clock->close();

        $clock = new MonotonicPacingClock();
        $trace = [];
        (new ReflectionProperty($clock, 'timer'))->getValue($clock)->close();
        waitAs($clock, fixtureDeadline(), 'fault', $trace);
        $stats = $clock->stats();
        $actual['native-arm-failure'] = [count($trace), $stats['open'], drained($clock), $stats['failure'] !== null];
    });

    $idle = [0, false];
    $closed = 'The native pacing clock is closed';
    $expected = [
        'reentrant-peer-that-just-became-due' => [['A', 'future:cancelled', 'B', 'C', 'D'], $idle],
        'reentrant-earlier-deadline-and-ties' => [['A', 'D', 'B', 'C', 'E'], $idle],
        'always-due-earlier' => [[], ['A', 'B', 'C'], $idle],
        'always-due-between' => [[], ['B', 'A', 'C'], $idle],
        'always-due-tied' => [[], ['B', 'C', 'A'], $idle],
        'always-due-later' => [[], ['B', 'C', 'A'], $idle],
        'past-integer-deadline-order' => [['first', 'second', 'B'], $idle],
        'cancel-already-due-peer' => [['A', 'B:cancelled', 'C'], $idle],
        'close-drains-waiters' => [['A', 'B:' . $closed, 'future:' . $closed], $idle, null, null],
        'failure-drains-waiters' => [['A', 'B:fixture-clock-failure', 'future:fixture-clock-failure'], $idle, null, 'fixture-clock-failure'],
        'singleton' => [['expired', 'future'], 0, 1, $idle],
        'native-arm-failure' => [1, false, $idle, true],
    ];
    $failed = 0;
    foreach ($expected as $name => $wanted) {
        $observed = $actual[$name];
        $passing = $observed === $wanted;
        $failed += (int)!$passing;
        echo json_encode([
            'case' => $name,
            'pass' => $passing,
            'observed' => $observed,
            'expected' => $wanted,
        ], JSON_THROW_ON_ERROR), PHP_EOL;
    }
    echo 'Pacing clock EDF: ', count($expected) - $failed, '/', count($expected), PHP_EOL;
    exit($failed === 0 ? 0 : 1);
}
