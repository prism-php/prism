<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Exceptions\PrismProviderUnresolved;
use Prism\Prism\Exceptions\PrismStepRefused;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;

// Every refusal the replay checks make carries a stable code: a caller (and a
// harness recovering a session) tells refusals apart by code, never by
// message. The classes are enumerated from what the checks throw, read from
// their source, so a refusal added later without a code fails here.

/** @return list<string> every exception class the replay checks throw */
function refusalCodeClasses(): array
{
    $root = dirname(__DIR__, 2).'/src';
    $files = [
        ...glob("{$root}/Support/Replay*.php"),
        "{$root}/Support/ToolCallIds.php",
        "{$root}/Support/StoredCitations.php",
        "{$root}/ValueObjects/ToolCall.php",
        ...glob("{$root}/Providers/*/Maps/*.php"),
    ];
    $classes = [];

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);

        preg_match_all('/throw new (Prism[A-Za-z]+)\(/', $source, $direct);
        preg_match_all('/throw PrismException::([a-zA-Z]+)\(/', $source, $factories);

        foreach ($direct[1] as $class) {
            // A bare PrismException in a mapper is a request the provider's
            // API cannot express (a system message where it takes none), not a
            // replay check, and predates them.
            if ($class !== 'PrismException') {
                $classes[] = "Prism\\Prism\\Exceptions\\{$class}";
            }
        }

        foreach ($factories[1] as $factory) {
            $parameters = (new ReflectionMethod(PrismException::class, $factory))->getParameters();
            $arguments = array_map(fn (ReflectionParameter $p): mixed => $p->getType()?->getName() === Throwable::class ? new RuntimeException('x') : 'x', $parameters);
            $classes[] = PrismException::$factory(...$arguments)::class;
        }
    }

    foreach (glob("{$root}/Exceptions/*.php") as $file) {
        $name = basename($file, '.php');

        if (preg_match('/Unresolved|Duplicate|InvalidToolCall|Malformed|StoredContent|StepRefused/', $name) === 1) {
            $classes[] = "Prism\\Prism\\Exceptions\\{$name}";
        }
    }

    $classes = array_values(array_unique($classes));
    sort($classes);

    return $classes;
}

it('finds the refusals the replay checks throw', function (): void {
    expect(refusalCodeClasses())->toContain(
        PrismUnresolvedToolResult::class,
        PrismDuplicateToolCallId::class,
        PrismInvalidToolCallId::class,
        PrismStepRefused::class,
        PrismStoredContentRefused::class,
        PrismProviderUnresolved::class,
    );
});

it('gives every refusal the replay checks throw a stable code of its own', function (): void {
    $codes = [];

    foreach (refusalCodeClasses() as $class) {
        expect(defined("{$class}::CODE"))->toBeTrue("{$class} has no code");

        $code = constant("{$class}::CODE");
        $instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        expect($code)->toBeString()->toMatch('/\A[a-z]+(_[a-z]+)*\z/', "{$class} has no stable code")
            ->and($instance->code())->toBe($code);
        $codes[$class] = $code;
    }

    expect(count(array_unique($codes)))->toBe(count($codes), 'two refusals share a code: '.json_encode($codes));
});

it('refuses with a code a stored call whose arguments cannot be read when no result answers it', function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $code = null;

    try {
        Prism::text()->using('anthropic', 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('c1', 'lookup', '{not json')]),
            new UserMessage('next'),
        ])->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    expect($code)->toBe('malformed_tool_call_arguments');
    Http::assertNothingSent();
});
