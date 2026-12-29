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

        // Reuse the same opt-in scope as contact verification. Keep legacy ONE
        // installations on their existing gTLD-only reminder scope.
        $hasScope = $this->pdo->query("SELECT 1 FROM schema_migrations
            WHERE version = '022_registrant_verification'")->fetchColumn() !== false;
        $scope = $hasScope
            ? "JOIN one_validation_scope vs ON vs.registry_id = o.registry_id AND vs.domain_name = o.object_name
                AND vs.reseller_id = o.reseller_id"
            : "JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND t.escrow_required = TRUE";
        $policy = $hasScope ? 'vs.enforce_validation AS escrow_scope' : '1 AS escrow_scope';

        $stmt = $this->pdo->query("
            SELECT o.object_name AS domain_name, f.automation_id AS domain_id,
                   f.creation_date, f.registrar_expires_at AS expires_at, {$policy},
                   f.registrant_name, f.registrant_organization, f.registrant_street, f.registrant_city,
                   f.registrant_state, f.registrant_postal_code, f.registrant_country,
                   f.registrant_phone, f.registrant_email,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.status')) AS domain_statuses,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.nameservers')) AS nameservers,
                   JSON_UNQUOTE(JSON_EXTRACT(f.public_rdds, '$.secureDNS')) AS dnssec_elements
            FROM object_ownership o
            {$scope}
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
            // Some ccTLDs have no recorded registrar expiration date. Active
            // opted-in registrations can still receive an accuracy reminder.
            // Preserve the existing expiration requirement for escrow-scoped domains.
            $eligible = $row['expires_at'] === null
                ? !(bool)$row['escrow_scope']
                : $row['expires_at'] >= $currentDate;
            unset($row['escrow_scope']);
            if (substr($row['creation_date'], 0, 4) < $year && $eligible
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

    private function validationRows(): array
    {
        // Older ONE deployments retain the existing gTLD workflow.
        $hasScope = $this->pdo->query("SELECT 1 FROM schema_migrations
            WHERE version = '022_registrant_verification'")->fetchColumn() !== false;
        $scope = $hasScope
            ? "JOIN one_validation_scope vs ON vs.registry_id = o.registry_id AND vs.domain_name = o.object_name
                AND vs.reseller_id = o.reseller_id"
            : "JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND t.escrow_required = TRUE";
        $policy = $hasScope ? 'vs.enforce_validation, vs.contact_verification_at'
            : '1 AS enforce_validation, NULL AS contact_verification_at';
        $stmt = $this->pdo->query("
            SELECT f.*, {$policy}, f.automation_id AS domain_id, v.id AS state_id, v.status AS state_status,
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
            {$scope}
            JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
            LEFT JOIN domain_validation v ON v.backend = 'ONE' AND v.domain_id = f.automation_id AND v.is_current = 1
            WHERE o.active = 1 AND o.domain_state = 'active'
            ORDER BY enforce_validation DESC, f.automation_id");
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
            return [];
        }
        // Fail before any policy state is created if email confirmation is not configured.
        $this->validationSecret();
        $this->getValidationUrl('test');
        if (array_filter($rows, static fn (array $row): bool => (bool)$row['enforce_validation'])
            && !is_readable((string)($this->config['one']['manage_path'] ?? '/opt/namingo-reseller-api/bin/manage.php'))) {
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
            $row['validation_email_only'] = !(bool)$row['enforce_validation'];
            $row['validation_deferred'] = !filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL)
                || (bool)$row['ambiguous'] || empty($row['creation_date'])
                || (!$row['validation_email_only'] && $row['registrar_expires_at'] === null)
                || ($row['state_id'] !== null && $row['state_domain'] !== $row['domain_name'])
                || ($row['state_id'] === null && $row['public_rdds'] === null);
            $row['token'] = null;
            // Keep a shared token recoverable even when its original registration is deferred.
            // Only rows matching the persisted contact key receive this token below.
            if (in_array($row['state_status'], ['pending', 'suspended'], true) && !empty($row['state_token_hash'])
                && $row['state_domain'] === $row['domain_name']
                && ($row['validation_deferred'] || ($row['state_key'] === $row['verification_key']
                    && hash_equals((string)$row['state_hash'], $hash)))) {
                $token = $this->validationToken((int)$row['state_id'], $row['state_key'], $row['state_hash']);
                if (hash_equals($row['state_token_hash'], hash('sha256', $token))) {
                    $tokens[$row['state_key']] = $token;
                }
            }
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
            $domainCutoff = $cutoff;
            if ($row['validation_email_only'] && $row['contact_verification_at'] !== null) {
                $domainCutoff = max($cutoff, new DateTimeImmutable($row['contact_verification_at'], new DateTimeZone('UTC')));
            }
            $row['registered_at'] = $registration < $domainCutoff
                || $row['state_status'] === 'inactive' ? $registeredAt : $registration->format('Y-m-d H:i:s');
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
        $result = $this->managementEpp($args, 'validation:job');
        if ($action === 'info' ? !is_array($result['status'] ?? null) : !is_bool($result['validation_changed'] ?? null)) {
            throw new RuntimeException('Invalid ONE validation result.');
        }
        return $result;
    }

    public function getErrpDnsEppClient(int $domainId, int $stateId): object
    {
        $run = fn (string $command, array $params): array => $this->managementEpp([
            'errp:epp', (string)$domainId, (string)$stateId, self::uuid(), $command, json_encode($params, JSON_THROW_ON_ERROR),
        ], 'errp:job');
        return new class($run) {
            public function __construct(private \Closure $run) {}
            public function domainInfo(array $params): array
            {
                $info = ($this->run)('domain.info', $params);
                foreach (['status', 'ns', 'dsData', 'keyData'] as $field) {
                    if (!is_array($info[$field] ?? null)) {
                        throw new RuntimeException('Incomplete ONE ERRP domain info.');
                    }
                }
                return $info;
            }
            public function domainUpdateNS(array $params): array { return ($this->run)('domain.update_ns', $params); }
            public function domainUpdateDNSSEC(array $params): array { return ($this->run)('domain.update_dnssec', $params); }
            public function logout(): void {}
        };
    }

    private function managementEpp(array $args, string $poll): array
    {
        $queued = $this->management($args);
        $job = (string)($queued['job_id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/D', $job)) {
            throw new RuntimeException('ONE did not return an EPP job ID.');
        }
        $until = microtime(true) + 30;
        do {
            $result = $this->management([$poll, $job]);
            if (($result['status'] ?? '') === 'succeeded' && (int)($result['epp_code'] ?? 0) === 1000
                && is_array($result['result'] ?? null) && (int)($result['result']['code'] ?? 0) === 1000) {
                return $result['result'];
            }
            if (($result['status'] ?? '') === 'succeeded') {
                throw new RuntimeException("ONE EPP job {$job} has no confirmed EPP response.");
            }
            if (in_array($result['status'] ?? '', ['unknown', 'rejected'], true)) {
                throw new RuntimeException("ONE EPP job {$job} is " . $result['status'] . '.');
            }
            usleep(500000);
        } while (microtime(true) < $until);
        throw new RuntimeException("ONE EPP job {$job} is still queued or processing; retry on the next run.");
    }

    private function management(array $args): array
    {
        $path = (string)($this->config['one']['manage_path'] ?? '/opt/namingo-reseller-api/bin/manage.php');
        // Trusted local command, no shell interpolation of user-provided values.
        $command = '/usr/bin/timeout 15s ' . implode(' ', array_map('escapeshellarg', [PHP_BINARY, $path, ...$args]));
        exec($command . ' 2>/dev/null', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException('ONE management command failed.');
        }
        $result = json_decode(implode("\n", $output), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new RuntimeException('Invalid ONE management response.');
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
            INSERT INTO support_tickets (id, reseller_id, subject_nonce, subject_cipher, category, priority, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'urs', 'urgent', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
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

    private const ERRP_DOMAINS = "
        SELECT f.automation_id AS id, f.domain_name, f.reseller_id, 1 AS errp_active,
               DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%d %H:%i:%s') AS expires_at
        FROM one_registration_feed f
        JOIN one_validation_scope v ON v.registry_id = f.registry_id AND v.domain_name = f.domain_name
            AND v.reseller_id = f.reseller_id
        JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
        WHERE v.enforce_validation = 1 AND v.active = 1 AND v.domain_state = 'active'
            AND v.job_id IS NULL AND f.registrar_expires_at IS NOT NULL";

    public function getExpiredDomains(
        int $limit = 500,
        int $afterId = 0
    ): array
    {
        $stmt = $this->pdo->prepare(self::ERRP_DOMAINS . "
            AND f.registrar_expires_at <= UTC_TIMESTAMP(6) AND f.automation_id > ?
            ORDER BY f.automation_id LIMIT ?");
        $stmt->bindValue(1, $afterId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
        $stmt = $this->pdo->prepare(self::ERRP_DOMAINS . ' AND f.automation_id = ?');
        $stmt->execute([$domainId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function updateErrpDomainNameservers(
        array $row,
        array $nameservers
    ): void
    {
        // ONE's worker invalidates public RDDS on NS/DS changes. Feed sync rebuilds it from the registry.
    }

    private function unsupported(string $method): RuntimeException
    {
        return new RuntimeException("ONE does not support {$method}.");
    }
}
