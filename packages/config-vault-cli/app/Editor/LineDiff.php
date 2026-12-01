<?php

declare(strict_types=1);

namespace App\Editor;

/** Unified diff of two texts (LCS based, 3 lines of context, no external tools). */
final class LineDiff
{
    private const int CONTEXT = 3;

    private const int MAX_CELLS = 4_000_000;

    public static function unified(string $file, string $old, string $new, bool $created = false): string
    {
        if ($old === $new) {
            return '';
        }

        $a = self::lines(self::printable($old));
        $b = self::lines(self::printable($new));
        $ops = count($a) * count($b) > self::MAX_CELLS ? self::replaceAll($a, $b) : self::script($a, $b);
        $out = '--- '.($created ? '/dev/null' : 'a/'.$file)."\n+++ b/".$file."\n";

        foreach (self::hunks($ops) as $hunk) {
            $out .= $hunk;
        }

        return $out;
    }

    /** Invalid UTF-8 bytes become U+FFFD: for display only, the diff is never applied. */
    private static function printable(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);

        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /** @return list<string> lines with their line break */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{0: string, 1: string}> [' ' | '-' | '+', line]
     */
    private static function replaceAll(array $a, array $b): array
    {
        return [...array_map(static fn (string $l): array => ['-', $l], $a), ...array_map(static fn (string $l): array => ['+', $l], $b)];
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{0: string, 1: string}>
     */
    private static function script(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $ops = [];
        $start = 0;

        while ($start < $n && $start < $m && $a[$start] === $b[$start]) {
            $ops[] = [' ', $a[$start]];
            $start++;
        }
        $endA = $n;
        $endB = $m;
        $tail = [];

        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
            $tail[] = [' ', $a[$endA]];
        }

        // lcs[i][j]: length of the LCS of a[i..endA) and b[j..endB)
        $lcs = array_fill($start, $endA - $start + 1, array_fill($start, $endB - $start + 1, 0));

        for ($i = $endA - 1; $i >= $start; $i--) {
            for ($j = $endB - 1; $j >= $start; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $i = $start;
        $j = $start;

        while ($i < $endA || $j < $endB) {
            if ($i < $endA && $j < $endB && $a[$i] === $b[$j]) {
                $ops[] = [' ', $a[$i]];
                $i++;
                $j++;
            } elseif ($i < $endA && ($j === $endB || $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                $ops[] = ['-', $a[$i]];
                $i++;
            } else {
                $ops[] = ['+', $b[$j]];
                $j++;
            }
        }

        return [...$ops, ...array_reverse($tail)];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $ops
     * @return list<string>
     */
    private static function hunks(array $ops): array
    {
        $count = count($ops);
        $changed = [];

        foreach ($ops as $index => $op) {
            if ($op[0] !== ' ') {
                $changed[] = $index;
            }
        }

        // ranges [from, to) of ops around the changes, merged when their contexts touch
        $ranges = [];

        foreach ($changed as $index) {
            $from = max(0, $index - self::CONTEXT);
            $to = min($count, $index + self::CONTEXT + 1);

            if ($ranges !== [] && $from <= $ranges[array_key_last($ranges)][1]) {
                $ranges[array_key_last($ranges)][1] = $to;
            } else {
                $ranges[] = [$from, $to];
            }
        }

        // line numbers (1-based) at the start of every op
        $oldAt = [];
        $newAt = [];
        $o = 1;
        $n = 1;

        foreach ($ops as $index => $op) {
            $oldAt[$index] = $o;
            $newAt[$index] = $n;

            if ($op[0] !== '+') {
                $o++;
            }

            if ($op[0] !== '-') {
                $n++;
            }
        }

        $hunks = [];

        foreach ($ranges as [$from, $to]) {
            $slice = array_slice($ops, $from, $to - $from);
            $oldCount = count(array_filter($slice, static fn (array $op): bool => $op[0] !== '+'));
            $newCount = count(array_filter($slice, static fn (array $op): bool => $op[0] !== '-'));
            $oldStart = $oldCount === 0 ? $oldAt[$from] - 1 : $oldAt[$from];
            $newStart = $newCount === 0 ? $newAt[$from] - 1 : $newAt[$from];
            $text = sprintf("@@ -%s +%s @@\n", self::range($oldStart, $oldCount), self::range($newStart, $newCount));

            foreach ($slice as [$kind, $line]) {
                $text .= $kind.$line;

                if (! str_ends_with($line, "\n")) {
                    $text .= "\n\\ No newline at end of file\n";
                }
            }
            $hunks[] = $text;
        }

        return $hunks;
    }

    private static function range(int $start, int $count): string
    {
        return $start.','.$count;
    }
}
