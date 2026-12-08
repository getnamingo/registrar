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

namespace Registrar;

use PDO;
use Swoole\Database\PDOProxy;

final class OneDomainLookup
{
    public static function normalize(string $domain): ?string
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

    public static function find(PDOProxy $pdo, string $domain): ?array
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
