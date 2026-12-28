<?php

// Use a disposable TEST_MYSQL_DSN with the billing module's namingo_reseller_rdds table.
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Registrar\{RddsSync, ResellerRdds};

require_once __DIR__ . '/../automation/vendor/autoload.php';
require_once __DIR__ . '/../rdap/helpers.php';
require_once __DIR__ . '/../rdap/src/RDAP/RdapInterface.php';
require_once __DIR__ . '/../rdap/src/RDAP/ONE.php';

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
$enabled = <<<'PHP'
<?php
$config = [
    'escrow' => ['backend' => 'BACKEND', 'reseller' => ['enabled' => false]],
    'rdds' => ['reseller' => ['enabled' => true, 'url' => 'https://reseller.example.test/v1/rdds']],
];
PHP;
$path = tempnam(sys_get_temp_dir(), 'rdds-test-');
try {
    foreach (['FOSS', 'WHMCS'] as $backend) {
        $settings = str_replace('BACKEND', $backend, $enabled);
        file_put_contents($path, '<?php $config = ["escrow" => ["backend" => "' . $backend . '", "reseller" => ["enabled" => true]]];');
        $pdo = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASSWORD') ?: '');
        [$companies, $links, $localId] = ResellerRdds::tables($backend);
        $pdo->exec("CREATE TEMPORARY TABLE $companies (id INT AUTO_INCREMENT PRIMARY KEY, identifier VARCHAR(100) UNIQUE,
            name VARCHAR(255), status VARCHAR(16) DEFAULT 'active') ENGINE=InnoDB");
        $pdo->exec("CREATE TEMPORARY TABLE $links (id INT AUTO_INCREMENT PRIMARY KEY, domain VARCHAR(255) UNIQUE,
            reseller_id INT, $localId INT) ENGINE=InnoDB");
        $pdo->exec('CREATE TEMPORARY TABLE service_domain (sld VARCHAR(255), tld VARCHAR(255))');
        $pdo->exec('CREATE TEMPORARY TABLE namingo_domain (name VARCHAR(255))');
        // Shadow the module's table for this connection without writing to it.
        $pdo->exec('CREATE TEMPORARY TABLE rdds_test LIKE namingo_reseller_rdds');
        $pdo->exec('CREATE TEMPORARY TABLE namingo_reseller_rdds LIKE rdds_test');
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
        file_put_contents($path, $settings);
        check($lookup('BÜCHER.com')['reseller'] === 'Example Ltd', 'IDN or approved name missing.');
        check(!ResellerRdds::lookup($pdo, ['registrar_iana' => 999] + $config, 'bücher.com', $path), 'Wrong IANA ID.');
        check($lookup('anonymous.com')['reseller'] === null && $lookup('manual.com')['reseller'] === null,
            'Unapproved or manual names exposed.');
        check(!ResellerRdds::lookup($pdo, ['backend' => 'ONE'] + $config, 'bücher.com', $path), 'ONE must not import.');
        file_put_contents($path, str_replace('true', 'false', $settings));
        check($lookup('bücher.com') === null, 'Disabled flag exposed a domain.');
        unlink($path);
        check($lookup('bücher.com') === null, 'Missing configuration exposed a domain.');
        file_put_contents($path, $settings);

        $location = ['registrantCountry' => 'CA', 'registrantState' => 'Québec'];
        $sync([$location + $row]);
        $record = $lookup('bücher.com');
        check($record['registrant_country'] === 'CA' && $record['registrant_state'] === 'Québec',
            'WHOIS registrant location missing.');
        $adapter = new \Registrar\RDAP\ONE($record);
        $card = $adapter->mapContactToVCard([], 'registrant', $config, $row['domain']);
        check($card['vcardArray'][1][2] === ['adr', ['cc' => 'CA'], 'text', ['', '', '', '', 'Québec', '', '']],
            'RDAP must include only the public address fields, even without a contact URL.');
        $card = $adapter->mapContactToVCard([], 'registrant', $config + ['contact_uri' => 'https://example.test'], $row['domain']);
        check(array_column($card['vcardArray'][1], 0) === ['version', 'fn', 'adr', 'contact-uri'],
            'Registrant contact URL missing.');

        foreach ([[[$row, $row], []], [[$row], ['count' => 0]], [[$row], ['iana' => 22]],
            [[$row], ['generated_at' => '2000-01-01T00:00:00Z']], [[['reseller' => "bad\nname"] + $row], []],
            [[['registrantCountry' => 'CAN'] + $row], []], [[['registrantState' => "bad\nstate"] + $row], []]] as [$data, $bad]) {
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
        check($lookup('bücher.com')['registrant_country'] === null && $lookup('bücher.com')['registrant_state'] === null,
            'Legacy snapshot retained an old location.');
        $sync([['reseller' => null, 'registrantCountry' => 'BG', 'registrantState' => null] + $row]);
        check($lookup('bücher.com')['registrant_country'] === 'BG' && $lookup('bücher.com')['registrant_state'] === null,
            'Country without a state or approved reseller name was lost.');
        check($lookup('bücher.com')['reseller'] === null, 'Name approval was not revoked.');
        $pdo->exec("INSERT INTO service_domain VALUES ('xn--bcher-kva', '.com')");
        $pdo->exec("INSERT INTO namingo_domain VALUES ('xn--bcher-kva.com')");
        check(!$lookup('bücher.com') && $sync([$row]) === 0, 'Local registration must win.');
        $sync([]);
        check((int)$pdo->query("SELECT COUNT(*) FROM $links")->fetchColumn() === 1
            && (int)$pdo->query("SELECT reseller_id FROM $links")->fetchColumn() === 42, 'Manual mapping changed.');
        echo "PASS: $backend reseller RDDS\n";
    }

    $owner = '859c5048-0822-4593-b710-e109770c127b';
    putenv('RDDS_API_RESELLER_NAMES=' . json_encode([$owner => 'Approved Ltd']));
    $pdo->exec("CREATE TEMPORARY TABLE registries (id INT PRIMARY KEY);
        CREATE TEMPORARY TABLE object_ownership (registry_id INT, object_type VARCHAR(16), object_name VARCHAR(253),
            reseller_id CHAR(36), active INT, domain_state VARCHAR(16), domain_expires_on DATE);
        CREATE TEMPORARY TABLE one_registration_feed (registry_id INT, domain_name VARCHAR(253), reseller_id CHAR(36),
            automation_id INT, public_rdds JSON, registrar_expires_at DATETIME, registrant_country CHAR(2), registrant_state VARCHAR(128));
        CREATE TEMPORARY TABLE resellers (id CHAR(36), role INT, billing_type VARCHAR(16), company VARCHAR(255));
        INSERT INTO registries VALUES (1), (2);
        INSERT INTO resellers VALUES ('$owner', 1, 'company', 'Approved Ltd');
        INSERT INTO object_ownership VALUES (1, 'domain', 'native.com', '$owner', 1, 'active', NULL);
        INSERT INTO one_registration_feed VALUES (1, 'native.com', '$owner', 42, '{}', NULL, 'ca', 'Québec')");
    $native = static fn() => ResellerRdds::one($pdo, 'native.com');
    $record = $native();
    check($record['reseller'] === 'Approved Ltd' && !isset($record['reseller_id']), 'Native ONE reseller approval failed.');
    $card = (new \Registrar\RDAP\ONE())->mapContactToVCard($record, 'registrant', [], 'native.com');
    check($card['vcardArray'][1][2] === ['adr', ['cc' => 'CA'], 'text', ['', '', '', '', 'Québec', '', '']],
        'Native ONE public location missing.');
    $pdo->exec("UPDATE resellers SET company = 'Approved LTD'");
    check($native()['reseller'] === null && $native()['registrant_country'] === 'CA', 'Company edit retained approval.');
    $pdo->exec("UPDATE resellers SET company = 'Approved Ltd', billing_type = 'individual'");
    check($native()['reseller'] === null, 'Individual exposed as a reseller.');
    $pdo->exec("INSERT INTO object_ownership VALUES (2, 'domain', 'native.com', '$owner', 1, 'active', NULL)");
    check($native() === null, 'Ambiguous ONE domain returned.');
    echo "PASS: native ONE RDDS\n";
} finally {
    if (is_file($path)) {
        unlink($path);
    }
}
