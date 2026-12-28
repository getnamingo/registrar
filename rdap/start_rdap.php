<?php

/*
 * Namingo Registrar
 *
 * Copyright (c) 2023-2026 Association NAMINGO
 * Copyright (c) 2025-2026 Namingo contributors
 *
 * Originally developed by Taras Kondratyuk,
 * with contributions from Terbora Ltd.
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

if (!extension_loaded('swoole')) {
    die('Swoole extension must be installed');
}

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/../automation/src/ResellerRdds.php';

use Registrar\ResellerRdds;
use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Namingo\Rately\Rately;
use Registrar\RDAP\PlatformFactory;

$c = require_once 'config.php';
require_once 'helpers.php';
$logFilePath = '/var/log/namingo/rdap.log';
$log = setupLogger($logFilePath, 'RDAP');

$backend = strtolower($c['backend'] ?? 'foss');
try {
    $adapter = PlatformFactory::create($backend);
} catch (\Throwable $e) {
    echo "RDAP backend error: " . $e->getMessage() . PHP_EOL;
    exit(1);
}

// Initialize the PDO connection pool
$pdoConfig = (new Swoole\Database\PDOConfig())
    ->withDriver($c['db_type'])
    ->withHost($c['db_host'])
    ->withPort($c['db_port'])
    ->withDbName($c['db_database'])
    ->withUsername($c['db_username'])
    ->withPassword($c['db_password'])
    ->withCharset('utf8mb4');

// Custom adapters may perform writes, which must not be replayed automatically.
if ($backend !== 'custom' && method_exists($pdoConfig, 'withRetryOnLostConnection')) {
    $pdoConfig->withRetryOnLostConnection(true);
}
$pool = new Swoole\Database\PDOPool($pdoConfig);

// Create a Swoole HTTP server
$http = new Server('127.0.0.1', 7500);
$http->set([
    'daemonize' => false,
    'log_file' => '/var/log/namingo/rdap_application.log',
    'log_level' => SWOOLE_LOG_INFO,
    'worker_num' => swoole_cpu_num() * 2,
    'pid_file' => '/var/run/rdap.pid',
    'max_request' => 1000,
    'dispatch_mode' => 1,
    'open_tcp_nodelay' => true,
    'max_conn' => 1024,
    'buffer_output_size' => 2 * 1024 * 1024,  // 2MB
    'heartbeat_check_interval' => 60,
    'heartbeat_idle_time' => 600,  // 10 minutes
    'package_max_length' => 2 * 1024 * 1024,  // 2MB
    'reload_async' => true,
    'http_compression' => false
]);

$rateLimiter = !empty($c['rately']) ? new Rately((int) ($c['rately_table_size'] ?? 65536)) : null;
$http->on('WorkerStart', static function ($server, int $workerId) use ($rateLimiter, $c, $log) {
    $interval = (int) ($c['rately_cleanup_interval'] ?? 60);
    if ($workerId !== 0 || $rateLimiter === null || $interval <= 0) {
        return;
    }
    Swoole\Timer::tick($interval * 1000, static function () use ($rateLimiter, $log) {
        try {
            $rateLimiter->cleanup();
        } catch (Throwable $e) {
            $log->error('Rately cleanup failed: ' . $e->getMessage());
        }
    });
});
$log->info('server started.');

// Handle incoming HTTP requests
$http->on('request', function ($request, $response) use ($c, $pool, $log, $adapter, $rateLimiter) {
    $remoteAddr = $request->server['remote_addr'];

    // Trust forwarded client IPs only from a local reverse proxy
    if (in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        $forwarded = explode(',', $request->header['x-forwarded-for'] ?? '');
        $clientIp = trim(end($forwarded));
        if (filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
            $remoteAddr = inet_ntop(inet_pton($clientIp));
        }
    }

    try {
        $rateLimited = $rateLimiter !== null && $rateLimiter->isRateLimited('rdap', $remoteAddr, $c['limit'], $c['period']);
    } catch (Throwable $e) {
        $log->error('Rately failed: ' . $e->getMessage());
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(503);
        $response->end(json_encode(['errorCode' => 503, 'title' => 'Service temporarily unavailable']));
        return;
    }

    if ($rateLimited) {
        $log->error('rate limit exceeded for ' . $remoteAddr);
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(429);
        $response->end(json_encode(['error' => 'Rate limit exceeded. Please try again later.']));
        return;
    }

    // Get a PDO connection from the pool
    try {
        $pdo = $pool->get();
        if (!$pdo) {
            throw new PDOException("Failed to retrieve a connection from Swoole PDOPool.");
        }
    } catch (PDOException $e) {
        $log->alert("Swoole PDO Pool failed: " . $e->getMessage());
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(500);
        $response->end(json_encode(['error' => 'Database failure. Please try again later.']));
        return;
    }

    try {
        // Extract the request path
        $requestPath = $request->server['request_uri'];

        // Handle domain query
        if (preg_match('#^/domain/([^/?]+)#', $requestPath, $matches)) {
            $domainName = $matches[1];
            handleDomainQuery($request, $response, $pdo, $domainName, $c, $log, $adapter);
        }
        // Handle help query
        elseif ($requestPath === '/help') {
            handleHelpQuery($request, $response, $pdo, $c);
        }
        else {
            $response->header('Content-Type', 'application/rdap+json');
            $response->status(404);
            $response->end(json_encode(['errorCode' => 404,'title' => 'Not Found','error' => 'Endpoint not found']));
        }
    } catch (PDOException $e) {
        // Handle database exceptions
        $log->error('Database error: ' . $e->getMessage());
        $response->status(500);
        $response->header('Content-Type', 'application/rdap+json');
        $response->end(json_encode(['errorCode' => 500, 'title' => 'Internal Server Error']));
        return;
    } catch (Throwable $e) {
        // Catch any other exceptions or errors
        $log->error('Error: ' . $e->getMessage());
        $response->status(500);
        $response->header('Content-Type', 'application/rdap+json');
        $response->end(json_encode(['errorCode' => 500, 'title' => 'Internal Server Error']));
        return;
    } finally {
        // Return the connection to the pool
        $pool->put($pdo);
    }

});

// Start the server
$http->start();

function handleDomainQuery($request, $response, $pdo, $domainName, $c, $log, $adapter) {
    // Extract and validate the domain name from the request
    $domain = urldecode($domainName);
    $domain = trim($domain);
    $domain = strtolower($domain);

    // Empty domain check
    if (!$domain) {
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(400); // Bad Request
        $response->end(json_encode(['error' => 'Please enter a domain name']));
        return;
    }
    
    $record = ResellerRdds::lookup($pdo, $c, $domain);
    if ($record !== null) {
        $adapter = new \Registrar\RDAP\ONE($record);
        $domain = $record['object_name'];
    }

    // Check domain length
    if ($record === null && strlen($domain) > 68) {
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(400); // Bad Request
        $response->end(json_encode(['error' => 'Domain name is too long']));
        return;
    }

    // Convert to Punycode if the domain is not in ASCII
    if (!mb_detect_encoding($domain, 'ASCII', true)) {
        $convertedDomain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($convertedDomain === false) {
            $response->header('Content-Type', 'application/rdap+json');
            $response->status(400); // Bad Request
            $response->end(json_encode(['error' => 'Domain conversion to Punycode failed']));
            return;
        } else {
            $domain = $convertedDomain;
        }
    }

    // Check for prohibited patterns in domain names
    if ($record === null && !preg_match('/^(?:(xn--[a-zA-Z0-9-]{1,63}|[a-zA-Z0-9-]{1,63})\.){1,3}(xn--[a-zA-Z0-9-]{2,63}|[a-zA-Z]{2,63})$/', $domain)) {
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(404); // Bad Request
        $response->end(json_encode(['error' => 'Domain name invalid format']));
        return;
    }

    // Extract TLD from the domain and prepend a dot
    $parts = explode('.', $domain);
    $partsCount = count($parts);

    if ($partsCount >= 2) {
        // FOSS stores the first label as SLD and the entire remaining suffix as TLD.
        $tldParts = $adapter instanceof \Registrar\RDAP\FOSS
            ? array_slice($parts, 1)
            : ($partsCount >= 3 ? array_slice($parts, -2) : array_slice($parts, -1));
        $tld = '.' . implode('.', $tldParts);
            
        // Get the domain name (SLD) right before the TLD
        $domainName = $parts[$partsCount - count($tldParts) - 1];
    } else {
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(404); // Bad Request
        $response->end(json_encode(['error' => 'Invalid domain']));
        return;
    }

    // Check if the TLD exists
    if (!$adapter->isValidTLD($pdo, $tld)) {
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(404); // Bad Request
        $response->end(json_encode(['error' => 'Invalid TLD. Please search only allowed TLDs']));
        return;
    }

    // Perform the RDAP lookup
    try {
        // Get domain details
        $domainDetails = $adapter->getDomainByName($pdo, $domain);

        // Check if the domain exists
        if (!$domainDetails) {
            // Domain not found, respond with a 404 error
            $response->header('Content-Type', 'application/rdap+json');
            $response->status(404);
            $response->end(json_encode([
                'rdapConformance' => [
                    'rdap_level_0',
                    'icann_rdap_response_profile_0',
                    'icann_rdap_response_profile_1',
                    'icann_rdap_technical_implementation_guide_0',
                    'icann_rdap_technical_implementation_guide_1',
                ],
                'errorCode' => 404,
                'title' => 'Not Found',
                'description' => ['The requested domain was not found in the RDAP database.'],
                "notices" => [
                    [
                        "title" => "Terms of Service",
                        "description" => [
                            "Access to RDAP information is provided to assist persons in determining the contents of a domain name registration record in the registrar database operated by {$c['registrar_name']}.",
                            "The data in this record is provided by {$c['registrar_name']} for informational purposes only, and {$c['registrar_name']} does not guarantee its accuracy.",
                            "This service is intended only for query-based access. You agree that you will use this data only for lawful purposes and that, under no circumstances will you use this data to: (a) allow,",
                            "enable, or otherwise support the transmission by e-mail, telephone, or facsimile of mass unsolicited, commercial advertising or solicitations to entities other than the data recipient's own existing customers; or",
                            "(b) enable high-volume, automated electronic processes that send queries or data to systems operated by {$c['registrar_name']}, except as reasonably necessary to register domain names or modify existing registrations.",
                            "All rights reserved. {$c['registrar_name']} reserves the right to modify these terms at any time. By submitting this query, you agree to abide by this policy."
                        ],
                        "links" => [
                            [
                                "href" => $c['registry_url'],
                                "value" => $c['rdap_url'] . "/domain/" . $domain,
                                "rel" => "terms-of-service",
                                "type" => "text/html"
                            ],
                        ]
                    ],
                    [
                    "description" => [
                        "For more information on domain status codes, please visit https://icann.org/epp"
                    ],
                    "links" => [
                        [
                            "href" => "https://icann.org/epp",
                            "value" => $c['rdap_url'] . "/domain/" . $domain,
                            "rel" => "glossary",
                            "type" => "text/html"
                        ]
                    ],
                        "title" => "Status Codes"
                    ],
                    [
                        "description" => [
                            "URL of the ICANN RDDS Inaccuracy Complaint Form: https://icann.org/wicf"
                        ],
                        "links" => [
                        [
                            "href" => "https://icann.org/wicf",
                            "value" => $c['rdap_url'] . "/domain/" . $domain,
                            "rel" => "help",
                            "type" => "text/html"
                        ]
                        ],
                        "title" => "RDDS Inaccuracy Complaint Form"
                    ],
                ]
            ], JSON_UNESCAPED_SLASHES));
            // Close the connection
            $pdo = null;
            return;
        }

        $contacts = [];
        $contacts = $adapter->getContacts($pdo, $domain, $domainDetails);

        $domainStatuses = $adapter->getDomainStatuses($pdo, $domainDetails['id']);
        $dnssecRecords = $adapter->getDNSSEC($pdo, $domainDetails['id']);

        $dsData = array_map(fn($r) => [
            'keyTag'     => $r['key_tag'],
            'algorithm'  => $r['algorithm'],
            'digest'     => $r['digest'],
            'digestType' => $r['digest_type']
        ], $dnssecRecords);

        $secureDNS = [
            'delegationSigned' => !empty($dsData),
        ];
        if (!empty($dsData)) {
            $secureDNS['dsData'] = $dsData;
        }

        // Define the basic events
        $events = [
            ['eventAction' => 'registration', 'eventDate' => $domainDetails['crdate']],
            ['eventAction' => 'expiration', 'eventDate' => $domainDetails['exdate']],
            ['eventAction' => 'registrar expiration', 'eventDate' => array_key_exists('registrar_exdate', $domainDetails) ? $domainDetails['registrar_exdate'] : $domainDetails['exdate']],
            ['eventAction' => 'last update of RDAP database', 'eventDate' => (new DateTime())->format('Y-m-d\TH:i:s.v\Z')],
        ];

        // Check if domain last update is set and not empty
        if (isset($domainDetails['update']) && !empty($domainDetails['update'])) {
            $events[] = ['eventAction' => 'last changed', 'eventDate' => (new DateTime($domainDetails['update']))->format('Y-m-d\TH:i:s.v\Z')];
        }

        // Check if domain transfer date is set and not empty
        if (isset($domainDetails['trdate']) && !empty($domainDetails['trdate'])) {
            $events[] = ['eventAction' => 'transfer', 'eventDate' => (new DateTime($domainDetails['trdate']))->format('Y-m-d\TH:i:s.v\Z')];
        }

        if ($adapter instanceof \Registrar\RDAP\FOSS) {
            $domainDetails['registrant_contact_id'] = $contacts['registrant']['id'] ?? null;
        }

        // Construct the RDAP response in JSON format
        $rdapResponse = [
            'rdapConformance' => [
                'rdap_level_0',
                'icann_rdap_response_profile_1',
                'icann_rdap_technical_implementation_guide_1',
                ...(!empty($c['minimum_data']) ? ['redacted'] : []),
            ],
            'objectClassName' => 'domain',
            'entities' => array_merge(
                [
                [
                    'objectClassName' => 'entity',
                    'entities' => [
                    [
                        'objectClassName' => 'entity',
                        'roles' => ["abuse"],
                        "vcardArray" => [
                            "vcard",
                            [
                                ['version', new stdClass(), 'text', '4.0'],
                                ["fn", new stdClass(), "text", $c['registrar_name']],
                                ["tel", ["type" => ["voice"]], "uri", "tel:" . $c['abuse_phone']],
                                ["email", new stdClass(), "text", $c['abuse_email']]
                            ]
                        ],
                    ],
                    ],
                    "handle" => (string)$c['registrar_iana'],
                    "publicIds" => [
                        [
                            "identifier" => (string)$c['registrar_iana'],
                            "type" => "IANA Registrar ID"
                        ]
                    ],
                    "roles" => ["registrar"],
                    "vcardArray" => [
                        "vcard",
                        [
                            ['version', new stdClass(), 'text', '4.0'],
                            ["fn", new stdClass(), "text", $c['registrar_name']]
                        ]
                    ],
                    "links" => [
                        [
                            "rel" => "about",
                            "href" => $c['registrar_url'],
                            "value" => $c['rdap_url'] . '/'
                        ]
                    ],
                    ],
                ],
                array_map(
                    fn($role) => $adapter->mapContactToVCard($contacts[$role] ?? [], $role, $c, $domain),
                    $record !== null || !empty($c['minimum_data'])
                        ? ['registrant']
                        : ['registrant', 'administrative', 'billing', 'technical']
                )
            ),
            'events' => $events,
            'handle' => $adapter->getDomainHandle($domainDetails),
            'ldhName' => $domain,
            'links' => [
                [
                    'href' => $c['rdap_url'] . '/domain/' . $domain,
                    'value' => $c['rdap_url'] . '/domain/' . $domain,
                    'rel' => 'self',
                    'type' => 'application/rdap+json',
                ]
            ],
            'nameservers' => array_map(function ($ns) use ($c) {
                return [
                    'objectClassName' => 'nameserver',
                    'ldhName' => $ns['name']
                ];
            }, $adapter->getNameservers($domainDetails)),
            'status' => $domainStatuses,
            "secureDNS" => $secureDNS,
            ...(!empty($c['minimum_data']) ? ['redacted' => getRdapRedactionMap()] : []),
            "notices" => [
                [
                    "title" => "Terms of Service",
                    "description" => [
                        "Access to RDAP information is provided to assist persons in determining the contents of a domain name registration record in the registrar database operated by {$c['registrar_name']}.",
                        "The data in this record is provided by {$c['registrar_name']} for informational purposes only, and {$c['registrar_name']} does not guarantee its accuracy.",
                        "This service is intended only for query-based access. You agree that you will use this data only for lawful purposes and that, under no circumstances will you use this data to: (a) allow,",
                        "enable, or otherwise support the transmission by e-mail, telephone, or facsimile of mass unsolicited, commercial advertising or solicitations to entities other than the data recipient's own existing customers; or",
                        "(b) enable high-volume, automated electronic processes that send queries or data to systems operated by {$c['registrar_name']}, except as reasonably necessary to register domain names or modify existing registrations.",
                        "All rights reserved. {$c['registrar_name']} reserves the right to modify these terms at any time. By submitting this query, you agree to abide by this policy."
                    ],
                    "links" => [
                        [
                            "href" => $c['registry_url'],
                            "value" => $c['rdap_url'] . "/domain/" . $domain,
                            "rel" => "terms-of-service",
                            "type" => "text/html"
                        ],
                    ]
                ],
                [
                "description" => [
                    "For more information on domain status codes, please visit https://icann.org/epp"
                ],
                "links" => [
                    [
                        "href" => "https://icann.org/epp",
                        "value" => $c['rdap_url'] . "/domain/" . $domain,
                        "rel" => "glossary",
                        "type" => "text/html"
                    ]
                ],
                    "title" => "Status Codes"
                ],
                [
                    "description" => [
                        "URL of the ICANN RDDS Inaccuracy Complaint Form: https://icann.org/wicf"
                    ],
                    "links" => [
                    [
                        "href" => "https://icann.org/wicf",
                        "value" => $c['rdap_url'] . "/domain/" . $domain,
                        "rel" => "help",
                        "type" => "text/html"
                    ]
                    ],
                    "title" => "RDDS Inaccuracy Complaint Form"
                ],
            ]
        ];

        if ($adapter instanceof \Registrar\RDAP\ONE) {
            $rdapResponse['events'] = array_values(array_filter($events, static fn ($event) => $event['eventDate'] !== null));
            if (isset($domainDetails['reseller'])) {
                $rdapResponse['entities'][] = [
                    'objectClassName' => 'entity',
                    'roles' => ['reseller'],
                    'vcardArray' => ['vcard', [
                        ['version', new stdClass(), 'text', '4.0'],
                        ['fn', new stdClass(), 'text', $domainDetails['reseller']],
                    ]],
                ];
            }
        }

        // Send the RDAP response
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(200);
        $response->end(json_encode($rdapResponse, JSON_UNESCAPED_SLASHES));
    } catch (PDOException $e) {
        $log->error('DB Connection failed: ' . $e->getMessage());
        $response->header('Content-Type', 'application/rdap+json');
        $response->status(503);
        $response->end(json_encode(['error' => 'Error connecting to the RDAP database']));
        return;
    } catch (Throwable $e) {
        $log->error('Error: ' . $e->getMessage());
        $response->status(500);
        $response->header('Content-Type', 'application/rdap+json');
        $response->end(json_encode(['errorCode' => 500, 'title' => 'Internal Server Error']));
        return;
    }
}

function handleHelpQuery($request, $response, $pdo, $c) {
    // Set the RDAP conformance levels
    $rdapConformance = [
        'rdap_level_0',
        'icann_rdap_response_profile_0',
        'icann_rdap_response_profile_1',
        'icann_rdap_technical_implementation_guide_0',
        'icann_rdap_technical_implementation_guide_1',
    ];

    // Set the descriptions and links for the help section
    $helpNotices = [
        "description" => [
            "domain/XXXX",
            "help/XXXX"
        ],
        'links' => [
            [
                'value' => $c['rdap_url'] . '/help',
                'rel' => 'self',
                'href' => $c['rdap_url'] . '/help',
                'type' => 'application/rdap+json',
            ],
            [
                'value' => 'https://namingo.org',
                'rel' => 'related',
                'href' => 'https://namingo.org',
                'type' => 'application/rdap+json',
            ]
        ],
        "title" => "RDAP Help"
    ];

    // Set the terms of service
    $termsOfService = [
        "title" => "Terms of Service",
        "description" => [
            "Access to RDAP information is provided to assist persons in determining the contents of a domain name registration record in the registrar database operated by {$c['registrar_name']}.",
            "The data in this record is provided by {$c['registrar_name']} for informational purposes only, and {$c['registrar_name']} does not guarantee its accuracy.",
            "This service is intended only for query-based access. You agree that you will use this data only for lawful purposes and that, under no circumstances will you use this data to: (a) allow,",
            "enable, or otherwise support the transmission by e-mail, telephone, or facsimile of mass unsolicited, commercial advertising or solicitations to entities other than the data recipient's own existing customers; or",
            "(b) enable high-volume, automated electronic processes that send queries or data to systems operated by {$c['registrar_name']}, except as reasonably necessary to register domain names or modify existing registrations.",
            "All rights reserved. {$c['registrar_name']} reserves the right to modify these terms at any time. By submitting this query, you agree to abide by this policy."
        ],
        "links" => [
        [
            "href" => $c['registry_url'],
            "value" => $c['rdap_url'] . "/help",
            "rel" => "terms-of-service",
            "type" => "text/html"
        ],
        ]
    ];

    // Construct the RDAP response for help query
    $rdapResponse = [
        "rdapConformance" => $rdapConformance,
        "notices" => [
            $helpNotices,
            $termsOfService
        ]
    ];

    // Send the RDAP response
    $response->header('Content-Type', 'application/rdap+json');
    $response->status(200);
    $response->end(json_encode($rdapResponse, JSON_UNESCAPED_SLASHES));
}