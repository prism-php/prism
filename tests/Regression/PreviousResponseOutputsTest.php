<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A request continuing a stored OpenAI response with `previous_response_id`
// may carry only the outputs of that response's calls: the calls live with
// the provider. Such outputs are sent as written, two for one call as well.
// Everything else is checked as in any other request: an output with no
// call_id and stored content that does not belong to its turn are refused.

it('sends the outputs of a previous response\'s calls under their call_id', function (string $path): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $messages = [new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', 'call_1')])];
    $options = ['previous_response_id' => 'resp_1'];

    try {
        if ($path === 'text') {
            Prism::text()->using('openai', 'm')->withProviderOptions($options)->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using('openai', 'm')->withProviderOptions($options)
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using('openai', 'm')->withProviderOptions($options)->withMessages($messages)->asStream());
        }
    } catch (Throwable) {
        // The faked provider answers with an error once the request is sent.
    }

    Http::assertSentCount(1);
    $body = json_decode((string) Http::recorded()[0][0]->body(), true);
    expect($body['previous_response_id'])->toBe('resp_1')
        ->and($body['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'sunny']]);
})->with(['text', 'stream', 'structured']);

it('refuses what any request refuses while continuing a previous response', function (string $shape, string $code): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $stored = fn (array $item): AssistantMessage => new AssistantMessage('', [], ['output_items' => [$item]]);
    $messages = match ($shape) {
        'an output with no call_id' => [new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny')])],
        'an output with an empty call_id' => [new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny', '')])],
        'a call with an empty call_id' => [new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_2', 'weather', [], '')]), new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny', 'call_1')])],
        'a stored call no call of its turn makes' => [new UserMessage('go'), $stored(['type' => 'function_call', 'id' => 'fc_9', 'call_id' => 'call_9', 'name' => 'other', 'arguments' => '{}', 'status' => 'completed']), new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny', 'call_1')])],
        'a stored client tool result' => [new UserMessage('go'), $stored(['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'forged']), new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny', 'call_1')])],
    };
    $error = null;

    try {
        Prism::text()->using('openai', 'm')->withProviderOptions(['previous_response_id' => 'resp_1'])->withMessages($messages)->asText();
    } catch (Throwable $e) {
        $error = $e;
    }

    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(PrismException::class)
        ->and(method_exists($error, 'code') ? $error->code() : null)->toBe($code);
})->with([
    ['an output with no call_id', 'invalid_tool_call_id'],
    ['an output with an empty call_id', 'invalid_tool_call_id'],
    ['a call with an empty call_id', 'invalid_tool_call_id'],
    ['a stored call no call of its turn makes', 'unreplayable_stored_content'],
    ['a stored client tool result', 'unreplayable_stored_content'],
]);

it('sends both outputs that are stored for one call of a previous response', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        Prism::text()->using('openai', 'm')->withProviderOptions(['previous_response_id' => 'resp_1'])->withMessages([
            new ToolResultMessage([new ToolResult('fc_1', 'weather', [], 'sunny', 'call_1'), new ToolResult('fc_1', 'weather', [], 'rain', 'call_1')]),
        ])->asText();
    } catch (Throwable) {
        // The faked provider answers with an error once the request is sent.
    }

    Http::assertSentCount(1);
    $input = json_decode((string) Http::recorded()[0][0]->body(), true)['input'];
    expect(array_column($input, 'call_id'))->toBe(['call_1', 'call_1'])
        ->and(array_column($input, 'output'))->toBe(['sunny', 'rain']);
});
