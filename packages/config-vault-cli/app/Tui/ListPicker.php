<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;

/**
 * A list of options in a box (Screen::pick() and Screen::confirm()). Typed characters narrow the list by label; they are not
 * hotkeys, and the picker does not take bursts (Screen drops a pasted "y\n" before it gets here). confirm() turns the narrowing off,
 * so only the arrows and Enter can answer it.
 *
 * @internal
 */
final class ListPicker implements View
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

    /** @param  array<int|string, string>  $options */
    public function __construct(
        private readonly string $title,
        array $options,
        ?string $default = null,
        private readonly ?string $note = null,
        private readonly bool $filterable = true,
    ) {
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
        $note = Box::clipNote(Box::lines($this->note ?? ''), $rows, ($this->filterable ? 1 : 0) + max(1, min(count($matches), 3)));
        $widest = max(array_map(Text::width(...), [...$this->labels, ...$note, '']));
        $chrome = 2 + count($note) + ($note === [] ? 0 : 1) + ($this->filterable ? 1 : 0);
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

        $this->page = max(1, $top + $height - $y);
        $this->scroll(count($matches));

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

    public function handle(Key $key, Screen $screen): ?Done
    {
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
