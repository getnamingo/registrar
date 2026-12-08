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

namespace Registrar\Escrow;

use LogicException;
use PDO;
use RuntimeException;

final class ONE implements EscrowInterface
{
    public const HEADER = [
        'domain', 'expiration-date', 'iana', 'rt-name', 'rt-street', 'rt-city', 'rt-state',
        'rt-zip', 'rt-country', 'rt-phone', 'rt-email', 'rt-org',
    ];

    public function __construct(private PDO $pdo, private string $full, string $hdl)
    {
    }

    public function generateFull(): void
    {
        throw new LogicException('ONE requires native RDE 2025 escrow.');
    }

    public function generateHDL(): void
    {
        throw new LogicException('ONE includes registrant data in the full CSV.');
    }

    public function generateRDE(int $ianaID): void
    {
        if ($ianaID < 1) {
            throw new RuntimeException('ONE escrow requires a positive registrar IANA ID.');
        }

        $rows = $this->pdo->query("
            SELECT domain_name, DATE_FORMAT(registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ'),
                   registrant_name, registrant_street, registrant_city, registrant_state,
                   registrant_postal_code, registrant_country, registrant_phone, registrant_email,
                   registrant_organization
            FROM one_escrow_domains
            ORDER BY domain_name
        ");

        $directory = dirname($this->full);
        if (!is_dir($directory) || !is_writable($directory) || ($temporary = tempnam($directory, '.one-rde-')) === false) {
            throw new RuntimeException('Could not create the ONE escrow output in its configured directory.');
        }

        $file = null;
        try {
            $file = fopen($temporary, 'wb');
            if ($file === false || fputcsv($file, self::HEADER, ',', '"', '', "\r\n") === false) {
                throw new RuntimeException('Could not write the ONE escrow header.');
            }

            $previous = null;
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                $domain = $row[0];
                if ($domain === $previous || array_intersect([null, ''], [$row[1], $row[2], $row[3], $row[4], $row[7], $row[8], $row[9]])) {
                    throw new RuntimeException("ONE escrow data is incomplete or ambiguous for {$domain}.");
                }

                array_splice($row, 2, 0, [$ianaID]);
                if (fputcsv($file, $row, ',', '"', '', "\r\n") === false) {
                    throw new RuntimeException('Could not write the ONE escrow file.');
                }
                $previous = $domain;
            }

            if ($previous === null || !fflush($file)) {
                throw new RuntimeException('ONE escrow needs a non-empty, complete export.');
            }
            fclose($file);
            $file = null;
            if (!rename($temporary, $this->full)) {
                throw new RuntimeException('Could not publish the ONE escrow file.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
