<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

use Dotenv\Parser\Lines;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * Structural model of one layer file: lines (kept byte for byte), headers (sections and subsections), entries with their
 * descriptions and notes.
 *
 * Inside a group a heading ("######### Title #########", a title line with no banner line next to it) and a separator (a lone line
 * of "#") are items between the entries; a heading may have a note like a header. The entries after one up to the next
 * heading, separator or the end of the group are its run.
 *
 * Headers: a banner (a run of "#####..." lines of 10 or more with one "### Title ###" line; two or more full lines on
 * both sides of the title make a section, one makes a subsection) or a compact marker ("# == Name ==" section,
 * "# -- Name --" subsection). A comment run directly under a header that ends in a blank line is the note of the header.
 * The comment run directly above an entry (after its last commented-out "KEY=value" line) is its description.
 */
final readonly class LayerDocument
{
    public const string DISABLED_PREFIX = '#~ ';

    /** The name of the part of a file before its first header (reserved: no header may use it). */
    public const string UNASSIGNED = 'Unassigned';

    private const string SECTION = '/^#\s*==\s*([^\s=\-].*?)\s*==\s*$/';

    private const string SUBSECTION = '/^#\s*--\s*([^\s=\-].*?)\s*--\s*$/';

    private const string BANNER_FULL = '/^#{10,}$/';

    private const string BANNER_TITLE = '/^#{3,}\s+(.+?)\s+#{3,}$/';

    private const string ENTRY = '/^\s*(export\s+)?([A-Za-z0-9_.]+)\s*=/';

    private const string PLACEHOLDER = '/^#\s*([A-Za-z0-9_.]+)=[ \t]*\z/';

    /** The only file where "# KEY=" is a placeholder (the key exists, it has no value here). */
    public const string DEFAULT_FILE = 'default.env';

    /**
     * @param  list<LayerLine>  $lines
     * @param  list<LayerEntry>  $entries
     * @param  list<string>  $sections
     * @param  list<LayerGroup>  $groups  the part before the first header first, then one group per header
     * @param  list<int>  $preamble  line indexes of the free comment block at the top of the file
     */
    private function __construct(
        private string $file,
        #[\SensitiveParameter] private string $content,
        private array $lines,
        private array $entries,
        private array $sections,
        private ?string $reason,
        private array $groups = [],
        private array $preamble = [],
        private ?string $structureReason = null,
    ) {}

    /** @param  string  $file  base name of the file, used in messages */
    public static function parse(string $file, #[\SensitiveParameter] string $content): self
    {
        $physicalLines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($physicalLines);
        $continuations = str_contains($content, '#') ? self::continuations($physicalLines) : [];
        $kinds = [];
        $names = [];
        $otherReason = null;
        $entryLines = [];

        foreach ($physicalLines as $index => $text) {
            $names[$index] = null;

            if (isset($continuations[$index])) {
                $kinds[$index] = LineKind::Other;
            } elseif (trim($text) === '') {
                $kinds[$index] = LineKind::Blank;
            } elseif (str_starts_with($text, self::DISABLED_PREFIX)) {
                $kinds[$index] = LineKind::Disabled;
                $names[$index] = self::commentedSignature(substr($text, strlen(self::DISABLED_PREFIX)))[0] ?? null;
            } elseif (str_starts_with(ltrim($text), '#')) {
                $kinds[$index] = LineKind::Comment;
            } elseif (preg_match(self::ENTRY, $text, $m) === 1) {
                $kinds[$index] = LineKind::Entry;
                $names[$index] = $m[2];
                $entryLines[] = $index;
            } else {
                $kinds[$index] = LineKind::Other;
                $otherReason ??= sprintf('line %d is not a comment, a section header or a KEY=value entry', $index + 1);
            }
        }

        if ($file === self::DEFAULT_FILE) {
            self::findPlaceholders($physicalLines, $kinds, $names);
        }

        [$headers, $marks] = self::headers($physicalLines, $kinds);

        foreach ($marks as $index => $mark) {
            $kinds[$index] = $mark['kind'];
            $names[$index] = $mark['name'];
        }

        [$groups, $preamble, $roles, $scopes] = self::cut($physicalLines, $kinds, $names, $continuations, $headers);

        $lines = [];

        foreach ($physicalLines as $index => $text) {
            [$section, $subsection, $start] = $scopes[$index];
            $header = $start === null ? null : $headers[$start];
            $lines[] = new LayerLine(
                $text,
                $header === null ? $kinds[$index] : $header['kind'],
                $header === null ? $names[$index] : $header['name'],
                $section,
                $subsection,
                $start,
                $roles[$index] ?? null,
            );
        }

        $sections = [];
        $sectionReason = null;

        foreach ($headers as $header) {
            if ($header['kind'] === LineKind::Section) {
                if (in_array($header['name'], $sections, true)) {
                    $sectionReason ??= sprintf('section "%s" appears more than once', $header['name']);
                }
                $sections[] = $header['name'];
            }
        }

        $parsed = InlineComment::signatures($content);
        $entries = [];
        $blocks = [];

        foreach ($groups as $group) {
            foreach ($group->blocks as $block) {
                $blocks[$block->line] = $block;
            }
        }

        if ($parsed !== null && count($parsed) === count($entryLines)) {
            foreach ($entryLines as $i => $index) {
                [$key, $chars, $vars] = $parsed[$i];
                $comments = [];

                for ($c = $index - 1; $c >= 0 && $lines[$c]->kind === LineKind::Comment; $c--) {
                    array_unshift($comments, rtrim($lines[$c]->text, "\r\n"));
                }

                [, $suffix] = InlineComment::split(rtrim($lines[$index]->text, "\r\n"));
                $inline = $suffix === null ? null : InlineComment::text($suffix);
                $description = array_map(static fn (int $l): string => rtrim($lines[$l]->text, "\r\n"), isset($blocks[$index]) ? $blocks[$index]->descriptionLines : []);

                $entries[] = new LayerEntry($key, $chars, $vars !== [], $lines[$index]->section, $comments, $index, $inline === '' ? null : $inline, $lines[$index]->subsection, $description);
            }
        }

        $reason = match (true) {
            $parsed === null => $otherReason ?? 'the content is not valid dotenv syntax',
            $otherReason !== null && self::entryLinesParseAlone($lines) => $otherReason, // a stray line, not the rest of a multi-line value
            ! self::linesParseAlone($lines, $parsed) => 'a value spans several lines',
            default => $sectionReason,
        };

        return new self($file, $content, $lines, $entries, $sections, $reason, $groups, $preamble, $reason ?? self::structureProblem($groups, $headers));
    }

    /**
     * In default.env a comment line "# KEY=" (empty value) of a key that the file does not define (active or "#~") is a placeholder:
     * only the first one of a key counts, the others and the ones of a defined key stay ordinary comments.
     *
     * @param  list<string>  $lines
     * @param  array<int, LineKind>  $kinds
     * @param  array<int, ?string>  $names
     *
     * @param-out array<int, LineKind>  $kinds
     * @param-out array<int, ?string>  $names
     */
    private static function findPlaceholders(array $lines, array &$kinds, array &$names): void
    {
        $defined = [];

        foreach ($kinds as $index => $kind) {
            if (($kind === LineKind::Entry || $kind === LineKind::Disabled) && $names[$index] !== null) {
                $defined[$names[$index]] = true;
            }
        }

        foreach ($kinds as $index => $kind) {
            if ($kind === LineKind::Comment && preg_match(self::PLACEHOLDER, rtrim($lines[$index], "\r\n"), $m) === 1 && ! isset($defined[$m[1]])) {
                $kinds[$index] = LineKind::Placeholder;
                $names[$index] = $m[1];
                $defined[$m[1]] = true;
            }
        }
    }

    /**
     * Header blocks by the index of their first line, and the headings and separators (a title line or a full line that is
     * not next to another banner line) by their line index; only after the first header, before it they stay ordinary comments.
     *
     * @param  list<string>  $lines
     * @param  array<int, LineKind>  $kinds
     * @return array{0: array<int, array{kind: LineKind, name: string, start: int, end: int}>, 1: array<int, array{kind: LineKind, name: ?string}>}
     */
    private static function headers(array $lines, array $kinds): array
    {
        $headers = [];
        $marks = [];
        $count = count($lines);
        $index = 0;

        while ($index < $count) {
            if ($kinds[$index] !== LineKind::Comment) {
                $index++;

                continue;
            }

            $trimmed = trim($lines[$index]);

            if (preg_match(self::BANNER_FULL, $trimmed) === 1 || preg_match(self::BANNER_TITLE, $trimmed) === 1) {
                $start = $index;
                $titles = [];
                $shape = [];
                $covered = [];

                while ($index < $count && $kinds[$index] === LineKind::Comment) {
                    $line = trim($lines[$index]);

                    if (preg_match(self::BANNER_TITLE, $line, $m) === 1) {
                        $titles[] = [$index, $m[1]];
                        $shape[$index] = $m[1];
                    } elseif (preg_match(self::BANNER_FULL, $line) !== 1) {
                        break;
                    } else {
                        $shape[$index] = true;
                    }
                    $index++;
                }

                // several titles in one run are consecutive banners: the full lines between two titles are shared so
                // that the upper banner is symmetric where possible, the rest belongs above the next title
                $above = $titles === [] ? 0 : $titles[0][0] - $start;

                foreach ($titles as $number => [$at, $name]) {
                    $available = ($titles[$number + 1][0] ?? $index) - $at - 1;
                    $below = isset($titles[$number + 1]) ? min($above, $available) : $available;
                    $beside = min($above, $below);

                    if ($beside >= 1) {
                        $headers[$at - $above] = ['kind' => $beside >= 2 ? LineKind::Section : LineKind::Subsection, 'name' => $name, 'start' => $at - $above, 'end' => $at + $below];
                        array_push($covered, ...range($at - $above, $at + $below));
                    }
                    $above = $available - $below;
                }

                // a title or a full line that no banner claims and that has no banner line next to it stands alone
                foreach ($shape as $at => $what) {
                    if (in_array($at, $covered, true) || $headers === [] || $at < min(array_keys($headers))) { // before the first header: an ordinary comment
                        continue;
                    }

                    $beside = [$shape[$at - 1] ?? null, $shape[$at + 1] ?? null];

                    if ($what === true && $beside === [null, null]) {
                        $marks[$at] = ['kind' => LineKind::Separator, 'name' => null];
                    } elseif (is_string($what) && ! in_array(true, $beside, true)) {
                        $marks[$at] = ['kind' => LineKind::Heading, 'name' => $what];
                    }
                }

                continue;
            }

            if (preg_match(self::SECTION, $trimmed, $m) === 1) {
                $headers[$index] = ['kind' => LineKind::Section, 'name' => $m[1], 'start' => $index, 'end' => $index];
            } elseif (preg_match(self::SUBSECTION, $trimmed, $m) === 1) {
                $headers[$index] = ['kind' => LineKind::Subsection, 'name' => $m[1], 'start' => $index, 'end' => $index];
            }
            $index++;
        }

        return [$headers, $marks];
    }

    /**
     * Cuts the file into groups (the part before the first header, then one per header) and finds notes, descriptions,
     * free comments and the preamble.
     *
     * @param  list<string>  $lines
     * @param  array<int, LineKind>  $kinds
     * @param  array<int, ?string>  $names
     * @param  array<int, true>  $continuations
     * @param  array<int, array{kind: LineKind, name: string, start: int, end: int}>  $headers
     * @return array{0: list<LayerGroup>, 1: list<int>, 2: array<int, string>, 3: array<int, array{0: ?string, 1: ?string, 2: ?int}>}
     */
    private static function cut(array $lines, array $kinds, array $names, array $continuations, array $headers): array
    {
        $count = count($lines);
        $roles = [];
        $scopes = [];
        $groups = [];
        $preamble = [];
        $section = null;
        $subsection = null;
        $index = 0;
        $header = null;

        $commentLike = static fn (int $i): bool => $kinds[$i] === LineKind::Comment || ($kinds[$i] === LineKind::Disabled && $names[$i] === null);
        $blockLine = static fn (int $i): bool => $kinds[$i] === LineKind::Entry || $kinds[$i] === LineKind::Placeholder || ($kinds[$i] === LineKind::Disabled && $names[$i] !== null);
        $candidates = [];
        $isCandidate = static function (int $i) use (&$candidates, $kinds, $lines): bool {
            return $candidates[$i] ??= $kinds[$i] === LineKind::Comment && self::isCommentedVariable($lines[$i]);
        };

        while (true) {
            $headerStart = null;
            $headerEnd = null;

            if ($header !== null) {
                $headerStart = $header['start'];
                $headerEnd = $header['end'];

                if ($header['kind'] === LineKind::Section) {
                    $section = $header['name'];
                    $subsection = null;
                } else {
                    $subsection = $header['name'];
                }

                for ($k = $headerStart; $k <= $headerEnd; $k++) {
                    $scopes[$k] = [$section, $subsection, $headerStart];
                }
                $index = $headerEnd + 1;
            }

            $end = $index;

            while ($end < $count && ! isset($headers[$end])) {
                $scopes[$end] = [$section, $subsection, null];
                $end++;
            }

            $note = [];
            $blocks = [];
            $pending = [];
            $marks = [];
            $at = $index;

            if ($at < $end && $kinds[$at] === LineKind::Comment) {
                $run = $at;

                while ($run < $end && $kinds[$run] === LineKind::Comment) {
                    $run++;
                }

                if ($run < $end && $kinds[$run] === LineKind::Blank && ! array_any(range($at, $run - 1), static fn (int $k): bool => self::isBannerLike($lines[$k]))) {
                    $lead = range($at, $run - 1);

                    if ($header !== null) {
                        $note = $lead;
                    } else {
                        $preamble = $lead;
                    }
                    array_walk($lead, static function (int $k) use (&$roles, $header): void {
                        $roles[$k] = $header !== null ? LayerLine::ROLE_NOTE : LayerLine::ROLE_PREAMBLE;
                    });
                    $at = $run;
                }
            }

            while ($at < $end) {
                if ($kinds[$at] === LineKind::Heading || $kinds[$at] === LineKind::Separator) {
                    $noteLines = [];
                    $next = $at + 1;

                    if ($kinds[$at] === LineKind::Heading) { // like the note of a header: comments directly under it, ended by a blank line
                        $run = $next;

                        while ($run < $end && $kinds[$run] === LineKind::Comment) {
                            $run++;
                        }

                        if ($run > $next && $run < $end && $kinds[$run] === LineKind::Blank && ! array_any(range($next, $run - 1), static fn (int $k): bool => self::isBannerLike($lines[$k]))) {
                            $noteLines = range($next, $run - 1);
                            self::mark($roles, $noteLines, LayerLine::ROLE_NOTE);
                            $next = $run;
                        }
                    }
                    $marks[] = new LayerMark($kinds[$at], $at, $names[$at], $noteLines, count($blocks));
                    $at = $next;

                    continue;
                }

                if ($commentLike($at)) {
                    $run = $at;

                    while ($run < $end && $commentLike($run)) {
                        $run++;
                    }

                    if ($run < $end && $blockLine($run)) {
                        $split = $at;

                        for ($k = $run - 1; $k >= $at; $k--) {
                            if ($isCandidate($k)) {
                                $split = $k + 1;
                                break;
                            }
                        }

                        for ($k = $run - 1; $k >= $split; $k--) { // banner-like lines are never a description
                            if (self::isBannerLike($lines[$k])) {
                                $split = $k + 1;
                                break;
                            }
                        }

                        if ($split > $at) {
                            $pending[] = range($at, $split - 1);
                            self::mark($roles, range($at, $split - 1), LayerLine::ROLE_FREE);
                        }
                        $description = $split < $run ? range($split, $run - 1) : [];
                        $blocks[] = new LayerBlock((string) $names[$run], $kinds[$run] === LineKind::Entry, $run, $description, $pending, $kinds[$run] === LineKind::Placeholder);
                        $pending = [];
                        self::mark($roles, $description, LayerLine::ROLE_DESCRIPTION);
                        $at = $run + 1;

                        while ($at < $end && isset($continuations[$at])) {
                            $at++;
                        }

                        continue;
                    }

                    $pending[] = range($at, $run - 1);
                    self::mark($roles, range($at, $run - 1), LayerLine::ROLE_FREE);
                    $at = $run;

                    continue;
                }

                if ($blockLine($at)) {
                    $blocks[] = new LayerBlock((string) $names[$at], $kinds[$at] === LineKind::Entry, $at, [], $pending, $kinds[$at] === LineKind::Placeholder);
                    $pending = [];
                    $at++;

                    while ($at < $end && isset($continuations[$at])) {
                        $at++;
                    }

                    continue;
                }

                $at++;
            }

            $groups[] = new LayerGroup($header === null ? null : $section, $header === null ? null : ($header['kind'] === LineKind::Subsection ? $subsection : null), $headerStart, $headerEnd, $note, $blocks, $pending, $marks);

            if ($end >= $count) {
                break;
            }
            $header = $headers[$end];
        }

        return [$groups, $preamble, $roles, $scopes + array_fill(0, $count, [null, null, null])];
    }

    /**
     * @param  array<int, string>  $roles
     * @param  list<int>  $indexes
     */
    private static function mark(array &$roles, array $indexes, string $role): void
    {
        foreach ($indexes as $index) {
            $roles[$index] = $role;
        }
    }

    /**
     * Why the structure (headers, notes, descriptions, order) cannot be rewritten although values can be edited.
     *
     * @param  list<LayerGroup>  $groups
     * @param  array<int, array{kind: LineKind, name: string, start: int, end: int}>  $headers
     */
    private static function structureProblem(array $groups, array $headers): ?string
    {
        $seen = [];
        $defined = ['active' => [], 'disabled' => []];

        foreach ($groups as $group) {
            if ($group->headerStart !== null) {
                $name = (string) $group->name();

                if ($name === self::UNASSIGNED && $group->subsection === null) { // only a top-level section, as in Layout::parse()
                    return sprintf('"%s" is a reserved section name', self::UNASSIGNED);
                }

                if ($group->section === null) {
                    return sprintf('subsection "%s" comes before the first section', $name);
                }

                if ($group->subsection !== null) {
                    if (isset($seen[$group->section."\0".$group->subsection])) {
                        return sprintf('subsection "%s" appears more than once in section "%s"', $group->subsection, $group->section);
                    }
                    $seen[$group->section."\0".$group->subsection] = true;
                }
            }

            $headings = [];

            foreach ($group->marks as $mark) {
                if ($mark->name === null) {
                    continue;
                }

                if (! self::isValidTitle($mark->name)) {
                    return sprintf('the heading "%s" has an invalid name', $mark->name);
                }

                if (isset($headings[$mark->name])) {
                    return sprintf('heading "%s" appears more than once in "%s"', $mark->name, (string) $group->name());
                }
                $headings[$mark->name] = true;
            }

            foreach ($group->blocks as $block) {
                $list = $block->active ? 'active' : 'disabled';

                if (isset($defined[$list][$block->key])) {
                    return sprintf('%s is defined%s more than once', $block->key, $block->active ? '' : ' (disabled)');
                }
                $defined[$list][$block->key] = true;
            }
        }

        foreach (array_keys($defined['active']) as $key) {
            if (isset($defined['disabled'][$key])) {
                return sprintf('%s is both defined and disabled in the same file', $key);
            }
        }

        return null;
    }

    /** Whether a name of a group or a heading can be written: not empty, at most 200 bytes, UTF-8, no control characters, no "==". */
    public static function isValidTitle(string $name): bool
    {
        return trim($name) !== '' && strlen($name) <= 200 && mb_check_encoding($name, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1 && ! str_contains($name, '==');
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

    /** Whether a line (without its ending) is a compact subsection marker "# -- Name --". */
    public static function isSubsectionMarker(string $line): bool
    {
        return preg_match(self::SUBSECTION, trim($line)) === 1;
    }

    /** Whether a line looks like a part of a banner: only "###" (3 or more) or "### Title ###", also after a "# " (such text is never a note or description). */
    public static function isBannerLike(string $line): bool
    {
        foreach ([trim($line), InlineComment::text(trim($line))] as $text) {
            if (preg_match('/^#{3,}$/', $text) === 1 || preg_match(self::BANNER_TITLE, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether a comment line is a commented-out variable "# KEY=value". */
    public static function isCommentedVariable(#[\SensitiveParameter] string $line): bool
    {
        $assignment = self::candidateAssignment($line);
        $signature = $assignment === null ? null : self::commentedSignature($assignment);

        return $signature !== null && Vault::isValidVariableName($signature[0]);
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

    /** @return list<LayerEntry> */
    public function disabledEntries(): array
    {
        return $this->commentedEntries(LineKind::Disabled);
    }

    /** @return list<LayerEntry> */
    public function commentedCandidates(): array
    {
        return $this->commentedEntries(LineKind::Comment);
    }

    /**
     * The placeholders "# KEY=" of default.env: keys that exist without a value in this file (always empty in other layers).
     *
     * @return list<LayerEntry>
     */
    public function placeholders(): array
    {
        $entries = [];

        foreach ($this->groups as $group) {
            foreach ($group->blocks as $block) {
                if ($block->placeholder) {
                    $line = $this->lines[$block->line];
                    $description = array_map(fn (int $l): string => rtrim($this->lines[$l]->text, "\r\n"), $block->descriptionLines);
                    $entries[] = new LayerEntry($block->key, '', false, $line->section, [], $block->line, null, $line->subsection, $description);
                }
            }
        }

        return $entries;
    }

    /** The raw assignment inside a comment, including its original line ending. */
    public static function candidateAssignment(string $line): ?string
    {
        return preg_match('/^\s*# ?(.*)\z/s', $line, $matches) === 1 ? $matches[1] : null;
    }

    /** @return list<LayerEntry> */
    private function commentedEntries(LineKind $kind): array
    {
        $entries = [];

        foreach ($this->lines as $index => $line) {
            if ($line->kind !== $kind || $line->role === LayerLine::ROLE_NOTE || $line->role === LayerLine::ROLE_DESCRIPTION) {
                continue;
            }

            $assignment = $kind === LineKind::Disabled
                ? substr($line->text, strlen(self::DISABLED_PREFIX))
                : self::candidateAssignment($line->text);
            $signature = $assignment === null ? null : self::commentedSignature($assignment);

            if ($assignment === null || $signature === null || ($kind === LineKind::Comment && ! Vault::isValidVariableName($signature[0]))) {
                continue;
            }

            [$name, $value, $vars] = $signature;
            $comments = [];

            for ($above = $index - 1; $above >= 0 && $this->lines[$above]->kind === LineKind::Comment; $above--) {
                array_unshift($comments, rtrim($this->lines[$above]->text, "\r\n"));
            }

            [, $suffix] = InlineComment::split(rtrim($assignment, "\r\n"));
            $inline = $suffix === null ? null : InlineComment::text($suffix);
            $description = [];

            if ($kind === LineKind::Disabled) {
                $block = array_find($this->allBlocks(), static fn (LayerBlock $block): bool => $block->line === $index);
                $description = array_map(fn (int $l): string => rtrim($this->lines[$l]->text, "\r\n"), $block->descriptionLines ?? []);
            }

            $entries[] = new LayerEntry($name, $value, $vars !== [], $line->section, $comments, $index, $inline === '' ? null : $inline, $line->subsection, $description);
        }

        return $entries;
    }

    /** @return ?array{0: string, 1: string, 2: list<int>} */
    private static function commentedSignature(#[\SensitiveParameter] string $assignment): ?array
    {
        if (preg_match(self::ENTRY, $assignment, $matches) !== 1) {
            return null;
        }

        $signatures = InlineComment::signatures($assignment);

        return $signatures !== null && count($signatures) === 1 && $signatures[0][0] === $matches[2] ? $signatures[0] : null;
    }

    /** @return list<LayerBlock> */
    private function allBlocks(): array
    {
        return array_merge(...array_map(static fn (LayerGroup $group): array => $group->blocks, $this->groups));
    }

    /** @return list<LayerGroup> the part before the first header (Unassigned) first, then one group per header in file order */
    public function groups(): array
    {
        return $this->groups;
    }

    /** @return list<int> indexes of the free comment block at the top of the file (ended by a blank line) */
    public function preamble(): array
    {
        return $this->preamble;
    }

    /** The text of a line without its ending. */
    public function lineBody(int $index): string
    {
        return rtrim($this->lines[$index]->text, "\r\n");
    }

    /** The note of a header (text of its note lines, joined by "\n"), null when it has none. */
    public function note(LayerGroup $group): ?string
    {
        return $this->commentText($group->noteLines);
    }

    /** The note of a heading (the comment lines under it, joined by "\n"), null when it has none. */
    public function headingNote(LayerMark $mark): ?string
    {
        return $this->commentText($mark->noteLines);
    }

    /** The shared description above an entry line, null when it has none. */
    public function description(LayerBlock $block): ?string
    {
        return $this->commentText($block->descriptionLines);
    }

    /** The layer note (trailing comment) of an entry line, null when it has none. */
    public function inlineNote(LayerBlock $block): ?string
    {
        if ($block->placeholder) {
            return null;
        }

        $body = $this->lineBody($block->line);
        [, $suffix] = InlineComment::split($block->active ? $body : substr($body, strlen(self::DISABLED_PREFIX)));
        $text = $suffix === null ? '' : InlineComment::text($suffix);

        return $text === '' ? null : $text;
    }

    /** @param  list<int>  $indexes */
    private function commentText(array $indexes): ?string
    {
        $text = implode("\n", array_map(fn (int $index): string => InlineComment::text($this->lineBody($index)), $indexes));

        return trim($text) === '' ? null : $text;
    }

    /** @return list<string> in order of appearance (sections only, no subsections) */
    public function sections(): array
    {
        return $this->sections;
    }

    public function editable(): bool
    {
        return $this->reason === null;
    }

    /**
     * Why the structure (headers, notes, descriptions and the order of entries) cannot be rewritten, null when it can: any
     * reason() plus a subsection before the first section, the reserved name "Unassigned", repeated subsections and
     * repeated keys. Values stay readable and, apart from reason(), editable. Never contains values.
     */
    public function structureReason(): ?string
    {
        return $this->structureReason;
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

    /**
     * Locate physical lines dotenv has already consumed as part of a multiline value.
     *
     * @param  list<string>  $lines
     * @return array<int, true>
     */
    private static function continuations(array $lines): array
    {
        $bodies = array_map(static fn (string $line): string => rtrim($line, "\r\n"), $lines);
        $continuations = [];
        $offset = 0;

        foreach (Lines::process($bodies) as $logical) {
            $parts = explode("\n", $logical);
            while (isset($bodies[$offset]) && $bodies[$offset] !== $parts[0]) {
                $offset++;
            }

            $first = $offset;
            $offset += count($parts);

            for ($i = $first + 1; $i < $offset; $i++) {
                $continuations[$i] = true;
            }
        }

        return $continuations;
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
