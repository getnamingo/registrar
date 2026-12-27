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

declare(strict_types=1);

namespace Registrar;

use RuntimeException;

/** Common transport and envelope for the two private Reseller exports. */
final class ResellerApi
{
    public static function fetch(array $config): string
    {
        $url = $config['url'] ?? '';
        $token = $config['token'] ?? '';
        if (!filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null
            || !preg_match('/^[a-f0-9]{64}$/D', $token) || !extension_loaded('curl')) {
            throw new RuntimeException('Check Reseller API URL, token and PHP cURL extension.');
        }

        $body = '';
        $curl = curl_init($url);
        $configured = curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(1, (int)($config['timeout'] ?? 120)),
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                // Bound the in-memory JSON response, including chunked transfers.
                if (strlen($body) + strlen($chunk) > 32 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured || !curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Reseller snapshot download failed.');
        }
        return $body;
    }

    public static function decode(string $body, int $iana): array
    {
        $export = json_decode($body, false, 12);
        $meta = $export->meta ?? null;
        $generated = strtotime($meta->generated_at ?? '') ?: 0;
        if (($meta->version ?? null) !== 1 || $iana < 1 || ($meta->iana ?? null) !== $iana
            || !is_array($export->data ?? null) || ($meta->count ?? null) !== count($export->data)
            || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $meta->snapshot_id ?? '')
            || gmdate('Y-m-d\TH:i:s\Z', $generated) !== $meta->generated_at
            || abs(time() - $generated) > 900) {
            throw new RuntimeException('Invalid, stale or mismatched Reseller snapshot.');
        }

        return [$export->data, $meta->snapshot_id];
    }
}
