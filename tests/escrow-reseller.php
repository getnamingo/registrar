<?php

// Namingo Registrar - consolidated RDE regression tests
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Psr\Log\NullLogger;
use Registrar\Escrow\{LOOM, ResellerSnapshot, Submission};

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
    $pdo->exec('DELETE FROM services');
    $driver->generateRDE(1234, $snapshot([$row]));
    check($submission->validateSources(['full' => [$path]], gmdate('Y-m-d'))[0]['rows'] === 1, 'Remote-only failed.');
} finally {
    unlink($path);
}

echo "PASS: Reseller escrow consolidation\n";
