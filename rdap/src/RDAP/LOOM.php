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

use Swoole\Database\PDOProxy;
use \PDO;

class LOOM implements RdapInterface
{
    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM providers WHERE tld = :tld");
        $stmt->bindParam(':tld', $tld);
        $stmt->execute();
        return $stmt->fetchColumn() > 0;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        $query = "SELECT *,
            DATE_FORMAT(registered_at, '%Y-%m-%dT%H:%i:%sZ') AS crdate,
            DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%sZ') AS `update`,
            DATE_FORMAT(expires_at, '%Y-%m-%dT%H:%i:%sZ') AS exdate
            FROM services WHERE service_name = :domain AND service_type = 'domain'";
        $stmt = $pdo->prepare($query);
        $stmt->bindParam(':domain', $domain, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getContacts(PDOProxy $pdo, string $domain, array $domainDetails): array
    {
        $config = json_decode($domainDetails['config'] ?? '{}', true);
        $contactsFromJson = $config['contacts'] ?? [];

        $map = [
            'registrant' => 'registrant',
            'admin' => 'administrative',
            'tech' => 'technical',
            'billing' => 'billing',
        ];

        $contacts = [];
        foreach ($map as $jsonKey => $rdapKey) {
            $contacts[$rdapKey] = $contactsFromJson[$jsonKey] ?? [];
            $contacts[$rdapKey]['id'] = $contacts[$rdapKey]['registry_id'] ?? null;
        }

        return $contacts;
    }

    public function getDomainStatuses(PDOProxy $pdo, int $domainId): array
    {
        $stmt = $pdo->prepare("SELECT config FROM services WHERE id = :domain_id AND service_type = 'domain'");
        $stmt->bindParam(':domain_id', $domainId);
        $stmt->execute();

        $configJson = $stmt->fetchColumn();
        $config = json_decode($configJson ?: '{}', true);

        $statuses = $config['status'] ?? [];

        $map = [
            'addPeriod'                 => 'add period',
            'autoRenewPeriod'           => 'auto renew period',
            'clientDeleteProhibited'    => 'client delete prohibited',
            'clientHold'                => 'client hold',
            'clientRenewProhibited'     => 'client renew prohibited',
            'clientTransferProhibited'  => 'client transfer prohibited',
            'clientUpdateProhibited'    => 'client update prohibited',
            'inactive'                  => 'inactive',
            'linked'                    => 'associated',
            'ok'                        => 'active',
            'pendingCreate'             => 'pending create',
            'pendingDelete'             => 'pending delete',
            'pendingRenew'              => 'pending renew',
            'pendingRestore'            => 'pending restore',
            'pendingTransfer'           => 'pending transfer',
            'pendingUpdate'             => 'pending update',
            'redemptionPeriod'          => 'redemption period',
            'renewPeriod'               => 'renew period',
            'serverDeleteProhibited'    => 'server delete prohibited',
            'serverRenewProhibited'     => 'server renew prohibited',
            'serverTransferProhibited'  => 'server transfer prohibited',
            'serverUpdateProhibited'    => 'server update prohibited',
            'serverHold'                => 'server hold',
            'transferPeriod'            => 'transfer period',
        ];

        return !empty($statuses)
            ? array_map(fn($status) => $map[$status] ?? $status, $statuses)
            : ['active'];
    }

    public function getNameservers(array $domain): array
    {
        $config = json_decode($domain['config'] ?? '{}', true);
        $rawNameservers = $config['nameservers'] ?? [];

        $nameservers = [];
        foreach ($rawNameservers as $i => $ns) {
            if (!empty($ns)) {
                $nameservers[] = [
                    'name' => $ns,
                    'host_id' => $i + 1
                ];
            }
        }

        return $nameservers;
    }

    public function getDNSSEC(PDOProxy $pdo, int $domainId): array
    {
        $stmt = $pdo->prepare("SELECT config FROM services WHERE id = :domain_id AND service_type = 'domain'");
        $stmt->bindParam(':domain_id', $domainId);
        $stmt->execute();

        $configJson = $stmt->fetchColumn();
        $config = json_decode($configJson ?: '{}', true);

        return $config['dnssec']['ds_records'] ?? [];
    }

    public function mapContactToVCard(array $contact, string $role, array $config, string $domain): array
    {
        return [
            'objectClassName' => 'entity',
            ...rdapIfNotMinData($config, ['handle' => $contact['registry_id'] ?? '']),
            'roles' => [$role],
            'vcardArray' => [
                "vcard",
                [
                    ['version', new \stdClass(), 'text', '4.0'],
                    ["fn", new \stdClass(), 'text', rdapValue($contact['name'] ?? '', $config)],
                    ...rdapIfNotMinData($config, [
                        ["org", new \stdClass(), 'text', rdapValue($contact['org'] ?? '', $config)],
                    ]),
                    ["adr", rdapAddressParameters($contact['cc'] ?? null), 'text', [
                        "",
                        rdapValue($contact['street1'] ?? '', $config),
                        rdapValue($contact['street2'] ?? '', $config),
                        rdapValue($contact['city'] ?? '', $config),
                        rdapRegion($contact['sp'] ?? null) ?? '',
                        rdapValue($contact['pc'] ?? '', $config),
                        ""
                    ]],
                    ...rdapIfNotMinData($config, [
                        ["tel", ["type" => "voice"], 'text', rdapValue($contact['phone'] ?? '', $config)],
                        ["tel", ["type" => "fax"], 'text', rdapValue($contact['fax'] ?? '', $config)],
                    ]),
                    rdapEmailOrContactUriProp($contact['email'] ?? '', $config, $domain),
                ]
            ],
        ];
    }

    public function getDomainHandle(array $domain): string
    {
        $config = json_decode($domain['config'] ?? '{}', true);
        return (string) ($config['registry_domain_id'] ?? '');
    }
}