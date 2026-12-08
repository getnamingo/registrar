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

use PDO;
use Swoole\Database\PDOProxy;
use Swoole\Server;

final class ONE implements WhoisInterface
{
    public function handleDomainQuery(string $domain, PDOProxy $pdo, Server $server, int $fd, $log, $c, $privacy): void
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === null) {
            $server->send($fd, "Invalid domain name\r\n");
            return;
        }

        $record = $this->findDomain($pdo, $domain);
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

    private function normalizeDomain(string $domain): ?string
    {
        $domain = trim($domain);
        if (preg_match('/[^\x00-\x7f]/', $domain)) {
            $domain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($domain === false) {
                return null;
            }
        }

        $domain = strtolower($domain);
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        return strlen($domain) <= 253 && preg_match("/^(?:$label\.)+$label$/D", $domain) === 1
            ? $domain
            : null;
    }

    private function findDomain(PDOProxy $pdo, string $domain): ?array
    {
        // Iterate registries so the full ownership primary key can be used for each lookup.
        $stmt = $pdo->prepare("SELECT o.object_name, o.domain_expires_on
            FROM registries r STRAIGHT_JOIN object_ownership o
                ON o.registry_id = r.id AND o.object_type = 'domain' AND o.object_name = ?
            WHERE o.active = 1 AND o.domain_state = 'active'
            LIMIT 2");
        $stmt->execute([$domain]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Multiple active ownership rows do not identify a single registration.
        if (count($rows) !== 1) {
            return null;
        }

        $row = $rows[0];
        if ($row['domain_expires_on'] === '0000-00-00') {
            $row['domain_expires_on'] = null;
        }

        return $row;
    }
}
