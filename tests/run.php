<?php

declare(strict_types=1);

/**
 * Dependency-free test runner. Composer is optional:
 *
 *   php tests/run.php
 *   composer test
 */

use Logophilia\Downloads\Cli\BasicAuthSetupCommand;
use Logophilia\Downloads\Cli\TransformCommand;
use Logophilia\Downloads\Snapshot\FakeSnapshotGenerator;
use Logophilia\Downloads\Snapshot\SnapshotWriter;
use Logophilia\Downloads\Transform\SnapshotParser;
use Logophilia\Downloads\Transform\Transformer;

require dirname(__DIR__) . '/bootstrap.php';

date_default_timezone_set('UTC');

final class TestFailure extends RuntimeException
{
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new TestFailure($message);
    }
}

/** @param mixed $expected @param mixed $actual */
function checkSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new TestFailure(
            $message . "\n  expected: " . var_export($expected, true)
            . "\n  actual:   " . var_export($actual, true)
        );
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

function runQuietly(callable $callback): int
{
    ob_start();

    try {
        return $callback();
    } finally {
        ob_end_clean();
    }
}

/** @return array<string, mixed> */
function loadGeneratedPayload(string $path): array
{
    $content = (string) file_get_contents($path);

    check(
        preg_match('/window\.DOWNLOAD_DATA = (\{.*\});\s*$/s', $content, $matches) === 1,
        'generated file does not contain a DOWNLOAD_DATA assignment'
    );

    $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    check(is_array($payload), 'generated payload is not a JSON object');

    return $payload;
}

$baseDir = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/logophilia-downloads-tests-' . getmypid();
removeTree($tmpDir);
mkdir($tmpDir, 0775, true);

$tests = [];

$tests['transform command produces the expected payload'] = static function () use ($baseDir, $tmpDir): void {
    $out = $tmpDir . '/data.js';
    $code = runQuietly(static fn (): int => (new TransformCommand($baseDir))->run([
        'transform.php',
        '--snapshots=' . $baseDir . '/tests/fixtures/snapshots',
        '--out=' . $out,
    ]));

    checkSame(0, $code, 'transform command should exit successfully');

    $payload = loadGeneratedPayload($out);

    checkSame(
        ['2026-01-01', '2026-01-02', '2026-01-03', '2026-01-04'],
        $payload['days'],
        'day list'
    );
    checkSame(
        ['alpha.pdf.app', 'beta.pdf.web', 'legacy.bin', 'new-0.1.apk.app'],
        $payload['files'],
        'file list'
    );
    checkSame(
        [
            'alpha.pdf.app' => 'app',
            'beta.pdf.web' => 'web',
            'legacy.bin' => 'other',
            'new-0.1.apk.app' => 'app',
        ],
        $payload['channels'],
        'channel mapping'
    );
    checkSame([10, 5, 2, 6], $payload['daily']['alpha.pdf.app'], 'alpha daily deltas');
    checkSame([5, 0, 5, 0], $payload['daily']['beta.pdf.web'], 'beta daily deltas');
    checkSame([2, 0, 0, 0], $payload['daily']['legacy.bin'], 'legacy daily deltas');
    checkSame([null, 4, 2, 0], $payload['daily']['new-0.1.apk.app'], 'new file daily deltas');
    checkSame([17, 9, 9, 6], $payload['dailyTotals'], 'daily totals');
    checkSame([17, 26, 32, 38], $payload['cumulativeByDay'], 'cumulative totals');
    checkSame(5, $payload['snapshotCount'], 'snapshot count');
    checkSame([1, 1, 2, 1], $payload['snapshotsPerDay'], 'snapshots per day');
    checkSame(1, count($payload['notes']), 'note count');
    checkSame('reset', $payload['notes'][0]['type'], 'note type');
    checkSame('2026-01-03', $payload['notes'][0]['day'], 'note day');
};

$tests['snapshot writer creates unique files with cumulative counts'] = static function () use ($tmpDir): void {
    $writer = new SnapshotWriter();
    $dir = $tmpDir . '/written';

    $stamp = 1700000000; // 2023-11-14 22:13:20 UTC
    $first = $writer->write($dir, $stamp, ['z.pdf.app' => 4, 'a.bin' => 7]);
    $second = $writer->write($dir, $stamp, ['z.pdf.app' => 8]);

    checkSame('downloads-2023-11-14_221320.txt', basename($first), 'first snapshot name');
    checkSame('downloads-2023-11-14_221320-2.txt', basename($second), 'collision suffix');

    $content = (string) file_get_contents($first);
    check(str_starts_with($content, "# generated: 2023-11-14T22:13:20+00:00\n"), 'header line');
    check(str_contains($content, "z.pdf.app : 4\n"), 'first counter line');
    check(str_contains($content, "a.bin : 7\n"), 'second counter line');
};

$tests['counter collection reads .sent files'] = static function () use ($tmpDir): void {
    $source = $tmpDir . '/source';
    mkdir($source, 0775, true);
    file_put_contents($source . '/beta.sent', "3\n");
    file_put_contents($source . '/alpha.sent', "12\n");
    file_put_contents($source . '/ignored.txt', "99\n");

    $counts = (new SnapshotWriter())->collectCounts($source);

    // Counter keys are the .sent filenames with the suffix removed.
    checkSame(['alpha' => 12, 'beta' => 3], $counts, 'collected counters');
};

$tests['snapshot parser falls back to the filename timestamp'] = static function () use ($tmpDir): void {
    $dir = $tmpDir . '/noheader';
    mkdir($dir, 0775, true);
    $path = $dir . '/downloads-2026-02-03_040506.txt';
    file_put_contents($path, "foo.bin : 3\n");

    [$timestamp, $counts] = (new SnapshotParser())->parse($path);

    checkSame('2026-02-03 04:05:06', gmdate('Y-m-d H:i:s', $timestamp), 'timestamp fallback');
    checkSame(['foo.bin' => 3], $counts, 'parsed counts');
};

$tests['fake generator exercises appearance, reset, and same-day runs'] = static function () use ($tmpDir): void {
    $snapshots = (new FakeSnapshotGenerator())->generate(5, $tmpDir . '/missing-example.txt');

    checkSame(7, count($snapshots), 'daily snapshots plus two same-day runs');
    check(!array_key_exists('LogophiliaHermes-0.0.8.apk.app', $snapshots[0]['counts']), 'new file absent at first');
    check(array_key_exists('LogophiliaHermes-0.0.8.apk.app', $snapshots[2]['counts']), 'new file appears halfway');
    checkSame($snapshots[5]['ts'] + 6 * 3600, $snapshots[6]['ts'], 'same-day run timestamps');
    checkSame($snapshots[5]['counts'], $snapshots[6]['counts'], 'same-day run counts');
};

$tests['channel mapping and median helpers'] = static function (): void {
    $transformer = new Transformer();

    checkSame('app', $transformer->channelOf('thing.APK.APP'), 'app channel');
    checkSame('web', $transformer->channelOf('thing.pdf.web'), 'web channel');
    checkSame('other', $transformer->channelOf('thing.bin'), 'other channel');
    checkSame(2.0, $transformer->median([3, 1, 2]), 'odd median');
    checkSame(2.5, $transformer->median([4, 1, 3, 2]), 'even median');
    checkSame(0.0, $transformer->median([]), 'empty median');
};

$tests['basic-auth setup writes private credentials and Apache config'] = static function () use ($tmpDir): void {
    $base = $tmpDir . '/auth-base';
    mkdir($base . '/public', 0775, true);

    $command = new BasicAuthSetupCommand($base);
    $password = 'correct horse battery staple';

    $code = runQuietly(static fn (): int => $command->run([
        'setup-basic-auth.php',
        '--user=tester',
        '--password=' . $password,
    ]));

    checkSame(0, $code, 'setup should exit successfully');

    $passwordFile = $base . '/var/private/htpasswd-downloads';
    $htaccessFile = $base . '/public/.htaccess';

    check(is_file($passwordFile), 'credential file should exist');
    check(is_file($htaccessFile), 'Apache config should exist');

    $credentials = (string) file_get_contents($passwordFile);
    check(preg_match('/^tester:(\$2y\$12\$[^\n]+)\n$/', $credentials, $matches) === 1, 'bcrypt credential line');
    check(password_verify($password, $matches[1]), 'password should verify against the hash');
    checkSame(0640, fileperms($passwordFile) & 0777, 'credential file permissions');
    checkSame(0750, fileperms(dirname($passwordFile)) & 0777, 'credential directory permissions');

    $htaccess = (string) file_get_contents($htaccessFile);
    check(str_contains($htaccess, "AuthUserFile {$passwordFile}\n"), 'absolute credential path');
    check(str_contains($htaccess, "Require valid-user\n"), 'valid-user requirement');

    // Re-running without --force must keep the existing password and only
    // rewrite the host-specific Apache configuration.
    $code = runQuietly(static fn (): int => $command->run(['setup-basic-auth.php']));

    checkSame(0, $code, 're-run should reuse credentials');
    checkSame($credentials, (string) file_get_contents($passwordFile), 'credentials unchanged on re-run');
};

$failures = 0;

foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS  {$name}\n";
    } catch (TestFailure $e) {
        $failures++;
        echo "FAIL  {$name}\n  {$e->getMessage()}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "ERROR {$name}\n  " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

removeTree($tmpDir);

echo "\n" . (count($tests) - $failures) . '/' . count($tests) . " tests passed\n";
exit($failures === 0 ? 0 : 1);
