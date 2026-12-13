<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Transform;

use stdClass;

final class Transformer
{
    // Suspected hotlinking: a single day's delta at least SPIKE_MULTIPLE times
    // the file's recent typical day, and at least SPIKE_MIN_ABSOLUTE downloads.
    // Tune these four constants to taste.
    public const SPIKE_MULTIPLE = 4;
    public const SPIKE_MIN_ABSOLUTE = 5;
    public const SPIKE_HISTORY_DAYS = 7;
    public const SPIKE_MIN_HISTORY = 3;

    /** The suffix left after .sent is removed tells us where a download happened. */
    public function channelOf(string $name): string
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

    public function median(array $values): float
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

    /**
     * Convert cumulative snapshots into the payload consumed by the page.
     *
     * @param list<array{ts: int, counts: array<string, int>, file: string}> $snapshots
     * @return array<string, mixed>
     */
    public function transform(array $snapshots): array
    {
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
                            'channel' => $this->channelOf($name),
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

                if (count($history) >= self::SPIKE_MIN_HISTORY) {
                    $baseline = $this->median(array_slice($history, -self::SPIKE_HISTORY_DAYS));

                    if ($delta >= max(self::SPIKE_MIN_ABSOLUTE, self::SPIKE_MULTIPLE * $baseline)) {
                        $typical = $baseline < 1 ? '<1' : (string) round($baseline, 1);
                        $notes[] = [
                            'day' => $days[$d],
                            'file' => $name,
                            'channel' => $this->channelOf($name),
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

        usort(
            $notes,
            static fn (array $a, array $b): int =>
                strcmp($a['day'], $b['day']) ?: strcmp($a['file'], $b['file'])
        );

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

        return [
            'generatedAt' => date(DATE_ATOM),
            'range' => ['from' => $days[0] ?? null, 'to' => end($days) ?: null],
            'days' => $days,
            'files' => $allFiles,
            'channels' => array_combine(
                $allFiles,
                array_map(fn (string $name): string => $this->channelOf($name), $allFiles)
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
    }
}
