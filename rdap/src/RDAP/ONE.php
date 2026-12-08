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

final class ONE implements RdapInterface, RdapQueryProfile
{
    public function normalizeDomain(string $domain): ?string
    {
        return OneDomainLookup::normalize($domain);
    }

    public function getRdapConformance(): array
    {
        return ['rdap_level_0'];
    }

    public function isValidTLD(PDOProxy $pdo, string $tld): bool
    {
        // ONE uses exact inventory matches across all registrable suffixes.
        return true;
    }

    public function getDomainByName(PDOProxy $pdo, string $domain): ?array
    {
        $record = OneDomainLookup::find($pdo, $domain);
        if ($record === null) {
            return null;
        }

        $record['events'] = [];
        if ($record['domain_expires_on'] !== null) {
            $record['events'][] = [
                'eventAction' => 'expiration',
                'eventDate' => $record['domain_expires_on'] . 'T00:00:00Z',
            ];
            $record['remarks'] = [[
                'title' => 'Registry expiry date',
                'description' => ['The source stores only a calendar date. The time in this event is a placeholder.'],
            ]];
        }

        return $record;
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
