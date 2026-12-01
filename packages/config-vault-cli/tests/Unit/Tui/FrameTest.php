<?php

declare(strict_types=1);

use App\Tui\Frame;
use App\Tui\Style;

/**
 * A minimal VT interpreter: applies the subset of sequences Frame::diff() emits (CUP, CHA, EL, ED 2, SGR and private modes ignored)
 * onto a grid of cells, wide glyphs taking two cells as on a terminal. Plain text lines come back, comparable with Frame::lines().
 *
 * @param  list<list<string>>  $grid
 * @return list<list<string>>
 */
function vtApply(array $grid, string $bytes, int $width, int $height): array
{
    $row = 0;
    $col = 0;

    preg_match_all('/\e\[([?\d;]*)([A-Za-z])|(.)/su', $bytes, $tokens, PREG_SET_ORDER);

    foreach ($tokens as $t) {
        if (isset($t[3]) && $t[3] !== '') {
            $w = mb_strwidth($t[3], 'UTF-8');
            $grid[$row][$col] = $t[3];

            if ($w > 1 && $col + 1 < $width) {
                $grid[$row][$col + 1] = '';
            }
            $col = min($col + $w, $width - 1);

            continue;
        }

        $params = array_map('intval', explode(';', $t[1]));

        match ($t[2]) {
            'H' => [$row, $col] = [max(1, $params[0]) - 1, max(1, $params[1] ?? 1) - 1],
            'G' => $col = max(1, $params[0]) - 1,
            'K' => array_splice($grid[$row], $col, $width - $col, array_fill(0, $width - $col, ' ')),
            'J' => $grid = array_fill(0, $height, array_fill(0, $width, ' ')),
            default => null, // SGR (m), cursor visibility (h/l)
        };
    }

    return $grid;
}

/** @return list<string> */
function vtLines(array $grid): array
{
    return array_map(static fn (array $r): string => implode('', $r), $grid);
}

/** Draws the frames in order the way a terminal would; returns the grid after the last one. */
function vtScreen(Frame ...$frames): array
{
    $first = $frames[0];
    $grid = array_fill(0, $first->height, array_fill(0, $first->width, '#'));
    $previous = null;

    foreach ($frames as $frame) {
        $grid = vtApply($grid, $frame->diff($previous), $frame->width, $frame->height);
        $previous = $frame;
    }

    return vtLines($grid);
}

it('describes a fixed grid as padded plain-text lines', function (): void {
    $frame = new Frame(10, 3);
    $frame->put(0, 0, 'hello');
    $frame->put(1, 4, 'world, clipped', Style::BOLD);
    $frame->put(5, 0, 'outside');

    expect($frame->lines())->toBe(['hello     ', '    world…', '          ']);
});

it('repaints everything without a previous frame', function (): void {
    $frame = new Frame(12, 3);
    $frame->put(0, 0, 'title', Style::REVERSE | Style::CYAN);
    $frame->put(2, 3, 'x');

    expect($frame->diff(null))->toStartWith("\e[?25l\e[0m\e[H\e[2J")
        ->and(vtScreen($frame))->toBe($frame->lines());
});

it('writes only the changed rows', function (): void {
    $a = new Frame(10, 3);
    $a->put(0, 0, 'same');
    $a->put(1, 0, 'before');
    $b = new Frame(10, 3);
    $b->put(0, 0, 'same');
    $b->put(1, 0, 'after');

    $diff = $b->diff($a);

    expect($diff)->toContain("\e[2;1H")
        ->and($diff)->not->toContain("\e[1;1H")
        ->and($diff)->not->toContain("\e[2J")
        ->and(vtScreen($a, $b))->toBe($b->lines())
        ->and($b->diff($b))->toBe('');
});

it('erases what is left of a shorter text', function (): void {
    $a = new Frame(12, 2);
    $a->put(0, 0, 'a long value');
    $b = new Frame(12, 2);
    $b->put(0, 0, 'short');

    expect(vtScreen($a, $b))->toBe(['short       ', '            ']);
});

it('repaints fully when the size changes', function (): void {
    $a = new Frame(10, 2);
    $b = new Frame(12, 3);
    $b->put(2, 0, 'bigger');

    expect($b->diff($a))->toContain("\e[2J");
});

it('places wide glyphs in two cells and positions the text after them again', function (): void {
    $a = new Frame(12, 2);
    $a->put(0, 0, '🔒 kid ab12');
    $b = new Frame(12, 2);
    $b->put(0, 0, '🔒 kid cd34');
    $b->put(1, 2, '中文x');

    expect($a->lines()[0])->toBe('🔒 kid ab12 ')
        ->and(mb_strwidth($b->lines()[1], 'UTF-8'))->toBe(12)
        ->and(vtScreen($a, $b))->toBe($b->lines())
        // a segment starts again (CHA) right after every non-ASCII glyph
        ->and($b->diff(null))->toContain("🔒\e[4Gkid")
        ->and($b->diff(null))->toContain("中\e[5G文\e[7Gx");
});

it('blanks the other half of a wide glyph that is partly overwritten', function (): void {
    $frame = new Frame(6, 1);
    $frame->put(0, 0, '中中');
    $frame->put(0, 1, 'x');

    expect($frame->lines())->toBe([' x中  ']);

    $frame->put(0, 2, 'y');

    expect($frame->lines())->toBe([' xy   ']);
});

it('cleans text put into the frame', function (): void {
    $frame = new Frame(8, 1);
    $frame->put(0, 0, "a\e[2Jb\u{202E}c");

    expect($frame->lines())->toBe(['a [2Jb c'])
        ->and($frame->diff(null))->not->toContain("\u{202E}");
});

it('shows the cursor only when it is set', function (): void {
    $frame = new Frame(10, 3);

    expect($frame->diff(null))->toEndWith("\e[?25l");

    $frame->setCursor(1, 4);

    expect($frame->cursor())->toBe([1, 4])
        ->and($frame->diff(null))->toEndWith("\e[2;5H\e[?25h");

    $moved = new Frame(10, 3);
    $moved->setCursor(2, 0);

    expect($moved->diff($frame))->toBe("\e[0m\e[3;1H\e[?25h");
});

it('emits SGR for styles, starting from a reset', function (): void {
    expect(Style::sgr(Style::PLAIN))->toBe("\e[0m")
        ->and(Style::sgr(Style::BOLD | Style::REVERSE | Style::RED))->toBe("\e[0;1;7;31m")
        ->and(Style::sgr(Style::DIM | Style::UNDERLINE | Style::CYAN))->toBe("\e[0;2;4;36m");

    $frame = new Frame(10, 1);
    $frame->put(0, 0, 'ab', Style::BOLD);
    $frame->put(0, 5, '  ', Style::REVERSE);

    expect($frame->diff(null))->toContain("\e[1G\e[0;1mab")
        ->and($frame->diff(null))->toContain("\e[6G\e[0;7m  ");
});
