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

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class ONE extends AbstractDriver
{
    /** @var array<string, string|null> Registry for the transfer events in this batch. */
    private array $transferRegistries = [];

    protected function notificationTable(): string
    {
        return 'one_registrar_notifications';
    }

    public function getWdrpDomains(string $currentDate): array
    {
        $year = substr($currentDate, 0, 4);
        $anniversaries = [substr($currentDate, 5)];
        if ($anniversaries === ['02-28'] && !checkdate(2, 29, (int)$year)) {
            $anniversaries[] = '02-29';
        }

        $stmt = $this->pdo->query("
            SELECT o.object_name AS domain_name, f.automation_id AS domain_id,
                   f.creation_date, f.registrar_expires_at AS expires_at,
                   f.registrant_name, f.registrant_organization, f.registrant_street, f.registrant_city,
                   f.registrant_state, f.registrant_postal_code, f.registrant_country,
                   f.registrant_phone, f.registrant_email,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.status')) AS domain_statuses,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.nameservers')) AS nameservers,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.secureDNS')) AS dnssec_elements
            FROM object_ownership o
            JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND t.escrow_required = TRUE
            LEFT JOIN one_registration_feed f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active'
            ORDER BY o.object_name
        ");

        $matches = [];
        $previous = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $name = $row['domain_name'];
            if ($name === $previous || $row['domain_id'] === null || $row['creation_date'] === null) {
                throw new RuntimeException("Missing or ambiguous ONE registration data for {$name}.");
            }
            if (substr($row['creation_date'], 0, 4) < $year && $row['expires_at'] >= $currentDate
                && in_array(substr($row['creation_date'], 5, 5), $anniversaries, true)) {
                $matches[] = $row;
            }
            $previous = $name;
        }

        return $matches;
    }

    public function hasRdrpNotification(int $domainId, int $year): bool
    {
        $table = $this->notificationTable();
        $stmt = $this->pdo->prepare("
            SELECT 1 FROM {$table}
            WHERE domain_id = ? AND type = 'rdrp'
                AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.notice_year')) = ?
            LIMIT 1
        ");
        $stmt->execute([$domainId, (string)$year]);

        return (bool)$stmt->fetchColumn();
    }

    public function storeRdrpNotification(array $data): void
    {
        $metadata = $data['metadata'];
        $sentAt = new DateTimeImmutable($data['sent_at'], new DateTimeZone('UTC'));
        $windowEnd = $sentAt->modify('+7 days');
        $year = (int)$sentAt->format('Y');
        // The existing job can send January reminders during the previous December.
        if ((int)$windowEnd->format('Y') > $year
            && substr($metadata['creation_date'], 5, 5) <= $windowEnd->format('m-d')) {
            $year++;
        }
        $metadata['notice_year'] = $year;

        $table = $this->notificationTable();
        $stmt = $this->pdo->prepare("
            INSERT INTO {$table} (domain_id, domain, type, recipient, subject, body, metadata, sent_at)
            VALUES (?, ?, 'rdrp', ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['domain_id'], $data['domain'], $data['recipient'], $data['subject'],
            $data['body'], json_encode($metadata, JSON_THROW_ON_ERROR), $data['sent_at'],
        ]);
    }

    public function getEppConfigurations(): array
    {
        $configured = $this->config['one']['poll_accounts'] ?? [];
        if (!is_array($configured)) {
            throw new RuntimeException('ONE poll_accounts must be keyed by ONE registry ID.');
        }

        $accounts = [];
        $registrarIds = [];
        $queues = [];
        $registry = $this->pdo->prepare('SELECT id FROM registries WHERE id = ?');

        foreach ($configured as $registryId => $account) {
            $id = (int)($account['registrar_id'] ?? 0);
            $registrar = trim((string)($account['registrar'] ?? ''));
            $settings = $account['config'] ?? [];
            $host = trim((string)($settings['host'] ?? ''));
            $clid = trim((string)($settings['clid'] ?? ''));
            if (!is_string($registryId) || $registryId === '' || $id < 1 || isset($registrarIds[$id])
                || $registrar === '' || $host === '' || $clid === ''
                || empty($settings['pw']) || empty($settings['local_cert']) || empty($settings['local_pk'])) {
                throw new RuntimeException('Invalid ONE poll account or duplicate registrar_id.');
            }

            $registry->execute([$registryId]);
            $exists = $registry->fetchColumn() !== false;
            $registry->closeCursor();
            if (!$exists) {
                throw new RuntimeException('Unknown ONE registry ID for poll account.');
            }

            $settings['host'] = $host;
            $settings['clid'] = $clid;
            $queue = strtolower($host) . '|' . (int)($settings['port'] ?? 700) . '|' . $clid;
            if (isset($queues[$queue])) {
                throw new RuntimeException('Configure each ONE EPP poll queue only once.');
            }
            $queues[$queue] = true;
            $registrarIds[$id] = true;
            $accounts[] = [
                'registry_id' => $registryId,
                'registrar_id' => $id,
                'registrar' => $registrar,
                'config' => $settings,
            ];
        }

        return $accounts;
    }

    public function getPendingTransferPollNotifications(int $limit = 500): array
    {
        $this->transferRegistries = [];
        $accounts = $this->getEppConfigurations();
        if ($accounts === []) {
            return [];
        }

        $selects = [];
        $params = [];
        foreach ($accounts as $account) {
            $settings = $account['config'];
            $selects[] = 'SELECT ? AS account_key, ? AS registry_id';
            // Match the account identity recorded by the existing poll job.
            $params[] = hash('sha256', implode('|', [
                strtolower($account['registrar']), $account['registrar_id'], strtolower($settings['host']),
                (int)($settings['port'] ?? 700), substr(trim($settings['clid']), 0, 255),
            ]));
            $params[] = $account['registry_id'];
        }
        $queues = implode(' UNION ALL ', $selects);
        $limit = max(1, min($limit, 1000));
        $table = $this->notificationTable();
        $stmt = $this->pdo->prepare("
            SELECT n.id, n.domain, n.recipient, n.metadata, n.sent_at, o.registry_id
            FROM {$table} n
            JOIN ({$queues}) p ON p.account_key = JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.epp.account_key'))
            JOIN object_ownership o ON o.registry_id = p.registry_id AND o.object_name = n.domain
                AND o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active'
            JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND t.escrow_required = TRUE
            WHERE n.type = 'epp_poll'
                AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.epp.event')) = 'domain_transfer'
                AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.epp.transfer.our_role')) = 'losing'
                AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.epp.transfer.status')) = 'pending'
                AND JSON_EXTRACT(n.metadata, '$.transfer_policy.foa.sent_at') IS NULL
            ORDER BY n.id ASC
            LIMIT {$limit}
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $domain = $row['domain'];
            if (!array_key_exists($domain, $this->transferRegistries)) {
                $this->transferRegistries[$domain] = $row['registry_id'];
            } elseif ($this->transferRegistries[$domain] !== $row['registry_id']) {
                $this->transferRegistries[$domain] = null;
            }
        }

        return array_values(array_filter($rows, fn (array $row): bool =>
            $this->transferRegistries[$row['domain']] !== null
        ));
    }

    public function getTransferRegistrant(string $domain): ?array
    {
        $registryId = $this->transferRegistries[$domain] ?? null;
        if ($registryId === null) {
            return null;
        }

        $stmt = $this->pdo->prepare("
            SELECT f.registrant_name, f.registrant_email AS email
            FROM object_ownership o
            JOIN one_registration_feed f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.registry_id = ? AND o.object_name = ? AND o.object_type = 'domain'
                AND o.active = 1 AND o.domain_state = 'active'
        ");
        $stmt->execute([$registryId, $domain]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getValidationEmailRows(): array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function storeValidationEmailToken(array $row, string $token): bool
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getValidationRows(string $registeredAt): array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getOrCreateValidationToken(array $row): string
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getValidationUrl(string $token): string
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function updateValidationNameservers(array $row, string $ns1, string $ns2): void
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function updateValidationStatus(array $row): void
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function markValidationReminderSent(array $row, mixed $eppResult): void
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getEppConfiguration(string $domain): array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function createUrsTicket(string $domain, string $provider, string $date): bool
    {
        // urs.php owns the transaction for the archived notice and all its tickets.
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('ONE URS ticket creation requires the notice transaction.');
        }

        $stmt = $this->pdo->prepare("
            SELECT o.reseller_id, a.role, t.escrow_required
            FROM registries r STRAIGHT_JOIN object_ownership o
                ON o.registry_id = r.id AND o.object_type = 'domain' AND o.object_name = ?
            JOIN resellers a ON a.id = o.reseller_id
            LEFT JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1)
            WHERE o.active = 1
            LIMIT 2 FOR UPDATE
        ");
        $stmt->execute([strtolower($domain)]);
        $owners = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($owners) !== 1 || (int)$owners[0]['role'] !== 1 || !(int)$owners[0]['escrow_required']) {
            $this->log->error("Missing, ambiguous or out-of-scope ONE registration for {$domain}.");
            return false;
        }

        $staffId = trim((string)($this->config['one']['urs_staff_id'] ?? getenv('ONE_URS_STAFF_ID')));
        $stmt = $this->pdo->prepare("
            SELECT id FROM resellers
            WHERE role = 0 AND status = 'active' AND (? = '' OR id = ?)
            LIMIT 2
        ");
        $stmt->execute([$staffId, $staffId]);
        $staff = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($staff) !== 1) {
            throw new RuntimeException('Configure ONE_URS_STAFF_ID for an active ONE administrator.');
        }

        // Match ONE's existing support-ticket encryption without exposing the key to RDDS.
        $encoded = (string)($this->config['one']['app_master_key'] ?? getenv('ONE_APP_MASTER_KEY'));
        $key = str_starts_with($encoded, 'base64:') ? base64_decode(substr($encoded, 7), true) : false;
        if ($key === false || strlen($key) !== 32 || !extension_loaded('sodium')) {
            throw new RuntimeException('ONE URS requires libsodium and the existing ONE_APP_MASTER_KEY.');
        }

        $ticket = self::uuid();
        $message = self::uuid();
        $subject = 'URS notice for ' . $domain;
        if (strlen($subject) > 150) {
            $subject = substr($subject, 0, 147) . '...';
        }
        $context = mb_substr(str_replace("\0", '', mb_scrub($provider, 'UTF-8')), 0, 7000, 'UTF-8');
        $body = "Verified URS notice for {$domain} received on {$date} UTC.\n\n{$context}\n\n"
            . 'Please review the archived notice and take the appropriate action.';
        [$subjectNonce, $subjectCipher] = self::encryptTicketText($subject, 'support-ticket:' . $ticket, $key);
        [$bodyNonce, $bodyCipher] = self::encryptTicketText($body, 'support-message:' . $ticket . ':' . $message, $key);

        $this->pdo->prepare("
            INSERT INTO support_tickets (id, reseller_id, subject_nonce, subject_cipher, created_at, updated_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
        ")->execute([$ticket, $owners[0]['reseller_id'], $subjectNonce, $subjectCipher]);
        $this->pdo->prepare("
            INSERT INTO support_messages (id, ticket_id, author_id, is_staff, body_nonce, body_cipher, created_at)
            VALUES (?, ?, ?, 1, ?, ?, UTC_TIMESTAMP(6))
        ")->execute([$message, $ticket, $staff[0], $bodyNonce, $bodyCipher]);

        $this->log->info("Created ONE URS support ticket {$ticket} for {$domain}.");
        return true;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function encryptTicketText(string $text, string $aad, #[\SensitiveParameter] string $key): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return [$nonce, sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($text, $aad, $nonce, $key)];
    }

    public function getErrpDomains(): array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function hasErrpNotification(
        int $domainId,
        string $type,
        string $expirationDate
    ): bool
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function storeErrpNotification(array $data): void
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getExpiredDomains(
        int $limit = 500,
        int $afterId = 0
    ): array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getExpiredDomainPurgeCandidates(
        string $expiredBefore,
        int $limit = 500,
        int $afterId = 0
    ): array {
        throw $this->unsupported(__FUNCTION__);
    }

    public function getErrpDnsDomain(int $domainId): ?array
    {
        throw $this->unsupported(__FUNCTION__);
    }

    public function updateErrpDomainNameservers(
        array $row,
        array $nameservers
    ): void
    {
        throw $this->unsupported(__FUNCTION__);
    }

    private function unsupported(string $method): RuntimeException
    {
        return new RuntimeException("ONE does not support {$method}.");
    }
}
