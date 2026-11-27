<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\CommentCommand as BaseCommentCommand;

/** The `comment` command: the vault command without the `vault:` prefix. */
final class CommentCommand extends BaseCommentCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('comment');
    }
}
