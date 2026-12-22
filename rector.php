<?php

declare(strict_types=1);

use Prism\Dev\Rectors\ReorderMethodsRector;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Set\ValueObject\SetList;

return RectorConfig::configure()
    ->withParallel()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/tests',
    ])
    ->withRules([
        ReorderMethodsRector::class,
    ])
    // Media names Guzzle 8's CurlVersion by string on purpose: the class does
    // not exist on Guzzle 7, which the package also supports.
    ->withSkip([
        StringClassNameToClassConstantRector::class => [__DIR__.'/src/ValueObjects/Media/Media.php'],
    ])
    ->withSets([
        LevelSetList::UP_TO_PHP_82,
        SetList::CODE_QUALITY,
        SetList::DEAD_CODE,
        SetList::EARLY_RETURN,
        SetList::TYPE_DECLARATION,
        SetList::PRIVATIZATION,
    ]);
