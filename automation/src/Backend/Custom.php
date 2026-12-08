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

use RuntimeException;

/**
 * Example custom backend driver.
 *
 * Replace the methods below with queries for your own billing/backend schema.
 * The automation scripts only depend on DriverInterface, so no cron files need
 * to be changed. You may also copy this file to Acme.php, rename the class to
 * Acme and set $config['escrow']['backend'] = 'Acme'.
 *
 * Normalize returned rows as follows:
 * - WDRP / ERRP: domain_name, expires_at, email
 * - validation rows: every active, unexpired domain with domain_name,
 *   registrant_email, validation, registered_at, verification_key and
 *   contact_data/registrant_data arrays used for exact hashing
 * - expired domains: id, domain_name, expires_at, nameservers and errp_active
 */
class Custom extends AbstractDriver
{
    public function getTransferRegistrant(string $domain): ?array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getWdrpDomains(string $currentDate): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function hasRdrpNotification(int $domainId, int $year): bool
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function storeRdrpNotification(array $data): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getValidationEmailRows(): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function storeValidationEmailToken(array $row, string $token): bool
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getValidationRows(string $registeredAt): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getOrCreateValidationToken(array $row): string
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getValidationUrl(string $token): string
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function updateValidationNameservers(array $row, string $ns1, string $ns2): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function updateValidationStatus(array $row): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function markValidationReminderSent(array $row, mixed $eppResult): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getEppConfiguration(string $domain): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function createUrsTicket(string $domain, string $provider, string $date): bool
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getErrpDomains(): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function hasErrpNotification(
        int $domainId,
        string $type,
        string $expirationDate
    ): bool
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function storeErrpNotification(array $data): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getExpiredDomains(
        int $limit = 500,
        int $afterId = 0
    ): array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getExpiredDomainPurgeCandidates(
        string $expiredBefore,
        int $limit = 500,
        int $afterId = 0
    ): array {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function getErrpDnsDomain(int $domainId): ?array
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    public function updateErrpDomainNameservers(
        array $row,
        array $nameservers
    ): void
    {
        throw $this->notImplemented(__FUNCTION__);
    }

    protected function notImplemented(string $method): RuntimeException
    {
        return new RuntimeException(static::class . " does not support {$method}.");
    }
}
