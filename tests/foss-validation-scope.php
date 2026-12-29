<?php

// Use a disposable TEST_MYSQL_DSN with CREATE/DROP DATABASE privileges.
// A unique test database isolates the regular validation table from any real data.
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Registrar\Backend\FOSS;

require_once __DIR__ . '/../automation/vendor/autoload.php';
require_once __DIR__ . '/../automation/helpers.php';

if (!getenv('TEST_MYSQL_DSN')) {
    exit("Set TEST_MYSQL_DSN to run the FOSSBilling validation scope test.\n");
}

$pdo = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root',
    getenv('TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database = 'namingo_foss_validation_' . bin2hex(random_bytes(8));
$pdo->exec("CREATE DATABASE `{$database}`");
try {
    $pdo->exec("USE `{$database}`");
    // MySQL cannot read a temporary table that is also the INSERT target.
    $pdo->exec('CREATE TEMPORARY TABLE tld_registrar (id INT PRIMARY KEY, registrar VARCHAR(32), config TEXT)');
    $pdo->exec("CREATE TEMPORARY TABLE client (
        id INT PRIMARY KEY, email VARCHAR(255), updated_at DATETIME,
        company VARCHAR(128), first_name VARCHAR(80), last_name VARCHAR(80),
        address_1 VARCHAR(128), address_2 VARCHAR(128), city VARCHAR(80), state VARCHAR(80),
        postcode VARCHAR(32), country VARCHAR(2), phone_cc VARCHAR(8), phone VARCHAR(32),
        custom_1 VARCHAR(255), custom_2 INT DEFAULT 0)");
    $pdo->exec("CREATE TEMPORARY TABLE service_domain (
        id INT PRIMARY KEY, client_id INT, tld_registrar_id INT, sld VARCHAR(64), tld VARCHAR(64),
        registered_at DATETIME, expires_at DATETIME, updated_at DATETIME, action VARCHAR(32),
        ns1 VARCHAR(255), ns2 VARCHAR(255), token VARCHAR(255))");
    $pdo->exec("CREATE TEMPORARY TABLE client_order (
        service_id INT, service_type VARCHAR(32), status VARCHAR(32), config TEXT, activated_at DATETIME)");
    $pdo->exec("CREATE TEMPORARY TABLE domain_meta (
        domain_id INT, registrant_contact_id VARCHAR(64), admin_contact_id VARCHAR(64),
        tech_contact_id VARCHAR(64), billing_contact_id VARCHAR(64))");
    $pdo->exec("CREATE TABLE domain_contact_validation (
        id INT AUTO_INCREMENT PRIMARY KEY, client_id INT UNIQUE, is_validated INT DEFAULT 0,
        validation_checked_at DATETIME, validation_method VARCHAR(100),
        validation_token VARCHAR(255), validation_log TEXT)");
    $registry = $pdo->prepare('INSERT INTO tld_registrar VALUES (?, ?, ?)');
    $registry->execute([1, 'gtld', json_encode(['gtld' => true, 'host' => 'example.test', 'clid' => 'test', 'pw' => 'test'])]);
    $registry->execute([2, 'cctld', '{}']);
    $pdo->exec("INSERT INTO client (id,email,updated_at,first_name,last_name)
        VALUES (1,'holder@example.test',NOW(),'Test','Holder'), (2,'another@example.test',NOW(),'Other','Holder')");
    $domain = $pdo->prepare("INSERT INTO service_domain
        (id,client_id,tld_registrar_id,sld,tld,registered_at,expires_at,updated_at,action)
        VALUES (?, ?, ?, ?, ?, '2026-01-01', ?, NOW(), 'register')");
    $order = $pdo->prepare("INSERT INTO client_order VALUES (?, 'domain', ?, '{}', NOW())");
    $fixtures = [
        [1, 1, 1, 'legacy', '.com', '2099-01-01', 'active'],
        [2, 1, 2, 'opted', '.de', '2099-01-01', 'active'],
        [3, 1, 1, 'multi', '.co.uk', '2099-01-01', 'active'],
        [4, 2, 2, 'not-opted', '.uk', '2099-01-01', 'active'],
        [5, 2, 1, 'expired', '.de', '2020-01-01', 'active'],
        [6, 2, 2, 'inactive', '.de', '2099-01-01', 'cancelled'],
        [7, 2, 1, 'not-opted', '.at', '2099-01-01', 'active'],
        [8, 2, 2, 'only-cc', 'DE', '2099-01-01', 'active'],
    ];
    foreach ($fixtures as [$id, $client, $module, $sld, $tld, $expiry, $status]) {
        $domain->execute([$id, $client, $module, $sld, $tld, $expiry]);
        $order->execute([$id, $status]);
    }
    $log = new class {
        public function warning(string $message): void {}
    };
    $check = static function (array $config, array $expected) use ($pdo, $log): array {
        $rows = (new FOSS($pdo, $config, $log))->getValidationRows('2026-12-29');
        $actual = [];
        foreach ($rows as $row) {
            $actual[(int)$row['id']] = (bool)$row['validation_email_only'];
            $expectedEmail = (int)$row['client_id'] === 1 ? 'holder@example.test' : 'another@example.test';
            if ($row['registrant_email'] !== $expectedEmail) {
                throw new RuntimeException('Unexpected registrant email.');
            }
        }
        ksort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Unexpected scope: ' . json_encode($actual));
        }
        return array_column($rows, 'verification_key', 'id');
    };
    $check([], [1 => false, 3 => false]);
    if ((int)$pdo->query('SELECT COUNT(*) FROM domain_contact_validation')->fetchColumn() !== 1) {
        throw new RuntimeException('Current contact validation table was not populated.');
    }
    $check(['validation_cctlds' => []], [1 => false, 3 => false]);
    $config = ['validation_cctlds' => ['.DE', 'co.uk', 'de']];
    $keys = $check($config, [1 => false, 2 => true, 3 => true, 8 => true]);
    if ($keys[1] !== $keys[2] || $keys[1] !== $keys[3] || $keys[1] === $keys[8]) {
        throw new RuntimeException('Account-based contact reuse or isolation failed.');
    }
    $pdo->exec("UPDATE tld_registrar SET config = '{}' WHERE id = 1");
    $check($config, [2 => true, 3 => true, 8 => true]);
    $check([], []);
    $pdo->exec("UPDATE tld_registrar SET config = '{\"gtld\":true,\"host\":\"example.test\",\"clid\":\"test\",\"pw\":\"test\"}' WHERE id = 1");
    try {
        $check(['validation_cctlds' => ['com']], []);
        throw new LogicException('A gTLD was accepted as an email-only ccTLD.');
    } catch (InvalidArgumentException $expected) {
        // Invalid configuration fails closed.
    }

    // Remove the fixture table to exercise the legacy client.custom_1/custom_2 fallback.
    $pdo->exec('DROP TABLE domain_contact_validation');
    $check([], [1 => false, 3 => false]);
    $check($config, [1 => false, 2 => true, 3 => true, 8 => true]);
} finally {
    $pdo->exec("DROP DATABASE `{$database}`");
}

echo "PASS: FOSSBilling ccTLD validation scope\n";
