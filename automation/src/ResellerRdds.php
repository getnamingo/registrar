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

/** Shared by the scheduler and both long-running lookup services. */
final class ResellerRdds
{
    private const SETTINGS = __DIR__ . '/../config.php';

    public static function enabled(array $config): bool
    {
        return ($config['rdds']['reseller']['enabled'] ?? false) === true
            && in_array(strtolower($config['escrow']['backend'] ?? ''), ['foss', 'fossbilling', 'whmcs'], true);
    }

    // Keep automation settings local to this scope. The lookup services only need the switch.
    private static function serving(string $backend, string $path): bool
    {
        if (!in_array($backend, ['foss', 'fossbilling', 'whmcs'], true) || !is_readable($path)) {
            return false;
        }
        try {
            $config = [];
            require $path;
            return self::enabled($config) && self::tables($config['escrow']['backend']) === self::tables($backend);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function identifier(string $name): string
    {
        return 'namingo-rdds:' . hash('sha256', $name);
    }

    public static function tables(string $backend): array
    {
        return match (strtolower($backend)) {
            'foss', 'fossbilling' => ['domain_reseller', 'domain_reseller_domain', 'service_domain_id'],
            'whmcs' => ['namingo_resellers', 'namingo_reseller_domains', 'whmcs_domain_id'],
        };
    }

    public static function directQuery(string $backend): string
    {
        return strtolower($backend) === 'whmcs'
            ? 'SELECT 1 FROM namingo_domain WHERE name = ?'
            : 'SELECT 1 FROM service_domain WHERE sld = ? AND tld = ?';
    }

    public static function directParams(string $backend, string $domain): array
    {
        [$sld, $suffix] = explode('.', $domain, 2);
        return strtolower($backend) === 'whmcs' ? [$domain] : [$sld, '.' . $suffix];
    }

    public static function lookup(PDO|\Swoole\Database\PDOProxy $pdo, array $config, string $domain, string $path = self::SETTINGS): ?array
    {
        $backend = strtolower($config['backend'] ?? 'foss');
        if (!self::serving($backend, $path) || strlen($domain) > 1024) {
            return null;
        }
        $domain = strtolower(trim($domain));
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if (preg_match('/[^\x00-\x7f]/', $domain)) {
            $domain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: '';
        }
        if (!str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        try {
            return self::find($pdo, $backend, (int)($config['registrar_iana'] ?? 0), $domain);
        } catch (\PDOException $e) {
            // An uninstalled optional schema must not take direct registrations offline.
            if (($e->errorInfo[1] ?? null) !== 1146) {
                throw $e;
            }
            return null;
        }
    }

    /** Native ONE reads current ownership directly, independently of the optional import. */
    public static function one(PDO|\Swoole\Database\PDOProxy $pdo, string $domain): ?array
    {
        try {
            return self::oneRecord($pdo, $domain, 'f.registrant_state, f.registrant_country,');
        } catch (\PDOException $e) {
            // Older read-only accounts lack the two location column grants.
            if (($e->errorInfo[1] ?? null) !== 1143) {
                throw $e;
            }
            return self::oneRecord($pdo, $domain, '');
        }
    }

    private static function oneRecord(object $pdo, string $domain, string $location): ?array
    {
        $stmt = $pdo->prepare("SELECT o.object_name, o.domain_expires_on, o.reseller_id, f.automation_id, f.public_rdds,
                   {$location} DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS registrar_exdate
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

        $record = $rows[0];
        $country = strtoupper(trim($record['registrant_country'] ?? ''));
        $state = trim($record['registrant_state'] ?? '');
        $record['registrant_country'] = preg_match('/^[A-Z]{2}$/D', $country) ? $country : null;
        $record['registrant_state'] = $state !== '' && !preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $state) ? $state : null;
        $record['reseller'] = self::approvedName($pdo, $record['reseller_id']);
        unset($record['reseller_id']);
        return $record;
    }

    private static function approvedName(object $pdo, string $id): ?string
    {
        static $approved;
        if ($approved === null) {
            $names = json_decode(getenv('RDDS_API_RESELLER_NAMES') ?: '{}', false, 4);
            $approved = is_object($names) ? array_change_key_case((array)$names) : [];
        }
        $name = $approved[strtolower($id)] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $name)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $id)) {
            return null;
        }

        // Match the exact approved spelling, even with a case-insensitive billing collation.
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM resellers WHERE id = ? AND role = 1
                AND billing_type = 'company' AND BINARY company = ?");
            $stmt->execute([$id, $name]);
            return $stmt->fetchColumn() ? $name : null;
        } catch (\PDOException $e) {
            if (!in_array($e->errorInfo[1] ?? null, [1142, 1143], true)) {
                throw $e;
            }
            return null;
        }
    }

    private static function find(object $pdo, string $backend, int $iana, string $domain): ?array
    {
        [$resellers, $mappings, $localId] = self::tables($backend);
        // A new local registration takes precedence even between syncs.
        $direct = self::directQuery($backend);
        $stmt = $pdo->prepare("SELECT c.domain AS object_name, c.public_rdds,
                c.registrar_expires_at AS registrar_exdate, r.name AS reseller, r.identifier
            FROM namingo_reseller_rdds c
            LEFT JOIN $mappings m ON m.id = c.mapping_id AND m.reseller_id = c.reseller_id AND m.domain = c.domain
                AND m.$localId IS NULL
            LEFT JOIN $resellers r ON r.id = m.reseller_id AND r.status = 'active'
            WHERE c.domain = ? AND c.iana_id = ? AND c.synced_at >= CURRENT_TIMESTAMP - INTERVAL 1 HOUR
              AND NOT EXISTS ($direct)");
        $stmt->execute([$domain, $iana, ...self::directParams($backend, $domain)]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$record) {
            return null;
        }
        if ($record['reseller'] !== null && $record['identifier'] !== self::identifier($record['reseller'])) {
            $record['reseller'] = null;
        }
        $data = json_decode($record['public_rdds'], true);
        $record['registrant_country'] = $data['registrantCountry'] ?? null;
        $record['registrant_state'] = $data['registrantState'] ?? null;
        return $record;
    }
}
