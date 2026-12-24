<?php

namespace libspech\Packet;

use libspech\Cache\cache;
use libspech\Network\network;
use libspech\Sip\sip;

class renderMessages
{
    /**
     * Resolve the UAC dialog target and route set from the INVITE 2xx.
     * Record-Route is reversed; loose and strict routing require different
     * Request-URIs, but both send to the first route when one exists.
     */
    public static function dialogRouting(array $headers): array
    {
        $contact = self::dialogHeaderValues($headers['Contact'] ?? $headers['m'] ?? []);
        if (count($contact) !== 1) {
            throw new \InvalidArgumentException('INVITE 2xx must contain one Contact URI');
        }

        $target = self::dialogUri($contact[0]);
        $routes = array_reverse(self::dialogHeaderValues($headers['Record-Route'] ?? []));
        $requestUri = $target;
        $nextHop = $target;

        if ($routes !== []) {
            $nextHop = self::dialogUri($routes[0]);
            $params = sip::extractURI($nextHop)['peer']['extra'] ?? '';
            if (!preg_match('/(?:^|;)lr(?:=([^;]*))?(?:;|$)/i', $params)) {
                $requestUri = $nextHop;
                array_shift($routes);
                $routes[] = '<' . $target . '>';
            }
        }

        $peer = sip::extractURI($nextHop)['peer'] ?? [];
        if (empty($peer['host'])) {
            throw new \InvalidArgumentException('Invalid SIP dialog next hop');
        }

        return [
            'requestUri' => $requestUri,
            'routes' => $routes,
            'host' => $peer['host'],
            'port' => (int)($peer['port'] ?? 5060),
        ];
    }

    /** Split repeated or comma-separated SIP headers without breaking name-addrs. */
    private static function dialogHeaderValues(array $headers): array
    {
        $values = [];
        foreach ($headers as $header) {
            $part = '';
            $quoted = false;
            $escaped = false;
            $angle = false;
            foreach (str_split($header) as $char) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($quoted && $char === '\\') {
                    $escaped = true;
                } elseif ($char === '"' && !$angle) {
                    $quoted = !$quoted;
                } elseif (!$quoted && $char === '<') {
                    $angle = true;
                } elseif (!$quoted && $char === '>') {
                    $angle = false;
                } elseif (!$quoted && !$angle && $char === ',') {
                    if (trim($part) !== '') {
                        $values[] = trim($part);
                    }
                    $part = '';
                    continue;
                }
                $part .= $char;
            }
            if (trim($part) !== '') {
                $values[] = trim($part);
            }
        }
        return $values;
    }

    private static function dialogUri(string $header): string
    {
        $uri = preg_match('/<\s*([^<>]+)\s*>/', $header, $matches)
            ? trim($matches[1])
            : trim($header);

        if (!preg_match('/^sip:[^\s<>]+$/i', $uri) || empty(sip::extractURI($uri)['peer']['host'])) {
            throw new \InvalidArgumentException('Invalid or unsupported SIP dialog URI');
        }
        return $uri;
    }

    public static function generateBye(array $headers200, ?string $localIp = null, ?int $localPort = null)
    {
        $localIp ??= network::getLocalIp();
        $routing = self::dialogRouting($headers200);
        $from = $headers200['From'][0] ?? $headers200['f'][0] ?? '';
        $to = $headers200['To'][0] ?? $headers200['t'][0] ?? '';
        $callId = $headers200['Call-ID'][0] ?? $headers200['i'][0] ?? '';
        $cseq = $headers200['CSeq'][0] ?? '';
        if ($from === '' || $to === '' || $callId === '' ||
            !preg_match('/^(\d+)\s+INVITE$/i', trim($cseq), $matches)) {
            throw new \InvalidArgumentException('Incomplete INVITE dialog headers for BYE');
        }

        $headers = [
            'Via' => ['SIP/2.0/UDP ' . sip::formatHostPort($localIp, $localPort) .
                ';branch=z9hG4bK' . bin2hex(random_bytes(12)) . ';rport'],
            'Max-Forwards' => ['70'],
            'From' => [$from],
            'To' => [$to],
            'Call-ID' => [$callId],
            'CSeq' => [((int)$matches[1] + 1) . ' BYE'],
            'Content-Length' => ['0'],
        ];
        if ($routing['routes'] !== []) {
            $headers['Route'] = $routing['routes'];
        }

        return [
            'method' => 'BYE',
            'methodForParser' => 'BYE ' . $routing['requestUri'] . ' SIP/2.0',
            'headers' => $headers,
        ];
    }

    public static function respondUserNotFound(array $headers, $optionalMessage = "Tente novamente"): string
    {
        return self::baseResponse($headers, "404", $optionalMessage);
    }

    public static function baseResponse(
        array $headers,
        string $statusCode,
        string $statusMessage,
        array $additionalHeaders = [],
        ?string $originatingIp = null
    ): string
    {
        // Processar cabeçalhos Via para manter rport/received se presentes
        $viaHeaders = $headers['Via'];
        if (is_array($viaHeaders) && !empty($viaHeaders[0])) {
            $via = $viaHeaders[0];
            // Manter os parâmetros rport e received se já estiverem presentes
            // Isso garante que as respostas sejam enviadas para o endereço correto em cenários NAT
            $viaHeaders[0] = $via;
        }

        $baseHeaders = [
            "Via" => $viaHeaders,
            "From" => $headers['From'],
            "To" => $headers['To'],
            "Call-ID" => $headers['Call-ID'] ?? ['' . md5(time())],
            "CSeq" => $headers['CSeq'] ?? ['1 ' . $statusCode],
            "Content-Length" => ["0"],


            "Server" => ["SPECHSHOP LIB"]
        ];

        $response = [
            "method" => $statusCode,
            "methodForParser" => "SIP/2.0 $statusCode $statusMessage",
            "headers" => array_merge($baseHeaders, $additionalHeaders)
        ];

        return sip::renderSolution($response, $originatingIp);
    }

    public static function respondForbidden(array $headers, string $message = "Forbidden"): string
    {
        return self::baseResponse($headers, "403", $message);
    }

    public static function respondOptions(array $headers, ?string $localIp = null, ?int $localPort = null): string
    {
        $localIp ??= network::getLocalIp();
        $contactUri = [
            'user' => 's',
            'peer' => [
                'host' => $localIp,
                'port' => $localPort,
            ]
        ];
        $headers['Contact'][0] = sip::renderURI($contactUri);

        $additionalHeaders = [
            "Contact" => [$headers['Contact'][0]],
            "Allow" => ["INVITE, ACK, BYE, CANCEL, OPTIONS, MESSAGE, INFO, REGISTER"],
            "Supported" => ["replaces, timer"]
        ];
        return self::baseResponse($headers, "200", "OK", $additionalHeaders, $localIp);
    }

    public static function respond100Trying(array $headers, $statusMessage = 'Trying...'): string
    {
        $additionalHeaders = [
            "Allow" => ["INVITE, ACK, BYE, CANCEL, OPTIONS, MESSAGE, INFO, REGISTER"],
            "Supported" => ["replaces, timer"]
        ];
        return self::baseResponse($headers, "100", $statusMessage, $additionalHeaders);
    }

    public static function respond202Accepted(array $headers): string
    {
        return self::baseResponse($headers, "202", "Accepted");
    }

    public static function respondAckModel(array $headers): string
    {
        return sip::renderSolution([
            "method" => "ACK",
            "methodForParser" => "ACK sip:" . sip::extractUri($headers['From'][0])['user'] . "@" . network::getLocalIp() . " SIP/2.0",
            "headers" => [
                "Via" => $headers['Via'],
                "From" => $headers['From'],
                "To" => $headers['To'],
                "Call-ID" => $headers['Call-ID'],
                "CSeq" => [(intval($headers['CSeq'][0]) ) . " ACK"],
                "Content-Length" => ["0"],
                "Server" => ["SPECHSHOP LIB"],
                "Allow" => ["INVITE, ACK, BYE, CANCEL, OPTIONS, MESSAGE, INFO, REGISTER"],
                "Supported" => ["replaces, timer"]
            ]
        ]);
    }


    public static function respond200OK(array $headers, string $body = "", ?string $originatingIp = null): string
    {
        $contentLength = strlen($body);
        $additionalHeaders = [
            "Content-Length" => [(string)$contentLength]
        ];

        if ($contentLength > 0) {
            $response = [
                "method" => "200",
                "methodForParser" => "SIP/2.0 200 OK",
                "headers" => array_merge($headers, $additionalHeaders),
                "body" => $body
            ];
            return sip::renderSolution($response, $originatingIp);
        }

        return self::baseResponse($headers, "200", "OK", [], $originatingIp);
    }

    public static function modelBye(mixed $byeNumber, mixed $callId, ?string $localIp, mixed $from, mixed $to, mixed $csq, string $authorization)
    {
        return [
            "method" => "BYE",
            "methodForParser" => "BYE sip:$byeNumber@$localIp SIP/2.0",
            "headers" => [
                "Via" => ["SIP/2.0/UDP " . network::getLocalIp() . ";branch=z9hG4bK-" . md5(random_bytes(4))],
                "From" => [$from],
                "To" => [$to],
                "Call-ID" => [$callId],
                "CSeq" => [((int)$csq) + 1 . " BYE"],
                "Max-Forwards" => ["70"],

                "User-Agent" => [cache::global()['interface']['server']['serverName']],
                "Allow" => ["INVITE, ACK, BYE, CANCEL, OPTIONS, MESSAGE, INFO, REGISTER"],
                "Server" => ["SPECHSHOP"],
                "Authorization" => [$authorization],
                "Content-Length" => ["0"],
            ],
        ];
    }

    public static function respond486Busy(mixed $backupHeaders, $message = "Busy Here"): string
    {
        return self::baseResponse($backupHeaders, "486", $message);
    }

    public static function respond487RequestTerminated(mixed $backupHeaders)
    {
        return self::baseResponse($backupHeaders, "487", "Request Terminated");
    }

    public static function e503Un(mixed $headers, $message = "Tente novamente"): string
    {
        return self::baseResponse($headers, "503", $message);
    }
    public static function eCode(mixed $headers, $message = "Tente novamente", mixed $code="500"): string
    {
        return self::baseResponse($headers, "$code", $message);
    }

    public static function e491RequestPending(mixed $headers, $message = "Request Pending"): string
    {
        return self::baseResponse($headers, "491", $message);
    }

    public static function modelMessage(array $headers, $message = "")
    {
        $uriFromBackup = sip::extractUri($headers['From'][0]);
        $uriToBackup = sip::extractUri($headers['To'][0]);
        $info = ['address' => $uriFromBackup['peer']['host'], 'port' => $uriFromBackup['peer']['port']];

        $model = [
            "method" => "MESSAGE",
            "methodForParser" => "MESSAGE sip:$uriFromBackup[user]@{$info['address']}:{$info['port']} SIP/2.0",
            "headers" => [
                "Via" => ["SIP/2.0/UDP " . $info['address'] . ":" . $info['port'] . ";branch=z9hG4bK" . uniqid()],
                "Max-Forwards" => ["70"],
                "To" => [
                    sip::renderURI([
                        "user" => $uriFromBackup["user"],
                        "peer" => [
                            "host" => $info["address"],
                            "port" => $info["port"],
                        ],
                        "additional" => ["tag" => uniqid(time())]
                    ]),
                ],
                "From" => [
                    sip::renderURI([
                        "user" => $uriToBackup['user'],
                        "peer" => [
                            "host" => network::getLocalIp(),
                            "port" => cache::get('interface')['server']['port'],
                        ],
                        "additional" => [
                            "tag" => uniqid(time()),
                        ],
                    ]),
                ],
                "Call-ID" => $headers['Call-ID'],
                "CSeq" => intval($headers['CSeq'][0]) . " MESSAGE",
                "User-Agent" => [cache::global()['interface']['server']['serverName'] ?? "SPECHSHOP LIB"],
                "Content-Type" => ["text/plain; charset=UTF-8"]
            ],
            "body" => $message,
        ];
        return $model;
    }

    public static function generateModelOptions(array $headers, $respondPort, ?string $localIp = null): array
    {
        $localIp ??= network::getLocalIp();
        if (!array_key_exists('Contact', $headers)) $headers['Contact'] = [sip::renderURI([
            'user' => 's',
            'peer' => [
                'host' => $localIp,
                'port' => $respondPort
            ]
        ])];

        $uriContact = sip::extractUri($headers['Contact'][0]);
        $uriContact['peer']['host'] = $localIp;
        $uriContact['peer']['port'] = $respondPort;
        $Ce = str_replace(['<', '>'], '', $headers['Contact'][0]);

        return [
            "method" => "OPTIONS",
            "methodForParser" => "OPTIONS " . $Ce . " SIP/2.0",
            "headers" => [
                "Via" => ["SIP/2.0/UDP " . sip::formatHostPort($localIp, $respondPort) . ";branch=z9hG4bK-" . md5(random_bytes(4)) . ";rport"],
                "From" => [sip::renderURI([
                        'user' => 'spechshop',
                        'peer' => [
                            'host' => $localIp,
                            'port' => $respondPort
                        ],
                        'additional' => ['tag' => uniqid()]
                    ])],
                "To" => [sip::renderURI([
                    'user' => sip::extractURI($headers['From'][0])['user'],
                    'peer' => [
                        'host' => $uriContact['peer']['host'],
                        'port' => $uriContact['peer']['port']
                    ]
                ])],
                "Max-Forwards" => ["70"],
                "Call-ID" => [$headers['Call-ID'][0] . '@' . sip::formatHost($localIp)],
                "CSeq" => ["102 OPTIONS"],
                "Server" => ["SPECHSHOP LIB"],
                 "Allow" => ["INVITE, ACK, CANCEL, OPTIONS, BYE, REFER, NOTIFY, MESSAGE"],
                "Content-Length" => ["0"],
                "Contact" => [
                    sip::renderURI([
                        'user' => 'spechshop',
                        'peer' => [
                            'host' => $localIp,
                            'port' => $respondPort
                        ]
                    ])
                ],
            ]
        ];

    }
}
