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

class LOOM implements EscrowInterface {
    private $pdo;
    private $full;
    private $hdl;

    public function __construct(\PDO $pdo, $full, $hdl)
    {
        $this->pdo = $pdo;
        $this->full = $full;
        $this->hdl = $hdl;
    }

    public function generateFull(): void
    {
        $stmt = $this->pdo->prepare("
            SELECT service_name, config, 
                   DATE_FORMAT(`expires_at`, '%Y-%m-%dT%H:%i:%sZ') AS exdate
            FROM services
            WHERE service_type = 'domain'
        ");
        $stmt->execute();

        $file = fopen($this->full, 'w');

        fwrite($file, '"domain","ns1","ns2","ns3","ns4","expiration_date","rt-handle","tc-handle","ac-handle","bc-handle","prt-handle","ptc-handle","pac-handle","pbc-handle"' . "\n");

        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $config = json_decode($row['config'] ?? '{}', true);

            $domainAscii = idn_to_ascii($row['service_name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $row['service_name'];

            // Skip ccTLDs (2-letter ASCII TLD)
            $tld = strtolower((string)substr((string)strrchr($domainAscii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            $nameservers = $config['nameservers'] ?? [];
            $ns1 = $nameservers[0] ?? '';
            $ns2 = $nameservers[1] ?? '';
            $ns3 = $nameservers[2] ?? '';
            $ns4 = $nameservers[3] ?? '';

            $contacts = $config['contacts'] ?? [];

            $registrantId = $contacts['registrant']['registry_id'] ?? '';
            $adminId      = $contacts['admin']['registry_id']      ?? '';
            $techId       = $contacts['tech']['registry_id']       ?? '';
            $billingId    = $contacts['billing']['registry_id']    ?? '';

            $line = "\"{$domainAscii}\",\"{$ns1}\",\"{$ns2}\",\"{$ns3}\",\"{$ns4}\",\"{$row['exdate']}\",\"{$registrantId}\",\"{$techId}\",\"{$adminId}\",\"{$billingId}\",\"\",\"\",\"\",\"\"";
            fwrite($file, "$line\n");
        }

        fclose($file);
    }

    public function generateHDL(): void
    {
        // Fetch all services and group by unique registrant registry_id
        $stmt = $this->pdo->prepare("
            SELECT config
            FROM services
            WHERE service_type = 'domain'
        ");
        $stmt->execute();
        $allConfigs = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $handles = [];
        foreach ($allConfigs as $configJson) {
            $config = json_decode($configJson ?? '{}', true);
            $registrant = $config['contacts']['registrant'] ?? [];

            $handle = $registrant['registry_id'] ?? null;
            if (!$handle || isset($handles[$handle])) {
                continue;
            }

            $handles[$handle] = [
                'handle' => $handle,
                'name'   => $registrant['name'] ?? '',
                'address'=> $registrant['street1'] ?? '',
                'state'  => $registrant['sp'] ?? 'No-State-Land',
                'zip'    => $registrant['pc'] ?? 'No-ZIP-City',
                'city'   => $registrant['city'] ?? '',
                'country'=> strtoupper($registrant['cc'] ?? ''),
                'email'  => $registrant['email'] ?? '',
                'phone'  => '+' . ltrim($registrant['phone'] ?? '', '+'),
                'fax'    => ''
            ];
        }

        $file = fopen($this->hdl, 'w');
        fwrite($file, '"handle","name","address","state","zip","city","country","email","phone","fax"' . "\n");

        foreach ($handles as $row) {
            $line = '"' . implode('","', $row) . '"';
            fwrite($file, "$line\n");
        }

        fclose($file);
    }

    public function generateRDE(int $ianaID, ?ResellerSnapshot $snapshot = null, bool $includeOrganization = false): void
    {
        // Open file
        $file = $snapshot ? tmpfile() : fopen($this->full, 'w');

        // Keep the organization in the staging CSV until the merger checks the registered header.
        $includeOrganization = $snapshot !== null || $includeOrganization;
        $escape = $includeOrganization ? '' : '\\';
        $header = $includeOrganization ? Submission::HEADER_WITH_ORG : Submission::HEADER;
        if (fputcsv($file, $header, ',', '"', $escape) === false) {
            throw new \RuntimeException('Cannot write the escrow header.');
        }

        // Fetch all domains with type 'domain'
        $stmt = $this->pdo->prepare("
            SELECT service_name, 
                   DATE_FORMAT(expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expire,
                   config
            FROM services
            WHERE type = 'domain'
        ");
        $stmt->execute();
        $domains = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($domains as $domain) {
            // Skip ccTLDs (2-letter ASCII TLD)
            $ascii = idn_to_ascii($domain['service_name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['service_name'];
            $tld = strtolower((string)substr((string)strrchr($ascii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            $config = json_decode($domain['config'] ?? '{}', true);
            $contacts = $config['contacts'] ?? [];

            $registrant = $contacts['registrant'] ?? [];
            $billing = $contacts['billing'] ?? [];

            $line = [
                $ascii,
                $domain['expire'] ?? '',
                $ianaID,
                $registrant['name'] ?? '',
                $registrant['street1'] ?? '',
                $registrant['city'] ?? '',
                $registrant['sp'] ?? '',
                $registrant['pc'] ?? '',
                strtoupper($registrant['cc'] ?? ''),
                $this->normalizePhone($registrant['phone'] ?? ''),
                $registrant['email'] ?? '',
                $billing['name'] ?? ''
            ];

            if ($includeOrganization) {
                $line[] = $registrant['org'] ?? '';
            }

            if (fputcsv($file, $line, ',', '"', $escape) === false) {
                throw new \RuntimeException('Cannot write a local escrow record.');
            }
        }

        $snapshot?->merge($file, $this->full);
        fclose($file);
        $this->splitCsvIfTooLarge($this->full, escape: $escape);
    }

    // Normalize phone to +E.164-like format
    private function normalizePhone(string $number): string
    {
        $number = preg_replace('/[^0-9.]/', '', $number);
        $number = trim(preg_replace('/\.+/', '.', $number), '.');

        return $number === '' ? '' : '+' . $number;
    }

    private function splitCsvIfTooLarge(string $path, int $maxLines = 1_000_000, int $maxBytes = 1_000_000_000, string $escape = '\\'): void
    {
        if (!file_exists($path)) {
            return;
        }

        $handle = fopen($path, 'rb');
        if (!$handle) {
            return;
        }

        $header = fgets($handle);
        if ($header === false) {
            fclose($handle);
            return;
        }

        // Pre-check (count CSV records, excluding header)
        $totalLines = 0;
        while (fgetcsv($handle, 0, ',', '"', $escape) !== false) {
            $totalLines++;
        }

        // Header counts as a row in the first file
        if ($totalLines + 1 <= $maxLines && filesize($path) <= $maxBytes) {
            fclose($handle);
            return;
        }

        // Rewind for the actual split pass
        rewind($handle);
        $header = fgets($handle);
        if ($header === false) {
            fclose($handle);
            return;
        }

        $pi   = pathinfo($path);
        $dir  = $pi['dirname'] ?? '.';
        $name = $pi['filename'] ?? 'export';
        $ext  = isset($pi['extension']) ? '.' . $pi['extension'] : '.csv';
        $dir  = rtrim($dir, DIRECTORY_SEPARATOR);

        $lineCount = 0;
        $bytesWritten = 0;
        $part = 0;
        $out = null;

        $offset = ftell($handle);
        while (fgetcsv($handle, 0, ',', '"', $escape) !== false) {
            // Use CSV record boundaries, but copy the original bytes without reserializing.
            $line = stream_get_contents($handle, ftell($handle) - $offset, $offset);
            $offset = ftell($handle);

            $lineLimit = $part === 1 ? $maxLines - 1 : $maxLines;

            if ($out === null || ($lineCount > 0 && (
                $lineCount >= $lineLimit ||
                $bytesWritten + strlen($line) > $maxBytes
            ))) {
                if ($out) {
                    fclose($out);
                }

                $part++;
                $target = $dir . DIRECTORY_SEPARATOR . $name . '_' . $part . $ext;

                $out = fopen($target, 'wb');
                if (!$out) {
                    fclose($handle);
                    return; // cannot write output
                }

                $lineCount = 0;
                $bytesWritten = 0;

                if ($part === 1) {
                    fwrite($out, $header); // header only in first split file
                    $bytesWritten += strlen($header);
                }
            }

            fwrite($out, $line);
            $lineCount++;
            $bytesWritten += strlen($line);
        }

        fclose($handle);
        if ($out) {
            fclose($out);
        }

        // Remove the original unsplit file; split files are now the deposit
        @unlink($path);
    }
}