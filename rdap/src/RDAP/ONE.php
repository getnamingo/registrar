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

namespace Registrar\RDAP;

use PDO;
use Swoole\Database\PDOProxy;

final class ONE implements RdapInterface
{
    public function __construct(private ?array $cached = null) {}

    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        // The full-name lookup checks the ownership inventory directly.
        return true;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        if ($this->cached !== null) {
            return self::details($this->cached);
        }
        $stmt = $pdo->prepare("SELECT o.object_name, o.domain_expires_on, f.automation_id, f.public_rdds,
                   DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS registrar_exdate
            FROM registries r STRAIGHT_JOIN object_ownership o
                ON o.registry_id = r.id AND o.object_type = 'domain' AND o.object_name = ?
            LEFT JOIN one_registration_feed f
                ON f.registry_id = o.registry_id AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.active = 1 AND o.domain_state = 'active'
            LIMIT 2");
        $stmt->execute([$domain]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) !== 1) {
            return null;
        }

        return self::details($rows[0]);
    }

    private static function details(array $row): array
    {
        $expiry = $row['domain_expires_on'] ?? null;
        $data = json_decode($row['public_rdds'] ?? '{}', true) ?: [];

        return [
            'id' => (int)($row['automation_id'] ?? 0),
            'name' => $row['object_name'],
            'handle' => $data['handle'] ?? $row['object_name'],
            'crdate' => $data['creationDate'] ?? null,
            'exdate' => $data['expirationDate'] ?? ($expiry !== null && $expiry !== '0000-00-00' ? $expiry . 'T00:00:00Z' : null),
            'registrar_exdate' => $row['registrar_exdate'],
            'update' => $data['updatedDate'] ?? null,
            'trdate' => $data['transferDate'] ?? null,
            'nameservers' => $data['nameservers'] ?? [],
        ];
    }

    public function getContacts(PDOProxy $pdo, string $domain, array $domainDetails): array
    {
        return [];
    }

    public function getDomainStatuses(PDOProxy $pdo, int $domainId): array
    {
        if ($this->cached !== null) {
            $statuses = json_decode($this->cached['public_rdds'], true)['status'];
        } else {
            $stmt = $pdo->prepare("SELECT JSON_EXTRACT(public_rdds, '$.status') FROM one_registration_feed WHERE automation_id = ?");
            $stmt->execute([$domainId]);
            $statuses = json_decode($stmt->fetchColumn() ?: '[]', true) ?: [];
        }

        return array_map(static fn (string $status) => match ($status) {
            'ok' => 'active',
            'linked' => 'associated',
            default => strtolower(preg_replace('/([a-z])([A-Z])/', '$1 $2', $status)),
        }, $statuses);
    }

    public function getNameservers(array $domain): array
    {
        return array_map(static fn (string $name) => ['name' => $name], $domain['nameservers']);
    }

    public function getDNSSEC(PDOProxy $pdo, int $domainId): array
    {
        if ($this->cached !== null) {
            $records = json_decode($this->cached['public_rdds'], true)['secureDNS']['dsData'] ?? [];
        } else {
            $stmt = $pdo->prepare("SELECT JSON_EXTRACT(public_rdds, '$.secureDNS.dsData') FROM one_registration_feed WHERE automation_id = ?");
            $stmt->execute([$domainId]);
            $records = json_decode($stmt->fetchColumn() ?: '[]', true) ?: [];
        }

        return array_map(static fn (array $record) => [
            'key_tag' => $record['keyTag'],
            'algorithm' => $record['algorithm'],
            'digest_type' => $record['digestType'],
            'digest' => $record['digest'],
        ], $records);
    }

    public function mapContactToVCard(array $contact, string $role, array $config, string $domain): array
    {
        $entity = ['objectClassName' => 'entity', 'roles' => [$role]];
        $country = $this->cached['registrant_country'] ?? null;
        $state = $this->cached['registrant_state'] ?? null;
        if ($role !== 'registrant' || ($country === null && $state === null && empty($config['contact_uri']))) {
            return $entity;
        }

        $properties = [
            ['version', new \stdClass(), 'text', '4.0'],
            ['fn', new \stdClass(), 'text', ''],
        ];
        if ($country !== null || $state !== null) {
            $properties[] = ['adr', $country === null ? new \stdClass() : ['cc' => $country], 'text',
                ['', '', '', '', $state ?? '', '', '']];
        }
        if (!empty($config['contact_uri'])) {
            $properties[] = rdapEmailOrContactUriProp('', ['minimum_data' => true] + $config, $domain);
        }
        $entity['vcardArray'] = ['vcard', $properties];
        return $entity;
    }

    public function getDomainHandle(array $domain): string
    {
        return $domain['handle'];
    }
}
