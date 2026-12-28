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

class WHMCS implements EscrowInterface {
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
        // Query to get id, registrant, admin, tech, billing, name, crdate, exdate from namingo_domain
        $sqlDomain = "SELECT d.id, d.registrant, d.admin, d.tech, d.billing, d.name, DATE_FORMAT(d.crdate, '%Y-%m-%dT%H:%i:%sZ') AS crdate, DATE_FORMAT(d.exdate, '%Y-%m-%dT%H:%i:%sZ') AS exdate FROM namingo_domain d";
        $stmtDomain = $this->pdo->prepare($sqlDomain);
        $stmtDomain->execute();
        $domains = $stmtDomain->fetchAll(\PDO::FETCH_ASSOC);

        // Open the file for writing and write the CSV header row
        $file = fopen($this->full, 'w');
        fwrite($file, '"domain","status","registration_date","expiry_date","next_due_date","rt-handle","tc-handle","ac-handle","bc-handle","prt-handle","ptc-handle","pac-handle","pbc-handle"' . "\n");
        fclose($file);

        // Loop through each domain and gather additional data
        foreach ($domains as $domain) {
            // Skip ccTLDs (2-letter ASCII TLD)
            $ascii = idn_to_ascii($domain['name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['name'];
            $tld = strtolower((string)substr((string)strrchr($ascii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            $domainId = $domain['id'];

            // Get status from namingo_domain_status, default to 'ok' if empty
            $sqlStatus = "SELECT status FROM namingo_domain_status WHERE domain_id = :domain_id";
            $stmtStatus = $this->pdo->prepare($sqlStatus);
            $stmtStatus->bindParam(':domain_id', $domainId, \PDO::PARAM_INT);
            $stmtStatus->execute();
            $status = $stmtStatus->fetchColumn();
            $domain['status'] = $status ? $status : 'ok';

            // Prepare to store contacts by type, including the identifier
            $domain['contacts'] = [
                'registrant' => $domain['registrant'] ?? null,
                'admin' => $domain['admin'] ?? null,
                'tech' => $domain['tech'] ?? null,
                'billing' => $domain['billing'] ?? null,
            ];

            // Collect contact IDs
            $contactIds = array_filter([$domain['registrant'], $domain['admin'], $domain['tech'], $domain['billing']]);

            // Map the identifiers to contact IDs
            $identifiers = [];
            if (!empty($contactIds)) {
                $sqlContacts = "SELECT id, identifier FROM namingo_contact WHERE id IN (" . implode(',', array_fill(0, count($contactIds), '?')) . ")";
                $stmtContacts = $this->pdo->prepare($sqlContacts);
                $stmtContacts->execute(array_values($contactIds));

                while ($row = $stmtContacts->fetch(\PDO::FETCH_ASSOC)) {
                    $identifiers[$row['id']] = $row['identifier'];
                }
            }

            // Replace the contact IDs with identifiers
            $domain['contacts'] = [
                'registrant' => $identifiers[$domain['registrant']] ?? null,
                'admin' => $identifiers[$domain['admin']] ?? null,
                'tech' => $identifiers[$domain['tech']] ?? null,
                'billing' => $identifiers[$domain['billing']] ?? null,
            ];

            // Add to the domains array for CSV writing
            $this->writeToCsv($domain);
        }
    }

    public function generateHDL(): void
    {
        // Query the database to get data from both tables
        $sql = "
            SELECT identifier, voice AS phone, fax, email, name, street1 AS address, city, sp AS state, pc AS postcode, cc AS country
            FROM namingo_contact c
            WHERE c.id = (
                SELECT MIN(c2.id)
                FROM namingo_contact c2
                WHERE c2.identifier = c.identifier
            )
        ";
        $stmt = $this->pdo->prepare($sql);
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

            // Ensure the fax number starts with a single '+'
            if (isset($row['fax'])) {
                $row['fax'] = '+' . ltrim($row['fax'], '+');
            } else {
                // Add a default value if no fax number is present
                $row['fax'] = '';
            }

            // Prepare the row by joining values with commas and surrounding with double quotes
            $line = '"' . $row['identifier'] . '","' . $row['name'] . '","' . $row['address'] . '","' . $row['state'] . '","' . $row['postcode'] . '","' . $row['city'] . '","' . $row['country'] . '","' . $row['email'] . '","' . $row['phone'] . '","' . $row['fax'] . '"';
            
            // Write the line to the file
            fwrite($file, "$line\n");
        }

        // Close the file
        fclose($file);
    }

    public function generateRDE(int $ianaID, ?ResellerSnapshot $snapshot = null, bool $includeOrganization = false): void
    {
        // Open file for writing
        $file = $snapshot ? tmpfile() : fopen($this->full, 'w');

        // Keep the organization in the staging CSV until the merger checks the registered header.
        $includeOrganization = $snapshot !== null || $includeOrganization;
        $escape = $includeOrganization ? '' : '\\';
        $header = $includeOrganization ? Submission::HEADER_WITH_ORG : Submission::HEADER;
        if (fputcsv($file, $header, ',', '"', $escape) === false) {
            throw new \RuntimeException('Cannot write the escrow header.');
        }

        // Fetch domains
        $sql = "SELECT id, registrant, billing, name, DATE_FORMAT(exdate, '%Y-%m-%dT%H:%i:%sZ') AS exdate FROM namingo_domain";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        $domains = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($domains as $domain) {
            // Skip ccTLDs (2-letter ASCII TLD)
            $ascii = idn_to_ascii($domain['name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['name'];
            $unicode = idn_to_utf8($domain['name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['name'];
            $tld = strtolower((string)substr((string)strrchr($ascii, '.'), 1));
            if (strlen($tld) === 2 && ctype_alpha($tld)) {
                continue;
            }

            // Fetch contacts (registrant and billing only)
            $contacts = [];

            // Prefer namingo_contact if IDs exist
            $contactIds = array_filter([$domain['registrant'], $domain['billing']]);

            if (!empty($contactIds)) {
                $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
                $stmtContacts = $this->pdo->prepare("
                    SELECT id, name, org, street1, city, sp, pc, cc, voice, email
                    FROM namingo_contact
                    WHERE id IN ($placeholders)
                ");
                $stmtContacts->execute(array_values($contactIds));

                while ($c = $stmtContacts->fetch(\PDO::FETCH_ASSOC)) {
                    $contacts[$c['id']] = $c;
                }
            }

            // If registrant still not found, fallback to WHMCS
            if (empty($contacts[$domain['registrant']])) {
                $stmt = $this->pdo->prepare("
                    SELECT
                        CASE
                            WHEN tct.id IS NOT NULL
                                THEN CONCAT(TRIM(tct.firstname), ' ', TRIM(tct.lastname))
                            ELSE CONCAT(TRIM(tc.firstname), ' ', TRIM(tc.lastname))
                        END AS name,
                        CASE WHEN tct.id IS NOT NULL THEN tct.companyname ELSE tc.companyname END AS org,
                        CASE WHEN tct.id IS NOT NULL THEN tct.address1 ELSE tc.address1 END AS street1,
                        CASE WHEN tct.id IS NOT NULL THEN tct.city ELSE tc.city END AS city,
                        CASE WHEN tct.id IS NOT NULL THEN tct.state ELSE tc.state END AS sp,
                        CASE WHEN tct.id IS NOT NULL THEN tct.postcode ELSE tc.postcode END AS pc,
                        CASE WHEN tct.id IS NOT NULL THEN tct.country ELSE tc.country END AS cc,
                        CASE WHEN tct.id IS NOT NULL THEN tct.phonenumber ELSE tc.phonenumber END AS voice,
                        CASE WHEN tct.id IS NOT NULL THEN tct.email ELSE tc.email END AS email
                    FROM tbldomains td
                    JOIN tblclients tc ON tc.id = td.userid
                    LEFT JOIN tblorders o
                        ON o.id = td.orderid
                    LEFT JOIN tblcontacts tct
                        ON tct.id = o.contactid
                       AND tct.userid = td.userid
                    WHERE td.domain = ?
                    ORDER BY td.id DESC LIMIT 1
                ");
                $stmt->execute([$unicode]);
                $fallbackRegistrant = $stmt->fetch(\PDO::FETCH_ASSOC);
                if ($fallbackRegistrant) {
                    $contacts[$domain['registrant']] = $fallbackRegistrant;
                }
            }

            // Build RDE row
            $registrant = $contacts[$domain['registrant']] ?? [];
            $billing    = $contacts[$domain['billing']] ?? [];

            if (empty($billing) && !empty($registrant)) {
                $billing = $registrant;
            }

            // Clean up registrant fields
            $registrant['name']     = $this->cleanText($registrant['name']     ?? '');
            $registrant['street1']  = $this->cleanText($registrant['street1']  ?? '');
            $registrant['city']     = $this->cleanText($registrant['city']     ?? '');
            $registrant['sp']       = $this->cleanText($registrant['sp']       ?? 'No-State-Land');
            $registrant['pc']       = $this->cleanText($registrant['pc']       ?? 'No-ZIP-City');
            $registrant['cc']       = $this->cleanText($registrant['cc']       ?? '');
            $registrant['email']    = $this->cleanText($registrant['email']    ?? '', true);
            $registrant['voice']    = $this->cleanText($registrant['voice']    ?? '');

            // Clean up billing fields
            $billing['name']        = $this->cleanText($billing['name']        ?? '');

            $row = [
                $ascii,
                $domain['exdate']            ?? '',
                $ianaID,
                $registrant['name']          ?? '',
                $registrant['street1']       ?? '',
                $registrant['city']          ?? '',
                $registrant['sp']            ?? '',
                $registrant['pc']            ?? '',
                $registrant['cc']            ?? '',
                $this->normalizePhone($registrant['voice'] ?? ''),
                $registrant['email']         ?? '',
                $billing['name']             ?? ''
            ];

            if ($includeOrganization) {
                $row[] = $registrant['org'] ?? '';
            }

            if (fputcsv($file, $row, ',', '"', $escape) === false) {
                throw new \RuntimeException('Cannot write a local escrow record.');
            }
        }

        $snapshot?->merge($file, $this->full);
        fclose($file);
        $this->splitCsvIfTooLarge($this->full, escape: $escape);
    }

    // Normalize phone numbers to +E.164
    private function normalizePhone(string $number): string
    {
        $number = preg_replace('/[^0-9.]/', '', $number);
        $number = trim(preg_replace('/\.+/', '.', $number), '.');

        return $number === '' ? '' : '+' . $number;
    }

    private function writeToCsv(array $domain): void
    {
        // Open the file for appending
        $file = fopen($this->full, 'a');

        // Extract the necessary data from the domain array
        $domainName = idn_to_ascii($domain['name'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain['name'];
        $status = $domain['status'];
        $registrationDate = $domain['crdate'];
        $expiryDate = $domain['exdate'];
        $nextDueDate = ''; // Assuming there is no `nextduedate` from your current data

        // Get handles for the CSV, use empty string if they do not exist
        $rtHandle = $domain['contacts']['registrant'] ?? '';
        $tcHandle = $domain['contacts']['tech'] ?? '';
        $acHandle = $domain['contacts']['admin'] ?? '';
        $bcHandle = $domain['contacts']['billing'] ?? '';

        // Create privacy-related handles (set them as empty for now)
        $prtHandle = '';
        $ptcHandle = '';
        $pacHandle = '';
        $pbcHandle = '';

        // Build the CSV line
        $line = "\"$domainName\",\"$status\",\"$registrationDate\",\"$expiryDate\",\"$nextDueDate\",\"$rtHandle\",\"$tcHandle\",\"$acHandle\",\"$bcHandle\",\"$prtHandle\",\"$ptcHandle\",\"$pacHandle\",\"$pbcHandle\"";
        fwrite($file, "$line\n");

        // Close the file
        fclose($file);
    }

    private function cleanText(string $text, bool $isEmail = false): string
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

        // Allow @ and _ only if it is an email address
        if ($isEmail) {
            $text = preg_replace('/[^A-Za-z0-9._%+\-@]/', '', $text);
        } else {
            $text = preg_replace('/[^\p{L}\p{N}\s\-\.\/]/u', '', $text);
        }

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