<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Cli;

use Logophilia\Downloads\Config;
use Logophilia\Downloads\Snapshot\FakeSnapshotGenerator;
use Logophilia\Downloads\Snapshot\SnapshotWriter;
use Throwable;

final class SnapshotCommand
{
    public function __construct(private readonly string $baseDir)
    {
    }

    public function run(array $argv): int
    {
        $opts = $this->parseArgs($argv);

        if ($opts['error']) {
            return 2;
        }

        if ($opts['help']) {
            $this->usage();
            return 0;
        }

        $snapshotDir = Env::or(
            $opts['snapshots'],
            'DOWNLOADS_SNAPSHOT_DIR',
            $this->baseDir . '/var/snapshots'
        );

        try {
            $writer = new SnapshotWriter();

            if ($opts['fake']) {
                $example = $this->baseDir . '/resources/example downloads report.txt';
                $snapshots = (new FakeSnapshotGenerator())->generate($opts['days'], $example);
                $written = [];

                foreach ($snapshots as $snapshot) {
                    $written[] = $writer->write($snapshotDir, $snapshot['ts'], $snapshot['counts']);
                }

                echo 'Wrote ' . count($written) . " fake snapshots to {$snapshotDir}\n";
                echo 'First: ' . basename($written[0]) . "\n";
                echo 'Last:  ' . basename(end($written)) . "\n";
                echo "Demo data only — delete the contents of var/snapshots/ before deployment.\n";
            } else {
                $sourceDir = Env::or($opts['source'], 'DOWNLOADS_SOURCE_DIR', Config::DEFAULT_SOURCE_DIR);
                $counts = $writer->collectCounts($sourceDir);
                $path = $writer->write($snapshotDir, time(), $counts);
                echo 'Snapshot written: ' . $path . ' (' . count($counts) . " counters)\n";
            }

            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /** @return array{source: ?string, snapshots: ?string, days: int, fake: bool, help: bool, error: bool} */
    private function parseArgs(array $argv): array
    {
        $opts = [
            'source' => null,
            'snapshots' => null,
            'days' => 30,
            'fake' => false,
            'help' => false,
            'error' => false,
        ];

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
                $this->usage();
                $opts['error'] = true;
                return $opts;
            }
        }

        return $opts;
    }

    private function usage(): void
    {
        $defaultSource = Config::DEFAULT_SOURCE_DIR;
        $defaultSnapshots = $this->baseDir . '/var/snapshots';

        echo <<<TXT
Usage: php bin/snapshot.php [options]

  --source=DIR      directory containing the *.sent counter files
                    (default: DOWNLOADS_SOURCE_DIR env var, then {$defaultSource})
  --snapshots=DIR   output directory for snapshot files
                    (default: DOWNLOADS_SNAPSHOT_DIR env var, then {$defaultSnapshots})
  --fake            generate fake demo snapshots instead of reading counters
  --days=N          number of daily snapshots in fake mode (default: 30)
  -h, --help        show this help

TXT;
    }
}
