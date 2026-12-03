<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

class DisableCommand extends ToggleKeyCommand
{
    #[\Override]
    protected $signature = 'vault:disable {env : Environment name or default} {key : Variable name} {--variant= : Server variant layer} {--everywhere : All layers of the environment}';

    #[\Override]
    protected $description = 'Disable a variable in a config vault layer';

    #[\Override]
    protected function enabling(): bool
    {
        return false;
    }
}
