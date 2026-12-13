#!/usr/bin/env php
<?php
/**
 * transform.php — turn all download snapshots into one JS data file.
 *
 * Reads every *.txt snapshot in snapshots/, converts the cumulative counters
 * into per-day differences, and writes data.js next to index.html.
 *
 * Usage:
 *   php transform.php
 *   php transform.php --snapshots=DIR --out=FILE
 *   php transform.php --help
 *
 * Environment overrides: DOWNLOADS_SNAPSHOT_DIR, DOWNLOADS_OUTPUT_FILE
 */

declare(strict_types=1);

date_default_timezone_set('UTC');

// Suspected hotlinking: a single day's delta at least SPIKE_MULTIPLE times the
// file's recent typical day, and at least SPIKE_MIN_ABSOLUTE downloads.
// Tune these four constants to taste.
const SPIKE_MULTIPLE = 4;
const SPIKE_MIN_ABSOLUTE = 5;
const SPIKE_HISTORY_DAYS = 7;
const SPIKE_MIN_HISTORY = 3;

/** The suffix left after .sent is removed tells us where a download happened. */
function channelOf(string $name): string
{
    $lower = strtolower($name);
    if (str_ends_with($lower, '.web')) {
        return 'web';
    }
    if (str_ends_with($lower, '.app')) {
        return 'app';
    }
    return 'other';
}

function median(array $values): float
{
    $values = array_values($values);
    sort($values, SORT_NUMERIC);
    $count = count($values);
    if ($count === 0) {
        return 0.0;
    }
    $middle = intdiv($count, 2);
    return $count % 2 === 1
        ? (float) $values[$middle]
        : ($values[$middle - 1] + $values[$middle]) / 2;
}

function usage(): void
{
    echo <<<TXT
Usage: php transform.php [options]

  --snapshots=DIR   directory containing snapshot .txt files
                    (default: DOWNLOADS_SNAPSHOT_DIR env var, then ./snapshots)
  --out=FILE        generated JS file
                    (default: DOWNLOADS_OUTPUT_FILE env var, then ./data.js)
  -h, --help        show this help

TXT;
}

/** @return array{snapshots:?string, out:?string, help:bool} */
function parseArgs(array $argv): array
{
    $opts = ['snapshots' => null, 'out' => null, 'help' => false];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } elseif (preg_match('/^--snapshots=(.+)$/', $arg, $m)) {
            $opts['snapshots'] = $m[1];
        } elseif (preg_match('/^--out=(.+)$/', $arg, $m)) {
            $opts['out'] = $m[1];
        } else {
            fwrite(STDERR, "Unknown option: {$arg}\n\n");
            usage();
            exit(2);
        }
    }

    return $opts;
}

function envOr(?string $cli, string $env, string $fallback): string
{
    if ($cli !== null && $cli !== '') {
        return $cli;
    }
    $value = getenv($env);
    return ($value !== false && $value !== '') ? $value : $fallback;
}

/**
 * Parse one snapshot: an optional "# generated: <date>" header, then
 * "filename : cumulative count" lines. Returns [timestamp, counts].
 */
function parseSnapshot(string $path): array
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
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d_His', str_replace('T', '_', $m[1]), new DateTimeZone('UTC'));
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

$opts = parseArgs($argv);
if ($opts['help']) {
    usage();
    exit(0);
}

$snapshotDir = envOr($opts['snapshots'], 'DOWNLOADS_SNAPSHOT_DIR', __DIR__ . '/snapshots');
$outFile = envOr($opts['out'], 'DOWNLOADS_OUTPUT_FILE', __DIR__ . '/data.js');

try {
    if (!is_dir($snapshotDir)) {
        throw new RuntimeException("Snapshot directory does not exist: {$snapshotDir}");
    }

    $paths = glob($snapshotDir . '/*.txt') ?: [];
    $snapshots = [];
    $skipped = 0;
    foreach ($paths as $path) {
        [$ts, $counts] = parseSnapshot($path);
        if ($counts === []) {
            $skipped++;
            continue;
        }
        $snapshots[] = ['ts' => $ts, 'counts' => $counts, 'file' => basename($path)];
    }
    usort($snapshots, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);

    // Distinct calendar days, in order. Several snapshots per day are summed.
    $days = [];
    $snapshotDay = [];
    foreach ($snapshots as $i => $snapshot) {
        $day = date('Y-m-d', $snapshot['ts']);
        $snapshotDay[$i] = $day;
        $days[$day] = true;
    }
    $days = array_keys($days);
    sort($days);
    $dayIndex = array_flip($days);

    // Union of all files ever seen.
    $allFiles = [];
    foreach ($snapshots as $snapshot) {
        foreach ($snapshot['counts'] as $name => $_) {
            $allFiles[$name] = true;
        }
    }
    $allFiles = array_keys($allFiles);
    usort($allFiles, 'strnatcasecmp');

    $notes = [];
    $daily = [];
    foreach ($allFiles as $name) {
        $row = array_fill(0, count($snapshots), null);
        // A file's first appearance is treated as if its counter stood at zero
        // just before: the API creates .sent counters on first download, so the
        // full first-seen value is that interval's delta. When exactly the zero
        // was counted does not matter for the chart.
        $previous = 0;

        foreach ($snapshots as $i => $snapshot) {
            $current = $snapshot['counts'][$name] ?? null;
            if ($current === null) {
                // File not present in this snapshot: no data for that moment.
                continue;
            }
            if ($previous !== null) {
                $delta = $current - $previous;
                if ($delta < 0) {
                    $notes[] = [
                        'day' => $snapshotDay[$i],
                        'file' => $name,
                        'channel' => channelOf($name),
                        'type' => 'reset',
                        'detail' => "counter dropped from {$previous} to {$current}; counted as 0",
                    ];
                    $delta = 0;
                }
                $row[$i] = $delta;
            }
            // With $previous starting at zero, a first appearance always
            // yields its full value as the interval's delta.
            $previous = $current;
        }
        $daily[$name] = $row;
    }

    // Collapse snapshot-level deltas into calendar days.
    $byDay = [];
    foreach ($allFiles as $name) {
        $row = array_fill(0, count($days), null);
        $sums = array_fill(0, count($days), 0);
        $seen = array_fill(0, count($days), false);
        foreach ($snapshots as $i => $_) {
            $value = $daily[$name][$i];
            if ($value === null) {
                continue;
            }
            $d = $dayIndex[$snapshotDay[$i]];
            $sums[$d] += $value;
            $seen[$d] = true;
        }
        foreach ($days as $d => $_) {
            $row[$d] = $seen[$d] ? $sums[$d] : null;
        }
        $byDay[$name] = $row;
    }

    // Suspected hotlinking: an unusual jump compared with the file's own
    // recent history. The median resists being skewed by an earlier spike.
    foreach ($allFiles as $name) {
        $history = [];
        foreach ($byDay[$name] as $d => $delta) {
            if ($delta === null || $delta <= 0) {
                continue;
            }
            if (count($history) >= SPIKE_MIN_HISTORY) {
                $baseline = median(array_slice($history, -SPIKE_HISTORY_DAYS));
                if ($delta >= max(SPIKE_MIN_ABSOLUTE, SPIKE_MULTIPLE * $baseline)) {
                    $typical = $baseline < 1 ? '<1' : (string) round($baseline, 1);
                    $notes[] = [
                        'day' => $days[$d],
                        'file' => $name,
                        'channel' => channelOf($name),
                        'type' => 'spike',
                        'delta' => $delta,
                        'baseline' => round($baseline, 2),
                        'detail' => "possible hotlinking: {$delta} downloads in one day, typical {$typical}/day",
                    ];
                }
            }
            $history[] = $delta;
        }
    }

    usort($notes, static fn(array $a, array $b): int =>
        strcmp($a['day'], $b['day']) ?: strcmp($a['file'], $b['file']));

    // Daily totals and last known cumulative total per day.
    $dailyTotals = [];
    $cumulativeByDay = array_fill(0, count($days), 0);
    foreach ($days as $d => $_) {
        $total = 0;
        $seen = false;
        foreach ($allFiles as $name) {
            $value = $byDay[$name][$d];
            if ($value !== null) {
                $total += $value;
                $seen = true;
            }
        }
        $dailyTotals[] = $seen ? $total : null;
    }
    foreach ($snapshots as $i => $snapshot) {
        $d = $dayIndex[$snapshotDay[$i]];
        $cumulativeByDay[$d] = array_sum($snapshot['counts']);
    }

    $payload = [
        'generatedAt' => date(DATE_ATOM),
        'range' => ['from' => $days[0] ?? null, 'to' => end($days) ?: null],
        'days' => $days,
        'files' => $allFiles,
        'channels' => array_combine(
            $allFiles,
            array_map(static fn(string $name): string => channelOf($name), $allFiles)
        ) ?: new stdClass(),
        'daily' => $byDay,
        'dailyTotals' => $dailyTotals,
        'cumulativeByDay' => $cumulativeByDay,
        'snapshotCount' => count($snapshots),
        'snapshotsPerDay' => array_map(static function (string $day) use ($snapshotDay): int {
            return count(array_keys($snapshotDay, $day, true));
        }, $days),
        'notes' => $notes,
    ];

    $json = json_encode(
        $payload,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        throw new RuntimeException('Could not encode data: ' . json_last_error_msg());
    }
    $content = "/* Generated by transform.php — do not edit by hand. */\n"
        . 'window.DOWNLOAD_DATA = ' . $json . ";\n";

    $tmp = $outFile . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $content, LOCK_EX) === false) {
        throw new RuntimeException("Cannot write {$tmp}");
    }
    if (!rename($tmp, $outFile)) {
        unlink($tmp);
        throw new RuntimeException("Cannot create {$outFile}");
    }

    printf(
        "Wrote %s: %d snapshots, %d days, %d files, %d note(s)%s\n",
        $outFile,
        count($snapshots),
        count($days),
        count($allFiles),
        count($notes),
        $skipped > 0 ? " ({$skipped} empty snapshot(s) skipped)" : ''
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
