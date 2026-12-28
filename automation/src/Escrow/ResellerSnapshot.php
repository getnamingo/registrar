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

namespace Registrar\Escrow;

use Registrar\ResellerApi;
use RuntimeException;

/** One authenticated v1 export, consumed before the driver's normal CSV split. */
final class ResellerSnapshot
{
    private ?array $counts = null;

    private function __construct(private array $rows, private string $id, private array $header, private int $iana) {}

    public static function enabled(array $config): bool
    {
        return ($config['reseller']['enabled'] ?? false) === true
            && in_array($config['backend'], ['FOSS', 'WHMCS', 'LOOM', 'Custom'], true)
            && (int)$config['specification'] === 2024;
    }

    public static function fetch(array $config): self
    {
        if (!self::enabled($config)) {
            throw new RuntimeException('Reseller escrow is disabled for this backend.');
        }
        return self::decode(ResellerApi::fetch($config['reseller']), $config);
    }

    public static function decode(string $body, array $config): self
    {
        $iana = (int)$config['ianaID'];
        [$records, $id] = ResellerApi::decode($body, $iana);
        $requireOrg = $config['rdeRequireOrganization'] ?? false;
        $header = $config['rdeHeaders']['full'] ?? ($requireOrg ? Submission::HEADER_WITH_ORG : Submission::HEADER);
        if ($header !== Submission::HEADER_WITH_ORG && ($header !== Submission::HEADER || $requireOrg)) {
            throw new RuntimeException('Use the standard full escrow header with optional trailing rt-org.');
        }
        $rows = [];
        foreach ($records as $record) {
            $domain = strtolower($record->domain ?? '');
            if (($record->iana ?? null) !== $iana || !str_contains($domain, '.')
                || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || isset($rows[$domain])) {
                throw new RuntimeException('Invalid or duplicate Reseller escrow domain or incorrect IANA ID.');
            }
            $expiry = $record->{'expiration-date'} ?? '';
            if ($expiry !== gmdate('Y-m-d\TH:i:s\Z', strtotime($expiry) ?: 0)) {
                throw new RuntimeException('Invalid Reseller escrow expiration date.');
            }
            if ($header !== Submission::HEADER_WITH_ORG && ($record->{'rt-org'} ?? '') !== '') {
                throw new RuntimeException('Reseller data includes organizations. Configure the rt-org column.');
            }
            $row = [];
            foreach ($header as $key) {
                $value = $key === 'iana' ? (string)$iana : ($record->$key ?? null);
                if (!is_string($value) || (trim($value) === '' && !in_array($key, ['rt-state', 'rt-zip', 'rt-org'], true))) {
                    throw new RuntimeException('Incomplete Reseller escrow record.');
                }
                $row[] = $value;
            }
            $rows[$domain] = $row;
        }
        return new self($rows, $id, $header, $iana);
    }

    /** @param resource $local Rewindable CSV written by the backend. */
    public function merge($local, string $path): void
    {
        if ($this->counts !== null) {
            throw new RuntimeException('Reseller snapshot has already been merged.');
        }
        $localHeader = fflush($local) && rewind($local) ? fgetcsv($local, null, ',', '"', '') : false;
        if ($localHeader !== Submission::HEADER && $localHeader !== Submission::HEADER_WITH_ORG) {
            throw new RuntimeException('Unexpected local escrow CSV header.');
        }
        $temp = tempnam(dirname($path), '.reseller-rde-');
        if ($temp === false) {
            throw new RuntimeException('Cannot stage consolidated escrow deposit.');
        }
        try {
            $out = fopen($temp, 'wb');
            $write = static function (array $row) use ($out): void {
                if (fputcsv($out, $row, ',', '"', '', "\r\n") === false) {
                    throw new RuntimeException('Cannot write consolidated escrow deposit.');
                }
            };
            $write($this->header);
            $seen = [];
            $overlap = 0;
            $escape = $localHeader === Submission::HEADER ? '\\' : '';
            while (($row = fgetcsv($local, null, ',', '"', $escape)) !== false) {
                $domain = strtolower($row[0] ?? '');
                if ($domain === '' || isset($seen[$domain]) || count($row) !== count($localHeader)
                    || $row[2] !== (string)$this->iana) {
                    throw new RuntimeException('Invalid or duplicate local escrow record.');
                }
                $seen[$domain] = true;
                $organization = $localHeader === Submission::HEADER_WITH_ORG ? array_pop($row) : '';
                if ($this->header === Submission::HEADER_WITH_ORG) {
                    $row[] = $organization;
                } elseif ($organization !== '') {
                    throw new RuntimeException('Direct data includes organizations. Configure the rt-org column.');
                }
                if (isset($this->rows[$domain])) {
                    if (array_slice($row, 1) !== array_slice($this->rows[$domain], 1)) {
                        throw new RuntimeException('Conflicting local and Reseller escrow records. Deposit not submitted.');
                    }
                    ++$overlap;
                    unset($this->rows[$domain]);
                }
                $write($row);
            }
            foreach ($this->rows as $row) {
                $write($row);
            }
            if (!feof($local) || (!$seen && !$this->rows) || !fflush($out) || !fclose($out) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot publish a complete consolidated escrow deposit.');
            }
            $this->counts = ['snapshot_id' => $this->id, 'direct' => count($seen),
                'reseller_added' => count($this->rows), 'overlap' => $overlap];
        } finally {
            if (is_resource($out ?? null)) {
                fclose($out);
            }
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public function summary(): array
    {
        // An older Custom driver may silently ignore the optional argument.
        return $this->counts ?? throw new RuntimeException('Escrow driver did not merge the Reseller snapshot.');
    }
}
