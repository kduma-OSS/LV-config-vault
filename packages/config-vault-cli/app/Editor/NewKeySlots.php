<?php

declare(strict_types=1);

namespace App\Editor;

use KDuma\ConfigVault\Layer\AddGroup;
use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerEdit;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\VaultException;

/**
 * The canonical slot of a key that a save adds to a layer file: right after the nearest preceding key of its group that the file
 * has, else at the start of the group, whose header (and the header of its section) is created as a banner with the note when the
 * file lacks it. The shared description comes along. Keys that exist never move.
 */
final class NewKeySlots
{
    /** @var array<int, true> canonical group index => the file has its header (the Unassigned group always) */
    private array $headers = [0 => true];

    /** @var array<int, list<string>> canonical group index => keys the file has in that group */
    private array $present = [];

    /** @var array<string, true> every key the file has, active or parked */
    private array $all = [];

    /**
     * @param  array{groups: list<array{section: ?string, subsection: ?string, note: ?string, keys: list<string>}>, keys: array<string, array{group: int, description: ?string}>}  $canonical
     */
    public function __construct(LayerDocument $document, private readonly array $canonical)
    {
        foreach ($document->groups() as $group) {
            $index = $this->index($group->section, $group->subsection);

            if ($index !== null && $group->headerStart !== null) {
                $this->headers[$index] = true;
            }

            foreach ($group->blocks as $block) {
                $this->all[$block->key] = true;

                if ($index !== null) {
                    $this->present[$index][] = $block->key;
                }
            }
        }
    }

    public function forget(string $key): void
    {
        unset($this->all[$key]);

        foreach ($this->present as $index => $keys) {
            $this->present[$index] = array_values(array_diff($keys, [$key]));
        }
    }

    /**
     * @return ?array{0: list<LayerEdit>, 1: Position, 2: ?string} the edits to run first, where the value goes and the description to put above it; null when the key is not part of the structure
     */
    public function place(string $key): ?array
    {
        $info = $this->canonical['keys'][$key] ?? null;

        if ($info === null) {
            return null;
        }

        if (isset($this->all[$key])) { // parked in this file: the active definition goes next to it, the description is there already
            return [[], Position::after($key), null];
        }

        $groups = $this->canonical['groups'];
        $index = $info['group'];
        $group = $groups[$index];
        $before = array_slice($group['keys'], 0, (int) array_search($key, $group['keys'], true));
        $edits = [];
        $previous = array_find(array_reverse($before), fn (string $other): bool => in_array($other, $this->present[$index] ?? [], true));

        if ($previous !== null) {
            $position = Position::after($previous);
        } elseif ($index === 0) {
            $position = Position::start();
        } else {
            $section = $index;

            while ($groups[$section]['subsection'] !== null) { // the header of the section comes first
                $section--;
            }

            foreach (array_unique([$section, $index]) as $target) {
                if (isset($this->headers[$target])) {
                    continue;
                }
                $follows = null;

                for ($i = $target - 1; $i >= 1; $i--) {
                    if (isset($this->headers[$i])) {
                        $follows = $groups[$i];

                        break;
                    }
                }
                $edits[] = new AddGroup((string) $groups[$target]['section'], $groups[$target]['subsection'], $groups[$target]['note'], $follows['section'] ?? null, $follows['subsection'] ?? null);
                $this->headers[$target] = true;
            }
            $position = Position::startOfGroup((string) $group['section'], $group['subsection']);
        }

        $this->present[$index][] = $key;
        $this->all[$key] = true;

        try {
            $description = CommentText::description($info['description']);
        } catch (VaultException) {
            $description = null; // a description that cannot be written is left out, the value is saved
        }

        return [$edits, $position, $description];
    }

    private function index(?string $section, ?string $subsection): ?int
    {
        if ($section === null) {
            return 0;
        }

        foreach ($this->canonical['groups'] as $index => $group) {
            if ($index > 0 && $group['section'] === $section && $group['subsection'] === $subsection) {
                return $index;
            }
        }

        return null;
    }
}
