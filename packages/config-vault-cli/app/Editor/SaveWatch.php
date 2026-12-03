<?php

declare(strict_types=1);

namespace App\Editor;

/**
 * What a save tells the signing session while it holds the vault lock: the files it is about to write (the state before them is
 * read now) and the files it wrote (the state after them is read now), so that nothing another process does in between is
 * attributed to the editor. Passed to {@see SavePlan::save()} by {@see SigningSession::trackSave()}.
 */
final class SaveWatch
{
    public bool $used = false;

    /**
     * @param  \Closure(list<string>): void  $onBefore
     * @param  \Closure(list<string>): void  $onAfter
     */
    public function __construct(private readonly \Closure $onBefore, private readonly \Closure $onAfter) {}

    /** @param  list<string>  $files names of the files about to be written (under the lock, before the first write) */
    public function before(array $files): void
    {
        $this->used = true;
        ($this->onBefore)($files);
    }

    /** @param  list<string>  $files names of the files written (under the lock, after the last write) */
    public function after(array $files): void
    {
        ($this->onAfter)($files);
    }
}
