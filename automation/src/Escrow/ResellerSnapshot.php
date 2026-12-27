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
        $url = $config['reseller']['url'] ?? '';
        $token = $config['reseller']['token'] ?? '';
        if (!self::enabled($config) || !filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null
            || !preg_match('/^[a-f0-9]{64}$/D', $token) || !extension_loaded('curl')) {
            throw new RuntimeException('Check Reseller escrow URL, token, backend and PHP cURL extension.');
        }

        $body = '';
        $curl = curl_init($url);
        $configured = curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(1, (int)($config['reseller']['timeout'] ?? 120)),
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                // Bound the in-memory JSON response, including chunked transfers.
                if (strlen($body) + strlen($chunk) > 32 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured || !curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Reseller escrow download failed. Deposit not submitted.');
        }
        return self::decode($body, $config);
    }

    public static function decode(string $body, array $config): self
    {
        $export = json_decode($body, false, 8);
        $meta = $export->meta ?? null;
        $iana = (int)$config['ianaID'];
        $generated = strtotime($meta->generated_at ?? '') ?: 0;
        if (($meta->version ?? null) !== 1 || $iana < 1 || ($meta->iana ?? null) !== $iana
            || !is_array($export->data ?? null) || ($meta->count ?? null) !== count($export->data)
            || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $meta->snapshot_id ?? '')
            || gmdate('Y-m-d\TH:i:s\Z', $generated) !== $meta->generated_at
            || abs(time() - $generated) > 900) {
            throw new RuntimeException('Invalid, stale or mismatched Reseller escrow snapshot.');
        }

        $withOrg = [...Submission::HEADER, 'rt-org'];
        $requireOrg = $config['rdeRequireOrganization'] ?? false;
        $header = $config['rdeHeaders']['full'] ?? ($requireOrg ? $withOrg : Submission::HEADER);
        if ($header !== $withOrg && ($header !== Submission::HEADER || $requireOrg)) {
            throw new RuntimeException('Use the standard full escrow header with optional trailing rt-org.');
        }
        $rows = [];
        foreach ($export->data as $record) {
            $domain = strtolower($record->domain ?? '');
            if (($record->iana ?? null) !== $iana || !str_contains($domain, '.')
                || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || isset($rows[$domain])) {
                throw new RuntimeException('Invalid or duplicate Reseller escrow domain or incorrect IANA ID.');
            }
            $expiry = $record->{'expiration-date'} ?? '';
            if ($expiry !== gmdate('Y-m-d\TH:i:s\Z', strtotime($expiry) ?: 0)) {
                throw new RuntimeException('Invalid Reseller escrow expiration date.');
            }
            if ($header !== $withOrg && ($record->{'rt-org'} ?? '') !== '') {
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
        return new self($rows, $meta->snapshot_id, $header, $iana);
    }

    /** @param resource $local Rewindable CSV written by the backend. */
    public function merge($local, string $path): void
    {
        if ($this->counts !== null) {
            throw new RuntimeException('Reseller snapshot has already been merged.');
        }
        if (!fflush($local) || !rewind($local) || fgetcsv($local, null, ',', '"', '\\') !== Submission::HEADER) {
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
            while (($row = fgetcsv($local, null, ',', '"', '\\')) !== false) {
                $domain = strtolower($row[0] ?? '');
                if ($domain === '' || isset($seen[$domain]) || count($row) !== count(Submission::HEADER)
                    || $row[2] !== (string)$this->iana) {
                    throw new RuntimeException('Invalid or duplicate local escrow record.');
                }
                $seen[$domain] = true;
                if ($this->header !== Submission::HEADER) {
                    $row[] = '';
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
