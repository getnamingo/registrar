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

namespace Registrar\Backend;

use PDO;
use Throwable;

final class FOSS extends AbstractDriver
{
    private ?PDO $fossPdo = null;

    protected function notificationTable(): string
    {
        return 'domain_registrar_notification';
    }

    public function getTransferRegistrant(string $domain): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT
                sd.id AS domain_id,
                CONCAT(
                    RTRIM(sd.sld),
                    CASE
                        WHEN LEFT(sd.tld, 1) = '.' THEN sd.tld
                        ELSE CONCAT('.', sd.tld)
                    END
                ) AS domain_name,
                COALESCE(NULLIF(sd.contact_email, ''), c.email) AS email,
                COALESCE(
                    NULLIF(
                        TRIM(CONCAT_WS(' ', sd.contact_first_name, sd.contact_last_name)),
                        ''
                    ),
                    'Registered Name Holder'
                ) AS registrant_name
            FROM service_domain sd
            LEFT JOIN client c ON c.id = sd.client_id
            WHERE LOWER(CONCAT(
                    RTRIM(sd.sld),
                    CASE
                        WHEN LEFT(sd.tld, 1) = '.' THEN sd.tld
                        ELSE CONCAT('.', sd.tld)
                    END
                  )) = LOWER(:domain)
            LIMIT 1
        ");
        $stmt->execute(['domain' => $domain]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function getWdrpDomains(string $currentDate): array
    {
        $date = new \DateTimeImmutable($currentDate);

        $year = (int)$date->format('Y');
        $month = (int)$date->format('n');
        $day = (int)$date->format('j');

        $includeFeb29 =
            $month === 3
            && $day === 1
            && !checkdate(2, 29, $year);

        $stmt = $this->pdo->prepare("
            SELECT
                sd.id AS domain_id,

                CONCAT(
                    RTRIM(sd.sld),
                    CASE
                        WHEN LEFT(sd.tld, 1) = '.'
                            THEN sd.tld
                        ELSE CONCAT('.', sd.tld)
                    END
                ) AS domain_name,

                sd.registered_at AS creation_date,
                sd.expires_at,

                COALESCE(
                    NULLIF(sd.contact_email, ''),
                    c.email
                ) AS email,

                TRIM(
                    CONCAT_WS(
                        ' ',
                        NULLIF(sd.contact_first_name, ''),
                        NULLIF(sd.contact_last_name, '')
                    )
                ) AS registrant_name,

                COALESCE(
                    sd.contact_company,
                    ''
                ) AS registrant_organization,

                CONCAT_WS(
                    ', ',
                    NULLIF(sd.contact_address1, ''),
                    NULLIF(sd.contact_address2, '')
                ) AS registrant_street,

                COALESCE(sd.contact_city, '') AS registrant_city,
                COALESCE(sd.contact_state, '') AS registrant_state,
                COALESCE(sd.contact_postcode, '') AS registrant_postal_code,
                COALESCE(UPPER(sd.contact_country), '') AS registrant_country,

                CASE
                    WHEN COALESCE(sd.contact_phone, '') = ''
                        THEN ''
                    WHEN COALESCE(sd.contact_phone_cc, '') = ''
                        THEN sd.contact_phone
                    ELSE CONCAT(
                        '+',
                        sd.contact_phone_cc,
                        '.',
                        sd.contact_phone
                    )
                END AS registrant_phone,

                COALESCE(sd.contact_email, '') AS registrant_email,

                COALESCE(
                    (
                        SELECT GROUP_CONCAT(
                            ds.status
                            ORDER BY ds.status
                            SEPARATOR ', '
                        )
                        FROM domain_status ds
                        WHERE ds.domain_id = sd.id
                    ),
                    'ok'
                ) AS domain_statuses,

                CONCAT_WS(
                    ', ',
                    NULLIF(sd.ns1, ''),
                    NULLIF(sd.ns2, ''),
                    NULLIF(sd.ns3, ''),
                    NULLIF(sd.ns4, '')
                ) AS nameservers,

                COALESCE(
                    (
                        SELECT GROUP_CONCAT(
                            CONCAT(
                                'keyTag=', dns.key_tag,
                                ', algorithm=', dns.algorithm,
                                ', digestType=', dns.digest_type,
                                ', digest=', dns.digest
                            )
                            ORDER BY dns.key_tag, dns.algorithm
                            SEPARATOR '\n'
                        )
                        FROM domain_dnssec dns
                        WHERE dns.domain_id = sd.id
                    ),
                    ''
                ) AS dnssec_elements

            FROM service_domain sd

            LEFT JOIN client c
                ON c.id = sd.client_id

            WHERE YEAR(sd.registered_at) < :year
              AND sd.expires_at >= :current_date
              AND (
                    (
                        MONTH(sd.registered_at) = :month
                        AND DAY(sd.registered_at) = :day
                    )
                    OR (
                        :include_feb29 = 1
                        AND MONTH(sd.registered_at) = 2
                        AND DAY(sd.registered_at) = 29
                    )
                  )
        ");

        $stmt->execute([
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'current_date' => $currentDate,
            'include_feb29' => $includeFeb29 ? 1 : 0,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasRdrpNotification(int $domainId, int $year): bool
    {
        // Legacy notices lack notice_year; account for January anniversaries sent in December.
        $stmt = $this->pdo->prepare("
            SELECT 1
            FROM domain_registrar_notification
            WHERE domain_id = ?
              AND type = 'rdrp'
              AND COALESCE(
                  JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.notice_year')),
                  CASE
                      WHEN DATE_FORMAT(sent_at, '%m-%d') >= '12-25'
                       AND SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.creation_date')), 6, 5)
                           BETWEEN '01-01' AND DATE_FORMAT(DATE_ADD(sent_at, INTERVAL 7 DAY), '%m-%d')
                      THEN YEAR(sent_at) + 1
                      ELSE YEAR(sent_at)
                  END
              ) = ?
            LIMIT 1
        ");
        $stmt->execute([$domainId, (string)$year]);

        return (bool)$stmt->fetchColumn();
    }

    public function storeRdrpNotification(array $data): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO domain_registrar_notification
                (domain_id, domain, type, recipient, subject, body, metadata, sent_at)
            VALUES (?, ?, 'rdrp', ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $data['domain_id'],
            $data['domain'],
            $data['recipient'],
            $data['subject'],
            $data['body'],
            json_encode($data['metadata'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $data['sent_at'],
        ]);
    }

    public function getValidationEmailRows(): array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT
                    dcv.id AS validation_id,
                    c.id AS contact_id,
                    c.email,
                    dcv.validation_token AS token,
                    0 AS is_legacy
                FROM domain_contact_validation dcv
                JOIN client c ON c.id = dcv.client_id
                WHERE dcv.is_validated = 0
                  AND dcv.validation_token IS NULL
            ");
            $stmt->execute();
        } catch (Throwable $e) {
            $this->log->warning('FOSSBilling new validation table unavailable, falling back to legacy client fields: ' . $e->getMessage());

            $stmt = $this->pdo->prepare("
                SELECT
                    id AS contact_id,
                    email,
                    custom_1 AS token,
                    NULL AS validation_id,
                    1 AS is_legacy
                FROM client
                WHERE custom_2 = 0
                  AND custom_1 IS NULL
            ");
            $stmt->execute();
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function storeValidationEmailToken(array $row, string $token): bool
    {
        if (!empty($row['validation_id'])) {
            $stmt = $this->pdo->prepare("
                UPDATE domain_contact_validation
                SET validation_token = :token,
                    validation_method = 'email',
                    validation_checked_at = NOW()
                WHERE id = :id
                  AND is_validated = 0
            ");
            $id = (int)$row['validation_id'];
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE client
                SET custom_1 = :token
                WHERE id = :id
            ");
            $id = (int)$row['contact_id'];
        }

        $stmt->execute([
            'token' => $token,
            'id' => $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function getValidationRows(string $registeredAt): array
    {
        $modules = [];
        $candidates = $this->pdo->query('SELECT id, config FROM tld_registrar')
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($candidates as $candidate) {
            $settings = json_decode((string)$candidate['config'], true);
            if (is_array($settings) && \validationRegistryEnabled($settings)) {
                $modules[] = (int)$candidate['id'];
            }
        }
        // Optional exact ccTLD suffixes. The legacy gTLD selector remains
        // unchanged when no suffixes are configured.
        $configured = $this->config['validation_cctlds'] ?? [];
        if (!is_array($configured)) {
            throw new \InvalidArgumentException('validation_cctlds must be an array of ccTLD suffixes.');
        }
        $ccTlds = [];
        foreach ($configured as $suffix) {
            $suffix = is_string($suffix) ? strtolower(trim(trim($suffix), '.')) : '';
            if (!preg_match('/^(?:[a-z0-9-]+\.)*[a-z]{2}$/D', $suffix)) {
                throw new \InvalidArgumentException('validation_cctlds requires an exact ASCII ccTLD suffix.');
            }
            $ccTlds[] = $suffix;
        }
        $ccTlds = array_values(array_unique($ccTlds));
        $scope = [];
        if ($modules !== []) {
            $placeholders = implode(',', array_fill(0, count($modules), '?'));
            $scope[] = "(sd.tld_registrar_id IN ({$placeholders})
                AND CHAR_LENGTH(TRIM(LEADING '.' FROM sd.tld)) > 2)";
        }
        if ($ccTlds !== []) {
            $placeholders = implode(',', array_fill(0, count($ccTlds), '?'));
            $scope[] = "LOWER(TRIM(LEADING '.' FROM sd.tld)) IN ({$placeholders})";
        }
        if ($scope === []) {
            return [];
        }
        $scopeSql = '(' . implode(' OR ', $scope) . ')';
        $scopeParams = array_merge($modules, $ccTlds);

        try {
            // In preview mode, do not even prepare a write statement. This
            // permits strictly read-only connections and avoids side effects.
            if (!defined('NAMINGO_VALIDATION_DRY_RUN')) {
                $stmt = $this->pdo->prepare("
                    INSERT IGNORE INTO domain_contact_validation (
                        client_id,
                        is_validated,
                        validation_checked_at
                    )
                    SELECT DISTINCT
                        sd.client_id,
                        0,
                        CURRENT_TIMESTAMP
                    FROM service_domain sd
                    JOIN tld_registrar tr ON tr.id = sd.tld_registrar_id
                    JOIN client_order co
                      ON co.service_id = sd.id
                     AND co.service_type = 'domain'
                     AND co.status = 'active'
                    JOIN client c ON c.id = sd.client_id
                    LEFT JOIN domain_contact_validation dcv ON dcv.client_id = c.id
                    WHERE sd.registered_at IS NOT NULL
                      AND sd.expires_at > NOW()
                      AND {$scopeSql}
                      AND dcv.id IS NULL
                ");
                if (!defined('NAMINGO_VALIDATION_AUDIT')) {
                    $stmt->execute($scopeParams);
                }
            }

            $preview = defined('NAMINGO_VALIDATION_DRY_RUN');
            $validationId = $preview ? "COALESCE(dcv.id, CONCAT('new:', c.id))" : 'dcv.id';
            $validationJoin = $preview ? 'LEFT JOIN' : 'JOIN';

            $stmt = $this->pdo->prepare("
                SELECT
                    sd.sld,
                    tr.registrar AS assigned_registrar,
                    sd.tld,
                    c.email AS contact_email,
                    dcv.validation_token AS token,
                    sd.id,
                    sd.ns1,
                    sd.ns2,
                    c.id AS client_id,
                    c.email,
                    CASE
                        WHEN sd.action = 'transfer'
                          OR co.config LIKE '%\"action\":\"transfer\"%'
                            THEN COALESCE(co.activated_at, sd.updated_at, sd.registered_at)
                        ELSE sd.registered_at
                    END AS registered_at,
                    sd.expires_at,
                    c.updated_at AS contact_updated_at,
                    CASE
                        WHEN sd.action = 'transfer'
                          OR co.config LIKE '%\"action\":\"transfer\"%'
                            THEN 'transfer_in'
                        ELSE 'registration'
                    END AS trigger_hint,
                    dm.registrant_contact_id,
                    dm.admin_contact_id,
                    dm.tech_contact_id,
                    dm.billing_contact_id,
                    c.company AS contact_company,
                    c.first_name AS contact_first_name,
                    c.last_name AS contact_last_name,
                    c.address_1 AS contact_address1,
                    c.address_2 AS contact_address2,
                    c.city AS contact_city,
                    c.state AS contact_state,
                    c.postcode AS contact_postcode,
                    c.country AS contact_country,
                    c.phone_cc AS contact_phone_cc,
                    c.phone AS contact_phone,
                    {$validationId} AS validation_id,
                    dcv.is_validated AS custom_2,
                    dcv.is_validated AS validation,
                    dcv.validation_checked_at,
                    dcv.validation_method,
                    dcv.validation_token,
                    dcv.validation_log
                FROM service_domain sd
                JOIN tld_registrar tr ON tr.id = sd.tld_registrar_id
                JOIN client_order co
                  ON co.service_id = sd.id
                 AND co.service_type = 'domain'
                 AND co.status = 'active'
                JOIN client c ON c.id = sd.client_id
                {$validationJoin} domain_contact_validation dcv ON dcv.client_id = c.id
                LEFT JOIN domain_meta dm ON dm.domain_id = sd.id
                WHERE sd.registered_at IS NOT NULL
                  AND sd.expires_at > NOW()
                  AND {$scopeSql}
            ");
            $stmt->execute($scopeParams);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log->warning('FOSSBilling contact validation table unavailable, falling back to legacy validation query: ' . $e->getMessage());

            $stmt = $this->pdo->prepare("
                SELECT
                    sd.sld,
                    tr.registrar AS assigned_registrar,
                    sd.tld,
                    c.email AS contact_email,
                    sd.token,
                    sd.id,
                    sd.ns1,
                    sd.ns2,
                    c.id AS client_id,
                    c.email,
                    c.custom_1 AS token,
                    c.custom_2 AS validation,
                    CASE
                        WHEN sd.action = 'transfer'
                          OR co.config LIKE '%\"action\":\"transfer\"%'
                            THEN COALESCE(co.activated_at, sd.updated_at, sd.registered_at)
                        ELSE sd.registered_at
                    END AS registered_at,
                    sd.expires_at,
                    c.updated_at AS contact_updated_at,
                    CASE
                        WHEN sd.action = 'transfer'
                          OR co.config LIKE '%\"action\":\"transfer\"%'
                            THEN 'transfer_in'
                        ELSE 'registration'
                    END AS trigger_hint,
                    dm.registrant_contact_id,
                    dm.admin_contact_id,
                    dm.tech_contact_id,
                    dm.billing_contact_id,
                    c.company AS contact_company,
                    c.first_name AS contact_first_name,
                    c.last_name AS contact_last_name,
                    c.address_1 AS contact_address1,
                    c.address_2 AS contact_address2,
                    c.city AS contact_city,
                    c.state AS contact_state,
                    c.postcode AS contact_postcode,
                    c.country AS contact_country,
                    c.phone_cc AS contact_phone_cc,
                    c.phone AS contact_phone
                FROM service_domain sd
                JOIN tld_registrar tr ON tr.id = sd.tld_registrar_id
                JOIN client_order co
                  ON co.service_id = sd.id
                 AND co.service_type = 'domain'
                 AND co.status = 'active'
                JOIN client c ON sd.client_id = c.id
                LEFT JOIN domain_meta dm ON dm.domain_id = sd.id
                WHERE sd.registered_at IS NOT NULL
                  AND sd.expires_at > NOW()
                  AND {$scopeSql}
            ");
            $stmt->execute($scopeParams);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($rows as &$row) {
            $row['domain_name'] = $this->buildDomainName($row);
            // An explicit ccTLD opt-in takes precedence over the historical
            // gTLD heuristic (including multi-label suffixes such as co.uk).
            $row['validation_email_only'] = in_array(
                strtolower(ltrim((string)$row['tld'], '.')), $ccTlds, true
            );
            $row['registrant_email'] = $row['contact_email'] ?: ($row['email'] ?? null);
            $row['validation'] = (int)($row['validation'] ?? $row['custom_2'] ?? 0);
            $row['verification_key'] = 'foss:' . ($row['validation_id'] ?? $row['client_id']);

            $contact = [
                'company' => (string)($row['contact_company'] ?? ''),
                'first_name' => (string)($row['contact_first_name'] ?? ''),
                'last_name' => (string)($row['contact_last_name'] ?? ''),
                'address1' => (string)($row['contact_address1'] ?? ''),
                'address2' => (string)($row['contact_address2'] ?? ''),
                'city' => (string)($row['contact_city'] ?? ''),
                'state' => (string)($row['contact_state'] ?? ''),
                'postcode' => (string)($row['contact_postcode'] ?? ''),
                'country' => (string)($row['contact_country'] ?? ''),
                'phone_cc' => (string)($row['contact_phone_cc'] ?? ''),
                'phone' => (string)($row['contact_phone'] ?? ''),
                'email' => (string)($row['registrant_email'] ?? ''),
            ];
            $row['registrant_data'] = ['id' => (string)($row['registrant_contact_id'] ?? '')] + $contact;
            $row['contact_data'] = [
                'registrant' => $row['registrant_data'],
                'administrative_id' => (string)($row['admin_contact_id'] ?? ''),
                'technical_id' => (string)($row['tech_contact_id'] ?? ''),
                'billing_id' => (string)($row['billing_contact_id'] ?? ''),
            ];
        }
        unset($row);

        return $rows;
    }

    public function getOrCreateValidationToken(array $row): string
    {
        $existingToken = $row['token']
            ?? $row['validation_token']
            ?? $row['validation_log']
            ?? null;

        if (empty($row['force_new_token']) && !empty($existingToken)) {
            return (string)$existingToken;
        }

        $token = bin2hex(random_bytes(32));

        if (!empty($row['validation_id'])) {
            $stmt = $this->pdo->prepare("
                UPDATE domain_contact_validation
                SET is_validated = 0,
                    validation_token = :token,
                    validation_method = 'email',
                    validation_checked_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                'token' => $token,
                'id' => $row['validation_id'],
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE client
                SET custom_1 = :token,
                    custom_2 = 0
                WHERE id = :id
            ");
            $stmt->execute([
                'token' => $token,
                'id' => $row['client_id'],
            ]);
        }

        return $token;
    }

    public function getValidationUrl(string $token): string
    {
        $baseUrl = !empty($this->config['contact_uri'])
            ? $this->config['contact_uri']
            : $this->config['registrar_url'];

        return rtrim($baseUrl, '/') . '/validation?token=' . urlencode($token);
    }

    public function updateValidationNameservers(array $row, string $ns1, string $ns2): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE service_domain
            SET ns1 = :ns1,
                ns2 = :ns2
            WHERE id = :id
        ");
        $stmt->execute([
            'ns1' => $ns1,
            'ns2' => $ns2,
            'id' => $row['id'],
        ]);
    }

    public function updateValidationStatus(array $row): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE service_domain
            SET locked = 1,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute(['id' => $row['id']]);
    }

    public function markValidationMigrated(array $row): void
    {
        if (!empty($row['validation_id'])) {
            $stmt = $this->pdo->prepare("
                UPDATE domain_contact_validation
                SET is_validated = 1,
                    validation_checked_at = NOW(),
                    validation_method = 'migration_cutoff',
                    validation_token = NULL
                WHERE id = :id
            ");
            $stmt->execute([
                'id' => $row['validation_id'],
            ]);
            return;
        }

        $stmt = $this->pdo->prepare("
            UPDATE client
            SET custom_2 = 1,
                custom_1 = NULL
            WHERE id = :id
        ");
        $stmt->execute([
            'id' => $row['client_id'],
        ]);
    }

    public function markValidationReminderSent(array $row, mixed $eppResult): void
    {
        if (empty($row['validation_id'])) {
            return;
        }

        $eppResultValue = is_scalar($eppResult)
            ? (string)$eppResult
            : json_encode($eppResult, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $stmt = $this->pdo->prepare("
            UPDATE domain_contact_validation
            SET validation_checked_at = NOW(),
                validation_method = 'email',
                validation_log = :validation_log
            WHERE id = :id
        ");
        $stmt->execute([
            'validation_log' => $eppResultValue,
            'id' => $row['validation_id'],
        ]);
    }

    public function getEppConfiguration(string $domain): array
    {
        $tld = \getLastTldFromDomain($domain);
        $registrar = strtoupper(\getRegistryExtensionByTld($tld));
        $pdo = $this->getFossPdo();

        try {
            $stmt = $pdo->prepare("
                SELECT DISTINCT tr.id, tr.config
                FROM service_domain sd
                JOIN tld_registrar tr ON tr.id = sd.tld_registrar_id
                WHERE LOWER(CONCAT(sd.sld, '.', TRIM(LEADING '.' FROM sd.tld))) = LOWER(:domain)
            ");
            $stmt->execute(['domain' => rtrim($domain, '.')]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1) {
                throw new \RuntimeException("Missing or ambiguous FOSSBilling registrar for {$domain}");
            }
            $row = $rows[0];

            $config = json_decode($row['config'] ?? '', true);
            if (!is_array($config)) {
                $err = json_last_error_msg();
                throw new \RuntimeException("Registrar config is empty/invalid JSON ({$err})");
            }

            if (empty($config)) {
                throw new \RuntimeException("Registrar config is empty: {$registrar}");
            }

            return [
                'backend' => 'FOSS',
                'registrar' => $registrar,
                'registrar_id' => (int)$row['id'],
                'config' => $config,
            ];
        } catch (\Throwable $e) {
            $this->log->error('FOSSBilling registrar config error: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getEppConfigurations(): array
    {
        $pdo = $this->getFossPdo();
        $stmt = $pdo->query("
            SELECT id, registrar, config
            FROM tld_registrar
            WHERE config IS NOT NULL
              AND config <> ''
            ORDER BY id
        ");

        $result = [];
        $seen = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $eppConfig = json_decode($row['config'] ?? '', true);

            if (!is_array($eppConfig) || empty($eppConfig)) {
                $this->log->warning(
                    'Skipping invalid EPP configuration for FOSSBilling registrar ID '
                    . (int)$row['id']
                );
                continue;
            }

            if (
                empty($eppConfig['host'])
                || empty($eppConfig['clid'])
                || empty($eppConfig['pw'])
                || empty($eppConfig['local_cert'])
                || empty($eppConfig['local_pk'])
            ) {
                continue;
            }

            $registrar = trim((string)($row['registrar'] ?? 'namingo'));
            if ($registrar === '') {
                $registrar = 'namingo';
            }

            $key = strtolower($registrar)
                . '|' . strtolower((string)$eppConfig['host'])
                . '|' . (int)($eppConfig['port'] ?? 700)
                . '|' . (string)$eppConfig['clid'];

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $result[] = [
                'backend' => 'FOSS',
                'registrar' => $registrar,
                'registrar_id' => (int)$row['id'],
                'config' => $eppConfig,
            ];
        }

        return $result;
    }

    public function createUrsTicket(string $domain, string $provider, string $date): bool
    {
        $parts = explode('.', $domain);
        $domainName = $parts[0];

        $stmt = $this->pdo->prepare("SELECT sld, tld, client_id FROM service_domain WHERE sld = ?");
        $stmt->execute([$domainName]);
        $domainResult = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$domainResult) {
            $this->log->error('Domain ' . $domain . ' does not exists in registry');
            return false;
        }

        $clientId = $domainResult['client_id'];
        $currentDateTime = date('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare("INSERT INTO support_ticket (support_helpdesk_id, client_id, priority, subject, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([1, $clientId, 100, 'New URS case for ' . $domain, 'on_hold', $currentDateTime, $currentDateTime]);

        $supportTicketId = $this->pdo->lastInsertId();
        $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $stmt = $this->pdo->prepare("INSERT INTO support_ticket_message (support_ticket_id, client_id, admin_id, content, attachment, ip, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$supportTicketId, null, 1, 'New URS case for ' . $domain . ' submitted by ' . $provider . ' on ' . $date . '. Please act accordingly', null, $clientIp, $currentDateTime, $currentDateTime]);

        $ticketId = $this->pdo->lastInsertId();
        $this->log->info("Created support ticket ID $ticketId for domain $domain.");
        return true;
    }

    public function getErrpDomains(): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id AS domain_id,
                   CONCAT(sld, '.', tld) AS domain_name,
                   expires_at,
                   contact_email AS email
            FROM service_domain
            WHERE DATE(expires_at) BETWEEN DATE_SUB(CURDATE(), INTERVAL 5 DAY)
                                       AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
        ");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasErrpNotification(
        int $domainId,
        string $type,
        string $expirationDate
    ): bool
    {
        $stmt = $this->pdo->prepare("
            SELECT 1
            FROM domain_registrar_notification
            WHERE domain_id = ?
              AND type = ?
              AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.expires_at')) = ?
            LIMIT 1
        ");
        $stmt->execute([$domainId, $type, $expirationDate]);

        return (bool)$stmt->fetchColumn();
    }

    public function storeErrpNotification(array $data): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO domain_registrar_notification
                (domain_id, domain, type, recipient, subject, body, metadata, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $data['domain_id'],
            $data['domain'],
            $data['type'],
            $data['recipient'],
            $data['subject'],
            $data['body'],
            json_encode(
                $data['metadata'],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            $data['sent_at'],
        ]);
    }

    public function getExpiredDomains(
        int $limit = 500,
        int $afterId = 0
    ): array
    {
        $limit = max(1, min($limit, 1000));
        $stmt = $this->pdo->prepare("
            SELECT sd.*
            FROM service_domain sd
            WHERE NOW() > sd.expires_at
              AND sd.id > :after_id
              AND sd.registered_at IS NOT NULL
              AND EXISTS (
                    SELECT 1
                    FROM client_order co
                    WHERE co.service_id = sd.id
                      AND co.service_type = 'domain'
                      AND co.status = 'active'
              )
            ORDER BY sd.id ASC
            LIMIT :limit
        ");
        $stmt->bindValue(':after_id', max(0, $afterId), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['domain_name'] = $this->buildDomainName($row);
            $row['nameservers'] = array_values(array_filter([
                $row['ns1'] ?? null,
                $row['ns2'] ?? null,
                $row['ns3'] ?? null,
                $row['ns4'] ?? null,
            ], static fn ($value): bool => trim((string)$value) !== ''));
            $row['errp_active'] = true;
        }
        unset($row);

        return $rows;
    }

    public function getExpiredDomainPurgeCandidates(
        string $expiredBefore,
        int $limit = 500,
        int $afterId = 0
    ): array {
        $limit = max(1, min($limit, 1000));
        $stmt = $this->pdo->prepare("
            SELECT sd.*
            FROM service_domain sd
            WHERE sd.expires_at <= :expired_before
              AND sd.id > :after_id
            ORDER BY sd.id ASC
            LIMIT :limit
        ");
        $stmt->bindValue(':expired_before', $expiredBefore);
        $stmt->bindValue(':after_id', max(0, $afterId), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['domain_name'] = $this->buildDomainName($row);
        }
        unset($row);

        return $rows;
    }

    protected function deleteExpiredDomainData(
        array $row,
        string $domain,
        string $purgedAt
    ): bool {
        $stmt = $this->pdo->prepare("
            UPDATE client_order
            SET canceled_at = COALESCE(canceled_at, :canceled_at),
                status = 'cancelled',
                reason = CASE
                    WHEN reason IS NULL OR reason = '' THEN 'domain deleted at registry'
                    ELSE reason
                END
            WHERE service_id = :service_id
              AND service_type = 'domain'
              AND status <> 'cancelled'
        ");
        $stmt->execute([
            'canceled_at' => $purgedAt,
            'service_id' => (int)$row['id'],
        ]);

        $stmt = $this->pdo->prepare("
            DELETE FROM service_domain
            WHERE id = :id
              AND expires_at = :expires_at
        ");
        $stmt->execute([
            'id' => (int)$row['id'],
            'expires_at' => (string)$row['expires_at'],
        ]);

        return $stmt->rowCount() === 1;
    }

    public function getErrpDnsDomain(int $domainId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT sd.*,
                   COALESCE((
                       SELECT co.status
                       FROM client_order co
                       WHERE co.service_id = sd.id
                         AND co.service_type = 'domain'
                       ORDER BY co.id DESC
                       LIMIT 1
                   ), '') AS billing_status,
                   EXISTS (
                       SELECT 1
                       FROM client_order active_order
                       WHERE active_order.service_id = sd.id
                         AND active_order.service_type = 'domain'
                         AND active_order.status = 'active'
                   ) AS errp_active
            FROM service_domain sd
            WHERE sd.id = :id
            LIMIT 1
        ");
        $stmt->execute(['id' => $domainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $row['domain_name'] = $this->buildDomainName($row);
        $row['nameservers'] = array_values(array_filter([
            $row['ns1'] ?? null,
            $row['ns2'] ?? null,
            $row['ns3'] ?? null,
            $row['ns4'] ?? null,
        ], static fn ($value): bool => trim((string)$value) !== ''));
        $row['errp_active'] = (bool)$row['errp_active'];

        return $row;
    }

    private function buildDomainName(array $row): string
    {
        $sld = rtrim((string)$row['sld'], '.');
        $tld = (string)$row['tld'];

        return $sld . (str_starts_with($tld, '.') ? $tld : '.' . $tld);
    }

    public function updateErrpDomainNameservers(
        array $row,
        array $nameservers
    ): void
    {
        $nameservers = array_pad(
            array_slice(array_values($nameservers), 0, 4),
            4,
            null
        );
        $stmt = $this->pdo->prepare("
            UPDATE service_domain
            SET ns1 = :ns1,
                ns2 = :ns2,
                ns3 = :ns3,
                ns4 = :ns4
            WHERE id = :id
        ");
        $stmt->execute([
            'ns1' => $nameservers[0],
            'ns2' => $nameservers[1],
            'ns3' => $nameservers[2],
            'ns4' => $nameservers[3],
            'id' => $row['id'],
        ]);
    }

    private function getFossPdo(): PDO
    {
        if ($this->fossPdo instanceof PDO) {
            return $this->fossPdo;
        }

        require_once '/var/www/load.php';
        $di = include '/var/www/di.php';

        $dbConfig = \FOSSBilling\Config::getProperty('db', []);
        $dsn = 'mysql:host=' . $dbConfig['host'] . ';port=' . $dbConfig['port'] . ';dbname=' . $dbConfig['name'] . ';charset=utf8mb4';

        $this->fossPdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password']);
        $this->fossPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $this->fossPdo;
    }
}
