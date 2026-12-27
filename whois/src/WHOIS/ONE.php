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
    public function __construct(private ?array $cached = null) {}

    public function handleDomainQuery(string $domain, PDOProxy $pdo, Server $server, int $fd, $log, $c, $privacy): void
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === null) {
            $server->send($fd, "Invalid domain name\r\n");
            return;
        }

        try {
            $record = $this->cached ?? $this->findDomain($pdo, $domain);
        } catch (\PDOException $e) {
            // Older ONE accounts only have access to the original public feed columns.
            if (($e->errorInfo[1] ?? null) !== 1143) {
                throw $e;
            }
            $record = $this->findDomain($pdo, $domain, false);
        }
        if ($record === null) {
            $server->send($fd, "NOT FOUND\r\n");
        } else {
            $data = json_decode($record['public_rdds'] ?? '{}', true) ?: [];
            if ($privacy && !empty($data['handle'])) {
                $data['handle'] = 'REDACTED';
            }
            $lines = [
                'Domain Name: ' . strtoupper($record['object_name']),
                'Registrar WHOIS Server: ' . $c['registrar_whois'],
                'Registrar URL: ' . $c['registrar_url'],
            ];
            foreach (['handle' => 'Registry Domain ID', 'creationDate' => 'Creation Date',
                'updatedDate' => 'Updated Date', 'transferDate' => 'Transfer Date'] as $key => $label) {
                if (!empty($data[$key])) {
                    $lines[] = $label . ': ' . str_replace(["\r", "\n"], '', $data[$key]);
                }
            }
            $expiry = $data['expirationDate'] ?? $record['domain_expires_on'] ?? null;
            if ($expiry !== null && $expiry !== '0000-00-00') {
                $lines[] = 'Registry Expiry Date: ' . $expiry;
            }
            if ($record['registrar_exdate'] !== null) {
                $lines[] = 'Registrar Registration Expiration Date: ' . $record['registrar_exdate'];
            }
            $lines[] = 'Registrar: ' . $c['registrar_name'];
            $lines[] = 'Registrar IANA ID: ' . $c['registrar_iana'];
            $lines[] = 'Registrar Abuse Contact Email: ' . $c['abuse_email'];
            $lines[] = 'Registrar Abuse Contact Phone: ' . $c['abuse_phone'];
            if (isset($record['reseller'])) {
                $lines[] = 'Reseller: ' . str_replace(["\r", "\n"], '', $record['reseller']);
            }
            foreach ($data['status'] ?? [] as $status) {
                if (preg_match('/^[a-zA-Z]+$/D', $status)) {
                    $lines[] = 'Domain Status: ' . $status . ' https://icann.org/epp#' . $status;
                }
            }
            foreach ($data['nameservers'] ?? [] as $serverName) {
                $lines[] = 'Name Server: ' . strtoupper($serverName);
            }
            if (!empty($data['secureDNS']['dsData'])) {
                $lines[] = 'DNSSEC: signedDelegation';
            }
            if (!empty($record['registrant_state'])) {
                $lines[] = 'Registrant State/Province: ' . str_replace(["\r", "\n"], '', $record['registrant_state']);
            }
            if (!empty($record['registrant_country'])) {
                $lines[] = 'Registrant Country: ' . strtoupper(str_replace(["\r", "\n"], '', $record['registrant_country']));
            }
            if (!empty($c['contact_uri'])) {
                $lines[] = 'Registrant Email: ' . whoisContactUrl($c, $domain);
            }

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

    private function findDomain(PDOProxy $pdo, string $domain, bool $includeLocation = true): ?array
    {
        $location = $includeLocation ? 'f.registrant_state, f.registrant_country,' : '';
        // Iterate registries so the full ownership primary key can be used for each lookup.
        $stmt = $pdo->prepare("SELECT o.object_name, o.domain_expires_on, f.public_rdds, {$location}
                   DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS registrar_exdate
            FROM registries r STRAIGHT_JOIN object_ownership o
                ON o.registry_id = r.id AND o.object_type = 'domain' AND o.object_name = ?
            LEFT JOIN one_registration_feed f
                ON f.registry_id = o.registry_id AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.active = 1 AND o.domain_state = 'active'
            LIMIT 2");
        $stmt->execute([$domain]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Multiple active ownership rows do not identify a single registration.
        if (count($rows) !== 1) {
            return null;
        }

        return $rows[0];
    }
}
