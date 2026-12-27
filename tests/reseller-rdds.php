<?php

// Namingo Registrar - run with TEST_MYSQL_DSN pointing at a disposable test database.
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Registrar\{RddsSync, ResellerRdds};

require_once __DIR__ . '/../automation/vendor/autoload.php';

if (!getenv('TEST_MYSQL_DSN')) {
    exit("Set TEST_MYSQL_DSN to run the RDDS integration tests.\n");
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$meta = ['version' => 1, 'iana' => 1234, 'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'snapshot_id' => '859c5048-0822-4593-b710-e109770c127b'];
$row = ['domain' => 'xn--bcher-kva.com', 'iana' => 1234, 'reseller' => 'Example Ltd',
    'registrarExpirationDate' => '2030-07-08T17:15:00Z',
    'public_rdds' => ['handle' => 'REG-1', 'status' => ['clientTransferProhibited'],
        'nameservers' => ['ns1.example.com']]];
$enabled = '{"enabled":true,"url":"https://reseller.example.test/v1/rdds"}';
$path = tempnam(sys_get_temp_dir(), 'rdds-test-');
try {
    foreach (['FOSS', 'WHMCS'] as $backend) {
        $pdo = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASSWORD') ?: '');
        [$companies, $links, $localId] = ResellerRdds::tables($backend);
        $pdo->exec("CREATE TEMPORARY TABLE $companies (id INT AUTO_INCREMENT PRIMARY KEY, identifier VARCHAR(100) UNIQUE,
            name VARCHAR(255), status VARCHAR(16) DEFAULT 'active') ENGINE=InnoDB");
        $pdo->exec("CREATE TEMPORARY TABLE $links (id INT AUTO_INCREMENT PRIMARY KEY, domain VARCHAR(255) UNIQUE,
            reseller_id INT, $localId INT) ENGINE=InnoDB");
        $pdo->exec('CREATE TEMPORARY TABLE service_domain (sld VARCHAR(255), tld VARCHAR(255))');
        $pdo->exec('CREATE TEMPORARY TABLE namingo_domain (name VARCHAR(255))');
        $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE',
            file_get_contents(__DIR__ . '/../docs/reseller-rdds.sql')));
        $pdo->exec("INSERT INTO $links (domain, reseller_id, $localId) VALUES ('manual.com', 42, 99)");

        $config = ['backend' => $backend, 'registrar_iana' => '1234'];
        $sync = static fn(array $data, array $override = []) => RddsSync::replace($pdo, $backend, 1234,
            json_encode(['meta' => $override + $meta + ['count' => count($data)], 'data' => $data], JSON_THROW_ON_ERROR));
        $lookup = static fn(string $name) => ResellerRdds::lookup($pdo, $config, $name, $path);
        $portfolio = [$row, ['domain' => 'manual.com'] + $row, ['domain' => 'anonymous.com', 'reseller' => null] + $row];
        $sync($portfolio);
        $sync($portfolio);
        check((int)$pdo->query("SELECT COUNT(*) FROM $companies")->fetchColumn() === 1, 'Duplicate company.');
        check($lookup('bücher.com') === null, 'Missing flag exposed a domain.');
        file_put_contents($path, $enabled);
        check($lookup('BÜCHER.com')['reseller'] === 'Example Ltd', 'IDN or approved name missing.');
        check(!ResellerRdds::lookup($pdo, ['registrar_iana' => 999] + $config, 'bücher.com', $path), 'Wrong IANA ID.');
        check($lookup('anonymous.com')['reseller'] === null && $lookup('manual.com')['reseller'] === null,
            'Unapproved or manual names exposed.');
        check(ResellerRdds::settings('ONE', $path) === null, 'ONE must not import.');
        file_put_contents($path, str_replace('true', 'false', $enabled));
        check($lookup('bücher.com') === null, 'Disabled flag exposed a domain.');
        unlink($path);
        check($lookup('bücher.com') === null, 'Missing configuration exposed a domain.');
        file_put_contents($path, $enabled);

        foreach ([[[$row, $row], []], [[$row], ['count' => 0]], [[$row], ['iana' => 22]],
            [[$row], ['generated_at' => '2000-01-01T00:00:00Z']], [[['reseller' => "bad\nname"] + $row], []]] as [$data, $bad]) {
            try {
                $sync($data, $bad);
                throw new LogicException('Invalid snapshot accepted.');
            } catch (RuntimeException) {
                check($lookup('bücher.com')['reseller'] === 'Example Ltd', 'Invalid snapshot replaced good data.');
            }
        }
        $pdo->prepare("INSERT INTO $companies (identifier, name) VALUES (?, 'Conflict')")
            ->execute([ResellerRdds::identifier('Other Ltd')]);
        try {
            $sync([['reseller' => 'Other Ltd'] + $row]);
            throw new LogicException('Conflicting reseller identifier accepted.');
        } catch (RuntimeException) {
            check($lookup('bücher.com')['reseller'] === 'Example Ltd', 'Failed sync did not roll back.');
        }
        $pdo->exec("UPDATE namingo_reseller_rdds SET synced_at = '2000-01-01 00:00:00'");
        check(!$lookup('bücher.com'), 'Stale cache was served.');
        $sync([['reseller' => 'New Ltd'] + $row]);
        check($lookup('bücher.com')['reseller'] === 'New Ltd' && !$lookup('anonymous.com'), 'Change or removal missed.');
        $sync([['reseller' => null] + $row]);
        check($lookup('bücher.com')['reseller'] === null, 'Name approval was not revoked.');
        $pdo->exec("INSERT INTO service_domain VALUES ('xn--bcher-kva', '.com')");
        $pdo->exec("INSERT INTO namingo_domain VALUES ('xn--bcher-kva.com')");
        check(!$lookup('bücher.com') && $sync([$row]) === 0, 'Local registration must win.');
        $sync([]);
        check((int)$pdo->query("SELECT COUNT(*) FROM $links")->fetchColumn() === 1
            && (int)$pdo->query("SELECT reseller_id FROM $links")->fetchColumn() === 42, 'Manual mapping changed.');
        file_put_contents($path, '{}');
        echo "PASS: $backend reseller RDDS\n";
    }
} finally {
    if (is_file($path)) {
        unlink($path);
    }
}
