#!/usr/bin/env php
<?php
/**
 * snapshot.php — write a timestamped download-counter snapshot.
 *
 * Real mode (default)
 *   Reads the *.sent counter files from the same directory the original
 *   downloads.php cron script uses, and writes one uniquely named snapshot
 *   file into the snapshots/ subdirectory.
 *
 * Demo mode (--fake)
 *   Generates a series of fake snapshots derived from
 *   "example downloads report.txt", including a new file appearing halfway
 *   through and one deliberate counter reset. For local development only:
 *   delete everything in snapshots/ before deployment.
 *
 * Usage:
 *   php snapshot.php
 *   php snapshot.php --source=/path/to/.sent/dir --snapshots=/path/to/snapshots
 *   php snapshot.php --fake --days=45
 *   php snapshot.php --help
 *
 * Environment overrides: DOWNLOADS_SOURCE_DIR, DOWNLOADS_SNAPSHOT_DIR
 */

declare(strict_types=1);

date_default_timezone_set('UTC');

const DEFAULT_SOURCE_DIR = '/home/logophilia/domains/api.logophilia.eu/api/downloads';

function usage(): void
{
    echo <<<TXT
Usage: php snapshot.php [options]

  --source=DIR      directory containing the *.sent counter files
                    (default: DOWNLOADS_SOURCE_DIR env var, then " . DEFAULT_SOURCE_DIR . ")
  --snapshots=DIR   output directory for snapshot files
                    (default: DOWNLOADS_SNAPSHOT_DIR env var, then ./snapshots)
  --fake            generate fake demo snapshots instead of reading counters
  --days=N          number of daily snapshots in fake mode (default: 30)
  -h, --help        show this help

TXT;
}

/** @return array{source:?string, snapshots:?string, days:int, fake:bool, help:bool} */
function parseArgs(array $argv): array
{
    $opts = ['source' => null, 'snapshots' => null, 'days' => 30, 'fake' => false, 'help' => false];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } elseif ($arg === '--fake') {
            $opts['fake'] = true;
        } elseif (preg_match('/^--source=(.+)$/', $arg, $m)) {
            $opts['source'] = $m[1];
        } elseif (preg_match('/^--snapshots=(.+)$/', $arg, $m)) {
            $opts['snapshots'] = $m[1];
        } elseif (preg_match('/^--days=(\d+)$/', $arg, $m)) {
            $opts['days'] = max(2, (int) $m[1]);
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

/** Read one counter directory: filename (without .sent) => cumulative count. */
function collectCounts(string $sourceDir): array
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

/** Write a snapshot atomically; the timestamp in the name makes it unique. */
function writeSnapshot(string $dir, int $timestamp, array $counts): string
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

/** Parse the example report into target cumulative counts. */
function parseExample(string $path): array
{
    $targets = [];
    foreach (preg_split('/\R/u', (string) file_get_contents($path)) ?: [] as $line) {
        $pos = strrpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        if ($name !== '' && preg_match('/^\d+$/', $value)) {
            $targets[$name] = (int) $value;
        }
    }
    ksort($targets, SORT_NATURAL);
    return $targets;
}

/**
 * Build a fake history walking backwards from the example totals, so each
 * series is cumulative and ends at the value from the example report.
 *
 * @return list<array{ts:int, counts:array<string,int>}>
 */
function fakeSeries(int $days, string $examplePath): array
{
    $targets = parseExample($examplePath);
    if ($targets === []) {
        $targets = ['Example file.pdf.app' => 30];
    }

    // Extra series to exercise the transformer's edge-case handling.
    $newName = 'LogophiliaHermes-0.0.8.apk.app';
    $targets[$newName] = 9;
    ksort($targets, SORT_NATURAL);

    $end = strtotime('today 06:00:00');
    $timestamps = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $timestamps[] = $end - $i * 86400;
    }
    $lastDay = count($timestamps) - 1;

    $values = [];
    foreach ($targets as $name => $target) {
        $value = $target;
        $row = [];
        for ($day = $lastDay; $day >= 0; $day--) {
            $row[$day] = $value;
            $step = mt_rand(0, 2) + (mt_rand(1, 20) === 1 ? 2 : 0);
            $value = max(0, $value - $step);
        }
        $values[$name] = $row;
    }

    // This file only starts counting halfway through the period.
    $appearAt = intdiv($days, 2);
    for ($day = 0; $day < $appearAt; $day++) {
        $values[$newName][$day] = null;
    }

    // One counter reset: the cumulative value drops below the previous day.
    $resetName = array_key_first($targets);
    $resetDay = max(1, $lastDay - 7);
    $values[$resetName][$resetDay] = max(0, $values[$resetName][$resetDay - 1] - 4);

    $snapshots = [];
    foreach ($timestamps as $day => $ts) {
        $counts = [];
        foreach ($values as $name => $row) {
            if ($row[$day] !== null) {
                $counts[$name] = $row[$day];
            }
        }
        $snapshots[] = ['ts' => $ts, 'counts' => $counts];
    }

    // Two extra same-day runs (e.g. manual invocations) to test aggregation.
    $last = $snapshots[$lastDay];
    $snapshots[] = ['ts' => $last['ts'] + 6 * 3600, 'counts' => $last['counts']];
    $snapshots[] = ['ts' => $last['ts'] + 12 * 3600, 'counts' => $last['counts']];

    return $snapshots;
}

$opts = parseArgs($argv);
if ($opts['help']) {
    usage();
    exit(0);
}

$snapshotDir = envOr($opts['snapshots'], 'DOWNLOADS_SNAPSHOT_DIR', __DIR__ . '/snapshots');

try {
    if ($opts['fake']) {
        $example = __DIR__ . '/example downloads report.txt';
        $snapshots = fakeSeries($opts['days'], $example);
        $written = [];
        foreach ($snapshots as $snapshot) {
            $written[] = writeSnapshot($snapshotDir, $snapshot['ts'], $snapshot['counts']);
        }
        echo 'Wrote ' . count($written) . " fake snapshots to {$snapshotDir}\n";
        echo 'First: ' . basename($written[0]) . "\n";
        echo 'Last:  ' . basename(end($written)) . "\n";
        echo "Demo data only — delete the contents of snapshots/ before deployment.\n";
    } else {
        $sourceDir = envOr($opts['source'], 'DOWNLOADS_SOURCE_DIR', DEFAULT_SOURCE_DIR);
        $counts = collectCounts($sourceDir);
        $path = writeSnapshot($snapshotDir, time(), $counts);
        echo 'Snapshot written: ' . $path . ' (' . count($counts) . " counters)\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
