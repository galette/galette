<?php

$finder = (new PhpCsFixer\Finder())
    ->in([
        __DIR__ . '/bin',
        __DIR__ . '/galette/lib',
        __DIR__ . '/galette/webroot',
        __DIR__ . '/galette/includes',
        __DIR__ . '/galette/install',
        __DIR__ . '/tests',
    ])
    //the only PHP file of bin/ without a .php extension, which every tool filters on
    ->append([__DIR__ . '/bin/console'])
;

/** @var PhpCsFixer\Config $config */
$config = require __DIR__ . '/.php-cs-fixer.common.php';

return $config
    ->setCacheFile(sys_get_temp_dir() . '/php-cs-fixer.galette.cache')
    ->setFinder($finder)
;
