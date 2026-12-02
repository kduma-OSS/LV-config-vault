<?php

declare(strict_types=1);

namespace App\Editor;

use App\Keys\VaultLock;
use App\Matrix\LayerStructure;
use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\Layer\AddSection;
use KDuma\ConfigVault\Layer\ConvertCommentedKey;
use KDuma\ConfigVault\Layer\DisableKey;
use KDuma\ConfigVault\Layer\EnableKey;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerEdit;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\RemoveDisabled;
use KDuma\ConfigVault\Layer\RemoveKey;
use KDuma\ConfigVault\Layer\RemoveSection;
use KDuma\ConfigVault\Layer\SetDescription;
use KDuma\ConfigVault\Layer\SetNote;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layer\ValueMode;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;

/** Renders the changes per file, checks the result on a temporary copy of the vault and writes it atomically. Only problems that the vault does not have yet block a save. */
final readonly class SavePlan
{
    /** The file the shared layout used to live in; an etag for it is refused. */
    private const string RETIRED_LAYOUT_FILE = 'layout.json';

    /**
     * @param  ?\Closure(Vault): list<string>  $checker  replaces Vault::check() (tests)
     * @param  ?\Closure(): void  $beforeWrite  runs under the lock, after the final etag check (tests)
     * @param  ?\Closure(string): void  $beforeRename  runs under the lock before a staged file replaces its target; gets the file name (tests)
     */
    public function __construct(
        private Vault $vault,
        private ?\Closure $checker = null,
        private ?\Closure $beforeWrite = null,
        private ?\Closure $beforeRename = null,
    ) {}

    /**
     * @param  array<string, ?string>  $etags  file name => sha256 of the content read (null: the file did not exist)
     *
     * @throws SaveConflict
     * @throws VaultException
     */
    public function preview(array $etags, ChangeSet $changes): PreviewResult
    {
        [$rendered, $problems, $new] = $this->render($etags, $changes);
        $files = [];

        foreach ($rendered as $file) {
            $files[] = ['file' => $file['file'], 'diff' => LineDiff::unified($file['file'], $file['old'], $file['new'], created: ! $file['existed'])];
        }

        return new PreviewResult($files, $problems, $new);
    }

    /**
     * @param  array<string, ?string>  $etags
     *
     * @throws SaveConflict
     * @throws SaveRejected when the result does not pass Vault::check() (nothing is written then)
     * @throws VaultException
     */
    public function save(array $etags, ChangeSet $changes): SaveResult
    {
        $lock = VaultLock::acquire($this->vault->directory());

        try {
            [$rendered, , $new] = $this->render($etags, $changes);

            if ($new !== []) {
                throw new SaveRejected($new);
            }

            $this->assertEtags($etags, array_column($rendered, 'file')); // again, right before writing
            ($this->beforeWrite)?->__invoke();
            $this->writeAll($rendered);
        } finally {
            $lock->release();
        }

        return new SaveResult(array_column($rendered, 'file'));
    }

    /**
     * All files or none: stages everything, then renames one by one and puts the previous content back when a rename fails.
     *
     * @param  list<array{file: string, path: string, old: string, new: string, existed: bool}>  $rendered
     */
    private function writeAll(array $rendered): void
    {
        $staged = [];

        try {
            foreach ($rendered as $file) {
                $staged[$file['path']] = AtomicFile::stage($file['path'], $file['new'], $file['existed'] ? null : 0644);
            }
        } catch (\Throwable) {
            array_map(AtomicFile::discard(...), $staged);

            throw new VaultException('Vault: cannot write the files; nothing was saved.');
        }

        $replaced = [];

        try {
            foreach ($rendered as $file) {
                ($this->beforeRename)?->__invoke($file['file']);
                AtomicFile::commit($staged[$file['path']], $file['path']);
                unset($staged[$file['path']]);
                $replaced[] = $file;
            }
        } catch (\Throwable) {
            array_map(AtomicFile::discard(...), $staged);
            $failed = false;

            foreach (array_reverse($replaced) as $file) {
                try {
                    if ($file['existed']) {
                        AtomicFile::write($file['path'], $file['old']);
                    } elseif (! unlink($file['path'])) {
                        $failed = true;
                    }
                } catch (\Throwable) {
                    $failed = true;
                }
            }

            throw new VaultException($failed
                ? 'Vault: saving failed and some files could not be restored; check the vault files.'
                : 'Vault: cannot write the files; nothing was saved.');
        }
    }

    /**
     * The value and note edits of every file first (a new key goes to its canonical slot), then, with a structure operation, every
     * layer rendered by the StructureWriter on that result: the writer sees the keys the request adds, removes or disables.
     *
     * @param  array<string, ?string>  $etags
     * @return array{0: list<array{file: string, path: string, old: string, new: string, existed: bool}>, 1: list<string>, 2: list<string>} rendered files, all problems of the result, problems that are not in the vault as it is now
     */
    private function render(array $etags, ChangeSet $changes): array
    {
        if (array_key_exists(self::RETIRED_LAYOUT_FILE, $etags)) {
            throw new VaultException('Vault: layout.json is no longer used; send the etags of the layer files.');
        }

        $groups = [];

        foreach ($changes as $change) {
            $groups[$change->path][] = $change;
        }

        $files = array_map(static fn (Change $c): string => $c->file, $changes->all());
        $layout = $changes->layout();
        $structure = LayerStructure::read($this->vault);

        if ($layout !== null) {
            if (! $structure->writable()) {
                throw new VaultException('Vault: the structure is read-only: '.$structure->reason());
            }
            $files = [...$files, ...$structure->files(), basename($this->vault->defaultPath())];
        }
        $this->assertEtags($etags, array_values(array_unique($files)), true);

        $canonical = self::canonical($layout !== null ? $layout->document : $structure->document());
        $editor = new VaultFileEditor;
        $rendered = [];

        foreach ($groups as $path => $group) {
            $path = (string) $path;

            if (is_link($path)) {
                throw new VaultException(sprintf('Vault: %s is a symbolic link; edit it by hand.', basename($path)));
            }
            $old = is_file($path) ? (string) file_get_contents($path) : '';
            $new = $editor->renderEdits($path, $this->edits($path, $group, $canonical));

            if ($new !== $old) {
                $rendered[$path] = ['file' => basename($path), 'path' => $path, 'old' => $old, 'new' => $new, 'existed' => is_file($path)];
            }
        }

        if ($layout !== null) {
            $rendered = $this->renderStructure($layout->document, $structure, $rendered);
        }

        $rendered = array_values($rendered);
        $problems = $this->checkResult($rendered);

        return [$rendered, $problems, array_values(array_diff($problems, $this->checkResult([])))];
    }

    /**
     * Every layer (default.env included, created when missing) rendered for the document, on top of the edits of the same request.
     * The result must have no structure drift.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, array{file: string, path: string, old: string, new: string, existed: bool}>  $rendered  by path
     * @return array<string, array{file: string, path: string, old: string, new: string, existed: bool}>
     */
    private function renderStructure(array $document, VaultStructure $structure, array $rendered): array
    {
        $writer = new StructureWriter;
        $default = $this->vault->defaultPath();
        $paths = array_values(array_unique([$default, ...VaultStructure::layerPaths($this->vault)]));
        $documents = [];

        foreach ($paths as $path) {
            if (is_link($path)) {
                throw new VaultException(sprintf('Vault: %s is a symbolic link; edit it by hand.', basename($path)));
            }
            $existed = is_file($path);
            $old = $rendered[$path]['old'] ?? ($existed ? (string) file_get_contents($path) : '');
            $base = $rendered[$path]['new'] ?? $old;
            $new = $writer->render(LayerDocument::parse(basename($path), $base), $document, $structure->descriptions(), $structure->unassigned());
            $documents[basename($path)] = LayerDocument::parse(basename($path), $new);

            if ($new !== $old || ! $existed) {
                $rendered[$path] = ['file' => basename($path), 'path' => $path, 'old' => $old, 'new' => $new, 'existed' => $existed];
            } else {
                unset($rendered[$path]);
            }
        }

        $drift = VaultStructure::fromDocuments($documents)->drift();

        if ($drift !== []) {
            throw new VaultException(sprintf('Vault: the layers would still differ in structure after saving (%s); nothing was saved.', $drift[0]));
        }

        return $rendered;
    }

    /**
     * The groups of a structure document in file order (Unassigned first, then every section followed by its subsections) and where
     * its keys are.
     *
     * @param  array<string, mixed>  $document
     * @return array{groups: list<array{section: ?string, subsection: ?string, note: ?string, keys: list<string>, items: list<array{0: string, 1: ?string, 2: ?string}>}>, keys: array<string, array{group: int, description: ?string}>}
     */
    private static function canonical(array $document): array
    {
        $groups = [['section' => null, 'subsection' => null, 'note' => null, 'keys' => [], 'items' => []]];
        $keys = [];
        $add = static function (int $group, array $item) use (&$groups, &$keys): void {
            if (isset($item['key'])) {
                $groups[$group]['keys'][] = $item['key'];
                $groups[$group]['items'][] = ['k', $item['key'], null];
                $keys[$item['key']] = ['group' => $group, 'description' => $item['description'] ?? null];
            } elseif (isset($item['heading'])) {
                $groups[$group]['items'][] = ['h', $item['heading'], $item['note'] ?? null];
            } else {
                $groups[$group]['items'][] = ['s', null, null];
            }
        };

        foreach ($document['sections'] ?? [] as $section) {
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

        return ['groups' => $groups, 'keys' => $keys];
    }

    /**
     * @param  array<string, ?string>  $etags
     * @param  list<string>  $files
     */
    private function assertEtags(array $etags, array $files, bool $requireAll = false): void
    {
        $conflicts = [];
        $directory = $this->vault->directory();

        foreach ($files as $file) {
            if (! array_key_exists($file, $etags)) {
                if ($requireAll) {
                    throw new VaultException(sprintf('Vault: the etag of %s is missing.', $file));
                }

                continue;
            }
            $path = $directory.'/'.$file;
            clearstatcache(true, $path);
            $current = is_file($path) ? hash('sha256', (string) file_get_contents($path)) : null;

            if ($current !== $etags[$file]) {
                $conflicts[] = $file;
            }
        }

        if ($conflicts !== []) {
            throw new SaveConflict($conflicts);
        }
    }

    /**
     * @param  list<Change>  $group  changes of one file, in order
     * @param  array{groups: list<array{section: ?string, subsection: ?string, note: ?string, keys: list<string>, items: list<array{0: string, 1: ?string, 2: ?string}>}>, keys: array<string, array{group: int, description: ?string}>}  $canonical
     * @return list<LayerEdit>
     */
    private function edits(string $path, array $group, array $canonical): array
    {
        $document = LayerDocument::read($path);
        $sections = $document->sections();
        $defined = array_map(static fn ($entry): string => $entry->name, $document->entries());
        $edits = [];
        $notes = []; // note edits go last, so a key added in the same save is already there
        $removed = array_map(static fn (Change $change): string => $change->name, array_filter($group, static fn (Change $change): bool => $change->op === Change::REMOVE));

        foreach ($group as $change) {
            if ($change->op === Change::COMMENT && in_array($change->name, $removed, true)) {
                throw new VaultException(sprintf('Vault: %s is removed and commented in one save.', $change->name));
            }
        }
        // entries before the first section header, in file order: new keys without a section go after the last of them
        $top = array_values(array_map(
            static fn ($entry): string => $entry->name,
            array_filter($document->entries(), static fn ($entry): bool => $entry->section === null),
        ));
        $slots = $document->structureReason() === null ? $this->slots($document, $canonical) : null;

        foreach ($group as $change) {
            $stateEdit = match ($change->op) {
                Change::DISABLE => new DisableKey($change->name),
                Change::ENABLE => new EnableKey($change->name),
                Change::REMOVE_DISABLED => new RemoveDisabled($change->name),
                Change::CONVERT_COMMENTED => new ConvertCommentedKey($change->name),
                default => null,
            };
            if ($stateEdit !== null) {
                $edits[] = $stateEdit;
                if ($change->op === Change::DISABLE) {
                    $top = array_values(array_diff($top, [$change->name]));
                    $defined = array_values(array_diff($defined, [$change->name]));
                } elseif ($change->op === Change::ENABLE) {
                    $defined[] = $change->name;
                } elseif ($change->op === Change::REMOVE_DISABLED) {
                    $slots?->forget($change->name);
                }

                continue;
            }

            if ($change->op === Change::REMOVE) {
                $edits[] = new RemoveKey($change->name, true);
                $top = array_values(array_diff($top, [$change->name]));
                $defined = array_values(array_diff($defined, [$change->name]));
                $slots?->forget($change->name);

                continue;
            }

            if ($change->op === Change::COMMENT) {
                $notes[] = new SetNote($change->name, $change->comment);

                continue;
            }

            if ($change->op === Change::ADD_SECTION) {
                $edits[] = new AddSection($change->name, $change->before);
                $sections[] = $change->name;

                continue;
            }

            if ($change->op === Change::REMOVE_SECTION) {
                $edits[] = new RemoveSection($change->name);
                $sections = array_values(array_diff($sections, [$change->name]));

                continue;
            }

            $position = null;
            $description = null;

            if (! in_array($change->name, $defined, true)) {
                $placed = $slots?->place($change->name);

                if ($placed !== null) {
                    [$before, $position, $description] = $placed;
                    array_push($edits, ...$before);
                } elseif ($change->after !== null) {
                    $position = Position::after($change->after);
                    $anchor = array_search($change->after, $top, true);

                    if ($anchor !== false) {
                        array_splice($top, $anchor + 1, 0, [$change->name]);
                    }
                } elseif ($change->section !== null) {
                    if (! in_array($change->section, $sections, true)) {
                        $edits[] = new AddSection($change->section);
                        $sections[] = $change->section;
                    }
                    $position = Position::inSection($change->section);
                } elseif ($top !== []) {
                    $position = Position::after($top[array_key_last($top)]);
                    $top[] = $change->name;
                } elseif ($sections !== []) {
                    $position = Position::start(); // before the first section header, so the key stays outside the sections
                    $top[] = $change->name;
                } else {
                    $position = Position::end();
                    $top[] = $change->name; // later unsectioned keys go after this one
                }
            }
            $defined[] = $change->name;

            $edits[] = $change->mode === Change::SECRET
                ? new SetValue($change->name, $this->vault->encrypt((string) $change->env, $change->name, $change->value), ValueMode::Ciphertext, $position)
                : new SetValue($change->name, $change->value, $change->mode === Change::EXPRESSION ? ValueMode::Expression : ValueMode::Literal, $position);

            if ($description !== null) {
                $edits[] = new SetDescription($change->name, $description);
            }
        }

        return [...$edits, ...$notes];
    }

    /**
     * Where the keys a save adds to one layer file go: their canonical slot, see {@see NewKeySlots}.
     *
     * @param  array{groups: list<array{section: ?string, subsection: ?string, note: ?string, keys: list<string>, items: list<array{0: string, 1: ?string, 2: ?string}>}>, keys: array<string, array{group: int, description: ?string}>}  $canonical
     */
    private function slots(LayerDocument $document, array $canonical): NewKeySlots
    {
        return new NewKeySlots($document, $canonical);
    }

    /**
     * @param  list<array{file: string, path: string, old: string, new: string}>  $rendered
     * @return list<string>
     */
    private function checkResult(array $rendered): array
    {
        $tmp = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(8));

        if (! mkdir($tmp, 0700)) {
            throw new \RuntimeException('cannot create a temporary directory');
        }

        try {
            $source = $this->vault->directory();

            // the same inputs for the check before and after the edits: symbolic links to layer files are skipped,
            // .gitignore is copied by content (it is not vault data), so a link there does not look like missing patterns
            foreach (glob($source.'/*.env') ?: [] as $file) {
                if (is_file($file) && ! is_link($file)) {
                    $this->copy($file, $tmp.'/'.basename($file));
                }
            }

            // public keys are not secret and Vault::encrypt() reads them through links: copied by content, like .gitignore
            foreach (glob($source.'/*.public.key') ?: [] as $file) {
                if (is_file($file)) {
                    $this->copy($file, $tmp.'/'.basename($file));
                }
            }

            if (is_file($source.'/.gitignore')) {
                $this->copy($source.'/.gitignore', $tmp.'/.gitignore');
            }

            // the vault config (public prefixes and references), so both checks judge by the same settings
            if (is_file($source.'/'.Vault::CONFIG_FILE)) {
                $this->copy($source.'/'.Vault::CONFIG_FILE, $tmp.'/'.Vault::CONFIG_FILE);
            }

            foreach ($rendered as $file) {
                file_put_contents($tmp.'/'.$file['file'], $file['new']);
                chmod($tmp.'/'.$file['file'], 0600);
            }

            return $this->check(new Vault($tmp));
        } finally {
            foreach (scandir($tmp) ?: [] as $name) {
                if ($name !== '.' && $name !== '..' && is_file($tmp.'/'.$name)) {
                    unlink($tmp.'/'.$name);
                }
            }
            rmdir($tmp);
        }
    }

    /** @return list<string> */
    private function check(Vault $vault): array
    {
        return $this->checker !== null ? ($this->checker)($vault) : $vault->check();
    }

    private function copy(string $from, string $to): void
    {
        if (! copy($from, $to)) {
            throw new \RuntimeException('cannot copy a vault file');
        }
        chmod($to, 0600);
    }
}
