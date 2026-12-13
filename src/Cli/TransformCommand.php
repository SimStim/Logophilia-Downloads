<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Cli;

use Logophilia\Downloads\Transform\DataFileWriter;
use Logophilia\Downloads\Transform\SnapshotParser;
use Logophilia\Downloads\Transform\Transformer;
use RuntimeException;
use Throwable;

final class TransformCommand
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
        $outFile = Env::or(
            $opts['out'],
            'DOWNLOADS_OUTPUT_FILE',
            $this->baseDir . '/public/data.js'
        );

        try {
            if (!is_dir($snapshotDir)) {
                throw new RuntimeException("Snapshot directory does not exist: {$snapshotDir}");
            }

            $parser = new SnapshotParser();
            $paths = glob($snapshotDir . '/*.txt') ?: [];
            $snapshots = [];
            $skipped = 0;

            foreach ($paths as $path) {
                [$ts, $counts] = $parser->parse($path);

                if ($counts === []) {
                    $skipped++;
                    continue;
                }

                $snapshots[] = ['ts' => $ts, 'counts' => $counts, 'file' => basename($path)];
            }

            usort($snapshots, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

            $payload = (new Transformer())->transform($snapshots);
            (new DataFileWriter())->write($outFile, $payload);

            printf(
                "Wrote %s: %d snapshots, %d days, %d files, %d note(s)%s\n",
                $outFile,
                count($snapshots),
                count($payload['days']),
                count($payload['files']),
                count($payload['notes']),
                $skipped > 0 ? " ({$skipped} empty snapshot(s) skipped)" : ''
            );

            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /** @return array{snapshots: ?string, out: ?string, help: bool, error: bool} */
    private function parseArgs(array $argv): array
    {
        $opts = ['snapshots' => null, 'out' => null, 'help' => false, 'error' => false];

        foreach (array_slice($argv, 1) as $arg) {
            if ($arg === '-h' || $arg === '--help') {
                $opts['help'] = true;
            } elseif (preg_match('/^--snapshots=(.+)$/', $arg, $m)) {
                $opts['snapshots'] = $m[1];
            } elseif (preg_match('/^--out=(.+)$/', $arg, $m)) {
                $opts['out'] = $m[1];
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
        $defaultSnapshots = $this->baseDir . '/var/snapshots';
        $defaultOut = $this->baseDir . '/public/data.js';

        echo <<<TXT
Usage: php bin/transform.php [options]

  --snapshots=DIR   directory containing snapshot .txt files
                    (default: DOWNLOADS_SNAPSHOT_DIR env var, then {$defaultSnapshots})
  --out=FILE        generated JS file
                    (default: DOWNLOADS_OUTPUT_FILE env var, then {$defaultOut})
  -h, --help        show this help

TXT;
    }
}
