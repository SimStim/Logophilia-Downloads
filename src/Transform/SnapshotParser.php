<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Transform;

use DateTimeImmutable;
use DateTimeZone;

final class SnapshotParser
{
    /**
     * Parse one snapshot: an optional "# generated: <date>" header, then
     * "filename : cumulative count" lines.
     *
     * @return array{0: int, 1: array<string, int>}
     */
    public function parse(string $path): array
    {
        $timestamp = null;
        $counts = [];

        foreach (preg_split('/\R/u', (string) file_get_contents($path)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            if (preg_match('/^\s*#\s*generated:\s*(.+?)\s*$/', $line, $m)) {
                $parsed = strtotime($m[1]);

                if ($parsed !== false) {
                    $timestamp = $parsed;
                }

                continue;
            }

            if (str_starts_with(ltrim($line), '#')) {
                continue;
            }

            $pos = strrpos($line, ':');

            if ($pos === false) {
                continue;
            }

            $name = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));

            if ($name !== '' && preg_match('/^\d+$/', $value)) {
                $counts[$name] = (int) $value;
            }
        }

        // Fallbacks for snapshots without a header: filename, then mtime.
        if ($timestamp === null && preg_match('/(\d{4}-\d{2}-\d{2}[_T]\d{6})/', basename($path), $m)) {
            $parsed = DateTimeImmutable::createFromFormat(
                'Y-m-d_His',
                str_replace('T', '_', $m[1]),
                new DateTimeZone('UTC')
            );

            if ($parsed !== false) {
                $timestamp = $parsed->getTimestamp();
            }
        }

        if ($timestamp === null) {
            $timestamp = filemtime($path) ?: time();
        }

        ksort($counts, SORT_NATURAL);

        return [$timestamp, $counts];
    }
}
