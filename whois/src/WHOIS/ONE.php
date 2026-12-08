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

namespace Registrar\WHOIS;

use Registrar\OneDomainLookup;
use Swoole\Database\PDOProxy;
use Swoole\Server;

require_once dirname(__DIR__, 3) . '/shared/OneDomainLookup.php';

final class ONE implements WhoisInterface
{
    public function handleDomainQuery(string $domain, PDOProxy $pdo, Server $server, int $fd, $log, $c, $privacy): void
    {
        $domain = OneDomainLookup::normalize($domain);
        if ($domain === null) {
            $server->send($fd, "Invalid domain name\r\n");
            return;
        }

        $record = OneDomainLookup::find($pdo, $domain);
        if ($record === null) {
            $server->send($fd, "NOT FOUND\r\n");
        } else {
            $lines = [
                'Domain Name: ' . strtoupper($record['object_name']),
                'Registrar WHOIS Server: ' . $c['registrar_whois'],
                'Registrar URL: ' . $c['registrar_url'],
            ];
            if ($record['domain_expires_on'] !== null) {
                $lines[] = 'Registry Expiry Date: ' . $record['domain_expires_on'];
            }
            $lines[] = 'Registrar: ' . $c['registrar_name'];
            $lines[] = 'Registrar IANA ID: ' . $c['registrar_iana'];
            $lines[] = 'Registrar Abuse Contact Email: ' . $c['abuse_email'];
            $lines[] = 'Registrar Abuse Contact Phone: ' . $c['abuse_phone'];

            $server->send($fd, implode("\r\n", $lines) . "\r\n");
        }

        $remoteAddr = $server->getClientInfo($fd)['remote_ip'] ?? 'unknown';
        $log->notice('new request from ' . $remoteAddr . ' | ' . $domain . ' | ' . ($record === null ? 'NOT FOUND' : 'FOUND'));
    }
}
