<?php

declare(strict_types=1);

use KDuma\LaravelConfigVault\Tests\TestCase;

// The core package (packages/config-vault) is plain Pest; the Laravel integration runs on Orchestra Testbench.
uses(TestCase::class)->in('../packages/laravel-config-vault/tests');
