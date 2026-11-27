<?php

declare(strict_types=1);
use App\Providers\AppServiceProvider;

return [
    'name' => 'config-vault',

    // Written by bin/build-cli-package (gitignored); "dev" when running from a checkout.
    'version' => is_file($file = __DIR__.'/../VERSION') ? trim((string) file_get_contents($file)) : 'dev',

    'env' => 'production',

    'providers' => [
        AppServiceProvider::class,
    ],
];
