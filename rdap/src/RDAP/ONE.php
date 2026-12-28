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

use Registrar\ResellerRdds;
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
        $row = $this->cached ?? ResellerRdds::one($pdo, $domain);
        if ($row === null) {
            return null;
        }
        $expiry = $row['domain_expires_on'] ?? null;
        $data = json_decode($row['public_rdds'] ?? '{}', true) ?: [];

        return [
            'id' => (int)($row['automation_id'] ?? 0),
            'name' => $row['object_name'],
            'reseller' => $row['reseller'] ?? null,
            'registrant_country' => $row['registrant_country'] ?? null,
            'registrant_state' => $row['registrant_state'] ?? null,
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
        return ['registrant' => [
            'registrant_country' => $domainDetails['registrant_country'],
            'registrant_state' => $domainDetails['registrant_state'],
        ]];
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
        $country = rdapCountryCode($contact['registrant_country'] ?? $this->cached['registrant_country'] ?? null);
        $state = rdapRegion($contact['registrant_state'] ?? $this->cached['registrant_state'] ?? null);
        $hasContactUri = !empty($config['contact_uri'])
            || ($this->cached !== null && !empty($config['registrar_url']));
        if ($role !== 'registrant' || ($country === null && $state === null && !$hasContactUri)) {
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
        if ($hasContactUri) {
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
