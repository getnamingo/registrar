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

use Registrar\OneDomainLookup;
use Swoole\Database\PDOProxy;

require_once dirname(__DIR__, 3) . '/shared/OneDomainLookup.php';

final class ONE implements RdapInterface
{
    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        // ONE uses exact inventory matches across all registrable suffixes.
        return true;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        return OneDomainLookup::find($pdo, $domain);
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
        return [];
    }

    public function getDomainHandle(array $domain): string
    {
        return '';
    }
}
