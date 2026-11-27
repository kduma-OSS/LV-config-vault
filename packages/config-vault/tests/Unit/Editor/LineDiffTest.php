<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\LineDiff;

it('is empty for equal texts', function (): void {
    expect(LineDiff::unified('a.env', "A=1\n", "A=1\n"))->toBe('');
});

it('shows an added, a removed and a changed line', function (): void {
    expect(LineDiff::unified('a.env', "A=1\nB=2\n", "A=1\nB=2\nC=3\n"))->toBe("--- a/a.env\n+++ b/a.env\n@@ -1,2 +1,3 @@\n A=1\n B=2\n+C=3\n")
        ->and(LineDiff::unified('a.env', "A=1\nB=2\n", "B=2\n"))->toBe("--- a/a.env\n+++ b/a.env\n@@ -1,2 +1,1 @@\n-A=1\n B=2\n")
        ->and(LineDiff::unified('a.env', "A=1\nB=2\n", "A=1\nB=3\n"))->toBe("--- a/a.env\n+++ b/a.env\n@@ -1,2 +1,2 @@\n A=1\n-B=2\n+B=3\n");
});

it('limits the context to three lines and splits distant changes into hunks', function (): void {
    $old = implode('', array_map(static fn (int $i): string => "L$i\n", range(1, 20)));
    $new = str_replace(["L2\n", "L18\n"], ["X2\n", "X18\n"], $old);

    expect(LineDiff::unified('f', $old, $new))->toBe(
        "--- a/f\n+++ b/f\n@@ -1,5 +1,5 @@\n L1\n-L2\n+X2\n L3\n L4\n L5\n@@ -15,6 +15,6 @@\n L15\n L16\n L17\n-L18\n+X18\n L19\n L20\n"
    );
});

it('merges hunks whose contexts touch', function (): void {
    $old = implode('', array_map(static fn (int $i): string => "L$i\n", range(1, 12)));
    $new = str_replace(["L2\n", "L9\n"], ["X2\n", "X9\n"], $old);

    expect(substr_count(LineDiff::unified('f', $old, $new), '@@ -'))->toBe(1);
});

it('handles empty sides and a missing final newline', function (): void {
    expect(LineDiff::unified('n.env', '', "A=1\n"))->toBe("--- a/n.env\n+++ b/n.env\n@@ -0,0 +1,1 @@\n+A=1\n")
        ->and(LineDiff::unified('n.env', "A=1\n", ''))->toBe("--- a/n.env\n+++ b/n.env\n@@ -1,1 +0,0 @@\n-A=1\n")
        ->and(LineDiff::unified('n.env', 'A=1', "A=1\n"))->toBe("--- a/n.env\n+++ b/n.env\n@@ -1,1 +1,1 @@\n-A=1\n\\ No newline at end of file\n+A=1\n");
});

it('replaces the whole file above the size cap', function (): void {
    $old = implode('', array_map(static fn (int $i): string => "A$i\n", range(1, 2100)));
    $new = implode('', array_map(static fn (int $i): string => "A$i\n", range(1, 2099)))."CHANGED\n";
    $diff = LineDiff::unified('big', $old, $new);

    expect($diff)->toStartWith("--- a/big\n+++ b/big\n@@ -1,2100 +1,2100 @@\n-A1\n")
        ->and(substr_count($diff, "\n-"))->toBe(2100)
        ->and(substr_count($diff, "\n+"))->toBe(2101); // 2100 lines and the +++ header
});
