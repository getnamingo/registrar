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

declare(strict_types=1);

namespace Registrar;

use PDO;
use RuntimeException;

final class RddsSync
{
    /** Replace one complete snapshot without creating customer or billing service records. */
    public static function replace(PDO $pdo, string $backend, int $iana, string $body): int
    {
        [$rows] = ResellerApi::decode($body, $iana);
        [$resellers, $mappings, $localId] = ResellerRdds::tables($backend);
        $seen = [];
        foreach ($rows as $row) {
            $domain = $row->domain ?? '';
            if (($row->iana ?? null) !== $iana || !is_string($domain) || strtolower($domain) !== $domain
                || !str_contains($domain, '.') || str_ends_with($domain, '.')
                || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || isset($seen[$domain])) {
                throw new RuntimeException('Invalid or duplicate RDDS domain.');
            }
            $seen[$domain] = true;
            self::validate($row);
            // Keep the wire format's public_rdds allowlist separate from the local cache.
            foreach (['registrantCountry', 'registrantState'] as $field) {
                if (isset($row->$field)) {
                    $row->public_rdds->$field = $row->$field;
                }
            }
        }
        unset($seen);

        $pdo->beginTransaction();
        try {
            // Remember exactly which billing mappings this integration created.
            $old = $pdo->query('SELECT domain, reseller_id, mapping_id FROM namingo_reseller_rdds FOR UPDATE')
                ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            $pdo->exec('DELETE FROM namingo_reseller_rdds');
            $direct = $pdo->prepare(ResellerRdds::directQuery($backend));
            $find = $pdo->prepare("SELECT id, name FROM $resellers WHERE identifier = ?");
            $create = $pdo->prepare("INSERT INTO $resellers (identifier, name) VALUES (?, ?)");
            $lookup = $pdo->prepare("SELECT id, reseller_id, $localId AS local_id FROM $mappings WHERE domain = ? FOR UPDATE");
            $link = $pdo->prepare("INSERT INTO $mappings (domain, reseller_id) VALUES (?, ?)");
            $unlink = $pdo->prepare("DELETE FROM $mappings WHERE id = ? AND reseller_id = ? AND domain = ? AND $localId IS NULL");
            $insert = $pdo->prepare('INSERT INTO namingo_reseller_rdds
                (domain, iana_id, reseller_id, mapping_id, registrar_expires_at, public_rdds) VALUES (?, ?, ?, ?, ?, ?)');
            $companies = [];
            $count = 0;
            foreach ($rows as $row) {
                $domain = $row->domain;
                $direct->execute(ResellerRdds::directParams($backend, $domain));
                if ($direct->fetchColumn()) {
                    continue;
                }
                $name = $row->reseller;
                $resellerId = $mappingId = null;
                if ($name !== null) {
                    // The API identifies approved public names, not private account IDs.
                    if (!isset($companies[$name])) {
                        $identifier = ResellerRdds::identifier($name);
                        $find->execute([$identifier]);
                        $existing = $find->fetch(PDO::FETCH_ASSOC);
                        if (!$existing) {
                            $create->execute([$identifier, $name]);
                        } elseif ($existing['name'] !== $name) {
                            throw new RuntimeException('Conflicting RDDS reseller identifier.');
                        }
                        $companies[$name] = $existing ? $existing['id'] : $pdo->lastInsertId();
                    }
                    $resellerId = $companies[$name];
                }
                $previous = $old[$domain] ?? null;
                if (isset($previous['mapping_id']) && (string)$previous['reseller_id'] !== (string)$resellerId) {
                    $unlink->execute([$previous['mapping_id'], $previous['reseller_id'], $domain]);
                }
                unset($old[$domain]);
                if ($resellerId !== null) {
                    $lookup->execute([$domain]);
                    $mapping = $lookup->fetch(PDO::FETCH_ASSOC);
                    if (!$mapping) {
                        $link->execute([$domain, $resellerId]);
                        $mappingId = $pdo->lastInsertId();
                    } elseif ((string)$mapping['id'] === (string)($previous['mapping_id'] ?? '')
                        && (string)$mapping['reseller_id'] === (string)$resellerId && $mapping['local_id'] === null) {
                        $mappingId = $mapping['id'];
                    }
                }
                $insert->execute([$domain, $iana, $resellerId, $mappingId, $row->registrarExpirationDate,
                    json_encode($row->public_rdds, JSON_THROW_ON_ERROR)]);
                ++$count;
            }
            foreach ($old as $domain => $previous) {
                if ($previous['mapping_id'] !== null) {
                    $unlink->execute([$previous['mapping_id'], $previous['reseller_id'], $domain]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $count;
    }

    private static function validate(object $row): void
    {
        $data = $row->public_rdds ?? null;
        $name = $row->reseller ?? null;
        if (!property_exists($row, 'reseller') || !property_exists($row, 'registrarExpirationDate')
            || ($name !== null && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $name)))
            || !is_object($data) || !is_array($data->nameservers ?? null) || !is_array($data->status ?? null)
            || array_diff(array_keys((array)$data), ['handle', 'creationDate', 'expirationDate', 'updatedDate',
                'transferDate', 'nameservers', 'status', 'secureDNS'])) {
            throw new RuntimeException('Invalid public RDDS record.');
        }
        $country = $row->registrantCountry ?? null;
        $state = $row->registrantState ?? null;
        if (($country !== null && (!is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country)))
            || ($state !== null && (!is_string($state) || trim($state) === '' || mb_strlen($state) > 128
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $state)))) {
            throw new RuntimeException('Invalid RDDS registrant location.');
        }
        foreach ([$row->registrarExpirationDate, $data->creationDate ?? null, $data->expirationDate ?? null,
            $data->updatedDate ?? null, $data->transferDate ?? null] as $date) {
            if ($date !== null && (!is_string($date) || $date !== gmdate('Y-m-d\TH:i:s\Z', strtotime($date) ?: 0))) {
                throw new RuntimeException('Invalid RDDS date.');
            }
        }
        foreach ([$data->handle ?? '', ...$data->status, ...$data->nameservers] as $field) {
            if (!is_string($field) || preg_match('/[\x00-\x1f\x7f]/', $field)) {
                throw new RuntimeException('Invalid RDDS field.');
            }
        }
        if (isset($data->secureDNS)) {
            if (!is_bool($data->secureDNS->delegationSigned ?? null) || !is_array($data->secureDNS->dsData ?? null)
                || count((array)$data->secureDNS) !== 2) {
                throw new RuntimeException('Invalid RDDS DNSSEC data.');
            }
            foreach ($data->secureDNS->dsData as $ds) {
                if (!is_int($ds->keyTag ?? null) || !is_int($ds->algorithm ?? null) || !is_int($ds->digestType ?? null)
                    || !is_string($ds->digest ?? null) || !ctype_xdigit($ds->digest) || count((array)$ds) !== 4) {
                    throw new RuntimeException('Invalid RDDS DS record.');
                }
            }
        }
    }
}
