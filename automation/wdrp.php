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

declare(strict_types=1);

use Registrar\Backend\DriverFactory;

date_default_timezone_set('UTC');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/vendor/autoload.php';

$whoisConfigPath = dirname(__DIR__) . '/rdap/config.php';

if (!is_readable($whoisConfigPath)) {
    throw new RuntimeException(
        "RDAP configuration not found: {$whoisConfigPath}"
    );
}

$registrar = require $whoisConfigPath;

if (!is_array($registrar)) {
    throw new RuntimeException('Invalid RDAP configuration.');
}

$logFilePath = '/var/log/namingo/wdrp.log';
$log = setupLogger($logFilePath, 'RDRP');
$log->info('job started.');

$registrationDataUpdateUrl = trim(
    (string)($config['registration_data_update_url'] ?? '')
);
$registrationAgreementUrl = trim(
    (string)($config['registration_agreement_url'] ?? '')
);

if ($registrationDataUpdateUrl === '' || $registrationAgreementUrl === '') {
    $log->error('RDRP correction or registration agreement URL is not configured.');
    exit(1);
}

try {
    $pdo = new PDO("mysql:host={$config['db']['host']};dbname={$config['db']['dbname']};charset=utf8mb4", $config['db']['username'], $config['db']['password']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $driver = DriverFactory::create($pdo, $config, $log);
} catch (Throwable $e) {
    $log->error('Initialization error: ' . $e->getMessage());
    exit(1);
}

try {
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));

    $sent = 0;

    /*
     * Look seven days ahead.
     */
    for ($offset = 0; $offset <= 7; $offset++) {
        $noticeDate = $today->modify("+{$offset} days");
        $targetDate = $noticeDate->format('Y-m-d');
        $noticeYear = (int)$noticeDate->format('Y');

        $domains = $driver->getWdrpDomains($targetDate);

        foreach ($domains as $domain) {
            $domainName = trim((string)($domain['domain_name'] ?? ''));

            $creationDate = trim((string)($domain['creation_date'] ?? ''));

            // RDRP contains registration data; never fall back to a billing/customer email.
            $to = trim((string)($domain['registrant_email'] ?? ''));

            if ($domainName === '' || $creationDate === '') {
                $log->warning('Skipping malformed RDRP row.');
                continue;
            }

            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $log->warning("Skipping {$domainName}: missing or invalid registrant email; correct registration data before retrying.");
                continue;
            }

            $correctionUrl = str_replace('{{domain_name}}', rawurlencode($domainName), $registrationDataUpdateUrl);

            if ($driver->hasRdrpNotification((int)$domain['domain_id'], $noticeYear)) {
                continue;
            }

            try {
                $email = render_email_template(
                    'wdrp',
                    [
                        'domain_name' => $domainName,

                        'registrar_whois' =>
                            $registrar['registrar_whois'] ?? '',

                        'registrar_url' =>
                            $registrar['registrar_url'] ?? '',

                        'registrar_name' =>
                            $registrar['registrar_name'] ?? '',

                        'registration_data_update_url' =>
                            $correctionUrl,

                        'registration_agreement_url' =>
                            $registrationAgreementUrl,

                        'icann_education_url' =>
                            'https://www.icann.org/resources/pages/benefits-2013-09-16-en',

                        'registrar_iana' =>
                            $registrar['registrar_iana'] ?? '',

                        'abuse_email' =>
                            $registrar['abuse_email'] ?? '',

                        'abuse_phone' =>
                            $registrar['abuse_phone'] ?? '',

                        'domain_statuses' =>
                            $domain['domain_statuses'] ?? '',

                        'registrant_name' =>
                            $domain['registrant_name'] ?? '',

                        'registrant_organization' =>
                            $domain['registrant_organization'] ?? '',

                        'registrant_street' =>
                            $domain['registrant_street'] ?? '',

                        'registrant_city' =>
                            $domain['registrant_city'] ?? '',

                        'registrant_state' =>
                            $domain['registrant_state'] ?? '',

                        'registrant_postal_code' =>
                            $domain['registrant_postal_code'] ?? '',

                        'registrant_country' =>
                            $domain['registrant_country'] ?? '',

                        'registrant_phone' =>
                            $domain['registrant_phone'] ?? '',

                        'registrant_email' => $to,

                        'creation_date' => $creationDate,

                        'expires_at' =>
                            $domain['expires_at'] ?? '',

                        'nameservers' =>
                            $domain['nameservers'] ?? '',

                        'dnssec_elements' =>
                            $domain['dnssec_elements'] ?? '',
                    ],
                    $config
                );

                if (!send_email($to, $email['subject'], $email['body'], $config, $log, $email['html'])) {
                    $log->error("RDRP delivery failed for {$domainName}.");
                    continue;
                }

                $driver->storeRdrpNotification([
                    'domain_id' => (int)$domain['domain_id'],
                    'domain' => $domainName,
                    'recipient' => $to,
                    'subject' => $email['subject'],
                    'body' => $email['body'],
                    'sent_at' => gmdate('Y-m-d H:i:s'),
                    'metadata' => [
                        'creation_date' => $creationDate,
                        'notice_year' => $noticeYear,
                        'html' => $email['html'],
                        'correction_url' => $correctionUrl,
                        'registration_agreement_url' => $registrationAgreementUrl,
                    ],
                ]);

                $sent++;

                $log->info("RDRP notice sent for {$domainName}.");
            } catch (Throwable $e) {
                $log->error("RDRP processing failed for {$domainName}: " . $e->getMessage());
                continue;
            }
        }
    }

    $log->info("job completed; {$sent} notice(s) sent.");
} catch (Throwable $e) {
    $log->error('RDRP error: ' . $e->getMessage());
    exit(1);
}