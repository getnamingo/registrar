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

namespace Registrar\One;

use Generator;
use PDO;
use RuntimeException;

/** Reads the private registration records published for ONE automation. */
final class RegistrationData
{
    private array $tlds;

    public function __construct(private PDO $pdo, array $config)
    {
        $tlds = $config['tlds'] ?? [];
        if (!is_array($tlds) || $tlds === []) {
            throw new RuntimeException('Set one.tlds to the gTLDs managed by this registrar.');
        }

        foreach ($tlds as $tld) {
            if (!is_string($tld) || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $tld)) {
                throw new RuntimeException('ONE gTLD scope must use lowercase A-label TLDs without a dot.');
            }
        }
        $this->tlds = array_values(array_unique($tlds));
    }

    public function registrations(bool $includeDeleted = false): Generator
    {
        $placeholders = implode(',', array_fill(0, count($this->tlds), '?'));
        $state = $includeDeleted ? '' : "AND o.domain_state = 'active'";
        $stmt = $this->pdo->prepare("
            SELECT o.object_name AS domain_name, s.id AS domain_id,
                   s.creation_date, s.expires_at, s.domain_statuses, s.nameservers, s.dnssec_elements,
                   s.registrant_name, s.registrant_organization, s.registrant_street, s.registrant_city,
                   s.registrant_state, s.registrant_postal_code, s.registrant_country,
                   s.registrant_phone, s.registrant_email
            FROM object_ownership o
            LEFT JOIN one_registrar_domains s ON s.registry_id = o.registry_id
                AND s.object_type = 'domain' AND s.domain_name = o.object_name AND s.reseller_id = o.reseller_id
            WHERE o.object_type = 'domain' AND o.active = 1 {$state}
                AND SUBSTRING_INDEX(o.object_name, '.', -1) IN ({$placeholders})
            ORDER BY o.object_name, o.registry_id
        ");
        $stmt->execute($this->tlds);

        $previous = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $domain = $row['domain_name'];
            if ($domain === $previous) {
                throw new RuntimeException("Multiple ONE ownership records for {$domain}.");
            }
            if ($row['domain_id'] === null) {
                throw new RuntimeException("Missing private ONE registration data for {$domain}.");
            }
            $previous = $domain;
            yield $row;
        }
    }

    public function transferRegistrant(string $domain, string $registryId): ?array
    {
        if (!$this->includes($domain)) {
            return null;
        }

        $stmt = $this->pdo->prepare("
            SELECT s.registrant_name, s.registrant_email AS email
            FROM object_ownership o
            JOIN one_registrar_domains s ON s.registry_id = o.registry_id
                AND s.object_type = 'domain' AND s.domain_name = o.object_name AND s.reseller_id = o.reseller_id
            WHERE o.registry_id = ? AND o.object_type = 'domain' AND o.object_name = ?
                AND o.active = 1 AND o.domain_state = 'active'
        ");
        $stmt->execute([$registryId, $domain]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function includes(string $domain): bool
    {
        return in_array(substr((string)strrchr($domain, '.'), 1), $this->tlds, true);
    }
}
