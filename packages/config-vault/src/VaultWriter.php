<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\DisableKey;
use KDuma\ConfigVault\Layer\EnableKey;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\SetComment;
use KDuma\ConfigVault\Layer\SetDescription;
use KDuma\ConfigVault\Layer\SetNote;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layer\ValueMode;
use KDuma\ConfigVault\Structure\VaultStructure;

/**
 * Sets values in a layer file: name rules, plain vs. encrypted, overlap with other layers.
 * Reading the value (prompt, stdin, argument) is up to the caller.
 */
final readonly class VaultWriter
{
    /** @param  ?\Closure(string): void  $beforeRename  runs before replacing a layer (for testing rollback) */
    public function __construct(
        private Vault $vault,
        private VaultFileEditor $editor = new VaultFileEditor,
        private ?\Closure $beforeRename = null,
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
        $this->vault->assertWritable();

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
     * Sets the shared description of a key in every layer file that defines it (also as a disabled definition), so the
     * layers stay in sync (null or empty removes it). Values, layer notes and the other lines are not touched; no private
     * key is needed. All files are checked before the first one is replaced.
     *
     * @return list<string> the layer files changed
     *
     * @throws VaultException when no layer defines the key or a layer that does cannot be edited
     */
    public function describe(string $name, ?string $description): array
    {
        $description = CommentText::description($description);
        $rendered = [];
        $found = false;

        foreach ($this->layerFiles() as $path) {
            $document = LayerDocument::read($path);

            if (! array_any($document->groups(), static fn ($group): bool => array_any($group->blocks, static fn ($block): bool => $block->key === $name))) {
                continue;
            }
            $found = true;
            $content = $this->editor->renderEdits($path, [new SetDescription($name, $description)]);

            if ($content !== $document->content()) {
                $rendered[$path] = $content;
            }
        }

        if (! $found) {
            throw VaultException::invalidFile('vault', sprintf('%s is not defined in any layer', $name));
        }

        return $this->replace($rendered);
    }

    /**
     * Sets the layer note (the trailing "# note", one line) of a key in one layer (null or empty removes it); the value,
     * also a ciphertext, and the description are not touched and no private key is needed.
     *
     * @param  string  $layer  "default", an environment ("production") or a variant layer ("production.web")
     * @return string the layer file
     *
     * @throws VaultException
     */
    public function note(string $layer, string $name, ?string $note): string
    {
        $parts = $layer === 'default' ? [] : explode('.', $layer);

        if ($layer !== 'default' && (count($parts) > 2 || array_any($parts, static fn (string $part): bool => ! Vault::isValidName($part) || $part === 'default'))) {
            throw VaultException::invalidName('layer', $layer);
        }

        $path = $layer === 'default' ? $this->vault->defaultPath() : $this->vault->layerPath($parts[0], $parts[1] ?? null);

        if (! is_file($path)) {
            throw VaultException::invalidFile(basename($path), 'the layer does not exist');
        }

        $this->editor->apply($path, [new SetNote($name, $note)]);

        return $path;
    }

    /** @return list<string> */
    private function layerFiles(): array
    {
        return VaultStructure::layerPaths($this->vault);
    }

    /**
     * @param  array<string, string>  $rendered  path => content
     * @return list<string> the files written
     */
    private function replace(array $rendered): array
    {
        $staged = [];
        $written = [];

        try {
            foreach ($rendered as $path => $content) {
                $staged[$path] = AtomicFile::stage($path, $content);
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

    /** @return list<string> files changed */
    public function disable(string $env, string $name, ?string $variant = null, bool $everywhere = false): array
    {
        return $this->toggle($env, $name, $variant, $everywhere, new DisableKey($name));
    }

    /** @return list<string> files changed */
    public function enable(string $env, string $name, ?string $variant = null, bool $everywhere = false): array
    {
        return $this->toggle($env, $name, $variant, $everywhere, new EnableKey($name));
    }

    /** @return list<string> files changed */
    private function toggle(string $env, string $name, ?string $variant, bool $everywhere, DisableKey|EnableKey $edit): array
    {
        if (! Vault::isValidVariableName($name)) {
            throw VaultException::invalidName('key', $name);
        }

        if (($everywhere && $variant !== null) || ($env === 'default' && ($variant !== null || $everywhere))) {
            throw new VaultException('Vault: choose a single layer or all layers of an environment.');
        }

        if ($env !== 'default' && ! $this->vault->isKnownEnvironment($env)) {
            throw VaultException::unknownEnvironment($env);
        }

        $paths = $everywhere
            ? $this->vault->environmentLayerPaths($env)
            : [$env === 'default' ? $this->vault->defaultPath() : $this->vault->layerPath($env, $variant)];
        $rendered = [];
        $originals = [];

        foreach ($paths as $path) {
            if (is_link($path)) {
                throw VaultException::invalidFile(basename($path), 'it is a symbolic link; edit it by hand');
            }

            $source = $edit instanceof EnableKey ? $this->vault->readDisabledLayer($path) : ($everywhere ? $this->vault->readLayer($path) : []);

            if ($everywhere && ! isset($source[$name])) {
                continue;
            }

            $originals[$path] = LayerDocument::read($path)->content();
            $rendered[$path] = $this->editor->renderEdits($path, [$edit]);
        }

        if ($rendered === []) {
            throw new VaultException(sprintf('Vault: no matching definitions of %s in %s.', $name, $env));
        }

        $staged = [];
        $replaced = [];

        try {
            foreach ($rendered as $path => $contents) {
                $staged[$path] = AtomicFile::stage($path, $contents);
            }

            foreach ($staged as $path => $temporary) {
                ($this->beforeRename)?->__invoke($path);
                if (is_link($path) || LayerDocument::read($path)->content() !== $originals[$path]) {
                    throw VaultException::invalidFile(basename($path), 'it changed during the edit');
                }

                AtomicFile::commit($temporary, $path);
                unset($staged[$path]);
                $replaced[] = $path;
            }
        } catch (\Throwable $e) {
            $restoreFailed = false;

            foreach (array_reverse($replaced) as $path) {
                try {
                    if (is_link($path) || LayerDocument::read($path)->content() !== $rendered[$path]) {
                        $restoreFailed = true;

                        continue;
                    }

                    AtomicFile::write($path, $originals[$path]);
                } catch (VaultException) {
                    $restoreFailed = true;
                }
            }

            if ($restoreFailed) {
                throw new VaultException('Vault: the edit failed and some layers could not be restored; check the vault files.');
            }

            throw $e;
        } finally {
            foreach ($staged as $temporary) {
                AtomicFile::discard($temporary);
            }
        }

        return array_keys($rendered);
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
