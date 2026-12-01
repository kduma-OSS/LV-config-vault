<?php

declare(strict_types=1);

use App\Tui\Key;
use App\Tui\KeyDecoder;
use App\Tui\Mouse;

/**
 * @param  list<Key>  $keys
 * @return list<string> "name" or "name:text"
 */
function keyNames(array $keys): array
{
    return array_map(static fn (Key $k): string => $k->text === '' ? $k->name : $k->name.':'.$k->text, $keys);
}

/** Feeds every chunk, then flushes; the names of all keys. */
function decodeKeys(string ...$chunks): array
{
    $decoder = new KeyDecoder;
    $keys = [];

    foreach ($chunks as $chunk) {
        array_push($keys, ...$decoder->feed($chunk));
    }

    return keyNames([...$keys, ...$decoder->flush()]);
}

it('decodes CSI and SS3 cursor keys', function (string $bytes, string $name): void {
    expect(decodeKeys($bytes))->toBe([$name]);
})->with([
    ["\e[A", Key::UP], ["\e[B", Key::DOWN], ["\e[C", Key::RIGHT], ["\e[D", Key::LEFT],
    ["\e[H", Key::HOME], ["\e[F", Key::END], ["\eOA", Key::UP], ["\eOB", Key::DOWN],
    ["\eOC", Key::RIGHT], ["\eOD", Key::LEFT], ["\eOH", Key::HOME], ["\eOF", Key::END],
    ["\e[1;5A", Key::UP], ["\e[Z", Key::SHIFT_TAB],
]);

it('decodes CSI n ~ keys', function (string $bytes, string $name): void {
    expect(decodeKeys($bytes))->toBe([$name]);
})->with([
    ["\e[1~", Key::HOME], ["\e[7~", Key::HOME], ["\e[4~", Key::END], ["\e[8~", Key::END],
    ["\e[3~", Key::DELETE], ["\e[5~", Key::PAGE_UP], ["\e[6~", Key::PAGE_DOWN],
]);

it('decodes control bytes', function (): void {
    expect(decodeKeys("\x7f\x08\r\n\t\x03\x01\x1a"))->toBe([
        Key::BACKSPACE, Key::BACKSPACE, Key::ENTER, Key::ENTER, Key::TAB, 'ctrl-c', 'ctrl-a', 'ctrl-z',
    ])->and(Key::ctrl('C'))->toBe('ctrl-c');
});

it('decodes characters, including UTF-8 split across feeds', function (): void {
    $lock = '🔒';

    expect(decodeKeys('aé'))->toBe(['char:a', 'char:é'])
        ->and(decodeKeys(substr($lock, 0, 1), substr($lock, 1, 2), substr($lock, 3)))->toBe(['char:'.$lock])
        ->and(decodeKeys("\xC3", "\xA9x"))->toBe(['char:é', 'char:x']);
});

it('drops invalid UTF-8 bytes', function (): void {
    expect(decodeKeys("a\xFFb\xC3(c\xE2\x82"))->toBe(['char:a', 'char:b', 'char:(', 'char:c'])
        ->and(decodeKeys("\xC0\xAFx\xED\xA0\x80y"))->toBe(['char:x', 'char:y']);
});

it('waits for the rest of a sequence split across feeds', function (): void {
    $decoder = new KeyDecoder;

    expect($decoder->feed("\e"))->toBe([])
        ->and($decoder->feed('['))->toBe([])
        ->and(keyNames($decoder->feed('A')))->toBe([Key::UP])
        ->and($decoder->feed("\e[5"))->toBe([])
        ->and(keyNames($decoder->feed('~q')))->toBe([Key::PAGE_UP, 'char:q']);
});

it('turns a lone ESC into the Esc key only on flush', function (): void {
    $decoder = new KeyDecoder;

    expect($decoder->feed("\e"))->toBe([])
        ->and(keyNames($decoder->flush()))->toBe([Key::ESC])
        ->and($decoder->flush())->toBe([])
        ->and(decodeKeys("\e\e[A"))->toBe([Key::ESC, Key::UP]);
});

it('swallows unknown escape sequences whole', function (string $bytes): void {
    expect(decodeKeys($bytes.'z'))->toBe(['char:z']);
})->with([
    'F1 (SS3)' => ["\eOP"],
    'F5' => ["\e[15~"],
    'insert' => ["\e[2~"],
    'device attributes reply' => ["\e[?1;2c"],
    'SGR mouse motion' => ["\e[<35;10;5M"],
    'X10 mouse' => ["\e[M !!"],
    'focus in' => ["\e[I"],
    'alt+x' => ["\ex"],
]);

it('drops an incomplete sequence on flush', function (): void {
    expect(decodeKeys("\e[12"))->toBe([])
        ->and(decodeKeys("\eO"))->toBe([])
        ->and(decodeKeys("\e[1;\x03"))->toBe(['ctrl-c']);
});

it('decodes a bracketed paste as one key, also split across feeds', function (): void {
    expect(decodeKeys("\e[200~hello\r\nworld\e[201~x"))->toBe(["paste:hello\nworld", 'char:x'])
        ->and(decodeKeys("\e[2", '00~ab', "c\e[2", '01~'))->toBe(['paste:abc'])
        ->and(decodeKeys("\e[200~a\e[A\x03b\xFF\e[201~"))->toBe(["paste:a\e[A\x03b"]);
});

it('keeps waiting for the end of a paste on flush', function (): void {
    $decoder = new KeyDecoder;

    expect($decoder->feed("\e[200~one"))->toBe([])
        ->and($decoder->flush())->toBe([])
        ->and(keyNames($decoder->feed(" two\e[201~")))->toBe(['paste:one two']);
});

it('swallows the Linux console function keys ESC [ [ A..E whole', function (): void {
    expect(decodeKeys("\e[[Dz"))->toBe(['char:z'])
        ->and(decodeKeys("\e[", '[', 'Ez'))->toBe(['char:z'])
        ->and(decodeKeys("\e[["))->toBe([])
        ->and(decodeKeys("\e[[\x03"))->toBe(['ctrl-c']);
});

it('swallows Alt plus a non-ASCII character like Alt plus an ASCII one, also split across feeds', function (): void {
    $lock = '🔒';

    expect(decodeKeys("\e\xc3\xa4z"))->toBe(['char:z'])
        ->and(decodeKeys("\e\xc3", "\xa4z"))->toBe(['char:z'])
        ->and(decodeKeys("\e".substr($lock, 0, 2), substr($lock, 2).'z'))->toBe(['char:z'])
        ->and(decodeKeys("\e\xc3"))->toBe([])
        ->and(decodeKeys("\e\xff\xa4z"))->toBe(['char:z']);
});

it('ends a paste that never gets its end marker after about a second of silence', function (): void {
    $decoder = new KeyDecoder;

    expect($decoder->feed("\e[200~one"))->toBe([])
        ->and($decoder->pasting())->toBeTrue();

    for ($i = 1; $i < 25; $i++) {
        expect($decoder->flush())->toBe([]);
    }

    expect(keyNames($decoder->flush()))->toBe(['paste:one'])
        ->and($decoder->pasting())->toBeFalse()
        ->and(keyNames($decoder->feed("\x03")))->toBe(['ctrl-c']);
});

it('counts only silence towards the end of a paste: a feed starts the count again', function (): void {
    $decoder = new KeyDecoder;
    $decoder->feed("\e[200~one");

    for ($i = 0; $i < 20; $i++) {
        $decoder->flush();
    }

    $decoder->feed(' two');

    for ($i = 0; $i < 20; $i++) {
        expect($decoder->flush())->toBe([]);
    }

    expect(keyNames($decoder->feed("\e[201~")))->toBe(['paste:one two']);
});

it('keeps at most 1 MiB of a paste', function (): void {
    $decoder = new KeyDecoder;
    $decoder->feed("\e[200~");

    for ($i = 0; $i < 3; $i++) {
        $decoder->feed(str_repeat('x', 524_288));
    }

    $keys = $decoder->feed("\e[201~");

    expect($keys)->toHaveCount(1)->and(strlen($keys[0]->text))->toBe(1_048_576);
});

it('tells keys apart with is() and isChar()', function (): void {
    $key = new Key(Key::CHAR, 'q');

    expect($key->isChar('q'))->toBeTrue()
        ->and($key->isChar('x'))->toBeFalse()
        ->and($key->is(Key::ENTER, Key::CHAR))->toBeTrue()
        ->and((new Key(Key::PASTE, 'q'))->isChar('q'))->toBeFalse();
});

// ---------- mouse ----------

/** @return list<?Mouse> the mouse report of every key decoded from the chunks (null for a key that is not one) */
function decodeMouse(string ...$chunks): array
{
    $decoder = new KeyDecoder;
    $keys = [];

    foreach ($chunks as $chunk) {
        array_push($keys, ...$decoder->feed($chunk));
    }

    return array_map(static fn (Key $k): ?Mouse => $k->mouse, [...$keys, ...$decoder->flush()]);
}

it('decodes SGR mouse presses, releases and the wheel with 0-based cells', function (string $bytes, string $kind, int $button, int $x, int $y, int $modifiers): void {
    $keys = (new KeyDecoder)->feed($bytes);

    expect($keys)->toHaveCount(1)
        ->and($keys[0]->name)->toBe(Key::MOUSE)->and($keys[0]->text)->toBe('')
        ->and($keys[0]->mouse)->toEqual(new Mouse($kind, $x, $y, $button, $modifiers));
})->with([
    'left press' => ["\e[<0;10;5M", Mouse::PRESS, 0, 9, 4, 0],
    'left release' => ["\e[<0;10;5m", Mouse::RELEASE, 0, 9, 4, 0],
    'right press' => ["\e[<2;1;1M", Mouse::PRESS, 2, 0, 0, 0],
    'ctrl + middle' => ["\e[<17;3;4M", Mouse::PRESS, 1, 2, 3, 16],
    'wheel up' => ["\e[<64;7;8M", Mouse::WHEEL_UP, -1, 6, 7, 0],
    'wheel down' => ["\e[<65;7;8M", Mouse::WHEEL_DOWN, -1, 6, 7, 0],
    'wheel left' => ["\e[<66;7;8M", Mouse::WHEEL_LEFT, -1, 6, 7, 0],
    'shift + wheel right' => ["\e[<71;7;8M", Mouse::WHEEL_RIGHT, -1, 6, 7, 4],
    'extra button 8' => ["\e[<128;2;2M", Mouse::PRESS, 8, 1, 1, 0],
    'beyond column 223' => ["\e[<0;300;250M", Mouse::PRESS, 0, 299, 249, 0],
]);

it('decodes a mouse report split across reads, between other keys', function (): void {
    $mice = decodeMouse('a', "\e", '[<', '0;1', '2;3', '4', 'M', "\e[<0;12;34mb");

    expect($mice)->toHaveCount(4)
        ->and($mice[0])->toBeNull()->and($mice[3])->toBeNull()
        ->and($mice[1]?->kind)->toBe(Mouse::PRESS)->and([$mice[1]?->x, $mice[1]?->y])->toBe([11, 33])
        ->and($mice[2]?->kind)->toBe(Mouse::RELEASE)
        ->and(decodeKeys('a', "\e[<0;1", '2;34M', 'b'))->toBe(['char:a', Key::MOUSE, 'char:b']);
});

it('swallows broken SGR reports, motion and a wheel release, never typing them', function (string $bytes): void {
    expect(decodeKeys($bytes, 'z'))->toBe(['char:z']);
})->with([
    'missing field' => ["\e[<0;5M"],
    'empty field' => ["\e[<0;;5M"],
    'zero column' => ["\e[<0;0;5M"],
    'colon' => ["\e[<0:1;5;5M"],
    'trailing separator' => ["\e[<0;5;5;M"],
    'doubled marker' => ["\e[<<0;5;5M"],
    'too many digits' => ["\e[<0;1234567;1M"],
    'four fields' => ["\e[<0;1;2;3M"],
    'motion with a button' => ["\e[<32;5;5M"],
    'wheel release' => ["\e[<64;5;5m"],
    'other final' => ["\e[<0;5;5X"],
    'urxvt 1015' => ["\e[32;5;5M"],
    'longer than any sequence' => ["\e[<".str_repeat('1', 40).';5;5M'],
]);

it('drops an incomplete SGR report on flush and decodes a control byte inside it on its own', function (): void {
    expect(decodeKeys("\e[<0;10"))->toBe([])
        ->and(decodeKeys("\e[<0;1\x03"))->toBe(['ctrl-c'])
        // an over-long one is swallowed through its final byte even when it arrives in pieces
        ->and(decodeKeys("\e[<".str_repeat('1', 40), str_repeat('2', 40), ';5;5M', 'z'))->toBe(['char:z']);
});

it('swallows legacy X10 mouse reports whole, high bytes and split reads included', function (): void {
    expect(decodeKeys("\e[M !!q"))->toBe(['char:q'])
        ->and(decodeKeys("\e[M\x20\xff\xfeq"))->toBe(['char:q'])
        ->and(decodeKeys("\e[M", 'a', 'bc', 'q'))->toBe(['char:q'])
        ->and(decodeKeys("\e[M#"))->toBe([]);
});

it('swallows the tail of a mouse report that was cut short by a flush, and decodes the next real key', function (string $head, string $tail): void {
    $decoder = new KeyDecoder;

    expect($decoder->feed($head))->toBe([])
        ->and($decoder->flush())->toBe([])
        ->and($decoder->feed($tail))->toBe([])
        ->and(keyNames($decoder->feed('ab')))->toBe(['char:a', 'char:b'])
        ->and(keyNames($decoder->feed("\e[A")))->toBe([Key::UP]);
})->with([
    'in the parameters' => ["\e[<0;1", '2;5M'],
    'before the final byte' => ["\e[<0;12;5", 'M'],
    'a release' => ["\e[<0;12;5", 'm'],
    'in pieces' => ["\e[<0;1", '2;'.'5'.'M'],
    'Linux console function key' => ["\e[[", 'A'],
    'X10 without bytes' => ["\e[M", ' !!'],
    'X10 one byte' => ["\e[M ", '!!'],
    'X10 two bytes' => ["\e[M !", '!'],
]);

it('ends the swallowing at the final byte, at a new escape or after a bound, and keeps a bare ESC [ as it was', function (): void {
    $decoder = new KeyDecoder;
    $decoder->feed("\e[<0;1");
    $decoder->flush();

    // a new sequence starts at ESC: the old tail is given up
    expect(keyNames($decoder->feed("\e[B")))->toBe([Key::DOWN])
        ->and(keyNames($decoder->feed('x')))->toBe(['char:x']);

    // digits and ";" are swallowed up to a bound, then typing is typing again
    $decoder->feed("\e[<0;1");
    $decoder->flush();

    expect(keyNames($decoder->feed(str_repeat('1', 40).'z')))->toBe([...array_fill(0, 8, 'char:1'), 'char:z']);

    // ESC [ alone (Alt+[) swallows nothing
    $decoder->feed("\e[");

    expect($decoder->flush())->toBe([])
        ->and(keyNames($decoder->feed('abc')))->toBe(['char:a', 'char:b', 'char:c']);

    // a complete report leaves no state behind
    expect(keyNames($decoder->feed("\e[<0;1;1Mab")))->toBe([Key::MOUSE, 'char:a', 'char:b']);
});
