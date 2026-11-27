<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Layer\CommentText;

class CommentCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:comment {env : Environment name} {key : Variable name} {comment? : The comment (public text, never put secrets in it); omitted or empty removes it} {--variant= : Server variant layer}';

    #[\Override]
    protected $description = 'Set, change or remove the comment of a variable (the value is not touched, no private key needed)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $name = (string) $this->argument('key');
        $comment = $this->argument('comment');
        $comment = is_string($comment) ? $comment : null;

        $path = $this->writer()->comment($env, $name, $this->variantOption(), $comment);

        $this->components->info(sprintf('Comment on %s %s in %s.', $name, CommentText::prepare($comment) === null ? 'removed' : 'set', basename($path)));

        return self::SUCCESS;
    }
}
