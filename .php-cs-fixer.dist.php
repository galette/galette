<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in([
        __DIR__ . '/bin',
        __DIR__ . '/galette/cron',
        __DIR__ . '/galette/lib',
        __DIR__ . '/galette/webroot',
        __DIR__ . '/galette/includes',
        __DIR__ . '/galette/install',
        __DIR__ . '/stubs',
        __DIR__ . '/tests',
    ])
    ->append([
        //the only PHP file of bin/ without a .php extension, which every tool filters on
        __DIR__ . '/bin/console',
        //single files, other ones of these directories are not ours or not versioned
        __DIR__ . '/.php-cs-fixer.common.php',
        __DIR__ . '/.php-cs-fixer.dist.php',
        __DIR__ . '/composer-dependency-analyser.php',
        __DIR__ . '/rector.php',
        __DIR__ . '/galette/index.php',
        __DIR__ . '/galette/config/index.php',
        __DIR__ . '/galette/data/index.php',
        __DIR__ . '/galette/lang/index.php',
        __DIR__ . '/galette/templates/index.php',
    ])
;

/** @var PhpCsFixer\Config $config */
$config = require __DIR__ . '/.php-cs-fixer.common.php';

return $config
    ->setCacheFile(sys_get_temp_dir() . '/php-cs-fixer.galette.cache')
    ->setFinder($finder)
;
