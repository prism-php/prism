<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Prism\Prism\Facades\Tool as ToolFacade;
use Prism\Prism\Tool;

/**
 * @return array<int, array{page: string, code: string, imports: array<string, string>}>
 */
function documentedExamples(): array
{
    $docs = dirname(__DIR__, 2).'/docs';
    $pages = [...File::glob("{$docs}/*.md"), ...File::glob("{$docs}/[!.]*/*.md")];

    return collect($pages)
        ->reject(fn (string $page): bool => str_contains($page, '/node_modules/'))
        ->flatMap(fn (string $page) => Str::matchAll('/^[ \t]*```php\b[^\n]*\n(.*?)^[ \t]*```/ms', File::get($page))
            ->map(fn (string $code): array => [
                'page' => Str::after($page, "{$docs}/"),
                'code' => $code,
                'imports' => Str::matchAll('/^\s*use (Prism\\\\Prism\\\\[\w\\\\]+);/m', $code)
                    ->mapWithKeys(fn (string $class): array => [class_basename($class) => $class])
                    ->all(),
            ]))
        ->all();
}

/**
 * @return array<int, array{class: string, method: string, page: string}>
 */
function documentedStaticCalls(): array
{
    $calls = [];

    foreach (documentedExamples() as $example) {
        preg_match_all('/(?<![\w\\\\])(\w+)::(\w+)\s*\(/', $example['code'], $matches, PREG_SET_ORDER);

        foreach ($matches as [, $name, $method]) {
            if (isset($example['imports'][$name])) {
                $calls[] = ['class' => $example['imports'][$name], 'method' => $method, 'page' => $example['page']];
            }
        }
    }

    return $calls;
}

function canCallStatically(string $class, string $method): bool
{
    // __callStatic() makes is_callable() true for any method, so ask the class it forwards to.
    return match (true) {
        $class === ToolFacade::class => method_exists(Tool::class, $method),
        is_subclass_of($class, Facade::class) => method_exists($class, $method) || method_exists($class::getFacadeRoot(), $method),
        default => is_callable([$class, $method]),
    };
}

it('finds examples to check', function (): void {
    expect(count(documentedStaticCalls()))->toBeGreaterThan(200);
});

it('imports only classes that exist', function (): void {
    $missing = collect(documentedExamples())
        ->flatMap(fn (array $example) => collect($example['imports'])
            ->reject(fn (string $class): bool => class_exists($class) || interface_exists($class) || trait_exists($class))
            ->map(fn (string $class): string => "{$example['page']}: {$class}"))
        ->unique()->values()->all();

    expect($missing)->toBe([]);
});

it('calls only static methods that exist', function (): void {
    $missing = collect(documentedStaticCalls())
        ->filter(fn (array $call): bool => class_exists($call['class']))
        ->reject(fn (array $call): bool => canCallStatically($call['class'], $call['method']))
        ->map(fn (array $call): string => "{$call['page']}: {$call['class']}::{$call['method']}()")
        ->unique()->values()->all();

    expect($missing)->toBe([]);
});
