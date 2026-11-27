<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

use KDuma\ConfigVault\VaultException;

/**
 * Structural model of one layer file: lines (kept byte for byte), sections, entries with their comments.
 * Sections are comment lines of the form "# == Name ==".
 */
final readonly class LayerDocument
{
    private const string SECTION = '/^#\s*==\s*(.+?)\s*==\s*$/';

    private const string ENTRY = '/^\s*(export\s+)?([A-Za-z0-9_.]+)\s*=/';

    /**
     * @param  list<LayerLine>  $lines
     * @param  list<LayerEntry>  $entries
     * @param  list<string>  $sections
     */
    private function __construct(
        private string $file,
        #[\SensitiveParameter] private string $content,
        private array $lines,
        private array $entries,
        private array $sections,
        private ?string $reason,
    ) {}

    /** @param  string  $file  base name of the file, used in messages */
    public static function parse(string $file, #[\SensitiveParameter] string $content): self
    {
        $lines = [];
        $sections = [];
        $section = null;
        $otherReason = null;
        $sectionReason = null;
        $entryLines = [];

        foreach (preg_split('/(?<=\n)/', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $index => $text) {
            $trimmed = trim($text);
            $name = null;

            if ($trimmed === '') {
                $kind = LineKind::Blank;
            } elseif (self::isSectionHeader($trimmed, $m)) {
                $kind = LineKind::Section;
                $name = $m[1];
                $section = $name;

                if (in_array($name, $sections, true)) {
                    $sectionReason ??= sprintf('section "%s" appears more than once', $name);
                }
                $sections[] = $name;
            } elseif (str_starts_with(ltrim($text), '#')) {
                $kind = LineKind::Comment;
            } elseif (preg_match(self::ENTRY, $text, $m) === 1) {
                $kind = LineKind::Entry;
                $name = $m[2];
                $entryLines[] = $index;
            } else {
                $kind = LineKind::Other;
                $otherReason ??= sprintf('line %d is not a comment, a section header or a KEY=value entry', $index + 1);
            }

            $lines[] = new LayerLine($text, $kind, $name, $section);
        }

        $parsed = InlineComment::signatures($content);
        $entries = [];

        if ($parsed !== null && count($parsed) === count($entryLines)) {
            foreach ($entryLines as $i => $index) {
                [$key, $chars, $vars] = $parsed[$i];
                $comments = [];

                for ($c = $index - 1; $c >= 0 && $lines[$c]->kind === LineKind::Comment; $c--) {
                    array_unshift($comments, rtrim($lines[$c]->text, "\r\n"));
                }

                [, $suffix] = InlineComment::split(rtrim($lines[$index]->text, "\r\n"));
                $inline = $suffix === null ? null : InlineComment::text($suffix);

                $entries[] = new LayerEntry($key, $chars, $vars !== [], $lines[$index]->section, $comments, $index, $inline === '' ? null : $inline);
            }
        }

        $reason = match (true) {
            $parsed === null => $otherReason ?? 'the content is not valid dotenv syntax',
            $otherReason !== null && self::entryLinesParseAlone($lines) => $otherReason, // a stray line, not the rest of a multi-line value
            ! self::linesParseAlone($lines, $parsed) => 'a value spans several lines',
            default => $sectionReason,
        };

        return new self($file, $content, $lines, $entries, $sections, $reason);
    }

    /**
     * Whether a line (without its ending) is a section header "# == Name ==".
     *
     * @param  array<int, string>  $matches
     */
    public static function isSectionHeader(string $line, ?array &$matches = null): bool
    {
        return preg_match(self::SECTION, trim($line), $matches) === 1;
    }

    /** A missing file is an empty document. */
    public static function read(string $path): self
    {
        if (! is_file($path)) {
            return self::parse(basename($path), '');
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        return self::parse(basename($path), $content);
    }

    public function file(): string
    {
        return $this->file;
    }

    public function content(): string
    {
        return $this->content;
    }

    /** @return list<LayerLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** @return list<LayerEntry> in file order (empty when the entries cannot be told apart from the lines, see editable()) */
    public function entries(): array
    {
        return $this->entries;
    }

    /** The entry of a name as dotenv sees it: the last one when it is repeated (null: not defined or the entries are not known, see editable()). */
    public function entry(string $name): ?LayerEntry
    {
        return array_find(array_reverse($this->entries), static fn (LayerEntry $entry): bool => $entry->name === $name);
    }

    /** @return list<string> in order of appearance */
    public function sections(): array
    {
        return $this->sections;
    }

    public function editable(): bool
    {
        return $this->reason === null;
    }

    /** Why the document cannot be edited (never contains values), null when it can. */
    public function reason(): ?string
    {
        return $this->reason;
    }

    public function etag(): string
    {
        return hash('sha256', $this->content);
    }

    /** The ending of the first line that has one, "\n" by default; used for inserted lines. */
    public function lineEnding(): string
    {
        foreach ($this->lines as $line) {
            if (preg_match('/(\r\n|\n|\r)\z/', $line->text, $m) === 1) {
                return $m[1];
            }
        }

        return "\n";
    }

    /** @param  list<LayerLine>  $lines */
    private static function entryLinesParseAlone(array $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->kind === LineKind::Entry && count(InlineComment::signatures($line->text) ?? []) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every entry line must parse to exactly one entry on its own, and together they must be what the whole file parses to.
     *
     * @param  list<LayerLine>  $lines
     * @param  list<array{0: string, 1: string, 2: list<int>}>  $whole
     */
    private static function linesParseAlone(array $lines, array $whole): bool
    {
        $alone = [];

        foreach ($lines as $line) {
            if ($line->kind !== LineKind::Entry) {
                continue;
            }

            $parsed = InlineComment::signatures($line->text);

            if ($parsed === null || count($parsed) !== 1) {
                return false;
            }
            $alone[] = $parsed[0];
        }

        return $alone === $whole;
    }
}
