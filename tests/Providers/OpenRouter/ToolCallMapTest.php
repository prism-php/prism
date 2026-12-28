<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool as PrismTool;

beforeEach(function (): void {
    config()->set('prism.providers.openrouter.api_key', 'sk-or-1234');
});

function fakeOpenRouterToolCall(array $function): void
{
    Http::preventStrayRequests();

    Http::fake([
        '*' => Http::sequence()
            ->push([
                'id' => 'gen-1',
                'model' => 'openai/gpt-4-turbo',
                'choices' => [[
                    'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'weather', ...$function],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'id' => 'gen-2',
                'model' => 'openai/gpt-4-turbo',
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => '{"answer":"Sunny"}'],
                ]],
            ]),
    ]);
}

function runOpenRouterToolCall(string $mode, PrismTool $tool): TextResponse|StructuredResponse
{
    if ($mode === 'structured') {
        return Prism::structured()
            ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
            ->withSchema(new ObjectSchema('output', 'The output', [new StringSchema('answer', 'The answer')], ['answer']))
            ->withPrompt('What is the weather?')
            ->withTools([$tool])
            ->withMaxSteps(2)
            ->asStructured();
    }

    return Prism::text()
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withPrompt('What is the weather?')
        ->withTools([$tool])
        ->withMaxSteps(2)
        ->asText();
}

it('runs the tool with the decoded arguments', function (string $mode, string|array $arguments, string $city): void {
    fakeOpenRouterToolCall(['arguments' => $arguments]);

    $cities = [];
    $tool = Tool::as('weather')
        ->for('Get the weather')
        ->withStringParameter('city', 'The city')
        ->using(function (string $city) use (&$cities): string {
            $cities[] = $city;

            return 'Sunny';
        });

    $response = runOpenRouterToolCall($mode, $tool);

    expect($cities)->toBe([$city])
        ->and($response->steps[0]->toolCalls[0]->arguments())->toBe(['city' => $city]);
})->with(['text', 'structured'])->with([
    'a JSON object' => ['{"city":"Detroit"}', 'Detroit'],
    'a double-encoded JSON object' => ['"{\"city\":\"Detroit\"}"', 'Detroit'],
    'an already decoded object' => [['city' => 'Detroit'], 'Detroit'],
    'a raw newline inside a string' => ["{\"city\":\"Detroit\nMichigan\"}", "Detroit\nMichigan"],
]);

it('sends the model a tool result it can recover from when the arguments are invalid JSON', function (string $mode, string $arguments): void {
    fakeOpenRouterToolCall(['arguments' => $arguments]);

    $calls = 0;
    $tool = Tool::as('weather')
        ->for('Get the weather')
        ->withStringParameter('city', 'The city')
        ->using(function (string $city) use (&$calls): string {
            $calls++;

            return 'Sunny';
        });

    $response = runOpenRouterToolCall($mode, $tool);

    expect($response->text)->toBe('{"answer":"Sunny"}')
        ->and($calls)->toBe(0);

    Http::assertSentCount(2);

    [$assistant, $toolResult] = array_slice(Http::recorded()[1][0]->data()['messages'], -2);

    expect(json_decode((string) $assistant['tool_calls'][0]['function']['arguments'], true))->toBe(['raw' => $arguments])
        ->and($toolResult['role'])->toBe('tool')
        ->and($toolResult['tool_call_id'])->toBe('call_1')
        ->and($toolResult['content'])->toContain('Parameter validation error');
})->with(['text', 'structured'])->with([
    'truncated JSON' => ['{"city":'],
    'a JSON string that does not contain JSON' => ['"Detroit"'],
]);

it('calls the tool without arguments when the model sends none', function (string $mode, array $function): void {
    fakeOpenRouterToolCall($function);

    $received = [];
    $tool = Tool::as('weather')
        ->for('Get the weather')
        ->using(function (...$arguments) use (&$received): string {
            $received[] = $arguments;

            return 'Sunny';
        });

    $response = runOpenRouterToolCall($mode, $tool);

    expect($received)->toBe([[]])
        ->and($response->text)->toBe('{"answer":"Sunny"}');
})->with(['text', 'structured'])->with([
    'an empty string' => [['arguments' => '']],
    'whitespace' => [['arguments' => " \n"]],
    'a null value' => [['arguments' => null]],
    'a JSON null' => [['arguments' => 'null']],
    'no arguments key' => [[]],
    'a bare number' => [['arguments' => '42']],
]);
