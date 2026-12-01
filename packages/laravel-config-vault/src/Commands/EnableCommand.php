<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

class EnableCommand extends ToggleKeyCommand
{
    #[\Override]
    protected $signature = 'vault:enable {env : Environment name or default} {key : Variable name} {--variant= : Server variant layer} {--everywhere : All layers of the environment}';

    #[\Override]
    protected $description = 'Enable a variable in a config vault layer';

    #[\Override]
    protected function enabling(): bool
    {
        return true;
    }
}
