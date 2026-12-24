<?php

declare(strict_types=1);

require __DIR__ . '/../_bootstrap.php';
extra_bootstrap();

use libspech\Packet\renderMessages;
use libspech\Sip\sip;
use libspech\Sip\trunkController;

function byeCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class ByeCaptureSocket extends SocketMutable
{
    public array $sent = [];
    public bool $fail = false;

    public function __construct() {}
    public function __destruct() {}

    public function sendto(string $addr, int $port, string $data): int|false
    {
        if ($this->fail) {
            return false;
        }
        $this->sent[] = [$addr, $port, $data];
        return strlen($data);
    }
}

$headers = [
    'Via' => ['SIP/2.0/UDP 192.0.2.10:5070;branch=z9hG4bK-old;received=192.0.2.10;rport=5070'],
    'From' => ['"Caller" <sip:caller@192.0.2.10>;tag=local'],
    'To' => ['<sip:destination@192.0.2.20;user=phone>;tag=remote'],
    'Call-ID' => ['dialog-test'],
    'CSeq' => ['42 INVITE'],
    'Contact' => ['<sip:callee@192.0.2.30:5090;transport=udp>'],
    'Content-Type' => ['application/sdp'],
    'Content-Length' => ['123'],
    'Proxy-Authorization' => ['old challenge'],
    'Server' => ['remote gateway'],
];

$direct = renderMessages::generateBye($headers, '192.0.2.10', 5070);
byeCheck($direct['methodForParser'] === 'BYE sip:callee@192.0.2.30:5090;transport=udp SIP/2.0', 'BYE must target remote Contact');
byeCheck($direct['headers']['CSeq'] === ['43 BYE'], 'CSeq must increment');
byeCheck($direct['headers']['From'] === $headers['From'] && $direct['headers']['To'] === $headers['To'], 'Dialog identity changed');
byeCheck($direct['headers']['Call-ID'] === $headers['Call-ID'], 'Call-ID changed');
byeCheck(!str_contains($direct['headers']['Via'][0], 'received=') && !str_contains($direct['headers']['Via'][0], 'z9hG4bK-old'), 'Old Via branch leaked');
byeCheck(!isset($direct['headers']['Contact']) && !isset($direct['headers']['Content-Type']), 'Response headers leaked');
byeCheck(!isset($direct['headers']['Proxy-Authorization']) && !isset($direct['headers']['Server']), 'Response headers leaked');
$wire = sip::renderSolution($direct, '192.0.2.10');
byeCheck(str_contains($wire, 'From: ' . $headers['From'][0] . "\r\n"), 'Renderer changed From');
byeCheck(str_contains($wire, 'To: ' . $headers['To'][0] . "\r\n"), 'Renderer changed To');
byeCheck(str_ends_with($wire, "Content-Length: 0\r\n\r\n"), 'BYE must have no body');

$headers['Record-Route'] = [
    '"Proxy, A" <sip:192.0.2.40:5061;lr>, <sip:192.0.2.41;lr>',
    '<sip:192.0.2.42:5080;lr>',
];
$loose = renderMessages::dialogRouting($headers);
byeCheck($loose['requestUri'] === 'sip:callee@192.0.2.30:5090;transport=udp', 'Loose route changed remote target');
byeCheck($loose['host'] === '192.0.2.42' && $loose['port'] === 5080, 'Wrong next hop');
byeCheck($loose['routes'] === ['<sip:192.0.2.42:5080;lr>', '<sip:192.0.2.41;lr>', '"Proxy, A" <sip:192.0.2.40:5061;lr>'], 'Wrong reversed route set');

$strictHeaders = $headers;
$strictHeaders['Record-Route'][1] = '<sip:192.0.2.42:5080>';
$strict = renderMessages::dialogRouting($strictHeaders);
byeCheck($strict['requestUri'] === 'sip:192.0.2.42:5080', 'Strict route must be Request-URI');
byeCheck($strict['routes'] === ['<sip:192.0.2.41;lr>', '"Proxy, A" <sip:192.0.2.40:5061;lr>', '<sip:callee@192.0.2.30:5090;transport=udp>'], 'Strict route set incorrect');

$ipv6Headers = $headers;
unset($ipv6Headers['Record-Route']);
$ipv6Headers['Contact'] = ['<sip:callee@[2001:db8::20]:5090>'];
$ipv6 = renderMessages::generateBye($ipv6Headers, '2001:db8::10', 5070);
byeCheck($ipv6['methodForParser'] === 'BYE sip:callee@[2001:db8::20]:5090 SIP/2.0', 'IPv6 target incorrect');
byeCheck(str_contains($ipv6['headers']['Via'][0], '[2001:db8::10]:5070;branch='), 'IPv6 Via incorrectly formatted');

$trunk = (new ReflectionClass(trunkController::class))->newInstanceWithoutConstructor();
$socket = new ByeCaptureSocket();
$trunk->socket = $socket;
$trunk->sipLocalIp = '192.0.2.10';
$trunk->socketPortListen = 5070;
$trunk->host = '192.0.2.20';
$trunk->port = 5060;
$trunk->callId = 'dialog-test';
$trunk->headers200 = ['headers' => $headers];
$trunk->callActive = true;

$socket->fail = true;
try {
    $trunk->bye();
    throw new LogicException('Failed send must be reported');
} catch (RuntimeException $e) {
    byeCheck(!$trunk->byeSent && $trunk->callActive, 'Failed send must not mark BYE as sent');
}

$socket->fail = false;
$trunk->bye();
$trunk->bye();
byeCheck(count($socket->sent) === 1, 'Duplicate bye() launched another transaction');
byeCheck($socket->sent[0][0] === '192.0.2.42' && $socket->sent[0][1] === 5080, 'BYE sent to wrong socket destination');
byeCheck($trunk->byeSent && !$trunk->receiveBye && !$trunk->callActive, 'Local BYE state must wait for remote response');

$pending = new ReflectionProperty($trunk, 'pendingBye');
$service = new ReflectionMethod($trunk, 'servicePendingBye');
$finish = new ReflectionMethod($trunk, 'finishPendingBye');

$transaction = $pending->getValue($trunk);
$transaction['nextRetry'] = microtime(true) - 1;
$pending->setValue($trunk, $transaction);
byeCheck($service->invoke($trunk) && count($socket->sent) === 2 && $socket->sent[0] === $socket->sent[1], 'Retransmission must use identical transaction and destination');

$response = ['method' => '200', 'headers' => [
    'Call-ID' => ['dialog-test'],
    'CSeq' => ['42 INVITE'],
    'Via' => ['SIP/2.0/UDP 192.0.2.10:5070;branch=' . $transaction['branch']],
]];
byeCheck(!$finish->invoke($trunk, $response, []) && !$trunk->receiveBye, 'INVITE response must not finish BYE');
$response['headers']['CSeq'] = ['43 BYE'];
$response['headers']['Call-ID'] = ['wrong-dialog'];
byeCheck(!$finish->invoke($trunk, $response, []), 'Other Call-ID must not finish BYE');
$response['headers']['Call-ID'] = ['dialog-test'];
byeCheck($finish->invoke($trunk, $response, []) && $trunk->receiveBye && !$trunk->callActive, 'Matching BYE final response must finish call');
byeCheck($pending->getValue($trunk) === null, 'Transaction must not retransmit after response');

echo "SIP BYE dialog and transaction regression: OK\n";
