<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

final readonly class LayerEntry
{
    /**
     * @param  string  $value  characters as the dotenv parser returns them (a ciphertext as written)
     * @param  bool  $expression  the value references other variables with ${VAR}
     * @param  ?string  $section  null before the first section header
     * @param  list<string>  $comments  comment lines directly above the entry (no blank line between), as written (with the "#"), without line endings
     * @param  int  $line  0-based line index
     * @param  ?string  $inlineComment  text of the trailing "# comment" of the entry line (without the "#"), null when there is none
     * @param  ?string  $subsection  null outside a subsection
     * @param  list<string>  $descriptionLines  the description lines above the entry as written (with the "#"), without line endings
     */
    public function __construct(
        public string $name,
        #[\SensitiveParameter] public string $value,
        public bool $expression,
        public ?string $section,
        public array $comments,
        public int $line,
        public ?string $inlineComment = null,
        public ?string $subsection = null,
        public array $descriptionLines = [],
    ) {}

    /** The shared description: the comment lines directly above the entry (after the last commented candidate), joined by "\n". */
    public function description(): ?string
    {
        $text = implode("\n", array_map(static fn (string $line): string => InlineComment::text($line), $this->descriptionLines));

        return trim($text) === '' ? null : $text;
    }

    /** The layer note: the text of the trailing "# note" of the entry line. */
    public function note(): ?string
    {
        return $this->inlineComment !== null && $this->inlineComment !== '' ? $this->inlineComment : null;
    }

    /** @return list<string> the lines above the entry without "#" and one optional space, then the inline comment */
    public function commentLines(): array
    {
        $lines = array_map(static fn (string $line): string => InlineComment::text($line), $this->comments);

        if ($this->inlineComment !== null && $this->inlineComment !== '') {
            $lines[] = $this->inlineComment;
        }

        return $lines;
    }

    /**
     * The whole comment (lines above and inline, joined by "\n"), null when there is no text.
     *
     * @deprecated use description() and note()
     */
    public function comment(): ?string
    {
        $text = implode("\n", $this->commentLines());

        return trim($text) === '' ? null : $text;
    }

    /**
     * @return 'above'|'inline'|'mixed'|null where the comment text is written
     *
     * @deprecated use description() and note()
     */
    public function commentStyle(): ?string
    {
        if ($this->comment() === null) {
            return null;
        }

        $inline = $this->inlineComment !== null && $this->inlineComment !== '';

        return match (true) {
            ! $inline => 'above',
            count($this->commentLines()) === 1 => 'inline',
            default => 'mixed',
        };
    }
}
