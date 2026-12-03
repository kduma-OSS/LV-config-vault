<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

use KDuma\ConfigVault\VaultException;

/** The text of a variable comment: normalised and validated before it is written. Messages never contain the text. */
final class CommentText
{
    public const int MAX_LINES = 20;

    public const int MAX_LINE = 500;

    public const int MAX_TOTAL = 2000;

    /** Line endings as "\n", tabs as spaces, no trailing whitespace on a line, trimmed; empty is null (no comment). */
    public static function normalise(?string $comment): ?string
    {
        if ($comment === null) {
            return null;
        }

        $lines = explode("\n", str_replace(["\r\n", "\t"], ["\n", ' '], $comment));
        $text = trim(implode("\n", array_map(rtrim(...), $lines)));

        return $text === '' ? null : $text;
    }

    /**
     * @return ?string the normalised text, null when there is none
     *
     * @throws VaultException
     */
    public static function prepare(?string $comment): ?string
    {
        $text = self::normalise($comment);

        if ($text !== null) {
            self::validate($text);
        }

        return $text;
    }

    /**
     * A group note (several lines, Markdown), same limits as a comment.
     *
     * @return ?string the normalised text, null when there is none
     *
     * @throws VaultException
     */
    public static function note(?string $note): ?string
    {
        return self::prepare($note);
    }

    /**
     * A shared description of a variable: also refuses lines that look like a commented variable ("KEY=value"), they would
     * be read as a commented-out variable, not as a part of the description.
     *
     * @return ?string the normalised text, null when there is none
     *
     * @throws VaultException
     */
    public static function description(?string $description): ?string
    {
        $text = self::normalise($description);

        if ($text !== null) {
            self::validate($text, true);
        }

        return $text;
    }

    /** @throws VaultException */
    public static function validate(string $text, bool $description = false): void
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new VaultException('Vault: a comment must be valid UTF-8.');
        }

        if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $text) === 1) {
            throw new VaultException('Vault: a comment must not contain control characters.');
        }

        if (preg_match('/[\p{Cf}\x{2028}\x{2029}]/u', $text) === 1) {
            throw new VaultException('Vault: a comment must not contain invisible formatting characters.');
        }

        $lines = explode("\n", $text);

        if (count($lines) > self::MAX_LINES) {
            throw new VaultException(sprintf('Vault: a comment can have at most %d lines.', self::MAX_LINES));
        }

        if (mb_strlen($text) > self::MAX_TOTAL) {
            throw new VaultException(sprintf('Vault: a comment can have at most %d characters.', self::MAX_TOTAL));
        }

        foreach ($lines as $line) {
            if (mb_strlen($line) > self::MAX_LINE) {
                throw new VaultException(sprintf('Vault: a line of a comment can have at most %d characters.', self::MAX_LINE));
            }

            if (LayerDocument::isSectionHeader(self::render($line))) {
                throw new VaultException('Vault: a comment line must not look like a section header.');
            }

            if (LayerDocument::isBannerLike(self::render($line)) || LayerDocument::isBannerLike($line)) {
                throw new VaultException('Vault: a comment line must not look like a banner.');
            }

            if (LayerDocument::isSubsectionMarker(self::render($line))) {
                throw new VaultException('Vault: a comment line must not look like a subsection header.');
            }

            if ($description && LayerDocument::isCommentedVariable(self::render($line))) {
                throw new VaultException('Vault: a description line must not look like a commented-out variable (KEY=value).');
            }
        }
    }

    /** One comment line as written above an entry. */
    public static function render(string $line): string
    {
        return rtrim('# '.$line);
    }
}
