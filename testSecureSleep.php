<?php

ini_set('memory_limit', '1024M');
require __DIR__ . '/plugins/autoloader.php';

use libspech\Sip\trunkController;
use Swoole\Coroutine;
use function libspech\Sip\interruptibleSleep;

function sleepCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

Coroutine\run(function (): void {
    $aborted = true;
    sleepCheck(!interruptibleSleep(2.5, $aborted), 'Legacy reference-based abort changed');
    $phone = (new ReflectionClass(trunkController::class))->newInstanceWithoutConstructor();
    sleepCheck($phone->waitForEnd(1), 'Inactive call did not return immediately');
    $phone->callActive = true;
    sleepCheck(!$phone->waitForEnd(0), 'Zero timeout should not end an active call');
    sleepCheck(!$phone->waitForEnd(.005), 'Elapsed timeout reported a hangup');
    $phone->error = true;
    sleepCheck($phone->waitForEnd(1), 'Failed call did not return immediately');
    $phone->error = false;
    $waiters = new ReflectionProperty($phone, 'callEndWaiters');
    sleepCheck($waiters->getValue($phone) === [], 'Timed-out waiter was retained');
    foreach ([false, true] as $remote) {
        $phone->byeSent = false;
        $phone->receiveBye = false;
        $results = [];
        for ($i = 0; $i < 3; $i++) {
            Coroutine::create(function () use ($phone, &$results): void {
                $results[] = $phone->waitForEnd();
            });
        }
        sleepCheck(count($waiters->getValue($phone)) === 3, 'Concurrent waiters were not registered');
        if ($remote) {
            // Same notification as an incoming BYE, without a network dependency.
            $phone->receiveBye = true;
            (new ReflectionMethod($phone, 'notifyCallEndWaiters'))->invoke($phone);
        } else {
            $phone->bye();
        }
        sleepCheck($results === [true, true, true], 'Hangup did not wake every waiter immediately');
        sleepCheck($waiters->getValue($phone) === [], 'Completed waiter was retained');
        sleepCheck($phone->waitForEnd(1), 'Already ended call blocked again');
    }
    echo "PASS call wait: timeout, zero, local/remote hangup, multiple waiters and legacy abort\n";
});
