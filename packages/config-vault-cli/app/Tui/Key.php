<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * One decoded key press. $name is one of the constants or "ctrl-<letter>" (Key::ctrl('c')); $text holds the character for CHAR
 * (one UTF-8 character) and the whole pasted string for PASTE (line breaks normalised to "\n"), and is empty otherwise. A MOUSE key
 * carries the report in $mouse (null for every other key); it is never text, whatever the view.
 *
 * @internal
 */
final readonly class Key
{
    public const string UP = 'up';

    public const string DOWN = 'down';

    public const string LEFT = 'left';

    public const string RIGHT = 'right';

    public const string HOME = 'home';

    public const string END = 'end';

    public const string PAGE_UP = 'pageup';

    public const string PAGE_DOWN = 'pagedown';

    public const string DELETE = 'delete';

    public const string BACKSPACE = 'backspace';

    public const string ENTER = 'enter';

    public const string TAB = 'tab';

    public const string SHIFT_TAB = 'shift-tab';

    public const string ESC = 'esc';

    public const string CHAR = 'char';

    public const string PASTE = 'paste';

    public const string MOUSE = 'mouse';

    public function __construct(
        public string $name,
        public string $text = '',
        public ?Mouse $mouse = null,
    ) {}

    /** The name of Ctrl plus a letter: Key::ctrl('c') === 'ctrl-c'. */
    public static function ctrl(string $letter): string
    {
        return 'ctrl-'.strtolower($letter);
    }

    public function is(string ...$names): bool
    {
        return in_array($this->name, $names, true);
    }

    /** A typed character equal to $char (so `q` and a pasted "q" are told apart). */
    public function isChar(string $char): bool
    {
        return $this->name === self::CHAR && $this->text === $char;
    }
}
