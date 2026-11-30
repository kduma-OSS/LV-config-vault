#!/usr/bin/env php
<?php

// Box's generated stub plus one case. A native binary (static-php-cli micro.sfx + this PHAR) hides its runtime in front of the
// PHAR only for files opened by exactly its own path. Started through a Windows 8.3 short path (C:\Users\RUNNER~1\...), PHP and
// the phar extension use the long path and read the runtime as the PHAR ("truncated manifest header"): start again by the long path.
// The guard CONFIG_VAULT_LONG_PATH is for the second process only: it is read and removed at once (getenv, $_SERVER and $_ENV, which
// Symfony Process builds the environment of children from), so a config-vault started by the application through a short path
// re-executes itself again.
if (function_exists('micro_get_self_filename') && PHP_OS_FAMILY === 'Windows') {
    $guard = getenv('CONFIG_VAULT_LONG_PATH') !== false;
    putenv('CONFIG_VAULT_LONG_PATH');
    unset($_SERVER['CONFIG_VAULT_LONG_PATH'], $_ENV['CONFIG_VAULT_LONG_PATH']);

    $self = micro_get_self_filename();
    $long = realpath($self);

    if (! $guard && is_string($long) && $long !== $self) {
        // the guard goes to this child only: once, never loops
        $process = proc_open([$long, ...array_slice($_SERVER['argv'], 1)], [STDIN, STDOUT, STDERR], $pipes, null, [...getenv(), 'CONFIG_VAULT_LONG_PATH' => '1']);

        exit($process === false ? 1 : proc_close($process));
    }

    unset($guard, $self, $long, $process, $pipes); // the application shares this global scope
}

Phar::mapPhar('config-vault.phar');

require 'phar://config-vault.phar/.box/bin/check-requirements.php';

$_SERVER['SCRIPT_FILENAME'] = 'phar://config-vault.phar/config-vault';
require 'phar://config-vault.phar/config-vault';

__HALT_COMPILER(); ?>
