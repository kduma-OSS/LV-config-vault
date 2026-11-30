#!/usr/bin/env php
<?php

// Box's generated stub plus one case. A native binary (static-php-cli micro.sfx + this PHAR) hides its runtime in front of the
// PHAR only for files opened by exactly its own path. Started through a Windows 8.3 short path (C:\Users\RUNNER~1\...), PHP and
// the phar extension use the long path and read the runtime as the PHAR ("truncated manifest header"): start again by the long path.
if (function_exists('micro_get_self_filename') && PHP_OS_FAMILY === 'Windows' && getenv('CONFIG_VAULT_LONG_PATH') === false) {
    $self = micro_get_self_filename();
    $long = realpath($self);

    if (is_string($long) && $long !== $self) {
        putenv('CONFIG_VAULT_LONG_PATH=1'); // once: never loops
        $process = proc_open([$long, ...array_slice($_SERVER['argv'], 1)], [STDIN, STDOUT, STDERR], $pipes);

        exit($process === false ? 1 : proc_close($process));
    }
}

Phar::mapPhar('config-vault.phar');

require 'phar://config-vault.phar/.box/bin/check-requirements.php';

$_SERVER['SCRIPT_FILENAME'] = 'phar://config-vault.phar/config-vault';
require 'phar://config-vault.phar/config-vault';

__HALT_COMPILER(); ?>
