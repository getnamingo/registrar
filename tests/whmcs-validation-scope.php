<?php

// Use a disposable TEST_MYSQL_DSN with CREATE/DROP DATABASE privileges.
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Registrar\Backend\WHMCS;

require_once __DIR__ . '/../automation/src/Backend/DriverInterface.php';
require_once __DIR__ . '/../automation/src/Backend/AbstractDriver.php';
require_once __DIR__ . '/../automation/src/Backend/WHMCS.php';

// Stub WHMCS's external registrar-settings/decryption boundary. No WHMCS
// bootstrap, remote API, registry connection or email is needed for this test.
function whmcs_registrar_settings(PDO $pdo, array $config, string $module): array
{
    return ['gtld' => $module === 'gtld'];
}

function validationRegistryEnabled(array $settings): bool
{
    return $settings['gtld'];
}

if (!getenv('TEST_MYSQL_DSN')) {
    exit("Set TEST_MYSQL_DSN to run the WHMCS validation scope test.\n");
}

$pdo = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root',
    getenv('TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = 'namingo_whmcs_validation_' . bin2hex(random_bytes(8));
$pdo->exec("CREATE DATABASE `{$db}`");
try {
    $pdo->exec("USE `{$db}`");
    // All tables are regular in this disposable database: several appear
    // multiple times in one query, which MySQL forbids for temporary tables.
    $pdo->exec('CREATE TABLE tblregistrars (registrar VARCHAR(32), setting VARCHAR(32))');
    $pdo->exec('CREATE TABLE tblclients (id INT PRIMARY KEY, email VARCHAR(255))');
    $pdo->exec('CREATE TABLE tblcontacts (id INT PRIMARY KEY, userid INT, email VARCHAR(255))');
    $pdo->exec('CREATE TABLE tblorders (id INT PRIMARY KEY, contactid INT)');
    $pdo->exec("CREATE TABLE tbldomains (
        id INT PRIMARY KEY, userid INT, orderid INT, registrar VARCHAR(32), domain VARCHAR(255),
        registrationdate DATE, expirydate DATE, status VARCHAR(32), type VARCHAR(32))");
    $pdo->exec("CREATE TABLE namingo_contact (
        id INT PRIMARY KEY, identifier VARCHAR(64), name VARCHAR(128), org VARCHAR(128),
        street1 VARCHAR(128), street2 VARCHAR(128), street3 VARCHAR(128), city VARCHAR(128),
        sp VARCHAR(128), pc VARCHAR(32), cc VARCHAR(2), voice VARCHAR(32), fax VARCHAR(32),
        email VARCHAR(255), validation INT DEFAULT 0, validation_stamp DATETIME, validation_log TEXT)");
    $pdo->exec("CREATE TABLE namingo_domain (
        name VARCHAR(255) PRIMARY KEY, registrant INT, admin INT, tech INT, billing INT,
        crdate DATETIME, trdate DATETIME, exdate DATETIME, lastupdate DATETIME)");
    $pdo->exec("CREATE TABLE namingo_contact_validation (
        id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, contact_id INT, is_validated INT DEFAULT 0,
        validation_checked_at DATETIME(3), validation_method VARCHAR(100),
        validation_token VARCHAR(255), validation_log TEXT, UNIQUE(client_id, contact_id))");
    $pdo->exec("INSERT INTO tblregistrars VALUES ('gtld','gtld'), ('cctld','gtld')");
    $pdo->exec("INSERT INTO tblclients VALUES (1,'account@example.test'), (2,'other@example.test')");
    $pdo->exec("INSERT INTO tblcontacts VALUES (10,1,'holder@example.test'), (20,2,'other@example.test')");
    $pdo->exec("INSERT INTO tblorders VALUES (1,0), (2,10), (3,20)");
    $pdo->exec("INSERT INTO namingo_contact (id,name,email) VALUES
        (101,'Account','account@example.test'), (102,'Holder','holder@example.test'),
        (103,'Different holder','different@example.test'), (104,'Missing email',''),
        (105,'Other owner','other@example.test')");
    $domain = $pdo->prepare("INSERT INTO tbldomains VALUES
        (?, ?, ?, ?, ?, '2026-01-01', ?, ?, 'Register')");
    $registry = $pdo->prepare("INSERT INTO namingo_domain
        (name,registrant,crdate,exdate,lastupdate) VALUES (?, ?, '2026-01-01', ?, NOW())");
    $fixtures = [
        // id, account, order, adapter, domain, registry contact, expiry, status
        [1,1,1,'gtld','legacy.com',101,'2099-01-01','Active'],
        [2,1,2,'cctld','opted.de',102,'2099-01-01','Active'],
        [3,1,2,'gtld','multi.co.uk',102,'2099-01-01','Active'],
        [4,1,1,'cctld','not-opted.uk',101,'2099-01-01','Active'],
        [5,1,1,'cctld','mismatch.de',103,'2099-01-01','Active'],
        [6,1,1,'cctld','missing.de',104,'2099-01-01','Active'],
        [7,1,3,'cctld','foreign.de',105,'2099-01-01','Active'],
        [8,2,1,'cctld','expired.de',105,'2020-01-01','Active'],
        [9,2,1,'cctld','inactive.de',105,'2099-01-01','Cancelled'],
        [10,1,1,'cctld','absent.de',null,'2099-01-01','Active'],
        [11,1,1,'cctld','nested.extra.de',101,'2099-01-01','Active'],
        [12,2,1,'cctld','account.DE',105,'2099-01-01','Active'],
    ];
    foreach ($fixtures as [$id,$client,$order,$module,$name,$contact,$expiry,$status]) {
        $domain->execute([$id,$client,$order,$module,$name,$expiry,$status]);
        if ($contact !== null) {
            $registry->execute([$name,$contact,$expiry]);
        }
    }

    $log = new class { public function warning(string $message): void {} };
    $check = static function (array $config, array $expected) use ($pdo, $log): array {
        $rows = (new WHMCS($pdo, $config, $log))->getValidationRows('2026-12-29');
        $rows = array_column($rows, null, 'id');
        $actual = [];
        foreach ($rows as $id => $row) {
            $actual[$id] = [(bool)$row['validation_email_only'], !empty($row['validation_deferred'])];
        }
        ksort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Unexpected scope: ' . json_encode($actual));
        }
        return $rows;
    };

    $baseline = [1 => [false,false], 3 => [false,false]];
    $check([], $baseline);
    $check(['validation_cctlds' => []], $baseline);
    if ((int)$pdo->query('SELECT COUNT(*) FROM namingo_contact_validation')->fetchColumn() !== 2) {
        throw new RuntimeException('Modern validation records were not inserted.');
    }
    $config = ['validation_cctlds' => ['.DE','co.uk','de']];
    $expected = [1 => [false,false], 2 => [true,false], 3 => [true,false],
        5 => [true,true], 6 => [true,true], 7 => [true,true], 10 => [true,true], 12 => [true,false]];
    $rows = $check($config, $expected);
    if ($rows[2]['registrant_email'] !== 'holder@example.test'
        || $rows[2]['verification_key'] !== $rows[3]['verification_key']
        || $rows[2]['verification_key'] === $rows[1]['verification_key']
        || $rows[6]['registrant_email'] !== '' || $rows[10]['registrant_email'] !== '') {
        throw new RuntimeException('Wrong registrant contact, fallback or token identity.');
    }
    $driver = new WHMCS($pdo, $config, $log);
    $token = $driver->getOrCreateValidationToken($rows[2] + ['force_new_token' => true]);
    $stmt = $pdo->prepare('SELECT client_id, contact_id FROM namingo_contact_validation WHERE validation_token = ?');
    $stmt->execute([$token]);
    $owner = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$owner || (int)$owner['client_id'] !== 1 || (int)$owner['contact_id'] !== 10) {
        throw new RuntimeException('Token not associated with the selected order contact.');
    }
    $stmt->closeCursor();

    try {
        $check(['validation_cctlds' => ['com']], []);
        throw new LogicException('A gTLD was accepted as an email-only ccTLD.');
    } catch (InvalidArgumentException $expectedException) {
        // Invalid opt-in fails closed.
    }

    $pdo->exec("DELETE FROM tblregistrars WHERE registrar = 'gtld'");
    $ccOnly = $expected;
    unset($ccOnly[1]);
    $check($config, $ccOnly);
    $check([], []);
    $pdo->exec("INSERT INTO tblregistrars VALUES ('gtld','gtld')");

    // A real legacy registry contact is itself the token identity; missing
    // registry data cannot appear in the inner-join legacy query.
    $pdo->exec('DROP TABLE namingo_contact_validation');
    $check([], $baseline);
    unset($expected[10]);
    $expected[5] = [true,false];
    $expected[7] = [true,false];
    $rows = $check($config, $expected);
    $token = $driver->getOrCreateValidationToken($rows[5] + ['force_new_token' => true]);
    $stmt = $pdo->prepare('SELECT id FROM namingo_contact WHERE validation_log = ?');
    $stmt->execute([$token]);
    if ((int)$stmt->fetchColumn() !== 103) {
        throw new RuntimeException('Legacy token did not belong to the registry contact.');
    }
} finally {
    $pdo->exec("DROP DATABASE `{$db}`");
}

echo "PASS: WHMCS ccTLD validation scope\n";
