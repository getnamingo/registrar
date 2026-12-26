<?php

/*
 * Namingo Registrar
 *
 * Copyright (c) 2023-2026 Association NAMINGO
 * Copyright (c) 2025-2026 Namingo contributors
 *
 * Originally developed by Taras Kondratyuk,
 * with contributions from Terbora Ltd.
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

require_once 'vendor/autoload.php';

use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\LineFormatter;
use Pinga\Tembo\EppRegistryFactory;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// Let WHMCS load its matching Monolog classes before the logger is created.
if (strcasecmp(trim((string)($config['escrow']['backend'] ?? '')), 'WHMCS') === 0 && is_file($config['whmcs']['init_path'] ?? '/var/www/whmcs/init.php')) {
    require_once ($config['whmcs']['init_path'] ?? '/var/www/whmcs/init.php');
}

function whmcs_decrypt_setting(string $value, array $config): string
{
    if ($value === '') {
        return '';
    }

    if (function_exists('decrypt')) {
        return (string)\decrypt($value);
    }

    $api = $config['whmcs'] ?? [];
    if (
        strtolower((string)parse_url($api['api_url'] ?? '', PHP_URL_SCHEME)) !== 'https'
        || empty($api['api_identifier'])
        || empty($api['api_secret'])
    ) {
        throw new RuntimeException('Local WHMCS is unavailable; configure whmcs.api_url (HTTPS), api_identifier and api_secret.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Remote WHMCS requires the PHP cURL extension.');
    }

    static $handles = [];
    $url = (string)$api['api_url'];
    $ch = $handles[$url] ??= curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'action' => 'DecryptPassword',
            'username' => $api['api_identifier'],
            'password' => $api['api_secret'],
            'password2' => $value,
            'responsetype' => 'json',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_IPRESOLVE => !empty($api['ipv4_only']) ? CURL_IPRESOLVE_V4 : CURL_IPRESOLVE_WHATEVER,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlNumber = curl_errno($ch);
    $curlError = curl_error($ch);

    if ($response === false || $httpCode === 0) {
        throw new RuntimeException(
            'WHMCS DecryptPassword transport failed (cURL ' . $curlNumber . ': ' . ($curlError ?: 'no HTTP response') . ').'
        );
    }
    if ($httpCode !== 200) {
        throw new RuntimeException('WHMCS DecryptPassword request failed (HTTP ' . $httpCode . ').');
    }

    $result = json_decode($response, true);
    if (!is_array($result)) {
        throw new RuntimeException('WHMCS DecryptPassword did not return JSON; check the API URL, redirect rules and reverse proxy.');
    }
    if (
        ($result['result'] ?? '') !== 'success'
        || !isset($result['password'])
        || !is_string($result['password'])
    ) {
        throw new RuntimeException('WHMCS DecryptPassword API error: ' . ($result['message'] ?? 'check API credentials, permissions and IP restrictions.'));
    }

    return htmlspecialchars_decode($result['password'], ENT_QUOTES | ENT_HTML5);
}

function whmcs_registrar_settings(PDO $pdo, array $config, string $registrar): array
{
    // Cache only remote settings; preserve local WHMCS's original live queries.
    static $cache = [];
    $local = function_exists('decrypt');
    $key = spl_object_id($pdo) . ':' . $registrar;
    if (!$local && isset($cache[$key])) {
        return $cache[$key];
    }

    if ($local) {
        $rows = \WHMCS\Database\Capsule::table('tblregistrars')
            ->where('registrar', $registrar)
            ->pluck('value', 'setting')
            ->all();
    } else {
        $stmt = $pdo->prepare('SELECT setting, value FROM tblregistrars WHERE registrar = :registrar');
        $stmt->execute(['registrar' => $registrar]);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    if ($rows === []) {
        throw new RuntimeException("Registrar not found or not configured in WHMCS: {$registrar}");
    }

    $settings = [];
    foreach ($rows as $setting => $value) {
        $settings[$setting] = whmcs_decrypt_setting((string)$value, $config);
    }

    $certDir = $config['whmcs']['cert_dir'] ?? '';
    if ($certDir !== '') {
        foreach (['local_cert', 'local_pk'] as $field) {
            if (!empty($settings[$field])) {
                $settings[$field] = rtrim($certDir, '/') . '/' . basename($settings[$field]);
            }
        }
    }

    if (!$local) {
        $cache[$key] = $settings;
    }
    return $settings;
}

// Reuse the registry policy flags already used by ERRP. A flag alone does
// not make a reseller/API adapter compatible with this direct-EPP workflow.
function validationRegistryEnabled(array $settings): bool
{
    foreach (['gtld', 'is_gtld', 'g_tld', 'min_data_set'] as $key) {
        if (array_key_exists($key, $settings)) {
            $enabled = in_array(strtolower(trim((string)$settings[$key])),
                ['1', 'true', 'yes', 'on', 'enabled'], true);
            return $enabled && !empty($settings['host'])
                && !empty($settings['clid']) && !empty($settings['pw']);
        }
    }
    return false;
}

function epp_client($config)
{
    $profile = $config['registrar'] ?? 'namingo';

    if (strcasecmp($profile, 'namingo') === 0) {
        $profile = 'generic';
    }

    $epp = EppRegistryFactory::create($profile);
    $epp->disableLogging();

    $tls_version = '1.2';
    if (!empty($config['config']['tls_version']) && $config['config']['tls_version'] !== '0') {
        $tls_version = '1.3';
    }
        
    $verify_peer = false;
    if (!empty($config['config']['verify_peer']) && $config['config']['verify_peer'] !== '0') {
        $verify_peer = true;
    }

    $moduleDir = __DIR__;

    $certPath = trim($config['config']['local_cert'] ?? '');
    $keyPath  = trim($config['config']['local_pk'] ?? '');

    if ($certPath === '' || $keyPath === '') {
        throw new RuntimeException('Client certificate and private key are required.');
    }

    if ($certPath[0] !== '/' && !preg_match('~^[A-Za-z]:[\\\\/]~', $certPath)) {
        $certPath = $moduleDir . '/' . $certPath;
    }
    if ($keyPath[0] !== '/' && !preg_match('~^[A-Za-z]:[\\\\/]~', $keyPath)) {
        $keyPath = $moduleDir . '/' . $keyPath;
    }

    $certPath = realpath($certPath);
    $keyPath  = realpath($keyPath);

    if (!$certPath || !$keyPath || !is_file($certPath) || !is_readable($certPath)
        || !is_file($keyPath) || !is_readable($keyPath)) {
        throw new RuntimeException('EPP TLS certificate or key not found or not readable.');
    }

    $info = [
        'host'    => $config['config']['host'] ?? '',
        'port'    => filter_var($config['config']['port'] ?? 700, FILTER_VALIDATE_INT),
        'timeout' => 30,
        'tls'     => $tls_version ?? '1.2',
        'bind'    => false,
        'bindip'  => '1.2.3.4:0',
        'verify_peer'      => !empty($verify_peer),
        'verify_peer_name' => false,
        'cafile'           => $config['config']['cafile'] ?? '',
        'local_cert' => $certPath,
        'local_pk' => $keyPath,
        'passphrase'       => $config['config']['passphrase'] ?? '',
        'allow_self_signed'=> true,
    ];
    if ($profile === 'generic') {
        $raw = $config['config']['login_extensions'] ?? '';

        if (is_array($raw)) {
            $info['loginExtensions'] = array_values(array_filter(array_map('trim', $raw)));
        } else {
            $info['loginExtensions'] = trim($raw) !== ''
                ? array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $raw))))
                : [
                    'urn:ietf:params:xml:ns:secDNS-1.1',
                    'urn:ietf:params:xml:ns:rgp-1.0',
                ];
        }

        $epp->setLoginExtensions($info['loginExtensions']);
    }

    if (trim($info['host']) === '' || $info['port'] < 1 || $info['port'] > 65535) {
        throw new RuntimeException('EPP host/port not configured or invalid.');
    }

    $epp->connect($info);

    try {
        $login = $epp->login([
            'clID'   => $config['config']['clid'] ?? '',
            'pw'     => $config['config']['pw'] ?? '',
            'prefix' => $config['config']['registrarprefix'] ?? 'epp',
        ]);
    } catch (Throwable $e) {
        $login = ['error' => true];
        if ($e instanceof \Pinga\Tembo\Exception\EppException) {
            $login['code'] = $e->getCode();
            $login['reason'] = $e->reason ?? null;
        }
    }

    if (!is_array($login) || isset($login['error']) || !in_array($login['code'] ?? null, [1000, '1000'], true)) {
        try { $epp->disconnect(); } catch (Throwable) {}
        $code = is_array($login) ? (int)($login['code'] ?? 0) : 0;
        throw new RuntimeException('EPP login failed: ' . epp_failure_summary($login), $code);
    }

    return $epp;
}

// Validation errors are logged and persisted. Never copy free-form registry text.
function epp_failure_summary(mixed $result): string
{
    if (!is_array($result)) {
        return 'invalid response';
    }

    $code = (int)($result['code'] ?? 0);
    $summary = $code > 0 ? "code {$code}" : 'no EPP result code';
    $reason = $result['reason'] ?? null;
    if (!is_string($reason) || $reason === '') {
        return $summary;
    }

    // Tembo 1.1.27 can join several fixed summaries. Custom drivers may return raw text.
    $safe = [
        'Credential exceeds the maximum permitted length.',
        'Credential is shorter than the minimum permitted length.',
        'Parameter exceeds the maximum permitted length.',
        'Parameter is shorter than the minimum permitted length.',
        'Invalid credential or authorization information.',
        'Parameter does not match the required format.',
        'Registry supplied additional validation details.',
    ];
    $details = array_intersect($safe, preg_split('/(?<=\.) /', $reason));
    return $details ? $summary . ': ' . implode(' ', $details) : $summary;
}

function epp_client_logout($epp)
{
    if ($epp === null) {
        return;
    }
    try { $epp->logout(); } catch (\Throwable $e) {}
}

/**
 * Load and render an automation email template.
 *
 * Local overrides are loaded from templates_custom first.
 * If no override exists, the bundled template from templates is used.
 *
 * Template format:
 *
 * Subject: Example subject for {{domain_name}}
 *
 * Message body...
 *
 * Available variables use {{variable_name}} syntax.
 */
function render_email_template(string $name, array $variables, array $config): array
{
    if (!preg_match('/^[a-z0-9_-]+$/i', $name)) {
        throw new InvalidArgumentException('Invalid email template name.');
    }

    $filename = $name . '.txt';
    $customTemplate = __DIR__ . '/templates_custom/' . $filename;
    $defaultTemplate = __DIR__ . '/templates/' . $filename;

    $template = is_readable($customTemplate)
        ? $customTemplate
        : $defaultTemplate;

    if (!is_readable($template)) {
        throw new RuntimeException(
            "Email template not found or not readable: {$filename}"
        );
    }

    $content = file_get_contents($template);

    if ($content === false) {
        throw new RuntimeException(
            "Unable to read email template: {$filename}"
        );
    }

    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $lines = explode("\n", $content);

    $subjectLine = array_shift($lines) ?? '';

    if (!str_starts_with($subjectLine, 'Subject:')) {
        throw new RuntimeException(
            "Email template {$filename} must begin with 'Subject:'"
        );
    }

    $subject = trim(substr($subjectLine, strlen('Subject:')));

    if (isset($lines[0]) && trim($lines[0]) === '') {
        array_shift($lines);
    }

    $body = rtrim(implode("\n", $lines)) . "\n";

    $variables = array_merge([
        'registrar_url' => rtrim(
            (string)($config['registrar_url'] ?? ''),
            '/'
        ),
        'registrar_name' => (string)(
            $config['registrar_name'] ?? ''
        ),
        'support_email' => (string)(
            $config['email']['reply-to'] ?? ''
        ),
        'from_email' => (string)(
            $config['email']['from'] ?? ''
        ),
    ], $variables);

    $replace = [];

    foreach ($variables as $key => $value) {
        $replace['{{' . $key . '}}'] =
            is_scalar($value) || $value === null
                ? (string)($value ?? '')
                : '';
    }

    $html = null;

    $customHtml = __DIR__ . '/templates_custom/' . $name . '.html';
    $defaultHtml = __DIR__ . '/templates/' . $name . '.html';

    /*
     * Preserve existing custom text-only installations:
     *
     * - custom HTML exists -> use it
     * - custom TXT exists without custom HTML -> remain text-only
     * - otherwise use bundled HTML if available
     */
    $htmlTemplate = null;

    if (is_readable($customHtml)) {
        $htmlTemplate = $customHtml;
    } elseif (!is_readable($customTemplate) && is_readable($defaultHtml)) {
        $htmlTemplate = $defaultHtml;
    }

    if ($htmlTemplate !== null) {
        $htmlContent = file_get_contents($htmlTemplate);

        if ($htmlContent === false) {
            throw new RuntimeException(
                "Unable to read HTML email template: {$name}.html"
            );
        }

        $htmlReplace = [];

        foreach ($variables as $key => $value) {
            $value = is_scalar($value) || $value === null
                ? (string)($value ?? '')
                : '';

            $htmlReplace['{{' . $key . '}}'] = htmlspecialchars(
                $value,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
        }

        $html = strtr($htmlContent, $htmlReplace);
    }

    return [
        'subject' => strtr($subject, $replace),
        'body' => strtr($body, $replace),
        'html' => $html,
    ];
}

function send_email($to, $subject, $message, $config, $log, $htmlMessage = null) {
    $mail = new PHPMailer(true);

    try {
        // SMTP settings
        $mail->isSMTP();
        $mail->Host = $config['email']['smtp']['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['email']['smtp']['username'];
        $mail->Password = $config['email']['smtp']['password'];
        $mail->SMTPSecure = $config['email']['smtp']['encryption'];
        $mail->Port = $config['email']['smtp']['port'];

        // Recipients
        $mail->setFrom($config['email']['from'], $config['registrar_name']);
        $mail->addAddress($to);
        $mail->addReplyTo($config['email']['reply-to']);

        $bcc = trim((string)($config['email']['bcc'] ?? ''));
        if ($bcc !== '') {
            $mail->addBCC($bcc);
        }

        // Content
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;

        if (is_string($htmlMessage) && trim($htmlMessage) !== '') {
            $mail->isHTML(true);
            $mail->Body = $htmlMessage;
            $mail->AltBody = $message;
        } else {
            $mail->isHTML(false);
            $mail->Body = $message;
        }

        $mail->send();

        return true;
    } catch (PHPMailerException $e) {
        $log->error('Email delivery failed: ' . $e->getMessage());
        return false;
    } catch (Throwable $e) {
        $log->error('Email delivery failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Sets up and returns a Logger instance.
 * 
 * @param string $logFilePath Full path to the log file.
 * @param string $channelName Name of the log channel (optional).
 * @return Logger
 */
function setupLogger($logFilePath, $channelName = 'app') {
    // Create a log channel
    $log = new Logger($channelName);

    // Set up the console handler
    $consoleHandler = new StreamHandler('php://stdout', Logger::DEBUG);
    $consoleFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u", // Date format
        true, // Allow inline line breaks
        true  // Ignore empty context and extra
    );
    $consoleHandler->setFormatter($consoleFormatter);
    $log->pushHandler($consoleHandler);

    // Set up the file handler
    $fileHandler = new RotatingFileHandler($logFilePath, 0, Logger::DEBUG);
    $fileFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u" // Date format
    );
    $fileHandler->setFormatter($fileFormatter);
    $log->pushHandler($fileHandler);

    return $log;
}

function getLastTldFromDomain(string $domain): string
{
    $domain = strtolower(trim($domain));
    $domain = rtrim($domain, '.');

    $parts = explode('.', $domain);
    $last = end($parts);

    if (empty($last)) {
        throw new InvalidArgumentException("Invalid domain: {$domain}");
    }

    return '.' . $last;
}

function getRegistryExtensionByTld(string $tld): string
{
    static $tldMap = [
        'fr' => 'FR',
        'pm' => 'FR',
        're' => 'FR',
        'tf' => 'FR',
        'wf' => 'FR',
        'yt' => 'FR',
        'hr' => 'HR',
        'lt' => 'LT',
        'eu' => 'EU',
        'gr' => 'GR',
        'ελ' => 'GR',
        'cz' => 'FRED',
        'ua' => 'UA',
        'se' => 'SE',
        'nu' => 'SE',
        'hk' => 'HK',
        'pl' => 'PL',
        'mx' => 'MX',
        'lv' => 'LV',
        'no' => 'NO',
        'pt' => 'PT',
        'it' => 'IT',
        'fi' => 'FI',
        'com' => 'VRSN',
        'net' => 'VRSN'
    ];

    $tld = strtolower(ltrim($tld, '.'));
    
    // If the TLD has multiple labels, check the last one.
    $parts = explode('.', $tld);
    if (count($parts) > 1) {
        $last = end($parts);

        // If last label is exactly 2 chars, treat as ccTLD
        if (strlen($last) === 2 && isset($tldMap[$last])) {
            return $tldMap[$last];
        }
    }

    return $tldMap[$tld] ?? 'namingo';
}