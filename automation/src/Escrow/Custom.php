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

namespace Registrar\Escrow;

use LogicException;

/**
 * Template class for creating a custom Escrow backend.
 * 
 * Keep the Custom class name for the optional Reseller integration.
 */

class Custom implements EscrowInterface {
    private $pdo;
    private $full;
    private $hdl;

    public function __construct(\PDO $pdo, $full, $hdl)
    {
        $this->pdo = $pdo;
        $this->full = $full;
        $this->hdl = $hdl;
    }

    public function generateFull(): void
    {
        throw new LogicException('generateFull() is not implemented. Please rename this class and implement your own backend logic.');
    }

    public function generateHDL(): void
    {
        throw new LogicException('generateHDL() is not implemented. Please rename this class and implement your own backend logic.');
    }
    
    public function generateRDE(int $ianaID, ?ResellerSnapshot $snapshot = null): void
    {
        // Write the standard full CSV to $file, then merge before splitting.
        // $file = $snapshot ? tmpfile() : fopen($this->full, 'w');
        // ... write the header and local rows ...
        // $snapshot?->merge($file, $this->full);
        // fclose($file);
        // $this->splitCsvIfTooLarge($this->full, 1_000_000);
        throw new LogicException('Implement generateRDE() for your custom escrow backend.');
    }

    private function splitCsvIfTooLarge(string $path, int $maxLines = 1_000_000, int $maxBytes = 1_000_000_000): void
    {
        if (!file_exists($path)) {
            return;
        }

        $handle = fopen($path, 'rb');
        if (!$handle) {
            return;
        }

        $header = fgets($handle);
        if ($header === false) {
            fclose($handle);
            return;
        }

        // Pre-check (count CSV records, excluding header)
        $totalLines = 0;
        while (fgetcsv($handle, 0, ',', '"', '\\') !== false) {
            $totalLines++;
        }

        // Header counts as a row in the first file
        if ($totalLines + 1 <= $maxLines && filesize($path) <= $maxBytes) {
            fclose($handle);
            return;
        }

        // Rewind for the actual split pass
        rewind($handle);
        $header = fgets($handle);
        if ($header === false) {
            fclose($handle);
            return;
        }

        $pi   = pathinfo($path);
        $dir  = $pi['dirname'] ?? '.';
        $name = $pi['filename'] ?? 'export';
        $ext  = isset($pi['extension']) ? '.' . $pi['extension'] : '.csv';
        $dir  = rtrim($dir, DIRECTORY_SEPARATOR);

        $lineCount = 0;
        $bytesWritten = 0;
        $part = 0;
        $out = null;

        $offset = ftell($handle);
        while (fgetcsv($handle, 0, ',', '"', '\\') !== false) {
            // Use CSV record boundaries, but copy the original bytes without reserializing.
            $line = stream_get_contents($handle, ftell($handle) - $offset, $offset);
            $offset = ftell($handle);

            $lineLimit = $part === 1 ? $maxLines - 1 : $maxLines;

            if ($out === null || ($lineCount > 0 && (
                $lineCount >= $lineLimit ||
                $bytesWritten + strlen($line) > $maxBytes
            ))) {
                if ($out) {
                    fclose($out);
                }

                $part++;
                $target = $dir . DIRECTORY_SEPARATOR . $name . '_' . $part . $ext;

                $out = fopen($target, 'wb');
                if (!$out) {
                    fclose($handle);
                    return; // cannot write output
                }

                $lineCount = 0;
                $bytesWritten = 0;

                if ($part === 1) {
                    fwrite($out, $header); // header only in first split file
                    $bytesWritten += strlen($header);
                }
            }

            fwrite($out, $line);
            $lineCount++;
            $bytesWritten += strlen($line);
        }

        fclose($handle);
        if ($out) {
            fclose($out);
        }

        // Remove the original unsplit file; split files are now the deposit
        @unlink($path);
    }
}