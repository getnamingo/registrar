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

use Registrar\Escrow\EscrowInterface;
use Registrar\Escrow\ResellerSnapshot;
use Registrar\Escrow\Submission;

date_default_timezone_set('UTC');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/vendor/autoload.php';

$logFilePath = '/var/log/namingo/escrow.log';
$log = setupLogger($logFilePath, 'Escrow');
$log->info('job started.');

// Set up database connection
try {
    $pdo = new PDO("mysql:host={$config['db']['host']};dbname={$config['db']['dbname']};charset=utf8mb4", $config['db']['username'], $config['db']['password']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    $log->error('Database connection error: ' . $e->getMessage());
    exit(1);
}

// Determine full class name with namespace
$backendClassName = 'Registrar\\Escrow\\' . $config['escrow']['backend'];

// Check if class exists
if (!class_exists($backendClassName)) {
    $log->error("Class $backendClassName not found.");
    exit(1);
}

// Instantiate the class
$escrowGenerator = new $backendClassName($pdo, $config['escrow']['full'], $config['escrow']['hdl']);

// Verify it implements the interface
if (!($escrowGenerator instanceof EscrowInterface)) {
    $log->error("Error: $backendClassName must implement EscrowInterface.");
    exit(1);
}

// Generate the escrow deposits
$spec = $config['escrow']['specification'] ?? null;

if ((int)$spec === 2007) {
    $escrowGenerator->generateFull();
    $escrowGenerator->generateHDL();
} elseif ((int)$spec === 2024) {
    $log->info('RDE CSV generation started.', [
        'backend' => $config['escrow']['backend'],
        'ianaID' => $config['escrow']['ianaID'],
    ]);
    try {
        if (ResellerSnapshot::enabled($config['escrow'])) {
            $snapshot = ResellerSnapshot::fetch($config['escrow']);
            $escrowGenerator->generateRDE($config['escrow']['ianaID'], $snapshot);
            $log->info('Reseller escrow snapshot merged.', $snapshot->summary());
            unset($snapshot);
        } elseif (in_array($config['escrow']['backend'], ['FOSS', 'WHMCS', 'LOOM'], true)
            && (!empty($config['escrow']['rdeRequireOrganization'])
                || ($config['escrow']['rdeHeaders']['full'] ?? null) === Submission::HEADER_WITH_ORG)) {
            $escrowGenerator->generateRDE($config['escrow']['ianaID'], null, true);
        } else {
            $escrowGenerator->generateRDE($config['escrow']['ianaID']);
        }
    } catch (UnexpectedValueException) {
        $log->error('RDE CSV generation failed: invalid data or text conversion error. Deposit not submitted.');
        exit(1);
    } catch (Throwable $e) {
        $log->error($e->getFile() === __DIR__ . '/src/Escrow/ResellerSnapshot.php' && get_class($e) === RuntimeException::class
            ? $e->getMessage() : 'RDE generation failed. Deposit not submitted.');
        exit(1);
    }
    $log->info('RDE CSV generation finished.');
} else {
    $log->error("Error: Escrow specification must be 2007 or 2024.");
    exit(1);
}

// Submit the escrow deposits
if (($config['escrow']['upload'] ?? '') !== 'native') {
    $configArray = [
        'ianaID' => $config['escrow']['ianaID'],
        'specification' => $config['escrow']['specification'],
        'depositBaseDir' => $config['escrow']['depositBaseDir'],
        'runDir' => $config['escrow']['runDir'],
        'compressAndEncrypt' => $config['escrow']['compressAndEncrypt'],
        'uploadFiles' => $config['escrow']['uploadFiles'],
        'multi' => $config['escrow']['multi'],
        'useFileSystemCache' => $config['escrow']['useFileSystemCache'],
        'gpg' => [
            'gpgPrivateKeyPath'     => $config['escrow']['gpgPrivateKeyPath'],
            'gpgPrivateKeyPass'     => $config['escrow']['gpgPrivateKeyPass'] ?? null,
            'gpgReceiverPubKeyPath' => $config['escrow']['gpgReceiverPubKeyPath'],
        ],
        'sftp' => [
            'sshHostname'           => $config['escrow']['sshHostname'],
            'sshPort'               => $config['escrow']['sshPort'],
            'sshUsername'           => $config['escrow']['sshUsername'],
            'sshPrivateKeyPath'     => $config['escrow']['sshPrivateKeyPath'],
            'sshPrivateKeyPassword' => $config['escrow']['sshPrivateKeyPassword'] ?? null,
            'sshHostPublicKeyPath' => $config['escrow']['sshHostPublicKeyPath'] ?? null,
        ],
    ];

    // Generate YAML string
    $yaml = yaml_emit($configArray);

    // Save to secure temporary file
    $tempFile = tempnam(sys_get_temp_dir(), 'namingo-rde-');
    if ($tempFile === false || !chmod($tempFile, 0600) || file_put_contents($tempFile, $yaml, LOCK_EX) === false) {
        if (is_string($tempFile)) {
            @unlink($tempFile);
        }
        $log->error('Failed to create secure temporary escrow configuration.');
        exit(1);
    }

    try {
        exec(__DIR__ . "/escrow-rde-client -c " . escapeshellarg($tempFile) . " 2>&1", $output, $exitCode);
    } finally {
        @unlink($tempFile);
    }

    // Log results
    foreach ($output as $line) {
        // Extract Go timestamp
        if (preg_match('/^\d{4}-\d{2}-\d{2} (\d{2}:\d{2}:\d{2}\.\d{3})\s+(.*)$/', $line, $matches)) {
            $goTimeOnly = $matches[1];  // just the time portion
            $message = $matches[2] . " [{$goTimeOnly}]";
        } else {
            $message = $line;
        }

        if (stripos($line, 'error') !== false) {
            $log->error($message);
        } elseif (stripos($line, 'expired') !== false) {
            $log->warning($message);
        } elseif (stripos($line, 'validation successful') !== false) {
            $log->info($message);
        } elseif (stripos($line, 'processed') !== false) {
            $log->info($message);
        } elseif (stripos($line, 'terminated successfully') !== false) {
            $log->info($message);
        } else {
            $log->debug($message); // Default catch-all
        }
    }

    if ($exitCode === 0) {
        $log->info('Escrow job finished successfully.');
    } else {
        $log->error("Escrow job failed with exit code: $exitCode", ['output' => $output]);
    }

    exit($exitCode);
} else {
    try {
        $submission = new Submission($config['escrow'], $log);
        $submission->run(Submission::options([]));

        $log->info('Escrow job finished successfully.');
        exit(0);
    } catch (Throwable $e) {
        $message = get_class($e) === RuntimeException::class
            && $e->getFile() === __DIR__ . '/src/Escrow/Submission.php'
            ? $e->getMessage()
            : 'Escrow submission failed; check keys, configuration and permissions.';

        $log->error($message);
        exit(1);
    }
}