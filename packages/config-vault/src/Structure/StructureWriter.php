<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Structure;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\InlineComment;
use KDuma\ConfigVault\Layer\LayerBlock;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerLine;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * @phpstan-type Plan array{groups: list<array{section: ?string, subsection: ?string, note: ?string, keys: list<string>, items: list<array{0: string, 1: ?string, 2: ?string}>}>, descriptions: array<string, ?string>, home: array<string, int>, order: list<string>}
 *
 * Renders layer files in the canonical form of a structure document (see {@see VaultStructure::document()}): headers as
 * banners, notes under them, descriptions above the entries, entries in the canonical order.
 *
 * Entry lines are reused byte for byte (encrypted values are opaque), only a layer note may be added to or removed from
 * them (see "migration" below). No line is ever dropped except the header, note and description lines, which are
 * rewritten from the document. Every rendered layer is verified: the same values, the same non-structural lines, the
 * canonical structure when parsed again, and the same bytes when rendered a second time.
 *
 * Free comment lines (comments that are neither notes nor descriptions) stay in front of the entry they were above, or at
 * the end of their group; the comment block at the top of a file stays on top.
 *
 * Migration: a comment above a key that differs from the description (and from the description the layers had before)
 * becomes the layer note of the key if it is a single line and the key has no note, else {@see StructureConflict} is
 * thrown. A layer note identical to the description of its key is dropped (the description above the key says the same);
 * that is also how an inline comment is imported as a description: put its text into the document.
 * Headings and separators of a group are items between its keys, each with a blank line before it; a heading may have a note
 * under it. A layer gets a heading (with its note) or a separator only when at least one key of its run (the keys after it up
 * to the next heading, separator or the end of the group) is in that layer, active or parked with "#~"; default.env gets all of
 * them. Keys the document does not list stay in the top zone, before the first header, in canonical order of first appearance.
 *
 * default.env lists every variable: a key of the document (and each key of $unassigned) that default.env has no definition of,
 * active or "#~", gets the placeholder "# KEY=" with its description above it in its canonical slot; a key that has a value never
 * gets one. An existing placeholder of a key that is neither in the document nor in $unassigned is removed (the variable is gone).
 */
final class StructureWriter
{
    private const int WIDTH = 60;

    /**
     * @param  array<string, mixed>  $document  see VaultStructure::document()
     * @param  ?array<string, string>  $current  key => description the layers had before the document was edited (default: the document's own)
     * @param  list<string>  $unassigned  canonical order of the keys that belong to no group (a layer keeps its own order for the others)
     *
     * @throws VaultException
     * @throws StructureConflict
     */
    public function render(LayerDocument $layer, array $document, ?array $current = null, array $unassigned = []): string
    {
        $plan = $this->plan($document, $unassigned);
        $output = $this->emit($layer, $plan, $current, $expected);
        $this->verify($layer, $output, $expected, $plan);

        return $output;
    }

    /**
     * Every layer of the vault (default.env included, created when missing) rendered for the document.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, string> path => content, only for the files whose content would change
     *
     * @throws VaultException
     */
    public function renderAll(Vault $vault, array $document): array
    {
        $structure = VaultStructure::read($vault);

        if (! $structure->writable()) {
            throw new VaultException('Vault: the structure is read-only: '.$structure->reason());
        }

        $paths = array_values(array_unique([$vault->defaultPath(), ...VaultStructure::layerPaths($vault)]));
        $rendered = [];

        foreach ($paths as $path) {
            $layer = LayerDocument::read($path);
            $content = $this->render($layer, $document, $structure->descriptions(), $structure->unassigned());

            if ($content !== $layer->content() || ! is_file($path)) {
                $rendered[$path] = $content;
            }
        }

        return $rendered;
    }

    /**
     * Renders and writes every layer: all files are staged first, then replaced one after another.
     *
     * @param  array<string, mixed>  $document
     * @return list<string> the files written
     *
     * @throws VaultException
     */
    public function write(Vault $vault, array $document): array
    {
        $staged = [];
        $written = [];

        try {
            foreach ($this->renderAll($vault, $document) as $path => $content) {
                $staged[$path] = AtomicFile::stage($path, $content, is_file($path) ? null : 0644);
            }

            foreach ($staged as $path => $tmp) {
                AtomicFile::commit($tmp, $path);
                unset($staged[$path]);
                $written[] = $path;
            }
        } finally {
            array_map(AtomicFile::discard(...), $staged);
        }

        return $written;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return Plan
     */
    private function plan(array $document, array $unassigned = []): array
    {
        $layout = Layout::parse($document);

        if ($layout->reason !== null) {
            throw new VaultException('Vault: the structure document is invalid: '.$layout->reason);
        }

        $groups = [['section' => null, 'subsection' => null, 'note' => null, 'keys' => [], 'items' => []]];
        $descriptions = [];
        $home = [];
        $add = static function (int $group, array $item) use (&$groups, &$descriptions, &$home): void {
            if (isset($item['key'])) {
                $groups[$group]['keys'][] = $item['key'];
                $groups[$group]['items'][] = ['k', $item['key'], null];
                $home[$item['key']] = $group;
                $descriptions[$item['key']] = CommentText::description($item['description'] ?? null);
            } elseif (isset($item['heading'])) {
                $groups[$group]['items'][] = ['h', $item['heading'], $item['note'] ?? null];
            } else {
                $groups[$group]['items'][] = ['s', null, null];
            }
        };

        foreach ($layout->document['sections'] as $section) {
            $groups[] = ['section' => $section['name'], 'subsection' => null, 'note' => $section['note'] ?? null, 'keys' => [], 'items' => []];
            $index = array_key_last($groups);

            foreach (array_filter($section['items'], static fn (array $item): bool => ! isset($item['group'])) as $item) {
                $add($index, $item);
            }

            foreach (array_filter($section['items'], static fn (array $item): bool => isset($item['group'])) as $item) {
                $groups[] = ['section' => $section['name'], 'subsection' => $item['group'], 'note' => $item['note'] ?? null, 'keys' => [], 'items' => []];

                foreach ($item['items'] as $child) {
                    $add(array_key_last($groups), $child);
                }
            }
        }

        return ['groups' => $groups, 'descriptions' => $descriptions, 'home' => $home, 'order' => $unassigned];
    }

    /**
     * @param  Plan  $plan
     * @param  ?array<string, string>  $current
     * @param  list<array{0: ?string, 1: ?string, 2: ?string, 3: list<array<int, ?string>>}>|null  $expected
     *
     * @param-out list<array{0: ?string, 1: ?string, 2: ?string, 3: list<array<int, ?string>>}>  $expected
     */
    private function emit(LayerDocument $layer, array $plan, ?array $current, ?array &$expected): string
    {
        $file = $layer->file();

        if (($reason = $layer->structureReason()) !== null) {
            throw VaultException::invalidFile($file, 'the structure is read-only: '.$reason);
        }

        $isDefault = $file === 'default.env';
        $ending = $layer->lineEnding();
        $blocks = [];
        $sources = [];
        $loose = [];

        foreach ($layer->groups() as $source) {
            $sources[$this->identity($source->section, $source->subsection)] = $source;

            foreach ($source->blocks as $block) {
                if ($block->placeholder && ! isset($plan['home'][$block->key]) && ! in_array($block->key, $plan['order'], true)) { // the variable left the document
                    if ($block->free !== []) {
                        throw VaultException::invalidFile($file, sprintf('the placeholder of %s has comments of its own above it and cannot be removed', $block->key));
                    }

                    continue;
                }
                $blocks[$block->key] = $block;

                if (! isset($plan['home'][$block->key])) { // listed nowhere: stays in the top zone, without group
                    $loose[] = $block->key;
                }
            }
        }

        $present = array_fill_keys(array_keys($blocks), true); // keys that get a line: default.env has all of them (a placeholder when it has no value)

        if ($isDefault) {
            foreach ($plan['order'] as $key) {
                if (! isset($blocks[$key]) && ! isset($plan['home'][$key])) {
                    $loose[] = $key;
                    $present[$key] = true;
                }
            }
            $present += array_fill_keys(array_keys($plan['home']), true);
        }

        $known = [];

        foreach ($plan['groups'] as $group) {
            $known[$this->identity($group['section'], $group['subsection'])] = true;
        }

        foreach ($sources as $identity => $source) {
            if ($source->trailingFree !== [] && ! isset($known[$identity])) {
                throw VaultException::invalidFile($file, sprintf('"%s" has comments of its own and cannot be removed', (string) $source->name()));
            }
        }

        $out = [];
        $expected = [];
        foreach ($layer->preamble() as $index) {
            $out[] = $layer->lines()[$index]->text;
        }

        $filled = []; // sections that have content in a subsection need their own header

        foreach ($plan['groups'] as $group) {
            $source = $sources[$this->identity($group['section'], $group['subsection'])] ?? null;

            if ($group['subsection'] !== null && ($source !== null && $source->trailingFree !== [] || array_any($group['keys'], static fn (string $key): bool => isset($present[$key])))) {
                $filled[(string) $group['section']] = true;
            }
        }

        $rank = array_flip($plan['order']);
        usort($loose, static fn (string $a, string $b): int => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX)); // stable: the rest keeps the file order

        foreach ($plan['groups'] as $number => $group) {
            $source = $sources[$this->identity($group['section'], $group['subsection'])] ?? null;
            $keys = $number === 0 ? $loose : array_values(array_filter($group['keys'], static fn (string $key): bool => isset($present[$key])));
            $free = $source === null ? [] : $source->trailingFree;

            if ($keys === [] && $free === [] && ($number === 0 || ! $isDefault) && ! ($group['subsection'] === null && isset($filled[(string) $group['section']]))) {
                continue;
            }

            if ($number === 0) {
                if ($layer->preamble() !== []) {
                    $this->blank($out, $ending, 1);
                }
            } else {
                $this->blank($out, $ending, $group['subsection'] === null ? 2 : 1);

                foreach ($this->banner((string) ($group['subsection'] ?? $group['section']), $group['subsection'] === null) as $line) {
                    $out[] = $line.$ending;
                }

                if ($group['note'] !== null) {
                    foreach (explode("\n", $group['note']) as $text) {
                        $out[] = CommentText::render($text).$ending;
                    }
                    $out[] = $ending;
                }
            }

            $items = [];
            $firstRuns = $group['note'] === null && $number !== 0;

            foreach ($number === 0 ? array_map(static fn (string $key): array => ['k', $key, null], $keys) : $this->present($group['items'], $present, $isDefault) as $item) {
                if ($item[0] === 'h' || $item[0] === 's') {
                    $this->blank($out, $ending, 1);
                    $out[] = ($item[0] === 'h' ? $this->heading((string) $item[1]) : $this->separator()).$ending;

                    foreach ($item[2] === null ? [] : explode("\n", $item[2]) as $text) {
                        $out[] = CommentText::render($text).$ending;
                    }

                    if ($item[2] !== null) {
                        $out[] = $ending;
                    }
                    $firstRuns = $item[2] === null;
                    $items[] = $item[0] === 'h' ? ['#h', $item[1], $item[2]] : ['#s'];

                    continue;
                }
                $key = (string) $item[1];
                $block = $blocks[$key] ?? null;

                if ($block === null) { // default.env has no line for the key yet: a placeholder with the description above it
                    $description = array_key_exists($key, $plan['descriptions']) ? $plan['descriptions'][$key] : ($number === 0 ? CommentText::normalise($current[$key] ?? null) : null);
                    $firstRuns = false;

                    foreach ($description === null ? [] : explode("\n", $description) as $text) {
                        $out[] = CommentText::render($text).$ending;
                    }
                    $out[] = '# '.$key.'='.$ending;
                    $items[] = [$key, $description];

                    continue;
                }
                [$description, $entryLine] = $this->resolve($layer, $block, array_key_exists($key, $plan['descriptions']) ? $plan['descriptions'][$key] : ($number === 0 ? CommentText::normalise($current[$key] ?? null) ?? CommentText::normalise($layer->description($block)) : null), $current);

                foreach ($block->free as $position => $run) {
                    if ($firstRuns) {
                        $this->blank($out, $ending, 1);
                    }
                    $firstRuns = false;

                    foreach ($run as $index) {
                        $out[] = $layer->lines()[$index]->text;
                    }

                    if ($position < count($block->free) - 1 || ! LayerDocument::isCommentedVariable($layer->lineBody(array_last($run)))) {
                        $this->blank($out, $ending, 1);
                    }
                }
                $firstRuns = false;

                foreach ($description === null ? [] : explode("\n", $description) as $text) {
                    $out[] = CommentText::render($text).$ending;
                }
                $out[] = $entryLine;
                $items[] = [$key, $description];
            }

            foreach ($free as $position => $run) {
                if ($firstRuns) {
                    $this->blank($out, $ending, 1);
                }
                $firstRuns = false;

                if ($position > 0) {
                    $this->blank($out, $ending, 1);
                }

                foreach ($run as $index) {
                    $out[] = $layer->lines()[$index]->text;
                }
            }

            if ($number !== 0 || $items !== []) {
                $expected[] = [$group['section'], $group['subsection'], $group['note'], $items];
            }
        }

        foreach ($out as $position => $line) {
            if ($position < count($out) - 1 && ! str_ends_with($line, "\n") && ! str_ends_with($line, "\r")) {
                $out[$position] = $line.$ending;
            }
        }

        return implode('', $out);
    }

    /**
     * The items of a group that a layer gets: its keys, and the headings and separators that have a key of their run in the layer
     * (all of them in default.env).
     *
     * @param  list<array{0: string, 1: ?string, 2: ?string}>  $items
     * @param  array<string, true>  $present  the keys the layer gets
     * @return list<array{0: string, 1: ?string, 2: ?string}>
     */
    private function present(array $items, array $present, bool $isDefault): array
    {
        $result = [];

        foreach ($items as $position => $item) {
            if ($item[0] === 'k') {
                if (isset($present[(string) $item[1]])) {
                    $result[] = $item;
                }

                continue;
            }

            $run = false;

            for ($next = $position + 1; isset($items[$next]) && $items[$next][0] === 'k'; $next++) {
                $run = $run || isset($present[(string) $items[$next][1]]);
            }

            if ($isDefault || $run) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * Pads the lines with blank ones until it ends with that many (nothing before the first line).
     *
     * @param  list<string>  $out
     */
    private function blank(array &$out, string $ending, int $count): void
    {
        if ($out === []) {
            return;
        }

        $have = 0;

        for ($i = count($out) - 1; $i >= 0 && trim($out[$i]) === ''; $i--) {
            $have++;
        }

        for (; $have < $count; $have++) {
            $out[] = $ending;
        }
    }

    /**
     * The description to write above a key and its (possibly rewritten) entry line.
     *
     * @param  ?array<string, string>  $current
     * @return array{0: ?string, 1: string}
     */
    private function resolve(LayerDocument $layer, LayerBlock $block, ?string $target, ?array $current): array
    {
        if ($block->placeholder) { // a placeholder has no layer note, the description is the shared one
            return [$target, $layer->lines()[$block->line]->text];
        }

        $own = CommentText::normalise($layer->description($block));
        $inline = $layer->inlineNote($block);
        $before = $current === null ? $target : CommentText::normalise($current[$block->key] ?? null);
        $note = $inline;

        if ($own !== null && $own !== $target && $own !== $before) { // this layer drifted from the others
            $single = ! str_contains($own, "\n");

            try {
                $valid = $single && CommentText::prepare($own) === $own;
            } catch (VaultException) {
                $valid = false;
            }

            if (! $valid || $inline !== null) {
                throw new StructureConflict($block->key, $layer->file());
            }
            $note = $own;
        }

        if ($note !== null && $note === $target) { // the note repeats the description: nothing is lost by dropping it
            $note = null;
        }

        $line = $layer->lines()[$block->line]->text;

        if ($note !== $inline) {
            $ending = preg_match('/(\r\n|\n|\r)\z/', $line, $m) === 1 ? $m[1] : '';
            $body = substr($line, 0, strlen($line) - strlen($ending));
            $prefix = $block->active ? '' : LayerDocument::DISABLED_PREFIX;
            [$head] = InlineComment::split(substr($body, strlen($prefix)));
            $line = $prefix.($note === null ? $head : rtrim($head).' # '.$note).$ending;
        }

        return [$target, $line];
    }

    /**
     * @param  list<array{0: ?string, 1: ?string, 2: ?string, 3: list<array<int, ?string>>}>  $expected
     * @param  Plan  $plan
     */
    private function verify(LayerDocument $layer, string $output, array $expected, array $plan): void
    {
        $file = $layer->file();
        $fail = static fn (string $what): never => throw VaultException::invalidFile($file, 'the rewritten structure is not safe to write ('.$what.')');
        $parsed = LayerDocument::parse($file, $output);

        if ($parsed->structureReason() !== null) {
            $fail('it does not parse as a structure');
        }

        if ($this->signatures($layer->content()) !== $this->signatures($output)) {
            $fail('the values would change');
        }

        if ($this->kept($layer) !== $this->kept($parsed)) {
            $fail('a line would be lost or changed');
        }

        if ($this->shape($parsed) !== $expected) {
            $fail('it does not read back as the requested structure');
        }

        if ($this->emitAgain($parsed, $plan) !== $output) {
            $fail('it is not stable');
        }
    }

    /** @param  Plan  $plan */
    private function emitAgain(LayerDocument $parsed, array $plan): string
    {
        return $this->emit($parsed, $plan, null, $unused);
    }

    /** @return array<string, array{0: string, 1: list<int>}> */
    private function signatures(#[\SensitiveParameter] string $content): array
    {
        $map = [];

        foreach (InlineComment::signatures($content) ?? [] as [$name, $chars, $vars]) {
            $map[$name] = [$chars, $vars];
        }
        ksort($map);

        return $map;
    }

    /**
     * What a rewrite must keep: the entry lines (without a layer note) and the free comment lines, as a sorted list.
     *
     * @return list<string>
     */
    private function kept(LayerDocument $document): array
    {
        $kept = [];

        foreach ($document->lines() as $index => $line) {
            $body = $document->lineBody($index);

            if ($line->kind === LineKind::Entry) {
                $kept[] = 'E:'.InlineComment::split($body)[0];
            } elseif ($line->kind === LineKind::Disabled && $line->name !== null && $line->role !== LayerLine::ROLE_FREE) {
                $kept[] = 'D:'.InlineComment::split(substr($body, strlen(LayerDocument::DISABLED_PREFIX)))[0];
            } elseif ($line->role === LayerLine::ROLE_FREE || $line->role === LayerLine::ROLE_PREAMBLE) {
                $kept[] = 'F:'.$body;
            }
        }
        sort($kept);

        return $kept;
    }

    /** @return list<array{0: ?string, 1: ?string, 2: ?string, 3: list<array<int, ?string>>}> */
    private function shape(LayerDocument $document): array
    {
        $shape = [];

        foreach ($document->groups() as $group) {
            $items = [];

            foreach ([...$group->blocks, null] as $at => $block) {
                foreach ($group->marks as $mark) {
                    if ($mark->before === $at) {
                        $items[] = $mark->isHeading() ? ['#h', $mark->name, $document->headingNote($mark)] : ['#s'];
                    }
                }

                if ($block !== null) {
                    $items[] = [$block->key, $document->description($block)];
                }
            }

            if (! $group->isUnassigned() || $items !== []) {
                $shape[] = [$group->section, $group->subsection, $group->isUnassigned() ? null : $document->note($group), $items];
            }
        }

        return $shape;
    }

    /** The line of a heading: the title centred between "#" (60 wide, at least 3 on each side), like the title line of a banner. */
    public function heading(string $title): string
    {
        return $this->banner($title, false)[1];
    }

    /** The line of a separator: a full line of "#". */
    public function separator(): string
    {
        return str_repeat('#', self::WIDTH);
    }

    private function identity(?string $section, ?string $subsection): string
    {
        return $section === null ? '' : $section."\0".($subsection ?? "\1");
    }

    /**
     * The lines of a header banner: 5 lines for a section, 3 for a subsection, each 60 characters wide, the title centred.
     *
     * @return list<string>
     */
    public function banner(string $title, bool $section): array
    {
        $full = str_repeat('#', self::WIDTH);
        $space = max(6, self::WIDTH - mb_strlen($title) - 2);
        $left = intdiv($space, 2);
        $line = str_repeat('#', $left).' '.$title.' '.str_repeat('#', $space - $left);

        return $section ? [$full, $full, $line, $full, $full] : [$full, $line, $full];
    }
}
