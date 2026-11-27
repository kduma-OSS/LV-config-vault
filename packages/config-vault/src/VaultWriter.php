<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\SetComment;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layer\ValueMode;

/**
 * Sets values in a layer file: name rules, plain vs. encrypted, overlap with other layers.
 * Reading the value (prompt, stdin, argument) is up to the caller.
 */
final readonly class VaultWriter
{
    public function __construct(
        private Vault $vault,
        private VaultFileEditor $editor = new VaultFileEditor,
    ) {}

    /**
     * Everything that can be checked before the value is known (so the caller can fail before prompting).
     *
     * @param  bool  $create  with $plain, allow creating a new environment
     * @param  bool  $expression  with $plain, keep ${VAR} references in the value (they interpolate when loaded)
     * @return string the layer file the value would be written to
     *
     * @throws VaultException
     */
    public function prepare(string $env, string $name, bool $plain, ?string $variant, bool $create = false, bool $expression = false): string
    {
        if (! Vault::isValidVariableName($name)) {
            throw new VaultException('Invalid key name, expected /^[A-Z_][A-Z0-9_]*$/.');
        }

        if ($expression && ! $plain) {
            throw new VaultException('Expressions are for plain values only (encrypted values are never interpolated).');
        }

        if (! $plain && $this->vault->isPublicName($name)) {
            throw new VaultException($this->vault->publicNameMessage($name));
        }

        $path = $this->vault->layerPath($env, $variant);

        if ($plain && ! $create && ! $this->vault->isKnownEnvironment($env)) {
            throw VaultException::unknownEnvironment($env);
        }

        if (! $plain) {
            $this->vault->publicKey($env);
        }

        return $path;
    }

    /**
     * Calls {@see self::prepare()} again, so it is safe to use on its own.
     * The comment of the entry (above it or inline) is kept; a $comment replaces it, an empty one removes it (public text, never a secret).
     *
     * @throws VaultException
     */
    public function set(string $env, string $name, #[\SensitiveParameter] string $value, bool $plain, ?string $variant, bool $create = false, bool $expression = false, ?string $comment = null): SetResult
    {
        $path = $this->prepare($env, $name, $plain, $variant, $create, $expression);
        $comment = $comment === null ? null : (CommentText::prepare($comment) ?? '');

        if ($plain && str_starts_with($value, 'vault:')) {
            throw new VaultException('A plain value must not start with "vault:" (that prefix marks encrypted values); drop --plain to encrypt it.');
        }

        if (! is_dir($this->vault->directory())) {
            $this->vault->ensureGitignore();
        }

        $stored = $plain ? $value : $this->vault->encrypt($env, $name, $value);
        $document = LayerDocument::read($path);

        if ($document->editable() || $expression || $comment !== null) { // one atomic write; comments of the entry stay
            $this->editor->apply($path, [
                new SetValue($name, $stored, $expression ? ValueMode::Expression : ($plain ? ValueMode::Literal : ValueMode::Ciphertext)),
                ...($comment !== null ? [new SetComment($name, $comment)] : []),
            ]);
        } else {
            $this->editor->set($path, $name, $stored); // a file that is not editable structurally: the legacy line replacement
        }

        return new SetResult($path, $plain, $this->overlaps($env, $name, $path));
    }

    /**
     * Changes the comment of a defined name in one layer (null or empty removes it); the value, also a ciphertext, is not touched
     * and no private key is needed.
     *
     * @return string the layer file
     *
     * @throws VaultException
     */
    public function comment(string $env, string $name, ?string $variant, ?string $comment): string
    {
        $path = $this->prepare($env, $name, true, $variant);
        $this->editor->apply($path, [new SetComment($name, CommentText::prepare($comment))]);

        return $path;
    }

    /**
     * Other layers that define the same name: "overrides" when the written layer sits above them,
     * "shadowed" when a variant layer overrides the written base layer.
     *
     * @return list<array{kind: 'overrides'|'shadowed', file: string}>
     */
    private function overlaps(string $env, string $name, string $target): array
    {
        $vault = $this->vault;
        $default = $vault->defaultPath();
        $base = $vault->layerPath($env, null);
        $overlaps = [];

        // default.env and the base layer sit below a variant, a variant sits above the base layer
        foreach (array_filter([$default, ...$vault->environmentLayerPaths($env)], is_file(...)) as $path) {
            if ($path === $target || ! array_key_exists($name, $vault->readLayer($path))) {
                continue;
            }

            if ($path === $default || $path === $base) {
                $overlaps[] = ['kind' => 'overrides', 'file' => basename($path)];
            } elseif ($target === $base) {
                $overlaps[] = ['kind' => 'shadowed', 'file' => basename($path)];
            }
        }

        return $overlaps;
    }
}
