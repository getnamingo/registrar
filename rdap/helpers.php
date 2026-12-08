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

use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\LineFormatter;
use Registrar\RDAP\RdapInterface;
use Registrar\RDAP\RdapQueryProfile;

/**
 * Sets up and returns a Logger instance.
 * 
 * @param string $logFilePath Full path to the log file.
 * @param string $channelName Name of the log channel (optional).
 * @return Logger
 */
function setupLogger($logFilePath, $channelName = 'app') {
    // Create a log channel
    $log = new Logger($channelName);

    // Set up the console handler
    $consoleHandler = new StreamHandler('php://stdout', Logger::DEBUG);
    $consoleFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u", // Date format
        true, // Allow inline line breaks
        true  // Ignore empty context and extra
    );
    $consoleHandler->setFormatter($consoleFormatter);
    $log->pushHandler($consoleHandler);

    // Set up the file handler
    $fileHandler = new RotatingFileHandler($logFilePath, 0, Logger::DEBUG);
    $fileFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u" // Date format
    );
    $fileHandler->setFormatter($fileFormatter);
    $log->pushHandler($fileHandler);

    return $log;
}

function getRdapRedactionMap(): array
{
    return [
        [
            "name" => ["type" => "Registrant Name"],
            "postPath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='fn')][3]",
            "pathLang" => "jsonpath",
            "method" => "emptyValue",
        ],
        [
            "name" => ["type" => "Registrant Organization"],
            "prePath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='org')]",
            "pathLang" => "jsonpath",
            "method" => "removal",
        ],
        [
            "name" => ["type" => "Registrant Street"],
            "postPath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='adr')][3][:3]",
            "pathLang" => "jsonpath",
            "method" => "emptyValue",
        ],
        [
            "name" => ["type" => "Registrant City"],
            "postPath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='adr')][3][3]",
            "pathLang" => "jsonpath",
            "method" => "emptyValue",
        ],
        [
            "name" => ["type" => "Registrant Postal Code"],
            "postPath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='adr')][3][5]",
            "pathLang" => "jsonpath",
            "method" => "emptyValue",
        ],
        [
            "name" => ["type" => "Registrant Phone"],
            "prePath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[1].type=='voice')]",
            "pathLang" => "jsonpath",
            "method" => "removal",
        ],
        [
            "name" => ["type" => "Registrant Fax"],
            "prePath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[1].type=='fax')]",
            "pathLang" => "jsonpath",
            "method" => "removal",
        ],
        [
            "name" => ["type" => "Registrant Email"],
            "prePath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='email')]",
            "replacementPath" => "$.entities[?(@.roles[0]=='registrant')].vcardArray[1][?(@[0]=='contact-uri')]",
            "pathLang" => "jsonpath",
            "method" => "replacementValue",
        ],
        [
            "name" => ["type" => "Registry Registrant ID"],
            "prePath" => "$.entities[?(@.roles[0]=='registrant')].handle",
            "pathLang" => "jsonpath",
            "method" => "removal",
        ],
    ];
}

function rdapValue(?string $value, array $c): string
{
    if (!empty($c['minimum_data'])) {
        return '';
    }

    if (!empty($c['privacy'])) {
        return 'REDACTED FOR PRIVACY';
    }

    return (string)($value ?? '');
}

function rdapEmailOrContactUriProp(?string $email, array $c, string $domain): array
{
    if (!empty($c['minimum_data'])) {
        if (!empty($c['contact_uri'])) {
            $backend = strtolower((string)($c['backend'] ?? 'custom'));
            $contactUri = rtrim((string)$c['contact_uri'], '/');

            $contactUri .= match ($backend) {
                'whmcs' => '/index.php?' . http_build_query([
                    'm'      => 'namingo_registrar',
                    'page'   => 'contact',
                    'domain' => $domain,
                ], '', '&', PHP_QUERY_RFC3986),

                'loom', 'foss' => '/contact?' . http_build_query([
                    'domain' => $domain,
                ], '', '&', PHP_QUERY_RFC3986),

                default => '?' . http_build_query([
                    'domain' => $domain,
                ], '', '&', PHP_QUERY_RFC3986),
            };

            return ["contact-uri", new stdClass(), "uri", $contactUri];
        }

        $registrarUrl = rtrim((string)($c['registrar_url'] ?? ''), '/');
        $backend = strtolower((string)($c['backend'] ?? 'foss'));

        $contactPath = match ($backend) {
            'whmcs' => '/index.php?' . http_build_query([
                'm'      => 'namingo_registrar',
                'page'   => 'contact',
                'domain' => $domain,
            ], '', '&', PHP_QUERY_RFC3986),

            'loom', 'foss' => '/contact?' . http_build_query([
                'domain' => $domain,
            ], '', '&', PHP_QUERY_RFC3986),

            'custom' => '/contact.php?' . http_build_query([
                'domain' => $domain,
            ], '', '&', PHP_QUERY_RFC3986),

            default => '/contact?' . http_build_query([
                'domain' => $domain,
            ], '', '&', PHP_QUERY_RFC3986),
        };

        $contactUri = $registrarUrl !== '' ? $registrarUrl . $contactPath : '';
        return ["contact-uri", new stdClass(), "uri", $contactUri];
    }

    return ["email", new stdClass(), "text", rdapValue($email, $c)];
}

function rdapIfNotMinData(array $c, array $items): array
{
    return empty($c['minimum_data']) ? $items : [];
}

function normalizeRdapDomain(RdapInterface $adapter, string $domain): string
{
    if ($adapter instanceof RdapQueryProfile) {
        return $adapter->normalizeDomain($domain)
            ?? throw new InvalidArgumentException('Invalid domain name', 400);
    }

    $domain = strtolower(trim($domain));
    if ($domain === '') {
        throw new InvalidArgumentException('Please enter a domain name', 400);
    }
    if (strlen($domain) > 68) {
        throw new InvalidArgumentException('Domain name is too long', 400);
    }
    if (!mb_detect_encoding($domain, 'ASCII', true)) {
        $domain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($domain === false) {
            throw new InvalidArgumentException('Domain conversion to Punycode failed', 400);
        }
    }
    if (!preg_match('/^(?:(xn--[a-zA-Z0-9-]{1,63}|[a-zA-Z0-9-]{1,63})\.){1,3}(xn--[a-zA-Z0-9-]{2,63}|[a-zA-Z]{2,63})$/', $domain)) {
        throw new InvalidArgumentException('Domain name invalid format', 404);
    }

    return $domain;
}

function rdapConformance(
    RdapInterface $adapter,
    bool $domainResponse = false,
    bool $minimumData = false
): array {
    if ($adapter instanceof RdapQueryProfile) {
        return $adapter->getRdapConformance();
    }

    if ($domainResponse) {
        return [
            'rdap_level_0',
            'icann_rdap_response_profile_1',
            'icann_rdap_technical_implementation_guide_1',
            ...($minimumData ? ['redacted'] : []),
        ];
    }

    return [
        'rdap_level_0',
        'icann_rdap_response_profile_0',
        'icann_rdap_response_profile_1',
        'icann_rdap_technical_implementation_guide_0',
        'icann_rdap_technical_implementation_guide_1',
    ];
}

function rdapDomainEvents(array $domain): array
{
    if (isset($domain['events']) && is_array($domain['events'])) {
        return $domain['events'];
    }

    $events = [
        ['eventAction' => 'registration', 'eventDate' => $domain['crdate']],
        ['eventAction' => 'expiration', 'eventDate' => $domain['exdate']],
        ['eventAction' => 'registrar expiration', 'eventDate' => $domain['exdate']],
        ['eventAction' => 'last update of RDAP database', 'eventDate' => (new DateTime())->format('Y-m-d\TH:i:s.v\Z')],
    ];

    foreach (['update' => 'last changed', 'trdate' => 'transfer'] as $field => $action) {
        if (!empty($domain[$field])) {
            $events[] = [
                'eventAction' => $action,
                'eventDate' => (new DateTime($domain[$field]))->format('Y-m-d\TH:i:s.v\Z'),
            ];
        }
    }

    return $events;
}
