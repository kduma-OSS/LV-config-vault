<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;

/**
 * A list of options in a box (Screen::pick() and Screen::confirm()). Typed characters narrow the list by label; they are not
 * hotkeys, and the picker does not take bursts (Screen drops a pasted "y\n" before it gets here). confirm() turns the narrowing off,
 * so only the arrows and Enter can answer it.
 *
 * Mouse: the wheel moves the selection; a click on an option selects it, and a second click on the option a click selected chooses it
 * (like Enter), however much later it comes, so a double click chooses too, but one click never does: not even on the option that is
 * selected by default or by the keyboard (a stray click must not answer "Discard?" or undo a change). Two clicks that arrive in one
 * read are a paste, not a person: the second never chooses. Any key in between, or the wheel, forgets the clicked option. Clicks elsewhere, on the box border or outside the box, do nothing.
 *
 * Buttons (while the mouse is on, see App\Tui\Buttons): [ Choose ] is Enter, [ Cancel ] is Esc (for confirm() too: Esc is "No"
 * there). [ Choose ] takes the selected option in one click, so a confirmation must preselect its harmless answer (confirm() does:
 * "No" unless asked otherwise), and a list whose preselected option must not be taken by one click is made $deliberate: there
 * [ Choose ] does nothing until an option was selected by hand (a click on it, a key, the wheel), which takes a press of another read.
 *
 * @internal
 */
final class ListPicker implements MouseView
{
    /** @var list<string> */
    private array $keys = [];

    /** @var list<string> */
    private array $labels = [];

    private string $filter = '';

    /** Index into matches(). */
    private int $selected = 0;

    private int $top = 0;

    private int $page = 1;

    /** Index into $labels of the option the last click selected; a click on it again chooses it. */
    private ?int $clicked = null;

    /** Mouse::$read of the click that selected $clicked: a click from the same read (a paste) never chooses. */
    private int $clickedRead = 0;

    /** @var array{0: int, 1: int, 2: int} [row of the first option shown, left column, width] at the last draw */
    private array $list = [0, 0, 0];

    /** An option was selected by hand since the list opened (see $deliberate). */
    private bool $touched = false;

    private readonly Buttons $buttons;

    /** @param  array<int|string, string>  $options */
    public function __construct(
        private readonly string $title,
        array $options,
        ?string $default = null,
        private readonly ?string $note = null,
        private readonly bool $filterable = true,
        private readonly bool $deliberate = false,
    ) {
        $this->buttons = new Buttons;

        foreach ($options as $key => $label) {
            $this->keys[] = (string) $key;
            $this->labels[] = $label;
        }

        $at = $default === null ? false : array_search($default, $this->keys, true);
        $this->selected = $at === false ? 0 : $at;
    }

    public function draw(Frame $frame, int $rows): void
    {
        $matches = $this->matches();
        // the filter row and (at most) three options always stay visible
        $buttonRow = $frame->mouse ? 1 : 0;
        $note = Box::clipNote(Box::lines($this->note ?? ''), $rows, ($this->filterable ? 1 : 0) + max(1, min(count($matches), 3)) + $buttonRow);
        $widest = max(array_map(Text::width(...), [...$this->labels, ...$note, '']));
        $chrome = 2 + count($note) + ($note === [] ? 0 : 1) + ($this->filterable ? 1 : 0) + $buttonRow;
        [$top, $left, $width, $height] = Box::draw(
            $frame,
            $rows,
            max(36, Text::width($this->title) + 8, $widest + 8),
            $chrome + max(1, count($matches)),
            $this->title,
            count($matches) > 1 ? ($this->selected + 1).'/'.count($matches) : '',
        );

        foreach ($note as $i => $line) {
            $frame->put($top + $i, $left, Text::clip($line, $width));
        }

        $y = $top + count($note) + ($note === [] ? 0 : 1);

        if ($this->filterable) {
            $frame->put($y, $left, $this->filter === '' ? 'Type to filter' : 'Filter: '.$this->filter, Style::DIM);
            $y++;
        }

        $this->page = max(1, $top + $height - $y - $buttonRow);
        $this->buttons->row($frame, $top + $height - 1, $left, $width, ['Choose' => Key::ENTER, 'Cancel' => Key::ESC]);
        $this->scroll(count($matches));
        $this->list = [$y, $left, $width];

        if ($matches === []) {
            $frame->put($y, $left, 'No match', Style::DIM);

            return;
        }

        foreach (array_slice($matches, $this->top, $this->page) as $i => $index) {
            $chosen = $this->top + $i === $this->selected;
            $frame->put($y + $i, $left, ($chosen ? '› ' : '  ').Text::cell($this->labels[$index], $width - 2), $chosen ? Style::REVERSE : Style::PLAIN);
        }

        if ($this->top > 0) {
            $frame->put($y, $left + $width, '↑', Style::DIM);
        }

        if ($this->top + $this->page < count($matches)) {
            $frame->put($y + $this->page - 1, $left + $width, '↓', Style::DIM);
        }
    }

    public function mouse(Mouse $event, Screen $screen): ?Done
    {
        $button = $this->buttons->hit($event);

        if ($button !== null) {
            if ($button->is(Key::ENTER) && $this->deliberate && ! $this->touched) {
                $screen->status('Click an entry first, then Choose (or click the entry twice).');

                return null;
            }

            return $this->handle($button, $screen);
        }

        $matches = $this->matches();

        if ($event->wheel()) {
            $this->clicked = null;
            $this->touched = true;
            $this->selected = max(0, min(count($matches) - 1, $this->selected + $event->vertical()));

            return null;
        }

        [$y, $left, $width] = $this->list;
        $at = $this->top + $event->y - $y;
        $shown = min($this->page, count($matches) - $this->top);

        if (! $event->in($y, $left, $width, $shown) || ! isset($matches[$at])) {
            return null;
        }

        if ($this->clicked === $matches[$at] && $this->selected === $at) {
            return $event->read === $this->clickedRead ? null : new Done($this->keys[$matches[$at]]);
        }

        $this->selected = $at;
        $this->touched = true;
        $this->clicked = $matches[$at];
        $this->clickedRead = $event->read;

        return null;
    }

    public function mouseHints(): string
    {
        return '↑↓ move  Enter or click twice choose  Esc back'.($this->filterable ? '  type to filter' : '');
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        $this->clicked = null;
        $this->touched = true;
        $matches = $this->matches();
        $last = max(0, count($matches) - 1);

        match (true) {
            $key->is(Key::UP) => $this->selected = max(0, $this->selected - 1),
            $key->is(Key::DOWN) => $this->selected = min($last, $this->selected + 1),
            $key->is(Key::PAGE_UP) => $this->selected = max(0, $this->selected - $this->page),
            $key->is(Key::PAGE_DOWN) => $this->selected = min($last, $this->selected + $this->page),
            $key->is(Key::HOME) => $this->selected = 0,
            $key->is(Key::END) => $this->selected = $last,
            $key->is(Key::ESC) && $this->filter !== '' => $this->narrow(''),
            $key->is(Key::ESC, Key::ctrl('c')) => throw new TuiCancelled,
            $key->is(Key::BACKSPACE) && $this->filter !== '' => $this->narrow(mb_substr($this->filter, 0, -1)),
            $key->name === Key::CHAR && $this->filterable => $this->narrow($this->filter.$key->text),
            default => null,
        };

        if ($key->is(Key::ENTER) && $matches !== []) {
            return new Done($this->keys[$matches[$this->selected]]);
        }

        return null;
    }

    public function hints(): string
    {
        return '↑↓ move  Enter choose  Esc back'.($this->filterable ? '  type to filter' : '');
    }

    public function takesText(): bool
    {
        return false;
    }

    /** @return list<int> indexes of the options whose label contains the filter */
    private function matches(): array
    {
        $all = array_keys($this->labels);

        if ($this->filter === '') {
            return $all;
        }

        return array_values(array_filter($all, fn (int $i): bool => mb_stripos($this->labels[$i], $this->filter, 0, 'UTF-8') !== false));
    }

    /** Changes the filter and keeps the selected option when it still matches. */
    private function narrow(string $filter): void
    {
        $current = $this->matches()[$this->selected] ?? null;
        $this->filter = $filter;
        $at = $current === null ? false : array_search($current, $this->matches(), true);
        $this->selected = $at === false ? 0 : $at;
        $this->top = 0;
    }

    private function scroll(int $count): void
    {
        $this->selected = max(0, min($this->selected, $count - 1));

        if ($this->selected < $this->top) {
            $this->top = $this->selected;
        } elseif ($this->selected >= $this->top + $this->page) {
            $this->top = $this->selected - $this->page + 1;
        }

        $this->top = max(0, min($this->top, $count - $this->page));
    }
}
