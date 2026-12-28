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

class FOSS implements EscrowInterface {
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
        // Query the database for the domain data and include domain_id (s.id)
        $stmt = $this->pdo->prepare("SELECT s.id, CONCAT(s.sld, '', s.tld) AS domain, s.ns1, s.ns2, s.ns3, s.ns4, s.expires_at, c.aid, DATE_FORMAT(`expires_at`, '%Y-%m-%dT%H:%i:%sZ') AS `exdate` FROM service_domain s JOIN client c ON s.client_id = c.id");
        $stmt->execute();

        // Open the file for writing
        $file = fopen($this->full, 'w');

        // Write the CSV header row
        fwrite($file, '"domain","ns1","ns2","ns3","ns4","expiration_date","rt-handle","tc-handle","ac-handle","bc-handle","prt-handle","ptc-handle","pac-handle","pbc-handle"' . "\n");

        // Write the data rows to the file
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            // Second query to get contact IDs from domain_meta based on domain_id
            $stmtMeta = $this->pdo->prepare("SELECT registrant_contact_id, admin_contact_id, tech_contact_id, billing_contact_id FROM domain_meta WHERE domain_id = :domain_id");
            $stmtMeta->bindParam(':domain_id', $row['id'], \PDO::PARAM_INT);
            $stmtMeta->execute();
            $meta = $stmtMeta->fetch(\PDO::FETCH_ASSOC);

            // Assign variables for contact IDs, use empty string if NULL
            $registrantContactId = $meta['registrant_contact_id'] ?? '';
            $adminContactId = $meta['admin_contact_id'] ?? '';
            $techContactId = $meta['tech_contact_id'] ?? '';
            $billingContactId = $meta['billing_contact_id'] ?? '';

            // Skip ccTLDs (2-letter ASCII TLD)
            $domainAscii = idn_to_ascii($row['domain'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $row['domain'];
            $tld = strtolower((string)substr((string)strrchr($domainAscii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            // Write the row data to the CSV
            $line = "\"{$domainAscii}\",\"{$row['ns1']}\",\"{$row['ns2']}\",\"{$row['ns3']}\",\"{$row['ns4']}\",\"{$row['exdate']}\",\"{$registrantContactId}\",\"{$techContactId}\",\"{$adminContactId}\",\"{$billingContactId}\",\"\",\"\",\"\",\"\"";
            fwrite($file, "$line\n");
        }

        // Close the file
        fclose($file);
    }

    public function generateHDL(): void
    {
        // Query the database to fetch data from service_domain and join domain_meta to get the registrant_contact_id
        $stmt = $this->pdo->prepare("
            SELECT dm.registrant_contact_id AS handle, 
                   CONCAT(s.contact_first_name, ' ', s.contact_last_name) AS name,
                   s.contact_address1 AS address,
                   s.contact_state AS state,
                   s.contact_postcode AS zip,
                   s.contact_city AS city,
                   s.contact_country AS country,
                   s.contact_email AS email,
                   CONCAT('+', s.contact_phone_cc, '.', s.contact_phone) AS phone
            FROM service_domain s
            JOIN domain_meta dm ON s.id = dm.domain_id
            WHERE dm.domain_id = (
                SELECT MIN(dm2.domain_id)
                FROM domain_meta dm2
                WHERE dm2.registrant_contact_id = dm.registrant_contact_id
            )
        ");
        $stmt->execute();

        // Open the file for writing
        $file = fopen($this->hdl, 'w');

        // Write the CSV header row
        fwrite($file, '"handle","name","address","state","zip","city","country","email","phone","fax"' . "\n");

        // Write the data rows to the file
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            // Ensure the phone number starts with a single '+'
            if (isset($row['phone'])) {
                $row['phone'] = '+' . ltrim($row['phone'], '+');
            }

            // Join the values with a comma separator and surround them with double quotes
            $line = '"' . implode('","', $row) . '"';

            // Add the value for fax that does not exist
            $line .= ',""';

            // Write the line to the file
            fwrite($file, "$line\n");
        }

        // Close the file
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

        // Fetch all domains and their contact mapping
        $stmt = $this->pdo->prepare("
            SELECT s.id AS domain_id,
                   CONCAT(s.sld, '', s.tld) AS domainname,
                   DATE_FORMAT(s.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expire,
                   dm.registrant_contact_id,
                   dm.billing_contact_id
            FROM service_domain s
            JOIN domain_meta dm ON s.id = dm.domain_id
        ");
        $stmt->execute();
        $domains = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($domains as $domain) {
            // Skip ccTLDs (2-letter ASCII TLD)
            $ascii = idn_to_ascii($domain['domainname'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['domainname'];
            $tld = strtolower((string)substr((string)strrchr($ascii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            // Fetch registrant and billing contact data
            $contactIds = array_filter([
                $domain['registrant_contact_id'] ?? null,
                $domain['billing_contact_id'] ?? null
            ]);

            $contacts = [];
            if (!empty($contactIds)) {
                $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
                $stmtContacts = $this->pdo->prepare("
                    SELECT aid AS id, company AS org,
                           CONCAT(first_name, ' ', last_name) AS name,
                           address_1 AS street,
                           city as contact_city,
                           state as contact_state,
                           postcode AS zip,
                           country as contact_country,
                           CONCAT('+', phone_cc, '.', phone) AS phone,
                           email
                    FROM client
                    WHERE aid IN ($placeholders)
                ");
                $stmtContacts->execute(array_values($contactIds));

                while ($c = $stmtContacts->fetch(\PDO::FETCH_ASSOC)) {
                    $contacts[$c['id']] = $c;
                }
            }

            $registrant = $contacts[$domain['registrant_contact_id']] ?? [];
            $billing    = $contacts[$domain['billing_contact_id']] ?? [];

            // Fallback: if registrant is missing or empty, try service_domain
            if (empty($registrant)) {
                $stmtFallback = $this->pdo->prepare("
                    SELECT
                        CONCAT(contact_first_name, ' ', contact_last_name) AS name,
                        contact_company AS org,
                        contact_address1 AS street,
                        contact_city,
                        contact_state,
                        contact_postcode AS zip,
                        contact_country,
                        CONCAT('+', contact_phone_cc, '.', contact_phone) AS phone,
                        contact_email AS email
                    FROM service_domain
                    WHERE id = ?
                ");
                $stmtFallback->execute([$domain['domain_id']]);
                $registrant = $stmtFallback->fetch(\PDO::FETCH_ASSOC) ?: [];

                if (empty($billing)) {
                    $billing['name'] = $registrant['name'] ?? '';
                }
            }

            // Clean up registrant fields
            $registrant['name']     = $this->cleanText($registrant['name']     ?? '');
            $registrant['street']  = $this->cleanText($registrant['street']  ?? '');
            $registrant['contact_city']     = $this->cleanText($registrant['contact_city']     ?? '');
            $registrant['contact_state']       = $this->cleanText($registrant['contact_state']       ?? '');
            $registrant['zip']       = $this->cleanText($registrant['zip']       ?? '');
            $registrant['contact_country']       = $this->cleanText($registrant['contact_country']       ?? '');

            // Compose row for RDE CSV
            $line = [
                $ascii,
                $domain['expire']             ?? '',
                $ianaID,
                $registrant['name']           ?? '',
                $registrant['street']         ?? '',
                $registrant['contact_city']   ?? '',
                $registrant['contact_state']  ?? 'No-State-Land',
                $registrant['zip']            ?? 'No-ZIP-City',
                $registrant['contact_country']?? '',
                $registrant['phone']          ?? '',
                $registrant['email']          ?? '',
                $billing['name']              ?? ''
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

    private function cleanText(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            throw new \UnexpectedValueException('Escrow contact data is not valid UTF-8.');
        }

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (class_exists('Transliterator')) {
            $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
        } else {
            $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        }
        if ($text === false) {
            throw new \UnexpectedValueException('Escrow contact text transliteration failed.');
        }

        $text = preg_replace('/[^\p{L}\p{N}\s\-\.\/]/u', '', $text);

        if ($text === null) {
            throw new \UnexpectedValueException('Escrow contact text sanitization failed.');
        }

        return trim(preg_replace('/\s+/', ' ', $text)
            ?? throw new \UnexpectedValueException('Escrow contact text normalization failed.'));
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