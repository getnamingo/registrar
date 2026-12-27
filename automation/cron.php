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

date_default_timezone_set('UTC');

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

$cronJobConfig = [
    'tools' => $config['cron_tools'] ?? false,
    'backup' => $config['cron_backup'] ?? false,
];

use GO\Scheduler;
use Registrar\ResellerRdds;
$scheduler = new Scheduler();

$log = setupLogger('/var/log/namingo/cron.log', 'Cron');
$alertEmail = $config['cron_alert_email'] ?? $config['email']['reply-to'] ?? '';

$addJob = static function (string $name, string $command, string $schedule) use ($scheduler, $config, $log, $alertEmail): void {
    $lock = '/run/lock/namingo-' . $name . '.lock';

    $scheduler->raw('/usr/bin/flock -n -E 75 ' . escapeshellarg($lock) . ' ' . $command)
        ->at($schedule)
        ->then(static function ($output, $returnCode) use ($name, $config, $log, $alertEmail): void {
            if ($returnCode === 0) {
                return;
            }

            if ($returnCode === 75) {
                $log->warning("{$name}: previous run still active; skipped.");
                return;
            }

            $message = "Automation job {$name} failed with exit code {$returnCode}.\n\n"
                . implode("\n", (array)$output);

            $log->error($message);

            if ($alertEmail !== '' && filter_var($alertEmail, FILTER_VALIDATE_EMAIL)) {
                send_email($alertEmail, "Namingo automation failure: {$name}", $message, $config, $log);
            } else {
                $log->critical('cron_alert_email is not configured; failure alert could not be sent.');
            }
        });
};

$php = escapeshellarg(PHP_BINARY);

if (ResellerRdds::settings($config['escrow']['backend'] ?? '') !== null) {
    $addJob('reseller-rdds', $php . ' /opt/registrar/automation/reseller_rdds.php', '*/5 * * * *');
}

// Compliance jobs are mandatory
$addJob('escrow', $php . ' /opt/registrar/automation/escrow.php', '0 17 * * 5');
$addJob('epp-poll', $php . ' /opt/registrar/automation/epp_poll.php', '*/5 * * * *');
$addJob('transfer-notify', $php . ' /opt/registrar/automation/transfer_notify.php', '*/5 * * * *');
$addJob(
    'restored-names-accuracy',
    $php . ' /opt/registrar/automation/restored_names_accuracy.php',
    '*/5 * * * *'
);

if ($cronJobConfig['tools']) {
    $addJob('wdrp', $php . ' /opt/registrar/automation/wdrp.php', '0 0 * * *');
    $addJob('validation', $php . ' /opt/registrar/automation/validation.php', '*/15 * * * *');
    $addJob('errp-notify', $php . ' /opt/registrar/automation/errp_notify.php', '0 1 * * *');
    $addJob('errp-dns', $php . ' /opt/registrar/automation/errp_dns.php', '*/5 * * * *');
    $addJob('domain-purge', $php . ' /opt/registrar/automation/domain_purge.php', '30 2 * * *');
    $addJob('urs-keyring', $php . ' /opt/registrar/automation/urs_keyring.php', '15 0 * * *');
    $addJob('urs', $php . ' /opt/registrar/automation/urs.php', '45 * * * *');
}

if ($cronJobConfig['backup']) {
    $addJob('backup', 'phpbu --configuration=/opt/registrar/automation/backup.json', '15 * * * *');
}

$scheduler->run();
