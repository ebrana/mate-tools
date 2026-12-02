<?php

declare(strict_types=1);

use Ebrana\CsFixerConfig\Config;
use PhpCsFixer\Finder;

$finder = (new Finder())
    ->in([
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/config',
        __DIR__.'/mate',
    ])
    ->name('*.php');

return Config::create($finder)->setCacheFile(__DIR__.'/.php-cs-fixer.cache');
