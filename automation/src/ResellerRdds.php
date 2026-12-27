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
