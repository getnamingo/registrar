<?php

// Run against a disposable TEST_MYSQL_DSN; only connection-local temporary tables are written.
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Registrar\Backend\ONE;

require_once __DIR__ . '/../automation/src/Backend/DriverInterface.php';
require_once __DIR__ . '/../automation/src/Backend/AbstractDriver.php';
require_once __DIR__ . '/../automation/src/Backend/ONE.php';

if (!getenv('TEST_MYSQL_DSN')) {
    exit("Set TEST_MYSQL_DSN to run the ONE annual reminder integration test.\n");
}

$pdo = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root',
    getenv('TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TEMPORARY TABLE schema_migrations (version VARCHAR(64) PRIMARY KEY)');
$pdo->exec('CREATE TEMPORARY TABLE registry_tlds (registry_id INT, tld VARCHAR(64), escrow_required BOOLEAN)');
$pdo->exec("CREATE TEMPORARY TABLE object_ownership (
    registry_id INT, object_name VARCHAR(255), reseller_id INT, object_type VARCHAR(16),
    active BOOLEAN, domain_state VARCHAR(16))");
$pdo->exec("CREATE TEMPORARY TABLE one_registration_feed (
    registry_id INT, domain_name VARCHAR(255), reseller_id INT, automation_id INT,
    creation_date DATETIME, registrar_expires_at DATETIME NULL,
    registrant_name VARCHAR(128), registrant_organization VARCHAR(128),
    registrant_street VARCHAR(128), registrant_city VARCHAR(128), registrant_state VARCHAR(128),
    registrant_postal_code VARCHAR(32), registrant_country VARCHAR(2),
    registrant_phone VARCHAR(32), registrant_email VARCHAR(255), public_rdds JSON)");
$pdo->exec("INSERT INTO registry_tlds VALUES (1, 'com', 1), (1, 'de', 0), (1, 'uk', 0)");
$owner = $pdo->prepare('INSERT INTO object_ownership VALUES (1, ?, 1, ?, ?, ?)');
$feed = $pdo->prepare("INSERT INTO one_registration_feed
    (registry_id, domain_name, reseller_id, automation_id, creation_date, registrar_expires_at, registrant_email, public_rdds)
    VALUES (1, ?, 1, ?, ?, ?, 'holder@example.test', '{}')");
$fixtures = [
    // name, creation, expiration, active, domain state
    ['legacy.com', '2024-02-29', '2030-01-01', 1, 'active'],
    ['missing-expiry.com', '2024-02-29', null, 1, 'active'],
    ['opted.de', '2024-02-29', null, 1, 'active'],
    ['opted.co.uk', '2024-02-29', '2030-01-01', 1, 'active'],
    ['not-opted.uk', '2024-02-29', '2030-01-01', 1, 'active'],
    ['expired.de', '2024-02-29', '2026-01-01', 1, 'active'],
    ['inactive.de', '2024-02-29', null, 0, 'active'],
    ['deleted.de', '2024-02-29', null, 1, 'deleted'],
    ['new.de', '2027-02-28', null, 1, 'active'],
    ['other-date.de', '2024-03-01', null, 1, 'active'],
];
foreach ($fixtures as $i => [$name, $creation, $expiry, $active, $state]) {
    $owner->execute([$name, 'domain', $active, $state]);
    $feed->execute([$name, $i + 1, $creation, $expiry]);
}

$driver = new ONE($pdo, [], new stdClass());
$check = static function (array $expected) use ($driver): void {
    $rows = $driver->getWdrpDomains('2027-02-28');
    $actual = array_column($rows, 'domain_name');
    if ($actual !== $expected || array_unique(array_column($rows, 'registrant_email')) !== ['holder@example.test']) {
        throw new RuntimeException('Unexpected reminder recipients: ' . json_encode($rows));
    }
};

// Older ONE installations must work without the migration-022 view.
$check(['legacy.com']);

// Represent migration 022's view output in a temporary table. Its suffix
// selection is owned by ONE/Reseller; this test exercises Registrar's join.
$pdo->exec("CREATE TEMPORARY TABLE one_validation_scope (
    registry_id INT, domain_name VARCHAR(255), reseller_id INT, enforce_validation BOOLEAN)");
$pdo->exec("INSERT INTO schema_migrations VALUES ('022_registrant_verification')");
$scope = $pdo->prepare('INSERT INTO one_validation_scope VALUES (1, ?, 1, ?)');
foreach ($fixtures as [$name]) {
    if ($name !== 'not-opted.uk') {
        $scope->execute([$name, (int)str_ends_with($name, '.com')]);
    }
}
$check(['legacy.com', 'opted.co.uk', 'opted.de']);

// Disabling the opt-in removes a domain from the next reminder selection.
$pdo->exec("DELETE FROM one_validation_scope WHERE domain_name = 'opted.de'");
$check(['legacy.com', 'opted.co.uk']);

// A different reseller's snapshot must never become the reminder recipient.
$pdo->exec("UPDATE one_registration_feed SET reseller_id = 2 WHERE domain_name = 'opted.co.uk'");
try {
    $driver->getWdrpDomains('2027-02-28');
    throw new LogicException('Missing owner-matched snapshot was accepted.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'Missing or ambiguous ONE registration data')) {
        throw $e;
    }
}

echo "PASS: ONE annual registration reminders\n";
