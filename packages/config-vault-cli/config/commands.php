<?php

declare(strict_types=1);

use App\Commands\AccessCommand;
use App\Commands\CheckCommand;
use App\Commands\CommentCommand;
use App\Commands\DisableCommand;
use App\Commands\EditCommand;
use App\Commands\EnableCommand;
use App\Commands\ExportCommand;
use App\Commands\KeysCommand;
use App\Commands\RemoveCommand;
use App\Commands\SetCommand;
use App\Commands\ShowCommand;
use App\Commands\SignCommand;
use App\Commands\TuiCommand;
use App\Commands\VerifyCommand;
use App\Commands\YubikeyCommand;
use Illuminate\Foundation\Console\ConfigPublishCommand;
use LaravelZero\Framework\Commands;
use NunoMaduro\Collision\Adapters\Laravel\Commands\TestCommand;
use Symfony\Component\Console\Command\ListCommand;

return [
    'default' => ListCommand::class,

    // Nothing is discovered: the commands are listed explicitly.
    'paths' => [],

    'add' => [
        AccessCommand::class,
        KeysCommand::class,
        SetCommand::class,
        CommentCommand::class,
        EnableCommand::class,
        DisableCommand::class,
        RemoveCommand::class,
        ShowCommand::class,
        ExportCommand::class,
        CheckCommand::class,
        SignCommand::class,
        VerifyCommand::class,
        EditCommand::class,
        TuiCommand::class,
        YubikeyCommand::class,
    ],

    'hidden' => [],

    // Laravel Zero's development commands make no sense in a vault tool (and write to the application directory).
    'remove' => [
        Commands\BuildCommand::class,
        Commands\RenameCommand::class,
        Commands\MakeCommand::class,
        Commands\InstallCommand::class,
        Commands\StubPublishCommand::class,
        Commands\TestMakeCommand::class,
        ConfigPublishCommand::class,
        TestCommand::class,
    ],
];
