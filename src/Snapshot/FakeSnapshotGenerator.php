<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Snapshot;

final class FakeSnapshotGenerator
{
    /**
     * Build a fake history walking backwards from the example totals, so each
     * series is cumulative and ends at the value from the example report.
     *
     * @return list<array{ts: int, counts: array<string, int>}>
     */
    public function generate(int $days, string $examplePath): array
    {
        $targets = $this->parseExample($examplePath);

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

    /**
     * Parse the example report into target cumulative counts.
     *
     * @return array<string, int>
     */
    private function parseExample(string $path): array
    {
        $targets = [];
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        foreach (preg_split('/\R/u', $contents) ?: [] as $line) {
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
}
