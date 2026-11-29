<?php

use libspech\Rtp\MediaChannel;

require dirname(__DIR__, 2).'/plugins/Utils/sip/MediaChannel.php';

$next = new ReflectionMethod(MediaChannel::class, 'nextRelayDeadlineNs');
$deadline = 5_000_000_000;
foreach ([10_000_000, 20_000_000, 40_000_000] as $period) {
    $half = intdiv($period, 2);
    // Offset of send completion and expected delay until the next packet, both in ns.
    $cases = [
        [0, $period],
        [$half - 1, $period - $half + 1],
        [$half, $period - $half],
        [$half + 1, $period],
        [$period - 1, $period],
        [$period, $period],
        [$period + 1, $period],
        [3 * $period, $period],
    ];
    foreach ($cases as [$offset, $wait]) {
        $completed = $deadline + $offset;
        if ($next->invoke(null, $deadline, $completed, $period) !== $completed + $wait) {
            throw new RuntimeException("Unexpected relay deadline for period=$period offset=$offset");
        }
    }
}
echo "PASS relay deadline boundaries\n";
