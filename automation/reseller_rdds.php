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

use Registrar\RddsSync;
use Registrar\ResellerApi;
use Registrar\ResellerRdds;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config.php';

$backend = $config['escrow']['backend'] ?? '';
$settings = ResellerRdds::settings($backend);
if ($settings === null) {
    exit(0);
}

try {
    $settings['token'] = getenv('NAMINGO_RESELLER_RDDS_TOKEN') ?: '';
    $body = ResellerApi::fetch($settings);
    $db = $config['db'];
    $pdo = new PDO("mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4",
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $count = RddsSync::replace($pdo, $backend, (int)$config['escrow']['ianaID'], $body);
    echo "Synchronized $count Reseller RDDS domains.\n";
} catch (Throwable $e) {
    $reason = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Check configuration and database permissions.';
    fwrite(STDERR, "Reseller RDDS synchronization failed. $reason\n");
    exit(1);
}
