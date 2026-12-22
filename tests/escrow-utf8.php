<?php

/*
 * Namingo Registrar - escrow contact text regression tests
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

require_once __DIR__ . '/../automation/src/Escrow/EscrowInterface.php';
require_once __DIR__ . '/../automation/src/Escrow/FOSS.php';
require_once __DIR__ . '/../automation/src/Escrow/WHMCS.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach ([Registrar\Escrow\FOSS::class, Registrar\Escrow\WHMCS::class] as $backend) {
    $class = new ReflectionClass($backend);
    $generator = $class->newInstanceWithoutConstructor();
    $cleanText = $class->getMethod('cleanText');

    // The ordinal indicator is valid UTF-8 and must not blank the address.
    $cleaned = $cleanText->invoke($generator, "Rua de Teste, 13 - 6\u{00BA}Dto");
    check(
        is_string($cleaned) && preg_match('//u', $cleaned) === 1
        && str_starts_with($cleaned, 'Rua de Teste 13 - 6')
        && str_ends_with($cleaned, 'Dto'),
        "$backend: valid UTF-8 address was lost or corrupted."
    );

    check($cleanText->invoke($generator, '') === '', "$backend: empty optional field changed.");
    check($cleanText->invoke($generator, 'Example  &amp;  Co.') === 'Example Co.', "$backend: normal cleaning changed.");

    // A bare Latin-1 ordinal byte is not valid UTF-8; fail, do not erase.
    try {
        $cleanText->invoke($generator, "Rua de Teste, 13 - 6\xBADto");
        throw new RuntimeException("$backend: invalid UTF-8 was silently accepted.");
    } catch (UnexpectedValueException) {
        // Expected.
    }

    if ($backend === Registrar\Escrow\WHMCS::class) {
        $email = 'contact+tag_test@example.test';
        check($cleanText->invoke($generator, $email, true) === $email, 'WHMCS: email cleaning changed.');
    }
}

echo "PASS: escrow UTF-8 regression checks\n";
