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

use Registrar\RDAP\FOSS;
use Registrar\RDAP\WHMCS;
use Registrar\RDAP\LOOM;
use Registrar\RDAP\CUSTOM;
use RuntimeException;

class PlatformFactory
{
    public static function create(string $backend): RdapInterface|RdapRequestHandler
    {
        return match (strtolower($backend)) {
            'foss', 'fossbilling' => new FOSS(),
            'whmcs'               => new WHMCS(),
            'loom'                => new LOOM(),
            'one'                 => new ONE(),
            'custom'              => new CUSTOM(),
            default               => throw new RuntimeException("Unsupported RDAP backend: $backend")
        };
    }
}