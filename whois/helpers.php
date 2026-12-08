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

require_once 'vendor/autoload.php';

use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\LineFormatter;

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

function parseQuery($data) {
    $data = trim($data);

    if (strpos($data, 'nameserver ') === 0) {
        return ['type' => 'nameserver', 'data' => substr($data, 11)];
    } elseif (strpos($data, 'registrar ') === 0) {
        return ['type' => 'registrar', 'data' => substr($data, 10)];
    } else {
        return ['type' => 'domain', 'data' => $data];
    }
}

function whoisContactUrl(array $c, string $domain): string
{
    $domain = strtolower($domain);
    $backend = strtolower((string)($c['backend'] ?? 'foss'));

    $query = http_build_query(
        ['domain' => $domain],
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    if (!empty($c['contact_uri'])) {
        $baseUrl = rtrim((string)$c['contact_uri'], '/');

        return match ($backend) {
            'whmcs' => $baseUrl . '/index.php?' . http_build_query([
                'm'      => 'namingo_registrar',
                'page'   => 'contact',
                'domain' => $domain,
            ], '', '&', PHP_QUERY_RFC3986),

            'loom', 'foss' => $baseUrl . '/contact?' . $query,

            default => $baseUrl . '?' . $query,
        };
    }

    $host = trim((string)($c['registrar_whois'] ?? ''));

    if ($host === '') {
        return '';
    }

    $baseUrl = 'https://' . rtrim($host, '/');

    return match ($backend) {
        'whmcs' => $baseUrl . '/index.php?' . http_build_query([
            'm'      => 'namingo_registrar',
            'page'   => 'contact',
            'domain' => $domain,
        ], '', '&', PHP_QUERY_RFC3986),

        'loom', 'foss' => $baseUrl . '/contact?' . $query,

        'custom' => $baseUrl . '/contact.php?' . $query,

        default => $baseUrl . '/contact?' . $query,
    };
}