<?php

// Run with: php tests/rdap-address.php
// SPDX-License-Identifier: MIT

declare(strict_types=1);

require_once __DIR__ . '/../rdap/helpers.php';
require_once __DIR__ . '/../rdap/src/RDAP/RdapInterface.php';

foreach (['WHMCS', 'FOSS', 'LOOM', 'ONE'] as $backend) {
    require_once __DIR__ . "/../rdap/src/RDAP/$backend.php";
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function address(array $entity): ?array
{
    foreach ($entity['vcardArray'][1] ?? [] as $property) {
        if ($property[0] === 'adr') {
            return $property;
        }
    }

    return null;
}

$config = ['minimum_data' => true, 'registrar_url' => 'https://example.test'];
$cases = [
    [" bg \r\n", "\n", 'BG', ''],
    ["\tca ", " Québec \r\n", 'CA', 'Québec'],
    ['BG', 'New York', 'BG', 'New York'],
    ['BG', "bad\nstate", 'BG', ''],
    ["B\nG", 'Sofia', null, 'Sofia'],
    ['BGR', 'Sofia', null, 'Sofia'],
    [" \n", "\t", null, ''],
    [null, null, null, ''],
];

foreach (['WHMCS', 'FOSS', 'LOOM', 'ONE'] as $backend) {
    $class = "Registrar\\RDAP\\$backend";
    $adapter = new $class();
    [$countryKey, $regionKey] = match ($backend) {
        'FOSS' => ['contact_country', 'contact_state'],
        'ONE' => ['registrant_country', 'registrant_state'],
        default => ['cc', 'sp'],
    };

    foreach ($cases as [$country, $region, $expectedCountry, $expectedRegion]) {
        $contact = [$countryKey => $country, $regionKey => $region];
        $card = $adapter->mapContactToVCard($contact, 'registrant', $config, 'example.test');
        $adr = address($card);

        if ($backend === 'ONE' && $expectedCountry === null && $expectedRegion === '') {
            check($adr === null, "$backend: absent location must not produce an address.");
            continue;
        }

        check($adr !== null, "$backend: missing address.");
        check(json_encode($adr[1]) === json_encode($expectedCountry === null
            ? new stdClass() : ['cc' => $expectedCountry]), "$backend: invalid country parameters.");
        check($adr[2] === 'text' && $adr[3] === ['', '', '', '', $expectedRegion, '', ''],
            "$backend: incorrect minimum-data address.");
    }

    echo "PASS: $backend RDAP address\n";
}

// Imported reseller data can reach the mapper through the cached ONE record.
$one = new Registrar\RDAP\ONE(['registrant_country' => " bg\n", 'registrant_state' => "\n"]);
$card = $one->mapContactToVCard([], 'registrant', $config, 'example.test');
check(address($card) === ['adr', ['cc' => 'BG'], 'text', ['', '', '', '', '', '', '']],
    'ONE: cached location was not normalized.');
check(address($one->mapContactToVCard([], 'technical', $config, 'example.test')) === null,
    'ONE: location must not be published for other roles.');

// Cached records should use the existing billing contact route even without contact_uri.
foreach (['foss' => '/contact?domain=example.test',
    'whmcs' => '/index.php?m=namingo_registrar&page=contact&domain=example.test'] as $backend => $path) {
    $billingConfig = ['backend' => $backend, 'registrar_url' => 'https://example.test'];
    $expected = ['contact-uri', new stdClass(), 'uri', 'https://example.test' . $path];
    foreach ([$one, new Registrar\RDAP\ONE([])] as $imported) {
        $card = $imported->mapContactToVCard([], 'registrant', $billingConfig, 'example.test');
        check(end($card['vcardArray'][1]) == $expected, "$backend: cached registrant contact URL missing.");
    }
    $card = (new Registrar\RDAP\ONE())->mapContactToVCard([], 'registrant', $billingConfig, 'example.test');
    check(!isset($card['vcardArray']), 'Native ONE must not assume a billing contact URL.');
    $card = $one->mapContactToVCard([], 'registrant',
        $billingConfig + ['contact_uri' => 'https://contact.example.test'], 'example.test');
    $expected[3] = 'https://contact.example.test' . $path;
    check(end($card['vcardArray'][1]) == $expected, "$backend: explicit contact URL must take precedence.");
}

echo "PASS: ONE cached RDAP address\n";
