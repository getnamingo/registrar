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

final class LOOM extends AbstractDriver
{
    protected function notificationTable(): string
    {
        return 'domain_registrar_notification';
    }

    public function getTransferRegistrant(string $domain): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT
                s.id AS domain_id,
                s.service_name AS domain_name,
                COALESCE(
                    NULLIF(
                        JSON_UNQUOTE(JSON_EXTRACT(s.config, '$.contacts.registrant.email')),
                        ''
                    ),
                    uc.email,
                    u.email
                ) AS email,
                COALESCE(
                    NULLIF(
                        JSON_UNQUOTE(JSON_EXTRACT(s.config, '$.contacts.registrant.name')),
                        ''
                    ),
                    'Registered Name Holder'
                ) AS registrant_name
            FROM services s
            LEFT JOIN users u ON u.id = s.user_id
            LEFT JOIN users_contact uc
                ON uc.user_id = s.user_id
               AND uc.type = 'owner'
            WHERE s.type = 'domain'
              AND LOWER(s.service_name) = LOWER(:domain)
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
                s.id AS domain_id,
                s.service_name AS domain_name,
                s.registered_at AS creation_date,
                s.expires_at,

                COALESCE(
                    NULLIF(
                        JSON_UNQUOTE(
                            JSON_EXTRACT(
                                s.config,
                                '$.contacts.registrant.email'
                            )
                        ),
                        ''
                    ),
                    uc.email,
                    u.email
                ) AS email,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.name'
                        )
                    ),
                    ''
                ) AS registrant_name,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.org'
                        )
                    ),
                    ''
                ) AS registrant_organization,

                CONCAT_WS(
                    ', ',
                    NULLIF(
                        JSON_UNQUOTE(
                            JSON_EXTRACT(
                                s.config,
                                '$.contacts.registrant.street1'
                            )
                        ),
                        ''
                    ),
                    NULLIF(
                        JSON_UNQUOTE(
                            JSON_EXTRACT(
                                s.config,
                                '$.contacts.registrant.street2'
                            )
                        ),
                        ''
                    )
                ) AS registrant_street,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.city'
                        )
                    ),
                    ''
                ) AS registrant_city,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.sp'
                        )
                    ),
                    ''
                ) AS registrant_state,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.pc'
                        )
                    ),
                    ''
                ) AS registrant_postal_code,

                COALESCE(
                    UPPER(
                        JSON_UNQUOTE(
                            JSON_EXTRACT(
                                s.config,
                                '$.contacts.registrant.cc'
                            )
                        )
                    ),
                    ''
                ) AS registrant_country,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.voice'
                        )
                    ),
                    ''
                ) AS registrant_phone,

                COALESCE(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            s.config,
                            '$.contacts.registrant.email'
                        )
                    ),
                    ''
                ) AS registrant_email,

                COALESCE(
                    (
                        SELECT GROUP_CONCAT(
                            j.status
                            ORDER BY j.ord
                            SEPARATOR ', '
                        )
                        FROM JSON_TABLE(
                            COALESCE(s.config, '{}'),
                            '$.status[*]'
                            COLUMNS (
                                ord FOR ORDINALITY,
                                status VARCHAR(64) PATH '$'
                            )
                        ) AS j
                    ),
                    'ok'
                ) AS domain_statuses,

                COALESCE(
                    (
                        SELECT GROUP_CONCAT(
                            j.nameserver
                            ORDER BY j.ord
                            SEPARATOR ', '
                        )
                        FROM JSON_TABLE(
                            COALESCE(s.config, '{}'),
                            '$.nameservers[*]'
                            COLUMNS (
                                ord FOR ORDINALITY,
                                nameserver VARCHAR(255) PATH '$'
                            )
                        ) AS j
                    ),
                    ''
                ) AS nameservers,

                COALESCE(
                    (
                        SELECT GROUP_CONCAT(
                            CONCAT(
                                'keyTag=', j.keytag,
                                ', algorithm=', j.algorithm,
                                ', digestType=', j.digesttype,
                                ', digest=', j.digest
                            )
                            ORDER BY j.ord
                            SEPARATOR '\n'
                        )
                        FROM JSON_TABLE(
                            COALESCE(s.config, '{}'),
                            '$.dnssec.ds_records[*]'
                            COLUMNS (
                                ord FOR ORDINALITY,
                                keytag VARCHAR(32) PATH '$.keytag',
                                algorithm VARCHAR(32) PATH '$.alg',
                                digesttype VARCHAR(32) PATH '$.digesttype',
                                digest TEXT PATH '$.digest'
                            )
                        ) AS j
                    ),
                    ''
                ) AS dnssec_elements

            FROM services s

            LEFT JOIN users u
                ON u.id = s.user_id

            LEFT JOIN users_contact uc
                ON uc.user_id = s.user_id
               AND uc.type = 'owner'

            WHERE s.type = 'domain'
              AND s.status = 'active'
              AND YEAR(s.registered_at) < :year
              AND (
                    (
                        MONTH(s.registered_at) = :month
                        AND DAY(s.registered_at) = :day
                    )
                    OR (
                        :include_feb29 = 1
                        AND MONTH(s.registered_at) = 2
                        AND DAY(s.registered_at) = 29
                    )
                  )
        ");

        $stmt->execute([
            'year' => $year,
            'month' => $month,
            'day' => $day,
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
        $stmt = $this->pdo->prepare("
            SELECT
                u.id AS contact_id,
                COALESCE(uc.email, u.email) AS email,
                u.validation_log AS token,
                NULL AS validation_id,
                0 AS is_legacy
            FROM users u
            LEFT JOIN users_contact uc
              ON uc.user_id = u.id AND uc.type = 'owner'
            WHERE (u.validation = 0 OR u.validation IS NULL)
              AND u.validation_log IS NULL
        ");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function storeValidationEmailToken(array $row, string $token): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET validation_log = :token
            WHERE id = :id
              AND (validation = 0 OR validation IS NULL)
        ");
        $stmt->execute([
            'token' => $token,
            'id' => (int)$row['contact_id'],
        ]);

        return $stmt->rowCount() > 0;
    }

    public function getValidationRows(string $registeredAt): array
    {
        $stmt = $this->pdo->prepare("
            SELECT
                s.id AS id,
                s.service_name AS service_name,
                s.config AS config,
                CASE WHEN LOWER(SUBSTRING_INDEX(COALESCE(o.service_type, ''), '.', -1)) = 'transfer'
                    THEN COALESCE(s.created_at, o.paid_at, s.registered_at)
                    ELSE s.registered_at END AS registered_at,
                s.expires_at AS expires_at,
                s.updated_at AS contact_updated_at,
                u.id AS user_id,
                u.validation AS validation,
                u.validation_stamp AS validation_stamp,
                u.validation_log AS validation_log,
                COALESCE(uc.email, u.email) AS email,
                CASE WHEN LOWER(SUBSTRING_INDEX(COALESCE(o.service_type, ''), '.', -1)) = 'transfer'
                    THEN 'transfer_in' ELSE 'registration' END AS trigger_hint
            FROM services s
            JOIN users u ON u.id = s.user_id
            LEFT JOIN orders o ON o.id = s.order_id
            LEFT JOIN users_contact uc
              ON uc.user_id = u.id AND uc.type = 'owner'
            WHERE s.type = 'domain'
              AND s.status = 'active'
              AND s.registered_at IS NOT NULL
              AND s.expires_at > NOW()
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['domain_name'] = $row['service_name'];
            $config = json_decode((string)($row['config'] ?? ''), true);
            $contacts = is_array($config['contacts'] ?? null) ? $config['contacts'] : [];
            $registrant = is_array($contacts['registrant'] ?? null) ? $contacts['registrant'] : [];
            if (empty($registrant['email'])) {
                $registrant['email'] = $row['email'];
            }
            $contacts['registrant'] = $registrant;
            $row['registrant_email'] = $registrant['email'] ?? $row['email'];
            $row['validation'] = (int)($row['validation'] ?? 0);
            $row['verification_key'] = 'loom:' . $row['user_id'];
            $row['registrant_data'] = $registrant;
            $row['contact_data'] = $contacts;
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

        if (empty($row['user_id'])) {
            throw new \RuntimeException('LOOM user_id is missing for validation token creation.');
        }

        $token = bin2hex(random_bytes(32));
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET validation = 0,
                validation_stamp = NOW(3),
                validation_log = :token
            WHERE id = :user_id
        ");
        $stmt->execute([
            'token' => $token,
            'user_id' => $row['user_id'],
        ]);

        return $token;
    }

    public function getValidationUrl(string $token): string
    {
        $baseUrl = !empty($this->config['contact_uri'])
            ? $this->config['contact_uri']
            : $this->config['registrar_url'];

        return rtrim($baseUrl, '/') . '/validation/' . urlencode($token);
    }

    public function updateValidationNameservers(array $row, string $ns1, string $ns2): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE services
            SET config = JSON_SET(
                COALESCE(config, JSON_OBJECT()),
                '$.nameservers',
                JSON_ARRAY(:ns1, :ns2)
            )
            WHERE id = :id
        ");
        $stmt->execute([
            'ns1' => trim($ns1),
            'ns2' => trim($ns2),
            'id' => $row['id'],
        ]);
    }

    public function updateValidationStatus(array $row): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE services
            SET config = JSON_SET(
                    COALESCE(config, JSON_OBJECT()),
                    '$.status',
                    JSON_ARRAY('clientHold')
                ),
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'id' => $row['id'],
        ]);
    }

    public function markValidationMigrated(array $row): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET validation = 1,
                validation_stamp = NOW(3),
                validation_log = NULL
            WHERE id = :user_id
        ");
        $stmt->execute([
            'user_id' => $row['user_id'],
        ]);
    }

    public function markValidationReminderSent(array $row, mixed $eppResult): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET validation_stamp = NOW()
            WHERE id = :uid
        ");
        $stmt->execute(['uid' => $row['user_id']]);
    }

    public function getEppConfiguration(string $domain): array
    {
        $tld = \getLastTldFromDomain($domain);
        $registrar = \getRegistryExtensionByTld($tld);
        $tldKey = '.' . ltrim(strtolower($tld), '.');

        try {
            $stmt = $this->pdo->prepare("
                SELECT id, name, api_endpoint, credentials
                FROM providers
                WHERE type = 'domain'
                  AND status IN ('active', 'testing')
                  AND (
                        tld = :tld_plain
                     OR tld = :tld_dot
                     OR pricing LIKE :pricing_tld
                  )
                LIMIT 1
            ");
            $stmt->execute([
                ':tld_plain' => ltrim($tldKey, '.'),
                ':tld_dot' => $tldKey,
                ':pricing_tld' => '%' . $tldKey . '%',
            ]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \RuntimeException("LOOM provider not found for TLD: {$tldKey}");
            }

            $credentials = json_decode($row['credentials'] ?? '', true);
            if (!is_array($credentials)) {
                $err = json_last_error_msg();
                throw new \RuntimeException("LOOM provider credentials are empty/invalid JSON ({$err})");
            }

            $endpoint = trim($row['api_endpoint'] ?? '');
            if ($endpoint === '') {
                throw new \RuntimeException("LOOM provider API endpoint is empty for TLD: {$tldKey}");
            }

            if (!str_contains($endpoint, '://')) {
                $endpoint = 'ssl://' . $endpoint;
            }

            $parts = parse_url($endpoint);
            $host = $parts['host'] ?? '';
            $port = (int)($parts['port'] ?? 700);

            if ($host === '') {
                throw new \RuntimeException("LOOM provider API endpoint is invalid: {$row['api_endpoint']}");
            }

            $config = [
                'host' => $host,
                'port' => $port,
                'tls_version' => !empty($credentials['ssl']) ? '1' : '0',
                'verify_peer' => !empty($credentials['verify_peer']) ? '1' : '0',
                'local_cert' => $credentials['cert_file'] ?? '',
                'local_pk' => $credentials['key_file'] ?? '',
                'cafile' => $credentials['cafile'] ?? '',
                'passphrase' => $credentials['passphrase'] ?? '',
                'clid' => $credentials['auth']['username'] ?? '',
                'pw' => $credentials['auth']['password'] ?? '',
                'registrarprefix' => $credentials['prefix'] ?? 'epp',
                'login_extensions' => $credentials['login_extensions'] ?? '',
            ];

            return [
                'backend' => 'LOOM',
                'registrar' => $registrar,
                'registrar_id' => (int)$row['id'],
                'config' => $config,
            ];
        } catch (\Throwable $e) {
            $this->log->error('LOOM provider config error: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getEppConfigurations(): array
    {
        $stmt = $this->pdo->query("
            SELECT id, name, tld, api_endpoint, credentials, pricing
            FROM providers
            WHERE type = 'domain'
              AND status IN ('active', 'testing')
            ORDER BY id
        ");

        $result = [];
        $seen = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $credentials = json_decode($row['credentials'] ?? '', true);
            if (!is_array($credentials)) {
                continue;
            }

            $endpoint = trim((string)($row['api_endpoint'] ?? ''));
            if ($endpoint === '') {
                continue;
            }

            if (!str_contains($endpoint, '://')) {
                $endpoint = 'ssl://' . $endpoint;
            }

            $parts = parse_url($endpoint);
            $host = $parts['host'] ?? '';
            $port = (int)($parts['port'] ?? 700);

            if ($host === '') {
                continue;
            }

            $tld = trim((string)($row['tld'] ?? ''));

            if ($tld === '') {
                $pricing = json_decode($row['pricing'] ?? '', true);
                if (is_array($pricing)) {
                    foreach (array_keys($pricing) as $candidate) {
                        if (is_string($candidate) && trim($candidate) !== '') {
                            $tld = $candidate;
                            break;
                        }
                    }
                }
            }

            $registrar = $tld !== ''
                ? \getRegistryExtensionByTld($tld)
                : 'namingo';

            $eppConfig = [
                'host' => $host,
                'port' => $port,
               'tls_version' => !empty($credentials['ssl']) ? '1' : '0',
                'verify_peer' => !empty($credentials['verify_peer']) ? '1' : '0',
                'local_cert' => $credentials['cert_file'] ?? '',
                'local_pk' => $credentials['key_file'] ?? '',
                'cafile' => $credentials['cafile'] ?? '',
                'passphrase' => $credentials['passphrase'] ?? '',
                'clid' => $credentials['auth']['username'] ?? '',
                'pw' => $credentials['auth']['password'] ?? '',
                'registrarprefix' => $credentials['prefix'] ?? 'epp',
                'login_extensions' => $credentials['login_extensions'] ?? '',
            ];

            if (
               empty($eppConfig['clid'])
                || empty($eppConfig['pw'])
                || empty($eppConfig['local_cert'])
                || empty($eppConfig['local_pk'])
            ) {
                continue;
            }

            $key = strtolower($registrar)
                . '|' . strtolower($host)
                . '|' . $port
                . '|' . (string)$eppConfig['clid'];

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $result[] = [
                'backend' => 'LOOM',
                'registrar' => $registrar,
               'registrar_id' => (int)$row['id'],
                'config' => $eppConfig,
            ];
        }

        return $result;
    }

    public function createUrsTicket(string $domain, string $provider, string $date): bool
    {
        $stmt = $this->pdo->prepare("SELECT user_id FROM services WHERE service_name = ? AND type = 'domain' AND status = 'active' LIMIT 1");
        $stmt->execute([$domain]);
        $svc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$svc || empty($svc['user_id'])) {
            $this->log->error('Domain ' . $domain . ' does not exist or is not active in LOOM services');
            return false;
        }

        $userId = (int)$svc['user_id'];
        $categoryId = (int)($this->config['loom']['support_category_id'] ?? 2);
        $subject = 'New URS case for ' . $domain;
        $message = 'New URS case for ' . $domain . ' submitted by ' . $provider . ' on ' . $date . '. Please review and act accordingly.';

        $stmt = $this->pdo->prepare("
            INSERT INTO support_tickets (user_id, category_id, subject, message, status, priority)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$userId, $categoryId, $subject, $message, 'Open', 'High']);

        $ticketId = $this->pdo->lastInsertId();
        $this->log->info("Created LOOM support ticket ID $ticketId for domain $domain (user_id=$userId).");
        return true;
    }

    public function getErrpDomains(): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id AS domain_id,
                   service_name AS domain_name,
                   expires_at,
                   JSON_UNQUOTE(JSON_EXTRACT(config, '$.contacts.registrant.email')) AS email
            FROM services
            WHERE type = 'domain'
              AND status IN ('active', 'expired')
              AND DATE(expires_at) BETWEEN DATE_SUB(CURDATE(), INTERVAL 5 DAY)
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
            SELECT *
            FROM services
            WHERE type = 'domain'
              AND status IN ('active', 'expired')
              AND NOW() > expires_at
              AND id > :after_id
            ORDER BY id ASC
            LIMIT :limit
        ");
        $stmt->bindValue(':after_id', max(0, $afterId), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['domain_name'] = $row['service_name'];
            $serviceConfig = json_decode((string)($row['config'] ?? ''), true);
            $row['nameservers'] = is_array($serviceConfig['nameservers'] ?? null)
                ? array_values($serviceConfig['nameservers'])
                : [];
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
            SELECT *
            FROM services
            WHERE type = 'domain'
              AND expires_at <= :expired_before
              AND id > :after_id
            ORDER BY id ASC
            LIMIT :limit
        ");
        $stmt->bindValue(':expired_before', $expiredBefore);
        $stmt->bindValue(':after_id', max(0, $afterId), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['domain_name'] = $row['service_name'];
        }
        unset($row);

        return $rows;
    }

    protected function deleteExpiredDomainData(
        array $row,
        string $domain,
        string $purgedAt
    ): bool {
        $orderId = (int)($row['order_id'] ?? 0);

        if ($orderId > 0) {
            $stmt = $this->pdo->prepare("
                UPDATE orders
                SET status = 'inactive'
                WHERE id = :id
                  AND service_type = 'domain'
                  AND status IN ('active', 'pending')
            ");
            $stmt->execute(['id' => $orderId]);
        }

        $stmt = $this->pdo->prepare("
            DELETE FROM domain_contact_map
            WHERE domain_id = :domain_id
        ");
        $stmt->execute(['domain_id' => (int)$row['id']]);

        $stmt = $this->pdo->prepare("
            DELETE FROM services
            WHERE id = :id
              AND type = 'domain'
              AND LOWER(service_name) = LOWER(:domain)
              AND expires_at = :expires_at
        ");
        $stmt->execute([
            'id' => (int)$row['id'],
            'domain' => $domain,
            'expires_at' => (string)$row['expires_at'],
        ]);

        return $stmt->rowCount() === 1;
    }

    public function getErrpDnsDomain(int $domainId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT *
            FROM services
            WHERE id = :id
              AND type = 'domain'
            LIMIT 1
        ");
        $stmt->execute(['id' => $domainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $serviceConfig = json_decode((string)($row['config'] ?? ''), true);
        $row['domain_name'] = $row['service_name'];
        $row['nameservers'] = is_array($serviceConfig['nameservers'] ?? null)
            ? array_values($serviceConfig['nameservers'])
            : [];
        $row['errp_active'] = in_array(
            (string)$row['status'],
            ['active', 'expired'],
            true
        );

        return $row;
    }

    public function updateErrpDomainNameservers(
        array $row,
        array $nameservers
    ): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE services
            SET config = JSON_SET(
                COALESCE(config, JSON_OBJECT()),
                '$.nameservers', JSON_EXTRACT(:nameservers, '$')
            )
            WHERE id = :id AND type = 'domain'
        ");
        $stmt->execute([
            'nameservers' => json_encode(
                array_values($nameservers),
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'id' => $row['id'],
        ]);
    }
}
