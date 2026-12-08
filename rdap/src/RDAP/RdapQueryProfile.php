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

/** Optional query validation and conformance for an RDAP driver. */
interface RdapQueryProfile
{
    public function normalizeDomain(string $domain): ?string;

    /** @return list<string> */
    public function getRdapConformance(): array;
}
