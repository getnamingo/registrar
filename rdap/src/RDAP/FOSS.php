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

class FOSS implements RdapInterface
{
    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM tld WHERE tld = :tld");
        $stmt->bindParam(':tld', $tld);
        $stmt->execute();
        return $stmt->fetchColumn() > 0;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        $parts = explode('.', $domain, 2);

        if (count($parts) < 2) {
            throw new \InvalidArgumentException("Invalid domain name: $domain");
        }

        $sld = $parts[0];
        $tld = '.' . $parts[1];

        $stmt = $pdo->prepare("SELECT *,
                DATE_FORMAT(registered_at, '%Y-%m-%dT%H:%i:%sZ') AS crdate,
                DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%sZ') AS `update`,
                DATE_FORMAT(expires_at, '%Y-%m-%dT%H:%i:%sZ') AS exdate
            FROM service_domain WHERE sld = :sld AND tld = :tld");
        $stmt->bindParam(':sld', $sld);
        $stmt->bindParam(':tld', $tld);
        $stmt->execute();
        $domainDetails = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$domainDetails) {
            return null;
        }

        $stmt = $pdo->prepare("SELECT * FROM domain_meta WHERE domain_id = :domain_id");
        $stmt->bindParam(':domain_id', $domainDetails['id']);
        $stmt->execute();
        $domainDetails['meta'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!empty($domainDetails['meta']['registry_updated_at'])) {
            $domainDetails['update'] = str_replace(' ', 'T', $domainDetails['meta']['registry_updated_at']) . 'Z';
        }
        return $domainDetails;
    }

    public function getContacts(PDOProxy $pdo, string $domain, array $domainDetails): array
    {
        $meta = $domainDetails['meta'] ?? [];
        $contactData = [];
        foreach ($domainDetails as $key => $value) {
            if (str_starts_with($key, 'contact_')) {
                $contactData[$key] = $value;
            }
        }

        $map = [
            'registrant' => 'registrant_contact_id',
            'administrative' => 'admin_contact_id',
            'technical' => 'tech_contact_id',
            'billing' => 'billing_contact_id',
        ];

        $contacts = [];
        foreach ($map as $role => $idKey) {
            $contacts[$role] = array_merge(
                ['id' => $meta[$idKey] ?? null],
                $contactData
            );
        }

        return $contacts;
    }

    public function getDomainStatuses(PDOProxy $pdo, int $domainId): array
    {
        $stmt = $pdo->prepare("SELECT status FROM domain_status WHERE domain_id = :domain_id");
        $stmt->bindParam(':domain_id', $domainId);
        $stmt->execute();
        $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);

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

        return $statuses
            ? array_map(fn($status) => $map[$status] ?? $status, $statuses)
            : ['active'];
    }

    public function getNameservers(array $domain): array
    {
        $nameservers = [];
        foreach (['ns1', 'ns2', 'ns3', 'ns4'] as $i => $key) {
            if (!empty($domain[$key])) {
                $nameservers[] = ['name' => $domain[$key], 'host_id' => $i + 1];
            }
        }
        return $nameservers;
    }

    public function getDNSSEC(PDOProxy $pdo, int $domainId): array
    {
        $stmt = $pdo->prepare("SELECT key_tag, algorithm, digest_type, digest FROM domain_dnssec WHERE domain_id = :domain_id");
        $stmt->bindParam(':domain_id', $domainId);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function mapContactToVCard(array $contact, string $role, array $config, string $domain): array
    {
        return [
            'objectClassName' => 'entity',
            ...rdapIfNotMinData($config, ['handle' => $contact['id'] ?? '']),
            'roles' => [$role],
            'vcardArray' => [
                "vcard",
                [
                    ['version', new \stdClass(), 'text', '4.0'],
                    ["fn", new \stdClass(), 'text', rdapValue(($contact['contact_first_name'] ?? '') . ' ' . ($contact['contact_last_name'] ?? ''), $config)],
                    ...rdapIfNotMinData($config, [
                        ["org", new \stdClass(), 'text', rdapValue($contact['contact_company'] ?? '', $config)],
                    ]),
                    ["adr", rdapAddressParameters($contact['contact_country'] ?? null), 'text', [
                        "",
                        rdapValue($contact['contact_address1'] ?? '', $config), // Extended address
                        rdapValue($contact['contact_address2'] ?? '', $config), // Street address
                        rdapValue($contact['contact_city'] ?? '', $config),     // Locality
                        rdapRegion($contact['contact_state'] ?? null) ?? '',    // Region
                        rdapValue($contact['contact_postcode'] ?? '', $config), // Postal code
                        ""
                    ]],
                    ...rdapIfNotMinData($config, [
                        ["tel", ["type" => "voice"], 'text', rdapValue(($contact['contact_phone_cc'] ?? '') . '.' . ($contact['contact_phone'] ?? ''), $config)],
                        ["tel", ["type" => "fax"], 'text', rdapValue($contact['fax'] ?? '', $config)],
                    ]),
                    rdapEmailOrContactUriProp($contact['contact_email'] ?? '', $config, $domain),
                ]
            ],
        ];
    }

    public function getDomainHandle(array $domain): string
    {
        return (string) $domain['id'];
    }
}