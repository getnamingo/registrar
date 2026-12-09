<?php
/*
 * Namingo Registrar
 * Copyright (c) 2023-2026 Association NAMINGO
 * SPDX-License-Identifier: MIT
 */
declare(strict_types=1);

use Registrar\Backend\ONE;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}
$token = $method === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
$valid = is_string($token) && preg_match('/^[1-9][0-9]{0,18}\.[0-9a-f]{64}$/D', $token);
$confirm = $method === 'GET' && $valid;
$message = 'This verification link is invalid or no longer current. Please use your latest validation email or contact support.';
if (!$valid) {
    http_response_code(400);
} elseif ($confirm) {
    $message = 'Confirm that this is your email address and that you have received the registration contact verification request.';
} else {
    try {
        require dirname(__DIR__) . '/vendor/autoload.php';
        // Dedicated public-confirmation database credentials; do not load private automation config.
        $dsn = getenv('ONE_VALIDATION_DSN');
        $user = getenv('ONE_VALIDATION_DB_USER');
        $password = getenv('ONE_VALIDATION_DB_PASSWORD');
        if (!$dsn || !$user || $password === false || !str_starts_with($dsn, 'mysql:')) {
            throw new RuntimeException('Public validation database is not configured.');
        }
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $driver = new ONE($pdo, [], new stdClass());
        if ($driver->confirmValidationToken($token)) {
            $message = 'Your email address has been verified for the current registration contact details. The registrar will process restoration of any validation-only suspension.';
        } else {
            http_response_code(400);
        }
    } catch (Throwable $e) {
        error_log('ONE public validation confirmation failed (' . get_class($e) . ').');
        http_response_code(503);
        $message = 'Verification is temporarily unavailable. Please try the link again shortly.';
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Registration contact verification</title>
<style>body{font:16px system-ui,sans-serif;line-height:1.6;max-width:40rem;margin:12vh auto;padding:0 1.5rem;color:#17202a}h1{font-size:1.55rem}button{font:inherit;background:#17202a;color:#fff;border:0;border-radius:.4rem;padding:.7rem 1.2rem;cursor:pointer}button:focus-visible{outline:3px solid #1677c9;outline-offset:3px}</style>
</head><body>
<main><h1>Registration contact verification</h1><p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php if ($confirm): ?>
<form method="post" action="?">
<input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
<button type="submit">Confirm email address</button>
</form>
<?php endif; ?>
</main></body></html>
