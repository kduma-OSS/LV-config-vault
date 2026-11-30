<?php

declare(strict_types=1);

use App\Tui\Text;

it('pads to exactly the width in display columns', function (): void {
    expect(Text::cell('abc', 6))->toBe('abc   ')
        ->and(Text::cell('', 3))->toBe('   ')
        ->and(Text::cell('🔒x', 5))->toBe('🔒x  ')
        ->and(Text::cell('anything', 0))->toBe('')
        ->and(Text::cell('anything', -2))->toBe('');
});

it('cuts long text with an ellipsis', function (): void {
    expect(Text::cell('abcdefgh', 5))->toBe('abcd…')
        ->and(Text::clip('abcdefgh', 5))->toBe('abcd…')
        ->and(Text::clip('abc', 5))->toBe('abc')
        ->and(Text::clip('abc', 1))->toBe('…');
});

it('never splits a wide glyph and still fills the width', function (): void {
    // room for 3 columns before the ellipsis: one wide glyph (2), the next does not fit
    expect(Text::clip('🔒🔒🔒', 4))->toBe('🔒…')
        ->and(Text::cell('🔒🔒🔒', 4))->toBe('🔒… ')
        ->and(Text::width(Text::cell('中文中文中文', 7)))->toBe(7)
        ->and(Text::width('🔒a'))->toBe(3);
});

it('replaces control characters, tab and newline included, with spaces', function (): void {
    expect(Text::cell("a\tb\nc\e[31md\x07", 12))->toBe('a b c [31md ')
        ->and(Text::clip("x\u{0085}y\x7f", 10))->toBe('x y ');
});

it('replaces bidi override and isolate controls', function (): void {
    expect(Text::clip("abc\u{202E}def\u{2066}g", 20))->toBe('abc def g')
        ->and(Text::width("\u{202E}"))->toBe(1);
});

it('makes invalid UTF-8 visible as question marks', function (): void {
    $cell = Text::cell("ok\xFF\xC3", 6);

    expect(mb_check_encoding($cell, 'UTF-8'))->toBeTrue()
        ->and($cell)->toBe('ok??  ');
});
