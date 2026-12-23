<?php

declare(strict_types=1);

use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Providers\GMI\Maps\ToolChoiceMap;
use Prism\Prism\Providers\GMI\Maps\ToolMap;
use Prism\Prism\Tool;

it('maps tools', function (): void {
    $tool = (new Tool)
        ->as('search')
        ->for('Searching the web')
        ->withStringParameter('query', 'the detailed search query')
        ->using(fn (): string => '[Search results]');

    expect(ToolMap::map([$tool]))->toBe([[
        'type' => 'function',
        'function' => [
            'name' => $tool->name(),
            'description' => $tool->description(),
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'description' => 'the detailed search query',
                        'type' => 'string',
                    ],
                ],
                'required' => $tool->requiredParameters(),
            ],
        ],
    ]]);
});

it('maps tool choice', function (): void {
    expect(ToolChoiceMap::map(null))->toBeNull();
    expect(ToolChoiceMap::map(ToolChoice::Auto))->toBe('auto');
    expect(ToolChoiceMap::map('search'))->toBe([
        'type' => 'function',
        'function' => ['name' => 'search'],
    ]);
});
