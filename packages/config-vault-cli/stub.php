#!/usr/bin/env php
<?php

// Box's generated stub, except how the PHAR is opened. In a native binary (static-php-cli micro.sfx + this PHAR) micro hides
// the runtime in front of the PHAR only for a path that is exactly its own: started through a Windows 8.3 short path
// (C:\Users\RUNNER~1\...) mapPhar() opens the long one and reads the runtime as the manifest. loadPhar() with micro's own
// file name reads the PHAR the way micro sees it.
if (function_exists('micro_get_self_filename')) {
    Phar::loadPhar(micro_get_self_filename(), 'config-vault.phar');
} else {
    Phar::mapPhar('config-vault.phar');
}

require 'phar://config-vault.phar/.box/bin/check-requirements.php';

$_SERVER['SCRIPT_FILENAME'] = 'phar://config-vault.phar/config-vault';
require 'phar://config-vault.phar/config-vault';

__HALT_COMPILER(); ?>
