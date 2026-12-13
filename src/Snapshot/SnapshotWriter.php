<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Snapshot;

use RuntimeException;

final class SnapshotWriter
{
    /**
     * Read one counter directory: filename (without .sent) => cumulative count.
     *
     * @return array<string, int>
     */
    public function collectCounts(string $sourceDir): array
    {
        if (!is_dir($sourceDir)) {
            throw new RuntimeException("Counter directory does not exist: {$sourceDir}");
        }

        $files = glob(rtrim($sourceDir, '/') . '/*.sent') ?: [];
        $counts = [];

        foreach ($files as $file) {
            $name = basename($file, '.sent');
            $raw = trim((string) file_get_contents($file));

            if (!preg_match('/^\d+$/', $raw)) {
                fwrite(STDERR, "Skipping {$file}: counter is not a plain integer\n");
                continue;
            }

            $counts[$name] = (int) $raw;
        }

        ksort($counts, SORT_NATURAL);

        return $counts;
    }

    /**
     * Write a snapshot atomically; the timestamp in the name makes it unique.
     *
     * @param array<string, int> $counts
     */
    public function write(string $dir, int $timestamp, array $counts): string
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create snapshot directory: {$dir}");
        }

        $base = 'downloads-' . date('Y-m-d_His', $timestamp);
        $path = "{$dir}/{$base}.txt";
        $suffix = 2;

        while (file_exists($path)) {
            $path = "{$dir}/{$base}-{$suffix}.txt";
            $suffix++;
        }

        $lines = ['# generated: ' . date(DATE_ATOM, $timestamp)];

        foreach ($counts as $name => $count) {
            $lines[] = $name . ' : ' . $count;
        }

        $tmp = $path . '.tmp.' . getmypid();

        if (file_put_contents($tmp, implode("\n", $lines) . "\n", LOCK_EX) === false) {
            throw new RuntimeException("Cannot write {$tmp}");
        }

        if (!rename($tmp, $path)) {
            unlink($tmp);
            throw new RuntimeException("Cannot create {$path}");
        }

        return $path;
    }
}
