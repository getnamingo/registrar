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
    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        // The full-name lookup checks the ownership inventory directly.
        return true;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        $stmt = $pdo->prepare("SELECT o.object_name, o.domain_expires_on
            FROM registries r STRAIGHT_JOIN object_ownership o
                ON o.registry_id = r.id AND o.object_type = 'domain' AND o.object_name = ?
            WHERE o.active = 1 AND o.domain_state = 'active'
            LIMIT 2");
        $stmt->execute([$domain]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) !== 1) {
            return null;
        }

        $expiry = $rows[0]['domain_expires_on'];

        return [
            'id' => 0, // The interface takes a numeric ID for its optional metadata lookups.
            'name' => $rows[0]['object_name'],
            'crdate' => null,
            'exdate' => $expiry !== null && $expiry !== '0000-00-00' ? $expiry . 'T00:00:00Z' : null,
        ];
    }

    public function getContacts(PDOProxy $pdo, string $domain, array $domainDetails): array
    {
        return [];
    }

    public function getDomainStatuses(PDOProxy $pdo, int $domainId): array
    {
        return [];
    }

    public function getNameservers(array $domain): array
    {
        return [];
    }

    public function getDNSSEC(PDOProxy $pdo, int $domainId): array
    {
        return [];
    }

    public function mapContactToVCard(array $contact, string $role, array $config, string $domain): array
    {
        return ['objectClassName' => 'entity', 'roles' => [$role]];
    }

    public function getDomainHandle(array $domain): string
    {
        return $domain['name'];
    }
}
