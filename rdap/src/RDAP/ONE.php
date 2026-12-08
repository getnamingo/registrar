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

namespace Registrar\RDAP;

use Registrar\OneDomainLookup;
use Swoole\Database\PDOProxy;

require_once dirname(__DIR__, 3) . '/shared/OneDomainLookup.php';

final class ONE implements RdapRequestHandler
{
    public function handleRdapRequest(PDOProxy $pdo, string $path, array $config): array
    {
        $data = ['rdapConformance' => ['rdap_level_0']];
        if ($path === '/help') {
            return ['status' => 200, 'body' => $data + ['notices' => [$this->termsNotice($config)]]];
        }
        if (!preg_match('#^/domain/([^/?]+)#', $path, $matches)) {
            return ['status' => 404, 'body' => $data + ['errorCode' => 404, 'title' => 'Not Found']];
        }

        $domain = OneDomainLookup::normalize(urldecode($matches[1]));
        if ($domain === null) {
            return ['status' => 400, 'body' => $data + ['errorCode' => 400, 'title' => 'Invalid domain name']];
        }

        $record = OneDomainLookup::find($pdo, $domain);
        if ($record === null) {
            return ['status' => 404, 'body' => $data + ['errorCode' => 404, 'title' => 'Not Found']];
        }

        $url = rtrim($config['rdap_url'], '/') . '/domain/' . $domain;
        $data += [
            'objectClassName' => 'domain',
            'ldhName' => $domain,
            'entities' => [$this->registrarEntity($config)],
            'links' => [['value' => $url, 'rel' => 'self', 'href' => $url, 'type' => 'application/rdap+json']],
            'notices' => [$this->termsNotice($config)],
        ];
        if ($record['domain_expires_on'] !== null) {
            $data['events'] = [[
                'eventAction' => 'expiration',
                'eventDate' => $record['domain_expires_on'] . 'T00:00:00Z',
            ]];
            $data['remarks'] = [[
                'title' => 'Registry expiry date',
                'description' => ['The source stores only a calendar date. The time in this event is a placeholder.'],
            ]];
        }

        return ['status' => 200, 'body' => $data];
    }

    private function registrarEntity(array $config): array
    {
        $iana = (string)$config['registrar_iana'];
        $root = rtrim($config['rdap_url'], '/') . '/';

        return [
            'objectClassName' => 'entity',
            'handle' => $iana,
            'publicIds' => [['identifier' => $iana, 'type' => 'IANA Registrar ID']],
            'roles' => ['registrar'],
            'vcardArray' => ['vcard', [
                ['version', new \stdClass(), 'text', '4.0'],
                ['fn', new \stdClass(), 'text', $config['registrar_name']],
            ]],
            'entities' => [[
                'objectClassName' => 'entity',
                'roles' => ['abuse'],
                'vcardArray' => ['vcard', [
                    ['version', new \stdClass(), 'text', '4.0'],
                    ['fn', new \stdClass(), 'text', $config['registrar_name']],
                    ['tel', ['type' => ['voice']], 'uri', 'tel:' . $config['abuse_phone']],
                    ['email', new \stdClass(), 'text', $config['abuse_email']],
                ]],
            ]],
            'links' => [['value' => $root, 'rel' => 'about', 'href' => $config['registrar_url']]],
        ];
    }

    private function termsNotice(array $config): array
    {
        return [
            'title' => 'Terms of Service',
            'description' => ['See the registrar’s terms of service for the use of registration data.'],
            'links' => [[
                'value' => $config['rdap_url'],
                'rel' => 'terms-of-service',
                'href' => $config['registry_url'],
                'type' => 'text/html',
            ]],
        ];
    }
}
