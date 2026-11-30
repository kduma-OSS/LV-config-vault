<?php

declare(strict_types=1);

use App\Tui\Key;
use App\Tui\KeyDecoder;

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
    'SGR mouse' => ["\e[<0;10;5M"],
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
