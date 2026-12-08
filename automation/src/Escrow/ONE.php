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
use Registrar\One\RegistrationData;
use RuntimeException;

final class ONE implements EscrowInterface
{
    public const HEADER = [
        'domain', 'expiration-date', 'iana', 'rt-name', 'rt-street', 'rt-city', 'rt-state',
        'rt-zip', 'rt-country', 'rt-phone', 'rt-email', 'rt-org',
    ];

    public function __construct(
        private PDO $pdo,
        private string $full,
        private array $config,
    ) {
    }

    public function generateFull(): void
    {
        throw new LogicException('ONE escrow uses the native RDE 2025 CSV format.');
    }

    public function generateHDL(): void
    {
        throw new LogicException('ONE escrow includes registrant data in its RDE 2025 CSV.');
    }

    public function generateRDE(int $ianaID): void
    {
        if ($ianaID < 1) {
            throw new RuntimeException('ONE escrow requires a positive registrar IANA ID.');
        }

        $source = new RegistrationData($this->pdo, $this->config);
        $directory = dirname($this->full);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('The ONE escrow output directory must exist and be writable.');
        }
        $temporary = tempnam($directory, '.one-rde-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create ONE escrow output.');
        }

        $file = null;
        try {
            if (!chmod($temporary, 0600) || ($file = fopen($temporary, 'wb')) === false
                || fputcsv($file, self::HEADER, ',', '"', '', "\r\n") === false) {
                throw new RuntimeException('Could not open or write the ONE escrow file.');
            }

            $rows = 0;
            foreach ($source->registrations(includeDeleted: true) as $row) {
                $required = ['registrant_name', 'registrant_street', 'registrant_city',
                    'registrant_country', 'registrant_phone', 'registrant_email'];
                foreach ($required as $field) {
                    if (trim($row[$field]) === '') {
                        throw new RuntimeException("Missing {$field} for {$row['domain_name']}.");
                    }
                }
                $record = [
                    $row['domain_name'], str_replace(' ', 'T', substr($row['expires_at'], 0, 19)) . 'Z', $ianaID,
                    $row['registrant_name'], $row['registrant_street'], $row['registrant_city'],
                    $row['registrant_state'], $row['registrant_postal_code'], $row['registrant_country'],
                    $row['registrant_phone'], $row['registrant_email'], $row['registrant_organization'],
                ];
                if (fputcsv($file, $record, ',', '"', '', "\r\n") === false) {
                    throw new RuntimeException('Writing the ONE escrow file failed.');
                }
                if (++$rows >= 1_000_000 || ftell($file) > Submission::MAX_FILE) {
                    throw new RuntimeException('ONE escrow inventory exceeds the single-file RDE limit.');
                }
            }

            if ($rows === 0 || !fflush($file)) {
                throw new RuntimeException('ONE escrow requires a non-empty complete deposit.');
            }
            $closed = fclose($file);
            $file = null;
            if (!$closed || !rename($temporary, $this->full)) {
                throw new RuntimeException('Publishing the ONE escrow file failed.');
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
