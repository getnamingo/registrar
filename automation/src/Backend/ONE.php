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

    private function validationRows(?string $tokenHash = null, ?string $verificationKey = null): array
    {
        $filter = $tokenHash === null ? '' : " AND v.token_hash = ? AND v.verification_key = ?
            AND v.status IN ('pending', 'suspended') AND v.verified_at IS NULL";
        $stmt = $this->pdo->prepare("
            SELECT f.*, f.automation_id AS domain_id, v.id AS state_id, v.status AS state_status,
                v.verification_key AS state_key, v.registrant_data_hash AS state_hash,
                v.token_hash AS state_token_hash, v.domain_name AS state_domain,
                EXISTS (SELECT 1 FROM registries other
                    STRAIGHT_JOIN object_ownership other_domain
                        ON other_domain.registry_id = other.id AND other_domain.object_type = 'domain'
                        AND other_domain.object_name = f.domain_name
                    WHERE other.id <> f.registry_id AND other_domain.active = 1 AND other_domain.domain_state = 'active') AS ambiguous
            FROM one_registration_feed f
            JOIN object_ownership o ON o.registry_id = f.registry_id AND o.object_name = f.domain_name
                AND o.reseller_id = f.reseller_id AND o.object_type = 'domain'
            JOIN registry_tlds t ON t.registry_id = o.registry_id AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1)
                AND t.escrow_required = TRUE
            JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
            LEFT JOIN domain_validation v ON v.backend = 'ONE' AND v.domain_id = f.automation_id AND v.is_current = 1
            WHERE o.active = 1 AND o.domain_state = 'active' AND f.registrar_expires_at IS NOT NULL
            {$filter}
            ORDER BY f.automation_id" . ($this->pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $stmt->execute($tokenHash === null ? [] : [$tokenHash, $verificationKey]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function registrantHash(array $row): string
    {
        $data = [];
        foreach (['name', 'organization', 'street', 'city', 'state', 'postal_code', 'country', 'phone', 'email'] as $field) {
            $data[$field] = $row['registrant_' . $field] ?? '';
        }
        ksort($data, SORT_STRING);
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function verificationKey(array $row): string
    {
        // Contacts with identical details under the same account share one challenge.
        return 'ONE:' . $row['reseller_id'] . ':' . self::registrantHash($row);
    }

    private function validationSecret(): string
    {
        $encoded = (string)($this->config['one']['validation_secret'] ?? getenv('ONE_VALIDATION_SECRET'));
        $key = str_starts_with($encoded, 'base64:') ? base64_decode(substr($encoded, 7), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Configure ONE_VALIDATION_SECRET with 32 random bytes encoded as base64:.');
        }
        return $key;
    }

    private function validationToken(int $stateId, string $key, string $hash): string
    {
        return $stateId . '.' . hash_hmac('sha256', "ONE-validation:{$stateId}:{$key}:{$hash}", $this->validationSecret());
    }

    public function getValidationRows(string $registeredAt): array
    {
        $rows = $this->validationRows();
        if ($rows === []) {
            return []; // No setup required for a deployment without eligible gTLDs.
        }
        // Fail before any policy state is created if email confirmation is not configured.
        $this->validationSecret();
        $this->getValidationUrl('test');
        if (!is_readable((string)($this->config['one']['manage_path'] ?? '/opt/namingo-reseller-api/bin/manage.php'))) {
            throw new RuntimeException('ONE validation management command is unavailable.');
        }
        $migration = $this->pdo->query("SELECT applied_at FROM schema_migrations WHERE version = '020_domain_validation'")->fetchColumn();
        if ($migration === false) {
            throw new RuntimeException('Apply the ONE validation bridge migration first.');
        }
        $cutoff = new DateTimeImmutable($migration, new DateTimeZone('UTC'));
        $rollout = trim((string)($this->config['one']['validation_rollout_at'] ?? getenv('ONE_VALIDATION_ROLLOUT_AT')));
        if ($rollout !== '') {
            $activation = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $rollout, new DateTimeZone('UTC'));
            if ($activation === false || $activation->format('Y-m-d H:i:s') !== $rollout
                || $activation > new DateTimeImmutable($registeredAt, new DateTimeZone('UTC'))) {
                throw new RuntimeException('ONE_VALIDATION_ROLLOUT_AT must be a fixed UTC startup date (YYYY-MM-DD HH:MM:SS).');
            }
            if ($activation > $cutoff) {
                $cutoff = $activation;
            }
        }
        $tokens = [];
        foreach ($rows as &$row) {
            $hash = self::registrantHash($row);
            $row['verification_key'] = self::verificationKey($row);
            $row['validation'] = 0; // The confirmation endpoint writes the central state, not a billing flag.
            $row['validation_method'] = 'email';
            $row['validation_deferred'] = !filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL)
                || (bool)$row['ambiguous'] || empty($row['creation_date'])
                || ($row['state_id'] !== null && $row['state_domain'] !== $row['domain_name'])
                || ($row['state_id'] === null && $row['public_rdds'] === null);
            $row['token'] = null;
            if ($row['validation_deferred']) {
                continue;
            }
            $public = json_decode($row['public_rdds'] ?? '{}', true) ?: [];
            $created = new DateTimeImmutable($row['creation_date'], new DateTimeZone('UTC'));
            $transferred = !empty($public['transferDate'])
                ? new DateTimeImmutable($public['transferDate'], new DateTimeZone('UTC')) : null;
            $registration = $transferred !== null && $transferred > $created ? $transferred : $created;
            $row['trigger_hint'] = $transferred !== null && $transferred > $created ? 'transfer_in' : 'registration';
            // Legacy registrations start their first challenge at rollout, not with an already elapsed deadline.
            $row['registered_at'] = $registration < $cutoff
                || $row['state_status'] === 'inactive' ? $registeredAt : $registration->format('Y-m-d H:i:s');
            if (in_array($row['state_status'], ['pending', 'suspended'], true) && !empty($row['state_token_hash'])
                && $row['state_key'] === $row['verification_key'] && hash_equals((string)$row['state_hash'], $hash)) {
                $token = $this->validationToken((int)$row['state_id'], $row['verification_key'], $hash);
                if (hash_equals($row['state_token_hash'], hash('sha256', $token))) {
                    $tokens[$row['verification_key']] = $token;
                }
            }
        }
        unset($row);
        foreach ($rows as &$row) {
            $row['token'] = $tokens[$row['verification_key']] ?? null;
        }
        unset($row);
        return $rows;
    }

    public function getOrCreateValidationToken(array $row): string
    {
        $hash = self::registrantHash($row);
        $stmt = $this->pdo->prepare("SELECT id FROM domain_validation
            WHERE backend = 'ONE' AND domain_id = ? AND is_current = 1
                AND verification_key = ? AND registrant_data_hash = ?
                AND status IN ('pending', 'suspended') AND verified_at IS NULL");
        $stmt->execute([$row['domain_id'], $row['verification_key'], $hash]);
        $stateId = $stmt->fetchColumn();
        if ($stateId === false) {
            throw new RuntimeException('No current validation challenge for this registrant.');
        }
        return $this->validationToken((int)$stateId, $row['verification_key'], $hash);
    }

    public function getValidationUrl(string $token): string
    {
        $url = (string)($this->config['one']['validation_url'] ?? getenv('ONE_VALIDATION_URL'));
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Configure ONE_VALIDATION_URL with the HTTPS confirmation endpoint.');
        }
        return $url . '?token=' . rawurlencode($token);
    }

    /** A POST to the public endpoint verifies the exact current holder challenge. */
    public function confirmValidationToken(string $token): bool
    {
        if (!preg_match('/^([1-9][0-9]{0,18})\.[0-9a-f]{64}$/D', $token, $parts)) {
            return false;
        }
        $lock = $this->pdo->query("SELECT GET_LOCK('namingo-domain-validation', 3)")->fetchColumn();
        if ((int)$lock !== 1) {
            throw new RuntimeException('Validation is temporarily busy.');
        }
        try {
            $this->pdo->beginTransaction();
            $hash = hash('sha256', $token);
            $stmt = $this->pdo->prepare("SELECT verification_key, registrant_data_hash FROM domain_validation
                WHERE id = ? AND backend = 'ONE' AND token_hash = ? FOR UPDATE");
            $stmt->execute([$parts[1], $hash]);
            $origin = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($origin === false) {
                $this->pdo->rollBack();
                return false;
            }
            $verified = false;
            foreach ($this->validationRows($hash, $origin['verification_key']) as $row) {
                if (!filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL) || (bool)$row['ambiguous']
                    || $row['state_domain'] !== $row['domain_name']
                    || !hash_equals($origin['registrant_data_hash'], self::registrantHash($row))
                    || !hash_equals($origin['verification_key'], self::verificationKey($row))
                    || !hash_equals($origin['registrant_data_hash'], (string)$row['state_hash'])) {
                    continue;
                }
                $this->pdo->prepare("UPDATE domain_validation
                    SET status = 'verified', verified_at = UTC_TIMESTAMP(6), verification_method = 'email', last_error = NULL
                    WHERE id = ? AND is_current = 1 AND status IN ('pending', 'suspended') AND token_hash = ?")
                    ->execute([$row['state_id'], $hash]);
                $verified = true;
            }
            $this->pdo->commit();
            return $verified;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('namingo-domain-validation')");
        }
    }

    public function getValidationEppClient(array $row, array $state): object
    {
        $run = fn (string $action, ?string $status = null): array => $this->validationEpp((int)$state['id'], $action, $status);
        return new class($run) {
            public function __construct(private \Closure $run) {}
            public function domainInfo(array $params): array { return ($this->run)('info'); }
            public function domainUpdateStatus(array $params): array { return ($this->run)($params['command'], $params['status']); }
            public function logout(): void {}
        };
    }

    private function validationEpp(int $stateId, string $action, ?string $status): array
    {
        $args = ['validation:epp', (string)$stateId, self::uuid(), $action];
        if ($status !== null) {
            $args[] = $status;
        }
        $queued = $this->validationManagement($args);
        $job = (string)($queued['job_id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/D', $job)) {
            throw new RuntimeException('ONE did not return a validation job ID.');
        }
        $until = microtime(true) + 30;
        do {
            $result = $this->validationManagement(['validation:job', $job]);
            if (($result['status'] ?? '') === 'succeeded' && (int)($result['epp_code'] ?? 0) === 1000
                && is_array($result['result'] ?? null) && (int)($result['result']['code'] ?? 0) === 1000
                && ($action === 'info' ? is_array($result['result']['status'] ?? null)
                    : is_bool($result['result']['validation_changed'] ?? null))) {
                return $result['result'];
            }
            if (($result['status'] ?? '') === 'succeeded') {
                throw new RuntimeException("ONE validation job {$job} has no confirmed EPP response.");
            }
            if (in_array($result['status'] ?? '', ['unknown', 'rejected'], true)) {
                throw new RuntimeException("ONE validation job {$job} is " . $result['status'] . '.');
            }
            usleep(500000);
        } while (microtime(true) < $until);
        throw new RuntimeException("ONE validation job {$job} is still queued or processing; retry on the next run.");
    }

    private function validationManagement(array $args): array
    {
        $path = (string)($this->config['one']['manage_path'] ?? '/opt/namingo-reseller-api/bin/manage.php');
        // Trusted local command, no shell interpolation of user-provided values.
        $command = '/usr/bin/timeout 15s ' . implode(' ', array_map('escapeshellarg', [PHP_BINARY, $path, ...$args]));
        exec($command . ' 2>/dev/null', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException('ONE validation management command failed.');
        }
        $result = json_decode(implode("\n", $output), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new RuntimeException('Invalid ONE validation management response.');
        }
        return $result;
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
