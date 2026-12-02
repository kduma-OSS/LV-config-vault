<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use KDuma\ConfigVault\Layer\AddGroup;
use KDuma\ConfigVault\Layer\AddHeading;
use KDuma\ConfigVault\Layer\AddPlaceholder;
use KDuma\ConfigVault\Layer\AddSection;
use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\ConvertCommentedKey;
use KDuma\ConfigVault\Layer\DisableKey;
use KDuma\ConfigVault\Layer\EnableKey;
use KDuma\ConfigVault\Layer\InlineComment;
use KDuma\ConfigVault\Layer\LayerBlock;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerEdit;
use KDuma\ConfigVault\Layer\LayerGroup;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Layer\MakePlaceholder;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\PositionKind;
use KDuma\ConfigVault\Layer\RemoveDisabled;
use KDuma\ConfigVault\Layer\RemoveKey;
use KDuma\ConfigVault\Layer\RemovePlaceholder;
use KDuma\ConfigVault\Layer\RemoveSection;
use KDuma\ConfigVault\Layer\SetComment;
use KDuma\ConfigVault\Layer\SetDescription;
use KDuma\ConfigVault\Layer\SetNote;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layer\ValueMode;
use KDuma\ConfigVault\Structure\StructureWriter;

/**
 * Line-preserving editor of a single dotenv file. Every change is verified with the dotenv parser
 * before it is written: the resulting entries must be exactly the original ones plus the requested change.
 */
final class VaultFileEditor
{
    public function set(string $path, string $key, #[\SensitiveParameter] string $value): void
    {
        AtomicFile::write($path, $this->render($path, [$key => $value]));
    }

    /**
     * The file content with the values set, nothing is written.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $disabledValues
     */
    public function render(string $path, #[\SensitiveParameter] array $values, #[\SensitiveParameter] array $disabledValues = []): string
    {
        $lines = $this->lines($path);
        $expected = $this->signatures($path, implode('', $lines));

        if ($disabledValues !== []) {
            $document = LayerDocument::parse(basename($path), implode('', $lines));
            $prefix = LayerDocument::DISABLED_PREFIX;

            foreach ($disabledValues as $key => $value) {
                $indexes = $this->keyLines($document, $key, LineKind::Disabled);

                if (count($indexes) !== 1) {
                    throw VaultException::invalidFile($document->file(), sprintf('expected exactly one disabled definition of %s', $key));
                }

                $index = $indexes[0];
                $lines[$index] = $prefix.$this->replacedLine(substr($lines[$index], strlen($prefix)), $key, $this->format($value));
            }
        }

        foreach ($values as $key => $value) {
            $lines = $this->withValue($lines, $key, $value);
            $expected[$key] = [$value, []];
        }

        $content = implode('', $lines);
        $this->assertEntries($path, $content, $expected);

        return $content;
    }

    public function remove(string $path, string $key): bool
    {
        $found = false;
        $out = [];

        foreach ($this->lines($path) as $line) {
            if (preg_match($this->pattern($key), $line) === 1) {
                $found = true;

                continue;
            }
            $out[] = $line;
        }

        if (! $found) {
            return false;
        }

        $expected = $this->signatures($path, (string) file_get_contents($path));
        unset($expected[$key]);

        $content = implode('', $out);
        $this->assertEntries($path, $content, $expected);
        AtomicFile::write($path, $content);

        return true;
    }

    /** Encrypted values (base64 with prefix) and simple values stay unquoted; everything else is a literal in double quotes. */
    public function format(#[\SensitiveParameter] string $value): string
    {
        if ($value !== '' && preg_match('/^[A-Za-z0-9_.\/:@,+=-]*\z/', $value) === 1) {
            return $value;
        }

        return '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ]).'"';
    }

    /**
     * Same as format(), but "$" is not escaped: "${VAR}" interpolates when the vault is loaded (an expression).
     * Refused: line breaks, a "vault:" prefix and anything that does not parse back to the same characters.
     */
    public function formatExpression(#[\SensitiveParameter] string $value): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new VaultException('Vault: an expression must not contain line breaks.');
        }

        if (Vault::isEncrypted($value)) {
            throw new VaultException('Vault: an expression must not start with "vault:" (that prefix marks encrypted values).');
        }

        $formatted = '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ]).'"';

        try {
            $entries = (new Parser)->parse('KEY='.$formatted);
        } catch (InvalidFileException) {
            throw new VaultException('Vault: the expression does not survive a dotenv round trip.');
        }

        if (count($entries) !== 1 || $entries[0]->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse('') !== $value) {
            throw new VaultException('Vault: the expression does not survive a dotenv round trip.');
        }

        return $formatted;
    }

    /**
     * The file content after the edits (applied in order), nothing is written. Refused for files that are not editable
     * structurally (see LayerDocument::editable()).
     *
     * @param  list<LayerEdit>  $edits
     */
    public function renderEdits(string $path, #[\SensitiveParameter] array $edits): string
    {
        $document = LayerDocument::read($path);
        $file = basename($path);

        if (! $document->editable()) {
            throw VaultException::invalidFile($file, (string) $document->reason());
        }

        $ending = $document->lineEnding();
        $expected = $this->signatures($path, $document->content());
        $lines = array_map(static fn ($line): string => $line->text, $document->lines());

        foreach ($edits as $edit) {
            $current = LayerDocument::parse($file, implode('', $lines));

            match (true) {
                $edit instanceof DisableKey, $edit instanceof EnableKey, $edit instanceof RemoveDisabled, $edit instanceof ConvertCommentedKey => $this->applyDisabledEdit($current, $lines, $expected, $edit),
                $edit instanceof SetValue => $this->applySet($current, $lines, $expected, $edit, $ending),
                $edit instanceof SetComment => $this->applySetComment($current, $lines, $edit, $ending),
                $edit instanceof SetDescription => $this->applySetDescription($current, $lines, $edit, $ending),
                $edit instanceof SetNote => $this->applySetNote($current, $lines, $edit),
                $edit instanceof RemoveKey => $this->applyRemoveKey($current, $lines, $expected, $edit),
                $edit instanceof AddPlaceholder => $this->applyAddPlaceholder($current, $lines, $edit, $ending),
                $edit instanceof MakePlaceholder => $this->applyMakePlaceholder($current, $lines, $expected, $edit),
                $edit instanceof RemovePlaceholder => $this->applyRemovePlaceholder($current, $lines, $edit),
                $edit instanceof AddSection => $this->applyAddSection($current, $lines, $edit, $ending),
                $edit instanceof AddGroup => $this->applyAddGroup($current, $lines, $edit, $ending),
                $edit instanceof AddHeading => $this->applyAddHeading($current, $lines, $edit, $ending),
                $edit instanceof RemoveSection => $this->applyRemoveSection($current, $lines, $edit),
                default => throw new VaultException(sprintf('Vault: unsupported edit %s.', $edit::class)),
            };
        }

        $content = implode('', $lines);
        $this->assertEntries($path, $content, $expected);

        return $content;
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     */
    private function applyDisabledEdit(LayerDocument $doc, array &$lines, array &$expected, DisableKey|EnableKey|RemoveDisabled|ConvertCommentedKey $edit): void
    {
        $key = $edit->key;
        $this->assertKey($key);
        $active = $this->keyLines($doc, $key);
        $disabled = $this->keyLines($doc, $key, LineKind::Disabled);
        $prefix = LayerDocument::DISABLED_PREFIX;
        $file = $doc->file();

        if ($edit instanceof DisableKey || $edit instanceof ConvertCommentedKey) {
            $source = $edit instanceof DisableKey
                ? $active
                : array_values(array_map(static fn ($entry): int => $entry->line, array_filter($doc->commentedCandidates(), static fn ($entry): bool => $entry->name === $key)));

            if (count($source) !== 1) {
                throw VaultException::invalidFile($file, sprintf('expected exactly one %s definition of %s', $edit instanceof DisableKey ? 'active' : 'commented', $key));
            }

            if ($disabled !== []) {
                throw VaultException::invalidFile($file, sprintf('%s already has a disabled definition', $key));
            }

            $index = $source[0];
            $line = $edit instanceof DisableKey ? $lines[$index] : (string) LayerDocument::candidateAssignment($lines[$index]);
            $lines[$index] = $prefix.$line;

            if (isset($lines[$index + 1])) {
                array_splice($lines, $index + 1, 0, [$this->ending($line)]);
            }

            if ($edit instanceof DisableKey) {
                unset($expected[$key]);
            }

            return;
        }

        if (count($disabled) !== 1) {
            throw VaultException::invalidFile($file, sprintf('expected exactly one disabled definition of %s', $key));
        }

        $index = $disabled[0];
        $line = substr($lines[$index], strlen($prefix));
        $separator = ($lines[$index + 1] ?? null) === $this->ending($line) ? 1 : 0;

        if ($edit instanceof RemoveDisabled) {
            $first = $this->blockStart($doc, $index);
            array_splice($lines, $first, $index - $first + 1 + $separator);

            return;
        }

        if ($active !== []) {
            throw VaultException::invalidFile($file, sprintf('%s already has an active definition', $key));
        }

        array_splice($lines, $index, 1 + $separator, [$line]);
        $expected[$key] = $this->signatures($file, $line)[$key];
    }

    /** @param  list<LayerEdit>  $edits */
    public function apply(string $path, #[\SensitiveParameter] array $edits): void
    {
        AtomicFile::write($path, $this->renderEdits($path, $edits));
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     *
     * @param-out array<int, string>  $lines
     */
    private function applySet(LayerDocument $doc, array &$lines, array &$expected, SetValue $edit, string $ending): void
    {
        $key = $edit->key;
        $file = $doc->file();
        $this->assertKey($key);

        if ($edit->mode === ValueMode::Ciphertext && KeyPair::ciphertextKeyId($edit->value) === null) {
            throw VaultException::invalidFile($file, sprintf('the value of %s is not a valid vault:v1 ciphertext', $key));
        }

        if ($edit->mode === ValueMode::Literal && Vault::isEncrypted($edit->value)) {
            throw VaultException::invalidFile($file, sprintf('the value of %s must not start with "vault:" unless it is a ciphertext', $key));
        }

        $formatted = match ($edit->mode) {
            ValueMode::Literal => $this->format($edit->value),
            ValueMode::Expression => $this->formatExpression($edit->value),
            ValueMode::Ciphertext => $edit->value,
        };
        $newLine = $key.'='.$formatted;
        $existing = $this->keyLines($doc, $key);
        $placeholder = $existing === [] ? $this->keyLines($doc, $key, LineKind::Placeholder) : [];

        if ($existing !== []) {
            $first = array_shift($existing);
            $lines[$first] = $this->replacedLine($lines[$first], $key, $formatted);

            foreach ($existing as $index) { // later duplicates are dropped, the last one would win otherwise
                unset($lines[$index]);
            }
            $lines = array_values($lines);
        } elseif ($placeholder !== []) { // the value takes the place of the placeholder, the description above stays
            $lines[$placeholder[0]] = $newLine.$this->ending($lines[$placeholder[0]]);
        } else {
            [$index, $section] = $this->insertionPoint($doc, $edit->position ?? Position::end());
            if ($index > 0 && $doc->lines()[$index - 1]->kind === LineKind::Disabled) {
                $this->insertLines($lines, $index, [$ending], $ending);
                $index++;
            }
            $this->insertLines($lines, $index, [$newLine.$ending], $ending);

            if ($edit->position?->kind === PositionKind::Start && $this->startsWithHeader($doc, $index)) {
                $this->insertLines($lines, $index + 1, [$ending], $ending); // keep the section header visually apart
            }

            $after = LayerDocument::parse($file, implode('', $lines));
            $landed = $after->lines()[$index] ?? null;

            if ($landed === null || $landed->kind !== LineKind::Entry || $landed->name !== $key || $landed->section !== $section || ($edit->position?->kind === PositionKind::InSection && $landed->subsection !== null) || ($edit->position?->kind === PositionKind::StartOfGroup && $landed->subsection !== $edit->position->subsection) || ($edit->position?->kind === PositionKind::AfterHeading && $landed->subsection !== $edit->position->subsection)) {
                throw VaultException::invalidFile($file, sprintf('%s did not land in the requested place', $key));
            }
        }

        $expected[$key] = match ($edit->mode) {
            ValueMode::Expression => $this->signatures($file, $key.'='.$formatted)[$key],
            default => [$edit->value, []],
        };
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyAddPlaceholder(LayerDocument $doc, array &$lines, AddPlaceholder $edit, string $ending): void
    {
        $key = $edit->key;
        $file = $doc->file();
        $this->assertPlaceholderKey($doc, $key);

        if ($this->keyBlock($doc, $key) !== null) {
            return; // the file has a line for the key
        }

        [$index, $section] = $this->insertionPoint($doc, $edit->position ?? Position::end());

        if ($index > 0 && $doc->lines()[$index - 1]->kind === LineKind::Disabled) {
            $this->insertLines($lines, $index, [$ending], $ending);
            $index++;
        }
        $this->insertLines($lines, $index, ['# '.$key.'='.$ending], $ending);

        if ($edit->position?->kind === PositionKind::Start && $this->startsWithHeader($doc, $index)) {
            $this->insertLines($lines, $index + 1, [$ending], $ending);
        }

        $landed = LayerDocument::parse($file, implode('', $lines))->lines()[$index] ?? null;

        if ($landed === null || $landed->kind !== LineKind::Placeholder || $landed->name !== $key || $landed->section !== $section || ($edit->position?->kind === PositionKind::InSection && $landed->subsection !== null) || ($edit->position?->kind === PositionKind::StartOfGroup && $landed->subsection !== $edit->position->subsection) || ($edit->position?->kind === PositionKind::AfterHeading && $landed->subsection !== $edit->position->subsection)) {
            throw VaultException::invalidFile($file, sprintf('the placeholder of %s did not land in the requested place', $key));
        }
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     *
     * @param-out array<int, string>  $lines
     */
    private function applyMakePlaceholder(LayerDocument $doc, array &$lines, array &$expected, MakePlaceholder $edit): void
    {
        $key = $edit->key;
        $this->assertPlaceholderKey($doc, $key);
        $active = $this->keyLines($doc, $key);
        $indexes = $active ?: $this->keyLines($doc, $key, LineKind::Disabled);

        if ($indexes === []) {
            if ($this->keyLines($doc, $key, LineKind::Placeholder) !== []) {
                return;
            }

            throw VaultException::invalidFile($doc->file(), sprintf('%s is not defined', $key));
        }

        $first = array_shift($indexes);
        $lines[$first] = '# '.$key.'='.$this->ending($lines[$first]);

        foreach ($indexes as $index) {
            unset($lines[$index]);
        }
        $lines = array_values($lines);

        if ($active !== []) {
            unset($expected[$key]);
        }

        $block = $this->keyBlock(LayerDocument::parse($doc->file(), implode('', $lines)), $key);

        if ($block === null || ! $block->placeholder) {
            throw VaultException::invalidFile($doc->file(), sprintf('the placeholder of %s did not land in the requested place', $key));
        }
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyRemovePlaceholder(LayerDocument $doc, array &$lines, RemovePlaceholder $edit): void
    {
        $this->assertPlaceholderKey($doc, $edit->key);
        $block = $this->keyBlock($doc, $edit->key);

        if ($block === null || ! $block->placeholder) {
            return;
        }

        foreach ([...$block->descriptionLines, $block->line] as $index) {
            unset($lines[$index]);
        }
        $lines = array_values($lines);
    }

    private function assertPlaceholderKey(LayerDocument $doc, string $key): void
    {
        $this->assertKey($key);

        if ($doc->file() !== LayerDocument::DEFAULT_FILE) {
            throw VaultException::invalidFile($doc->file(), sprintf('a placeholder of %s belongs to default.env only', $key));
        }
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     *
     * @param-out array<int, string>  $lines
     */
    private function applyRemoveKey(LayerDocument $doc, array &$lines, array &$expected, RemoveKey $edit): void
    {
        $this->assertKey($edit->key);
        $indexes = $this->keyLines($doc, $edit->key);

        if ($indexes === []) {
            throw VaultException::invalidFile($doc->file(), sprintf('%s is not defined', $edit->key));
        }

        foreach ($indexes as $index) {
            unset($lines[$index]);

            for ($above = $index - 1; $edit->withComments && $above >= 0 && $doc->lines()[$above]->kind === LineKind::Comment; $above--) {
                unset($lines[$above]);
            }
        }
        $lines = array_values($lines);
        unset($expected[$edit->key]);
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applySetComment(LayerDocument $doc, array &$lines, SetComment $edit, string $ending): void
    {
        $key = $edit->key;
        $file = $doc->file();
        $this->assertKey($key);
        $comment = CommentText::prepare($edit->comment);
        $entry = $doc->entry($key);

        if ($entry === null) {
            throw VaultException::invalidFile($file, sprintf('%s is not defined', $key));
        }

        if (CommentText::normalise($entry->comment()) === $comment) {
            return; // nothing to change, the text stays as it was written
        }

        $index = $entry->line;
        $above = $index;

        while ($above > 0 && $doc->lines()[$above - 1]->kind === LineKind::Comment) {
            $above--;
        }

        $inline = $comment !== null && ! str_contains($comment, "\n") && $entry->commentStyle() !== 'above';
        $lineEnding = $this->ending($lines[$index]);
        [$head] = InlineComment::split(substr($lines[$index], 0, strlen($lines[$index]) - strlen($lineEnding)));

        $lines[$index] = ($inline ? rtrim($head).' # '.$comment : $head).$lineEnding;
        $new = [];

        if ($comment !== null && ! $inline) {
            foreach (explode("\n", $comment) as $text) {
                $new[] = CommentText::render($text).$ending;
            }
        }
        array_splice($lines, $above, $index - $above + 1, [...$new, $lines[$index]]);

        $after = LayerDocument::parse($file, implode('', $lines))->entry($key);

        if ($after === null || CommentText::normalise($after->comment()) !== $comment) {
            throw VaultException::invalidFile($file, sprintf('the comment of %s does not survive a dotenv round trip', $key));
        }
    }

    /**
     * Replaces the description (the comment lines directly above the entry) of a key; the layer note of the entry line stays.
     *
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applySetDescription(LayerDocument $doc, array &$lines, SetDescription $edit, string $ending): void
    {
        $key = $edit->key;
        $file = $doc->file();
        $this->assertKey($key);
        $description = CommentText::description($edit->description);
        $block = $this->keyBlock($doc, $key);

        if ($block === null) {
            throw VaultException::invalidFile($file, sprintf('%s is not defined', $key));
        }

        if ($doc->description($block) === $description) {
            return; // nothing to change, the text stays as it was written
        }

        $new = [];

        foreach ($description === null ? [] : explode("\n", $description) as $text) {
            $new[] = CommentText::render($text).$ending;
        }

        $first = $block->descriptionLines === [] ? $block->line : $block->descriptionLines[0];
        array_splice($lines, $first, $block->line - $first, $new);

        $after = LayerDocument::parse($file, implode('', $lines));
        $landed = $this->keyBlock($after, $key);

        if ($landed === null || $after->description($landed) !== $description) {
            throw VaultException::invalidFile($file, sprintf('the description of %s does not survive a round trip', $key));
        }
    }

    /**
     * Replaces the layer note (the trailing comment of the entry line) of a key; the description above it stays.
     *
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applySetNote(LayerDocument $doc, array &$lines, SetNote $edit): void
    {
        $key = $edit->key;
        $file = $doc->file();
        $this->assertKey($key);
        $note = CommentText::prepare($edit->note);
        $block = $this->keyBlock($doc, $key);

        if ($block === null || $block->placeholder) {
            throw VaultException::invalidFile($file, sprintf('%s is not defined', $key));
        }

        if ($note !== null && str_contains($note, "\n")) {
            throw new VaultException('Vault: a layer note must be a single line.');
        }

        if ($doc->inlineNote($block) === $note) {
            return;
        }

        $line = $lines[$block->line];
        $ending = $this->ending($line);
        $body = substr($line, 0, strlen($line) - strlen($ending));
        $prefix = $block->active ? '' : LayerDocument::DISABLED_PREFIX;
        [$head] = InlineComment::split(substr($body, strlen($prefix)));
        $lines[$block->line] = $prefix.($note === null ? $head : rtrim($head).' # '.$note).$ending;

        $landed = $this->keyBlock(LayerDocument::parse($file, implode('', $lines)), $key);

        if ($landed === null || LayerDocument::parse($file, implode('', $lines))->inlineNote($landed) !== $note) {
            throw VaultException::invalidFile($file, sprintf('the note of %s does not survive a dotenv round trip', $key));
        }
    }

    /** The active definition of a key (the last one when it is repeated), else its disabled one. */
    private function keyBlock(LayerDocument $doc, string $key): ?LayerBlock
    {
        $found = null;

        foreach ($doc->groups() as $group) {
            foreach ($group->blocks as $block) {
                if ($block->key === $key && ($found === null || $block->active || ! $found->active)) {
                    $found = $block;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyAddSection(LayerDocument $doc, array &$lines, AddSection $edit, string $ending): void
    {
        $name = trim($edit->name);
        $file = $doc->file();

        if ($name === '' || preg_match('/[\r\n]/', $name) === 1 || str_contains($name, '==')) {
            throw VaultException::invalidName('section', $name);
        }

        if (in_array($name, $doc->sections(), true)) {
            throw VaultException::invalidFile($file, sprintf('section "%s" already exists', $name));
        }

        $header = '# == '.$name.' =='.$ending;

        if ($edit->before === null) {
            $last = array_last($doc->lines());
            $new = $last !== null && $last->kind !== LineKind::Blank ? [$ending, $header] : [$header];
            $this->insertLines($lines, count($lines), $new, $ending);
        } else {
            $index = $this->withComments($doc, $this->sectionLine($doc, $edit->before));
            $this->insertLines($lines, $index, [$header, $ending], $ending);
        }

        if (! in_array($name, LayerDocument::parse($file, implode('', $lines))->sections(), true)) {
            throw VaultException::invalidName('section', $name);
        }
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyAddGroup(LayerDocument $doc, array &$lines, AddGroup $edit, string $ending): void
    {
        $file = $doc->file();
        $section = trim($edit->section);
        $subsection = $edit->subsection === null ? null : trim($edit->subsection);

        foreach (array_filter([$section, $subsection], static fn (?string $name): bool => $name !== null) as $name) {
            if ($name === '' || ($name === LayerDocument::UNASSIGNED && $name === $section && $subsection === null) || preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || str_contains($name, '==')) {
                throw VaultException::invalidName($subsection === null ? 'section' : 'subsection', $name);
            }
        }

        $headers = array_values(array_filter($doc->groups(), static fn ($group): bool => $group->headerStart !== null));

        if (array_any($headers, static fn ($group): bool => $group->section === $section && $group->subsection === $subsection)) {
            throw VaultException::invalidFile($file, sprintf('"%s" already exists', $subsection ?? $section));
        }

        if ($subsection !== null && ! array_any($headers, static fn ($group): bool => $group->section === $section && $group->subsection === null)) {
            throw VaultException::invalidFile($file, sprintf('section "%s" does not exist', $section));
        }

        $note = CommentText::note($edit->note);

        if ($edit->afterSection !== null) {
            $index = $this->groupEnd($doc, $this->groupOf($doc, $edit->afterSection, $edit->afterSubsection)) + 1;
        } elseif ($headers !== []) {
            $index = (int) $headers[0]->headerStart;

            while ($index > 0 && $doc->lines()[$index - 1]->kind === LineKind::Blank) {
                $index--;
            }
        } else {
            $index = count($lines);
        }

        $new = [];

        if ($index > 0) {
            $have = 0;

            for ($i = $index - 1; $i >= 0 && $doc->lines()[$i]->kind === LineKind::Blank; $i--) {
                $have++;
            }

            for (; $have < ($subsection === null ? 2 : 1); $have++) {
                $new[] = $ending;
            }
        }

        foreach ((new StructureWriter)->banner($subsection ?? $section, $subsection === null) as $line) {
            $new[] = $line.$ending;
        }

        foreach ($note === null ? [] : explode("\n", $note) as $text) {
            $new[] = CommentText::render($text).$ending;
        }

        if ($note !== null) {
            $new[] = $ending;
        }

        // a header that follows needs its own blank lines after the group that gets this one (the key goes in right below the banner)
        $following = $index;
        $blanks = 0;

        while (($doc->lines()[$following]->kind ?? null) === LineKind::Blank) {
            $following++;
            $blanks++;
        }
        $next = $doc->lines()[$following] ?? null;

        if ($next !== null && $next->isHeader()) {
            for (; $blanks < ($next->kind === LineKind::Subsection ? 1 : 2); $blanks++) {
                $new[] = $ending;
            }
        }

        $this->insertLines($lines, $index, $new, $ending);
        $parsed = LayerDocument::parse($file, implode('', $lines));
        $made = array_find($parsed->groups(), static fn ($group): bool => $group->headerStart !== null && $group->section === $section && $group->subsection === $subsection);

        if ($made === null || $parsed->note($made) !== $note) {
            throw VaultException::invalidFile($file, sprintf('"%s" did not become a header', $subsection ?? $section));
        }
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyAddHeading(LayerDocument $doc, array &$lines, AddHeading $edit, string $ending): void
    {
        $file = $doc->file();
        $name = trim($edit->heading);

        if (! LayerDocument::isValidTitle($name)) {
            throw VaultException::invalidName('heading', $name);
        }

        $group = $this->groupOf($doc, $edit->section, $edit->subsection);

        if (array_any($group->marks, static fn ($mark): bool => $mark->name === $name)) {
            throw VaultException::invalidFile($file, sprintf('the heading "%s" already exists', $name));
        }

        $note = CommentText::note($edit->note);

        [$index] = $this->insertionPoint($doc, $edit->at ?? Position::startOfGroup($edit->section, $edit->subsection));

        $new = [];

        for ($i = $index - 1, $have = 0; $i >= 0 && $doc->lines()[$i]->kind === LineKind::Blank; $i--) {
            $have++;
        }

        if ($index > 0 && $have === 0) {
            $new[] = $ending;
        }
        $new[] = (new StructureWriter)->heading($name).$ending;

        foreach ($note === null ? [] : explode("\n", $note) as $text) {
            $new[] = CommentText::render($text).$ending;
        }

        if ($note !== null) {
            $new[] = $ending;
        }
        $this->insertLines($lines, $index, $new, $ending);
        $parsed = LayerDocument::parse($file, implode('', $lines));
        $made = array_find($parsed->groups(), static fn ($candidate): bool => $candidate->headerStart !== null && $candidate->section === $edit->section && $candidate->subsection === $edit->subsection);
        $mark = $made === null ? null : array_find($made->marks, static fn ($candidate): bool => $candidate->name === $name);

        if ($mark === null || $parsed->headingNote($mark) !== $note) {
            throw VaultException::invalidFile($file, sprintf('the heading "%s" did not land in the requested place', $name));
        }
    }

    private function groupOf(LayerDocument $doc, string $section, ?string $subsection): LayerGroup
    {
        $group = array_find($doc->groups(), static fn (LayerGroup $group): bool => $group->headerStart !== null && $group->section === $section && $group->subsection === $subsection);

        return $group ?? throw VaultException::invalidFile($doc->file(), sprintf('"%s" does not exist', $subsection ?? $section));
    }

    /** The index of the last line that belongs to the group (header, note, entries with their comments, free comments at the end). */
    private function groupEnd(LayerDocument $doc, LayerGroup $group): int
    {
        $last = max([$group->headerEnd ?? 0, ...$group->noteLines]);

        foreach ($group->blocks as $block) {
            $last = max($last, $block->line);
        }

        foreach ($group->trailingFree as $run) {
            $last = max($last, ...$run);
        }

        foreach ($group->marks as $mark) {
            $last = max($last, $mark->line, ...$mark->noteLines);
        }

        return $last;
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function applyRemoveSection(LayerDocument $doc, array &$lines, RemoveSection $edit): void
    {
        $index = $this->sectionLine($doc, $edit->name);

        if (array_any([...$doc->entries(), ...$doc->disabledEntries(), ...$doc->placeholders()], static fn ($entry): bool => $entry->section === $edit->name)) {
            throw VaultException::invalidFile($doc->file(), sprintf('section "%s" still has entries', $edit->name));
        }

        $groups = array_filter($doc->groups(), static fn ($group): bool => $group->headerStart === $index || ($group->headerStart !== null && $group->section === $edit->name && $group->subsection !== null));

        foreach ($groups as $group) { // the empty subsections go with their section, with their notes
            $this->removeGroup($doc, $lines, $group);
        }
        $lines = array_values($lines);
    }

    /**
     * @param  array<int, string>  $lines
     *
     * @param-out array<int, string>  $lines
     */
    private function removeGroup(LayerDocument $doc, array &$lines, LayerGroup $group): void
    {
        $index = (int) $group->headerStart;
        $last = max($group->headerEnd ?? $index, ...($group->noteLines ?: [$index]));

        if ($group->noteLines !== [] && ($doc->lines()[$last + 1]->kind ?? null) === LineKind::Blank) {
            $last++; // the blank line that ends the note
        }

        for ($at = $index; $at <= $last; $at++) {
            unset($lines[$at]);
        }

        foreach ($group->marks as $mark) { // headings and separators of the group go with it
            foreach ([$mark->line, ...$mark->noteLines] as $at) {
                unset($lines[$at]);
            }

            if ($mark->noteLines !== [] && ($doc->lines()[array_last($mark->noteLines) + 1]->kind ?? null) === LineKind::Blank) {
                unset($lines[array_last($mark->noteLines) + 1]);
            }

            if (($doc->lines()[$mark->line - 1]->kind ?? null) === LineKind::Blank) {
                unset($lines[$mark->line - 1]);
            }
        }

        if ($index > 0 && $doc->lines()[$index - 1]->kind === LineKind::Blank) {
            unset($lines[$index - 1]);
        }
    }

    /** The first line of the block whose entry is at the index: its own description only, never a commented candidate of another key. */
    private function blockStart(LayerDocument $doc, int $index): int
    {
        foreach ($doc->groups() as $group) {
            foreach ($group->blocks as $block) {
                if ($block->line === $index) {
                    return $block->descriptionLines === [] ? $index : $block->descriptionLines[0];
                }
            }
        }

        return $index;
    }

    /** Moves an index up over the comment lines directly above it (they belong to the line at the index). */
    private function withComments(LayerDocument $doc, int $index): int
    {
        while ($index > 0 && $doc->lines()[$index - 1]->kind === LineKind::Comment) {
            $index--;
        }

        return $index;
    }

    /** Whether the first non-comment line at or after the index is a header. */
    private function startsWithHeader(LayerDocument $doc, int $index): bool
    {
        $lines = $doc->lines();

        while (isset($lines[$index]) && $lines[$index]->kind === LineKind::Comment) {
            $index++;
        }

        return isset($lines[$index]) && $lines[$index]->isHeader();
    }

    /**
     * The line with a new value: indentation, the export prefix and a trailing inline comment of the original are kept.
     */
    private function replacedLine(#[\SensitiveParameter] string $line, string $key, #[\SensitiveParameter] string $formatted): string
    {
        $ending = $this->ending($line);
        $body = substr($line, 0, strlen($line) - strlen($ending));
        $prefix = preg_match('/^\s*(export\s+)?/', $body, $m) === 1 ? $m[0] : '';
        [, $suffix] = InlineComment::split($body);

        return $prefix.$key.'='.$formatted.($suffix ?? '').$ending;
    }

    /** @return list<int> indexes of the entry lines of the key */
    private function keyLines(LayerDocument $doc, string $key, LineKind $kind = LineKind::Entry): array
    {
        $indexes = [];

        foreach ($doc->lines() as $index => $line) {
            if ($line->kind === $kind && $line->name === $key) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    private function sectionLine(LayerDocument $doc, string $name): int
    {
        foreach ($doc->lines() as $index => $line) {
            if ($line->kind === LineKind::Section && $line->name === $name) {
                return $index;
            }
        }

        throw VaultException::invalidFile($doc->file(), sprintf('section "%s" does not exist', $name));
    }

    /**
     * @return array{0: int, 1: ?string} line index to insert at, section the new line must be in
     */
    private function insertionPoint(LayerDocument $doc, Position $position): array
    {
        $lines = $doc->lines();
        $end = count($lines);

        switch ($position->kind) {
            case PositionKind::End:
                return [$end, $end === 0 ? null : $lines[$end - 1]->section];
            case PositionKind::Start:
                $from = $doc->preamble() === [] ? 0 : array_last($doc->preamble()) + 1; // the preamble stays on top

                foreach ($lines as $index => $line) {
                    if ($index < $from || ($index === $from && $line->kind === LineKind::Blank && $from > 0)) {
                        continue;
                    }

                    if ($line->isHeader()) {
                        return [$this->withComments($doc, $index), null];
                    }

                    if ($line->kind === LineKind::Entry || $line->kind === LineKind::Disabled || $line->kind === LineKind::Placeholder) {
                        while ($index > 0 && $lines[$index - 1]->kind === LineKind::Comment) { // keep the comments with their entry
                            $index--;
                        }

                        return [$index, null];
                    }
                }

                return [$end, null];
            case PositionKind::InSection:
                $name = (string) $position->target;
                $index = $this->sectionLine($doc, $name);
                $group = array_find($doc->groups(), static fn ($group): bool => $group->headerStart === $index);
                $index = $group === null ? $index : ($group->headerEnd ?? $index);

                foreach ($lines as $i => $line) { // the keys of the section itself come before its subsections
                    if (($line->kind === LineKind::Entry || $line->kind === LineKind::Disabled || $line->kind === LineKind::Placeholder) && $line->section === $name && $line->subsection === null) {
                        $index = $i;
                    }
                }

                if ($group !== null && $group->noteLines !== [] && $index <= array_last($group->noteLines)) {
                    $index = array_last($group->noteLines);

                    if (($lines[$index + 1]->kind ?? null) === LineKind::Blank) {
                        $index++;
                    }
                }

                $next = $index + 1;
                if ($lines[$index]->kind === LineKind::Disabled && ($lines[$next]->kind ?? null) === LineKind::Blank) {
                    $next++;
                }

                return [$next, $name];
            case PositionKind::StartOfGroup:
                $group = $this->groupOf($doc, (string) $position->target, $position->subsection);
                $index = $group->headerEnd ?? $group->headerStart ?? 0;

                if ($group->noteLines !== []) {
                    $index = array_last($group->noteLines);

                    if (($lines[$index + 1]->kind ?? null) === LineKind::Blank) {
                        $index++;
                    }
                }

                return [$index + 1, (string) $position->target];
            case PositionKind::AfterHeading:
                $group = $this->groupOf($doc, (string) $position->target, $position->subsection);
                $mark = array_find($group->marks, static fn ($mark): bool => $mark->name === $position->heading)
                    ?? throw VaultException::invalidFile($doc->file(), sprintf('the heading "%s" does not exist', (string) $position->heading));
                $index = $mark->line;

                if ($mark->noteLines !== []) {
                    $index = array_last($mark->noteLines);

                    if (($lines[$index + 1]->kind ?? null) === LineKind::Blank) {
                        $index++;
                    }
                }

                return [$index + 1, (string) $position->target];
            case PositionKind::After:
                $key = (string) $position->target;
                $this->assertKey($key);
                $indexes = $this->keyLines($doc, $key) ?: $this->keyLines($doc, $key, LineKind::Disabled) ?: $this->keyLines($doc, $key, LineKind::Placeholder);

                if ($indexes === []) {
                    throw VaultException::invalidFile($doc->file(), sprintf('%s is not defined', $key));
                }
                $last = $indexes[array_key_last($indexes)];

                $next = $last + 1;
                if ($lines[$last]->kind === LineKind::Disabled && ($lines[$next]->kind ?? null) === LineKind::Blank) {
                    $next++;
                }

                return [$next, $lines[$last]->section];
        }
    }

    /**
     * @param  array<int, string>  $lines
     * @param  list<string>  $new
     *
     * @param-out array<int, string>  $lines
     */
    private function insertLines(array &$lines, int $index, array $new, string $ending): void
    {
        if ($index > 0 && $index === count($lines) && ! str_ends_with($lines[$index - 1], "\n") && ! str_ends_with($lines[$index - 1], "\r")) {
            $lines[$index - 1] .= $ending;
        }

        array_splice($lines, $index, 0, $new);
    }

    /**
     * @param  array<int, string>  $lines
     * @return list<string>
     */
    private function withValue(array $lines, string $key, #[\SensitiveParameter] string $value): array
    {
        $newLine = $key.'='.$this->format($value);
        $done = false;
        $out = [];

        foreach ($lines as $line) {
            if (preg_match($this->pattern($key), $line) !== 1) {
                $out[] = $line;

                continue;
            }

            if (! $done) { // later duplicates are dropped, the last one would win otherwise
                $done = true;
                $out[] = $newLine.$this->ending($line);
            }
        }

        if (! $done) {
            if ($out !== [] && ! str_ends_with($out[array_key_last($out)], "\n")) {
                $out[array_key_last($out)] .= "\n";
            }
            $out[] = $newLine."\n";
        }

        return $out;
    }

    /**
     * @return list<string> lines with their line endings
     */
    private function lines(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        return preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function assertKey(string $key): void
    {
        if (preg_match('/^[A-Za-z0-9_.]+\z/', $key) !== 1) {
            throw VaultException::invalidName('key', $key);
        }
    }

    private function pattern(string $key): string
    {
        $this->assertKey($key);

        return '/^\s*(export\s+)?'.preg_quote($key, '/').'\s*=/';
    }

    private function ending(string $line): string
    {
        return preg_match('/(\r\n|\n|\r)\z/', $line, $m) === 1 ? $m[1] : '';
    }

    /**
     * @return array<string, array{0: string, 1: list<int>}> name => [characters, interpolation positions], sorted by name
     */
    private function signatures(string $path, #[\SensitiveParameter] string $content): array
    {
        try {
            $entries = (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            throw VaultException::dotenvSyntax(basename($path), $e);
        }

        $signatures = [];

        foreach ($entries as $entry) {
            $signatures[$entry->getName()] = [
                $entry->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse(''),
                $entry->getValue()->map(static fn ($v): array => array_values($v->getVars()))->getOrElse([]),
            ];
        }

        ksort($signatures);

        return $signatures;
    }

    /**
     * The content must parse to exactly the expected entries (name => [characters, interpolation positions]).
     *
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     */
    public function assertEntries(string $path, #[\SensitiveParameter] string $content, #[\SensitiveParameter] array $expected): void
    {
        ksort($expected);

        if ($this->signatures($path, $content) !== $expected) {
            throw VaultException::invalidFile(basename($path), 'the result would change other entries or does not survive a dotenv round trip (multi-line values?); edit the file by hand');
        }
    }
}
