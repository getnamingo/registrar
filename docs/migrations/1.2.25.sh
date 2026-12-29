#!/usr/bin/env bash

set -Eeuo pipefail

case "${1:-}" in
    pre)
        # No pre-upgrade actions required.
        ;;

    post)
        CONFIG_FILE="${NAMINGO_INSTALL_DIR:-/opt/registrar}/automation/config.php"
        PHP_BIN="php${NAMINGO_PHP_VERSION:-}"

        "$PHP_BIN" /dev/stdin "$CONFIG_FILE" <<'PHP'
<?php
$file = $argv[1];
$contents = @file_get_contents($file);
if ($contents === false) {
    fwrite(STDERR, "Cannot read $file.\n");
    exit(1);
}

// Inspect tokens without executing the installed configuration.
$tokens = [];
$offset = 0;
foreach (token_get_all($contents, TOKEN_PARSE) as $token) {
    $text = is_array($token) ? $token[1] : $token;
    if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        $tokens[] = [$text, $offset];
    }
    $offset += strlen($text);
}

$positions = [];
foreach ($tokens as $i => [$text, $offset]) {
    $next = $tokens[$i + 1][0] ?? '';
    if (in_array($text, ["'validation_cctlds'", '"validation_cctlds"'], true)
        && in_array($next, ['=>', ']'], true)) {
        echo "validation_cctlds already exists; leaving it unchanged.\n";
        exit(0);
    }
    if ($text === '$config' && $next === '=') {
        $opening = $tokens[$i + 2][0] ?? '';
        if ($opening === '[') {
            $positions[] = $tokens[$i + 2][1] + 1;
        } elseif (strtolower($opening) === 'array' && ($tokens[$i + 3][0] ?? '') === '(') {
            $positions[] = $tokens[$i + 3][1] + 1;
        }
    }
}

if (count($positions) !== 1) {
    fwrite(STDERR, "Cannot locate a unique configuration array in $file; no changes made.\n");
    exit(1);
}

$offset = $positions[0];
$newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
$block = $newline
    . "    // FOSSBilling and WHMCS: optional ccTLD email-only validation." . $newline
    . "    'validation_cctlds' => [],";
if (!str_starts_with(substr($contents, $offset), $newline)) {
    $block .= $newline;
}
$updated = substr_replace($contents, $block, $offset, 0);
token_get_all($updated, TOKEN_PARSE);

// Backup the original configuration once, as in previous migrations.
$backup = $file . '.pre-1.2.25';
if (!file_exists($backup)) {
    $handle = @fopen($backup, 'x');
    if ($handle === false) {
        fwrite(STDERR, "Cannot create backup $backup; no changes made.\n");
        exit(1);
    }
    if (!chmod($backup, 0600) || fwrite($handle, $contents) !== strlen($contents)) {
        fclose($handle);
        @unlink($backup);
        fwrite(STDERR, "Cannot write backup $backup; no changes made.\n");
        exit(1);
    }
    fclose($handle);
}

if (file_put_contents($file, $updated, LOCK_EX) !== strlen($updated)) {
    fwrite(STDERR, "Cannot update $file; restore $backup.\n");
    exit(1);
}

echo "Added empty validation_cctlds setting. Backup: $backup\n";
PHP
        ;;

    *)
        echo "Usage: $0 {pre|post}" >&2
        exit 2
        ;;
esac
