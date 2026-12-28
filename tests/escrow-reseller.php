<?php

// Namingo Registrar - consolidated RDE regression tests
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Psr\Log\NullLogger;
use Registrar\Escrow\{FOSS, LOOM, ResellerSnapshot, Submission, WHMCS};

require_once __DIR__ . '/../automation/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $run): void
{
    try {
        $run();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('Unexpectedly accepted invalid escrow input.');
}

$config = ['ianaID' => 1234, 'specification' => 2024, 'backend' => 'LOOM'];
check(!ResellerSnapshot::enabled($config), 'Must be opt-in.');
$config['reseller'] = ['enabled' => true];
foreach (['FOSS', 'WHMCS', 'LOOM', 'Custom', 'ONE', 'Other'] as $backend) {
    check(ResellerSnapshot::enabled(['backend' => $backend] + $config) === !in_array($backend, ['ONE', 'Other'], true), $backend);
}
check(!ResellerSnapshot::enabled(['specification' => 2007] + $config), 'Legacy escrow must stay local.');
rejects(fn() => ResellerSnapshot::fetch($config));
rejects(fn() => ResellerSnapshot::fetch(['reseller' => [
    'enabled' => true, 'url' => 'http://example.test/v1/escrow', 'token' => str_repeat('a', 64),
]] + $config));

$row = ['iana' => 1234, 'domain' => 'xn--bcher-kva.com', 'expiration-date' => '2030-01-01T00:00:00Z',
    'rt-name' => 'A, "B"', 'rt-street' => '1 Example St', 'rt-city' => 'Sofia', 'rt-state' => '',
    'rt-zip' => '', 'rt-country' => 'BG', 'rt-phone' => '+359.21234567', 'rt-email' => 'a@example.com',
    'rt-org' => '', 'bc-name' => 'A, "B"'];
$meta = ['version' => 1, 'iana' => 1234, 'snapshot_id' => '859c5048-0822-4593-b710-e109770c127b',
    'generated_at' => gmdate('Y-m-d\TH:i:s\Z')];
$snapshot = static fn(array $data, array $override = []) => ResellerSnapshot::decode(json_encode([
    'meta' => $override + $meta + ['count' => count($data)], 'data' => $data,
], JSON_THROW_ON_ERROR), $config);

foreach ([['iana' => 123], ['version' => 2], ['count' => 0], ['generated_at' => '2020-01-01T00:00:00Z']] as $bad) {
    rejects(fn() => $snapshot([$row], $bad));
}
rejects(fn() => ResellerSnapshot::decode('{"data":[', $config));
rejects(fn() => $snapshot([$row, $row]));
rejects(fn() => $snapshot([['iana' => 123] + $row]));
rejects(fn() => $snapshot([['rt-email' => ''] + $row]));
rejects(fn() => $snapshot([['expiration-date' => 'invalid'] + $row]));
rejects(fn() => $snapshot([['rt-org' => 'Example Ltd'] + $row]));
rejects(fn() => $snapshot([])->summary());

// Exercise the real backend and native source validator without keys or upload.
$pdo = new PDO('sqlite::memory:');
$pdo->sqliteCreateFunction('DATE_FORMAT', static fn($date, $format) => $date, 2);
$pdo->exec('CREATE TABLE services (service_name, expires_at, config, type)');
$contact = ['name' => $row['rt-name'], 'street1' => '1 Example St', 'city' => 'Sofia',
    'cc' => 'BG', 'phone' => $row['rt-phone'], 'email' => $row['rt-email']];
$pdo->prepare("INSERT INTO services VALUES ('Direct.com', ?, ?, 'domain')")->execute([
    $row['expiration-date'], json_encode(['contacts' => ['registrant' => $contact, 'billing' => $contact]])]);
$path = tempnam(sys_get_temp_dir(), 'escrow-test-');
try {
    $driver = new LOOM($pdo, $path, '');
    $driver->generateRDE(1234);
    $local = file_get_contents($path);
    $driver->generateRDE(1234, $snapshot([]));
    check(str_replace("\r\n", "\n", file_get_contents($path)) === $local, 'Empty remote changed local records.');

    $overlap = ['domain' => 'direct.com'] + $row;
    $mixed = $snapshot([$row, $overlap]);
    $driver->generateRDE(1234, $mixed);
    $summary = $mixed->summary();
    check($summary['reseller_added'] === 1 && $summary['overlap'] === 1, 'Incorrect overlap handling.');
    $submission = new Submission($config, new NullLogger());
    $entries = $submission->validateSources(['full' => [$path]], gmdate('Y-m-d'));
    check(count($entries) === 1 && $entries[0]['rows'] === 2, 'Expected one deposit with two records.');

    $before = file_get_contents($path);
    rejects(fn() => $driver->generateRDE(1234, $snapshot([['rt-name' => 'Different'] + $overlap])));
    check(file_get_contents($path) === $before, 'Conflict replaced the last deposit.');
    $orgConfig = ['rdeRequireOrganization' => true] + $config;
    $org = ResellerSnapshot::decode(json_encode(['meta' => $meta + ['count' => 1],
        'data' => [['rt-org' => 'Example Ltd'] + $row]], JSON_THROW_ON_ERROR), $orgConfig);
    $driver->generateRDE(1234, $org);
    (new Submission($orgConfig, new NullLogger()))->validateSources(['full' => [$path]], gmdate('Y-m-d'));
    check(str_contains(file_get_contents($path), '"Example Ltd"'), 'Lost organization.');
    // Local contact sources must not substitute a billing or account organization.
    $pdo->sqliteCreateFunction('CONCAT', static fn(...$parts) => implode('', $parts));
    $company = 'Café "A", Ltd';
    $pdo->prepare('UPDATE services SET config = ?')->execute([json_encode(['contacts' => [
        'registrant' => ['org' => $company] + $contact, 'billing' => $contact]])]);
    $pdo->exec("CREATE TABLE client (id, aid, first_name, last_name, company, address_1, city, state, postcode, country, phone_cc, phone, email);
        CREATE TABLE service_domain (id INTEGER, sld, tld, expires_at, contact_first_name, contact_last_name, contact_company,
            contact_address1, contact_city, contact_state, contact_postcode, contact_country, contact_phone_cc, contact_phone, contact_email);
        CREATE TABLE domain_meta (domain_id, registrant_contact_id, billing_contact_id);
        INSERT INTO domain_meta VALUES (1, 'REG', 'BILL'), (2, 'missing', NULL);
        INSERT INTO client VALUES (42, 'BILL', 'Bill', 'To', 'Billing Ltd', '', '', '', '', '', '', '', '');
        INSERT INTO service_domain (id, sld, tld, expires_at) VALUES (1, 'direct', '.com', '2030-01-01T00:00:00Z');
        INSERT INTO service_domain VALUES (2, 'fallback', '.com', '2030-01-01T00:00:00Z', 'Test', 'Holder', 'Fallback Ltd',
            'Road', 'Sofia', '', '', 'BG', '359', '21234567', 'a@example.com')");
    $pdo->prepare("INSERT INTO client VALUES (41, 'REG', 'Test', 'Holder', ?, 'Road', 'Sofia', '', '', 'BG', '359', '21234567', 'a@example.com')")
        ->execute([$company]);
    $pdo->exec("CREATE TABLE namingo_domain (id, registrant, billing, name, exdate);
        CREATE TABLE namingo_contact (id INTEGER, name, org, street1, city, sp, pc, cc, voice, email);
        CREATE TABLE tbldomains (id, domain, userid, orderid);
        CREATE TABLE tblorders (id, contactid);
        CREATE TABLE tblclients (id, firstname, lastname, companyname, address1, city, state, postcode, country, phonenumber, email);
        CREATE TABLE tblcontacts AS SELECT *, 1 AS userid FROM tblclients;
        INSERT INTO namingo_domain VALUES (1, 41, NULL, 'direct.com', '2030-01-01T00:00:00Z'),
            (2, NULL, NULL, 'fallback.com', '2030-01-01T00:00:00Z');
        INSERT INTO tbldomains VALUES (2, 'fallback.com', 1, 3);
        INSERT INTO tblorders VALUES (3, 4);
        INSERT INTO tblclients VALUES (1, 'Account', 'Owner', 'Account Ltd', 'Road', 'Sofia', 'Sofia', '1000', 'BG', '+359.21234567', 'a@example.com');
        INSERT INTO tblcontacts VALUES (4, 'Test', 'Holder', 'Fallback Ltd', 'Road', 'Sofia', 'Sofia', '1000', 'BG', '+359.21234567', 'a@example.com', 1)");
    $pdo->prepare("INSERT INTO namingo_contact VALUES (41, 'Test Holder', ?, 'Road', 'Sofia', 'Sofia', '1000', 'BG', '+359.21234567', 'a@example.com')")
        ->execute([$company]);
    foreach ([$driver, new FOSS($pdo, $path, ''), new WHMCS($pdo, $path, '')] as $source) {
        $mixed = ResellerSnapshot::decode(json_encode(['meta' => $meta + ['count' => 1],
            'data' => [['rt-org' => 'Remote Ltd'] + $row]], JSON_THROW_ON_ERROR), $orgConfig);
        $source->generateRDE(1234, $mixed);
        (new Submission($orgConfig, new NullLogger()))->validateSources(['full' => [$path]], gmdate('Y-m-d'));
        $csv = array_map(static fn($line) => str_getcsv($line, ',', '"', ''), file($path, FILE_IGNORE_NEW_LINES));
        $names = array_column($csv, count(Submission::HEADER), 0);
        check($names['domain'] === 'rt-org' && $names['direct.com'] === $company
            && $names[$row['domain']] === 'Remote Ltd', 'Organization lost or misquoted.');
        if ($source !== $driver) {
            check($names['fallback.com'] === 'Fallback Ltd', 'Wrong fallback organization.');
        }
        $before = file_get_contents($path);
        rejects(fn() => $source->generateRDE(1234, $snapshot([])));
        check(file_get_contents($path) === $before, 'Unregistered column replaced the last deposit.');
        $source->generateRDE(1234, null, true);
        check(str_contains(file_get_contents($path), 'rt-org'), 'Direct organization column missing.');
        if ($source instanceof WHMCS) {
            $pdo->exec('DELETE FROM tblcontacts');
            $source->generateRDE(1234, null, true);
            check(str_contains(file_get_contents($path), 'Account Ltd'), 'Missing WHMCS client fallback.');
        }
    }
    $pdo->exec('DELETE FROM services');
    $driver->generateRDE(1234, $snapshot([$row]));
    check($submission->validateSources(['full' => [$path]], gmdate('Y-m-d'))[0]['rows'] === 1, 'Remote-only failed.');
} finally {
    unlink($path);
}

echo "PASS: Reseller escrow consolidation\n";
