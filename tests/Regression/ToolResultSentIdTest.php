<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A provider pairs a tool result with its call by ONE id: the call_id on
// OpenAI Responses, the tool call id on every format that pairs by id. That id
// has to name a call sent before the result when an approved call runs in this
// send. Where nothing runs, a stored conversation goes out as it is stored.
// On the formats that pair by the tool call id, a result whose id names no call
// goes out under the id of the call its call_id names. On Responses the tool
// call id is not sent. Where it names another call than the call_id does, and
// neither call needs an approval, the result is refused. Continuing a stored
// response relaxes this only for the Responses format, and only for an output
// that names no call of the request at all. Formats that pair by tool name are
// covered by NamePairingTest. Every check reads the wire: what was sent, the
// refusal code, and nothing else.

function sentIdResponses(string $provider): bool
{
    return $provider === 'openai-responses';
}

function sentIdCall(string $provider, string $id): ToolCall
{
    return sentIdResponses($provider) ? new ToolCall("fc_{$id}", 'probe', ['q' => 'a'], "call_{$id}") : new ToolCall($id, 'probe', ['q' => 'a']);
}

/** @return list<object> */
function sentIdShape(string $provider, string $shape): array
{
    $r = sentIdResponses($provider);
    $user = new UserMessage('go');
    $calls = new AssistantMessage('', [sentIdCall($provider, 'c1'), sentIdCall($provider, 'c2')]);
    $result = fn (string $id, ?string $resultId): ToolResultMessage => new ToolResultMessage([new ToolResult($id, 'probe', ['q' => 'a'], 'ok', $resultId)]);

    return match ($shape) {
        'control' => [$user, $calls, $r
            ? new ToolResultMessage([new ToolResult('fc_c1', 'probe', ['q' => 'a'], 'ok', 'call_c1'), new ToolResult('fc_c2', 'probe', ['q' => 'a'], 'ok', 'call_c2')])
            : new ToolResultMessage([new ToolResult('c1', 'probe', ['q' => 'a'], 'ok'), new ToolResult('c2', 'probe', ['q' => 'a'], 'ok')])],
        // The id the provider sends names no call; the other id names one.
        'the sent id names no call, the other names one' => [$user, $calls, $r ? $result('fc_c1', 'call_zz') : $result('zz', 'c1')],
        // Each id names a call, but not the same one.
        'the two ids name different calls' => [$user, $calls, $r ? $result('fc_c1', 'call_c2') : $result('c1', 'c2')],
        // The sent id names a call; the other id names none.
        'the other id names no call' => [$user, $calls, $r ? $result('fc_zz', 'call_c1') : $result('c1', 'zz')],
        // No id the provider sends.
        'the sent id is empty' => [$user, $calls, $r ? $result('fc_c1', '') : $result('', null)],
        'the sent id is empty, the other names a call' => [$user, $calls, $r ? $result('fc_c1', null) : $result('', 'c1')],
        'both ids are empty' => [$user, $calls, $result('', '')],
    };
}

function sentIdSend(string $path, string $provider, array $messages, array $options = []): ?Throwable
{
    foreach (['anthropic', 'openai', 'mistral', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;

    try {
        if ($path === 'text') {
            Prism::text()->using($name, 'm')->withProviderOptions($options)->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using($name, 'm')->withProviderOptions($options)
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using($name, 'm')->withProviderOptions($options)->withMessages($messages)->asStream());
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function sentIdCode(?Throwable $e): ?string
{
    return $e instanceof Throwable && method_exists($e, 'code') && is_string($e->code()) ? $e->code() : ($e instanceof Throwable ? $e::class : null);
}

/** @return list<string> the ids tool results went out under, as the wire carries them */
function sentIdWireResultIds(): array
{
    $ids = [];

    foreach (Http::recorded() as [$request]) {
        $data = $request->data();

        foreach ($data['messages'] ?? [] as $message) {
            if (($message['role'] ?? null) === 'tool') {
                $ids[] = $message['tool_call_id'] ?? null;
            }

            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'tool_result') {
                    $ids[] = $part['tool_use_id'] ?? null;
                }
            }
        }

        foreach ($data['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call_output') {
                $ids[] = $item['call_id'] ?? null;
            }
        }
    }

    return $ids;
}

$sentIdCells = [];
foreach (['anthropic', 'openai-responses', 'openai-chat', 'mistral'] as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        $sentIdCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

// Per shape: the outcome on Responses, then the one where only the tool call
// id is sent (a refusal code, or the wire id the result goes out under).
$sentIdOutcomes = [
    'the sent id names no call, the other names one' => ['the sent id names no call, the other names one', ['call_zz'], ['c1']],
    'the two ids name different calls' => ['the two ids name different calls', 'unresolved_tool_result', ['c1']],
    'the other id names no call' => ['the other id names no call', ['call_c1'], ['c1']],
    'the sent id is empty' => ['the sent id is empty', 'invalid_tool_call_id', 'invalid_tool_call_id'],
    'the sent id is empty, the other names a call' => ['the sent id is empty, the other names a call', ['call_c1'], ['c1']],
    'both ids are empty' => ['both ids are empty', 'invalid_tool_call_id', 'invalid_tool_call_id'],
];

it('judges a tool result by the id its provider sends', function (string $provider, string $path, string $shape, string|array $responses, string|array $byId): void {
    $outcome = sentIdResponses($provider) ? $responses : $byId;
    $e = sentIdSend($path, $provider, sentIdShape($provider, $shape));

    if (is_string($outcome)) {
        expect(sentIdCode($e))->toBe($outcome);
        Http::assertNothingSent();

        return;
    }

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe($outcome);
})->with($sentIdCells)->with($sentIdOutcomes);

it('sends a stored result whose call_id names another call where only the tool call id is sent', function (string $provider, string $path, ?string $resultId): void {
    $e = sentIdSend($path, $provider, [
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId)]),
        new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', 'call_9')]),
        new UserMessage('Again?'),
    ]);

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(['fc_1']);
})->with(array_filter($sentIdCells, fn (array $cell): bool => ! sentIdResponses($cell[0])))->with([
    'the call with no call id' => [null],
    'the call with a call id' => ['call_1'],
]);

it('sends results whose ids name the call they answer', function (string $provider, string $path): void {
    expect(sentIdCode(sentIdSend($path, $provider, sentIdShape($provider, 'control'))))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);

    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(sentIdResponses($provider) ? ['call_c1', 'call_c2'] : ['c1', 'c2']);
})->with($sentIdCells);

it('sends a result before any call as it is stored, where the format has no previous_response_id', function (string $provider, string $path): void {
    $e = sentIdSend($path, $provider, [new UserMessage('go'), new ToolResultMessage([new ToolResult('c1', 'probe', ['q' => 'a'], 'ok', 'c1')])], ['previous_response_id' => 'resp_1']);

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(['c1']);
})->with(array_filter($sentIdCells, fn (array $cell): bool => $cell[0] !== 'openai-responses'));

it('sends a result before any call as it is stored, with an empty or non-string previous_response_id', function (string $path, mixed $previous): void {
    $e = sentIdSend($path, 'openai-responses', [new UserMessage('go'), new ToolResultMessage([new ToolResult('fc_x', 'probe', ['q' => 'a'], 'ok', 'call_x')])], ['previous_response_id' => $previous]);

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(['call_x']);
})->with(['text', 'stream', 'structured'])->with(['empty' => '', 'false' => false, 'zero' => 0]);

it('sends, when continuing a stored response, an output that names a call sent later in the request', function (string $path): void {
    $e = sentIdSend($path, 'openai-responses', [
        new UserMessage('go'),
        new ToolResultMessage([new ToolResult('fc_c1', 'probe', ['q' => 'a'], 'ok', 'call_c1')]),
        new AssistantMessage('', [new ToolCall('fc_c1', 'probe', ['q' => 'a'], 'call_c1')]),
        new UserMessage('next'),
    ], ['previous_response_id' => 'resp_1']);

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(['call_c1']);
})->with(['text', 'stream', 'structured']);

it('sends, when continuing a stored response, an output for a held call whatever tool call id its result carries', function (string $path): void {
    $e = sentIdSend($path, 'openai-responses', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_c1', 'probe', ['q' => 'a'], 'call_c1')]),
        new ToolResultMessage([new ToolResult('fc_c1', 'probe', ['q' => 'a'], 'ok', 'call_held')]),
    ], ['previous_response_id' => 'resp_1']);

    expect(sentIdCode($e))->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    Http::assertSentCount(1);
    expect(sentIdWireResultIds())->toBe(['call_held']);
})->with(['text', 'stream', 'structured']);

it('sends an output for a call the stored response holds when continuing it', function (string $path): void {
    sentIdSend($path, 'openai-responses', [new UserMessage('go'), new ToolResultMessage([new ToolResult('fc_held', 'probe', ['q' => 'a'], 'ok', 'call_held')])], ['previous_response_id' => 'resp_1']);

    Http::assertSentCount(1);
})->with(['text', 'stream', 'structured']);
