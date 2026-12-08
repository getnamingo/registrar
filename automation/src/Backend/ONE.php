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

use Registrar\One\RegistrationData;
use RuntimeException;

final class ONE extends Custom
{
    private ?RegistrationData $source = null;

    private function source(): RegistrationData
    {
        return $this->source ??= new RegistrationData($this->pdo, $this->config['one'] ?? []);
    }

    protected function notificationTable(): string
    {
        return 'one_registrar_notifications';
    }

    public function getWdrpDomains(string $currentDate): array
    {
        // February 29 registrations use February 28 in years without that date.
        $anniversaries = [substr($currentDate, 5)];
        if ($anniversaries === ['02-28'] && !checkdate(2, 29, (int)$currentDate)) {
            $anniversaries[] = '02-29';
        }

        $matches = [];
        foreach ($this->source()->registrations() as $row) {
            if (in_array(substr($row['creation_date'], 5, 5), $anniversaries, true)) {
                $matches[] = $row;
            }
        }

        return $matches;
    }

    public function hasRdrpNotification(int $domainId, int $year): bool
    {
        $stmt = $this->pdo->prepare("
            SELECT 1 FROM one_registrar_notifications
            WHERE domain_id = ? AND type = 'rdrp'
                AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.notice_year')) = ?
            LIMIT 1
        ");
        $stmt->execute([$domainId, (string)$year]);

        return (bool)$stmt->fetchColumn();
    }

    public function storeRdrpNotification(array $data): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO one_registrar_notifications
                (domain_id, domain, type, recipient, subject, body, metadata, sent_at)
            VALUES (?, ?, 'rdrp', ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['domain_id'], $data['domain'], $data['recipient'], $data['subject'],
            $data['body'], json_encode($data['metadata'], JSON_THROW_ON_ERROR), $data['sent_at'],
        ]);
    }

    public function getEppConfigurations(): array
    {
        $this->source();
        $configured = $this->config['one']['poll_accounts'] ?? [];
        if (!is_array($configured)) {
            throw new RuntimeException('ONE poll_accounts must be keyed by ONE registry UUID.');
        }
        $accounts = [];
        $seen = [];
        $registry = $this->pdo->prepare('SELECT id FROM registries WHERE id = ?');

        foreach ($configured as $id => $account) {
            $settings = $account['config'] ?? [];
            $profile = $account['registrar'] ?? '';
            $registry->execute([$id]);
            $exists = $registry->fetchColumn() !== false;
            $registry->closeCursor();
            if (!is_string($id) || !$exists || $profile === ''
                || empty($settings['host']) || empty($settings['clid']) || empty($settings['pw'])
                || empty($settings['local_cert']) || empty($settings['local_pk'])) {
                throw new RuntimeException('Invalid ONE EPP poll account or unknown ONE registry ID.');
            }

            $key = strtolower($settings['host']) . '|' . (int)($settings['port'] ?? 700) . '|' . $settings['clid'];
            if (isset($seen[$key])) {
                throw new RuntimeException('Configure each ONE EPP poll queue only once.');
            }
            $seen[$key] = true;

            $accounts[] = ['registry_id' => $id, 'registrar' => $profile, 'config' => $settings];
        }

        return $accounts;
    }

    public function getTransferRegistrant(string $domain, ?string $registryId = null): ?array
    {
        if ($registryId === null || $registryId === '') {
            return null;
        }

        return $this->source()->transferRegistrant($domain, $registryId);
    }

    public function includesTransferDomain(string $domain): bool
    {
        return $this->source()->includes($domain);
    }

    public function getPendingRestoredAccuracyNotifications(int $afterId = 0, int $limit = 500): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }
}
