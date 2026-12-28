<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Gemini, Vertex and Ollama's native API send a tool result under its tool
// name only, and pair results with the calls of the assistant message just
// before them by name, in order. Before an approved call runs, a result has to
// answer a call of that message with its own name, each call once, and calls
// sharing a name in the order they were made. Where nothing runs, the
// conversation goes out as it is stored, with the results of one step in the
// order of its calls and the same result once. Every expectation below is
// written out per shape, and every check reads the request that went out.

/** @return array{0: int, 1: ?string, 2: list<string>} requests sent, the refusal code, the tool names results went out under */
function namePairingSend(string $provider, string $path, array $messages): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->data();

        return Http::response(['error' => ['message' => 'stop']], 400);
    });
    $code = null;

    try {
        if ($path === 'text') {
            Prism::text()->using($provider, 'm')->withMessages($messages)->asText();
        } elseif ($path === 'structured') {
            Prism::structured()->using($provider, 'm')
                ->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withMessages($messages)->asStructured();
        } else {
            iterator_count(Prism::text()->using($provider, 'm')->withMessages($messages)->asStream());
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    $names = [];

    foreach ($bodies[0]['contents'] ?? [] as $content) {
        foreach ($content['parts'] ?? [] as $part) {
            if (isset($part['functionResponse'])) {
                $names[] = $part['functionResponse']['name'].':'.json_decode((string) $part['functionResponse']['response']['content']);
            }
        }
    }

    foreach ($bodies[0]['messages'] ?? [] as $message) {
        if (($message['role'] ?? null) === 'tool') {
            $names[] = $message['tool_name'].':'.$message['content'];
        }
    }

    return [count($bodies), $code, $names];
}

$namePairingCells = [];
foreach (['gemini', 'vertex', 'ollama'] as $provider) {
    foreach (['text', 'stream', 'structured'] as $path) {
        $namePairingCells["{$provider}/{$path}"] = [$provider, $path];
    }
}

$call = fn (string $id, string $name = 'lookup', string $q = 'a'): ToolCall => new ToolCall($id, $name, ['q' => $q]);
$result = fn (string $id, string $name = 'lookup', string $out = 'found'): ToolResult => new ToolResult($id, $name, ['q' => 'a'], $out);
$turn = fn (array $calls, array $results): array => [
    new UserMessage('go'),
    new AssistantMessage('', $calls),
    new ToolResultMessage($results),
    new UserMessage('next'),
];

$asStored = [
    'a result whose id names a call of another tool' => [fn (): array => $turn([$call('c1')], [$result('c1', 'other')]), ['other:found']],
    'a result whose id and name match no call' => [fn (): array => $turn([$call('c1')], [$result('zz', 'other')]), ['other:found']],
    'a result with no assistant message before it' => [fn (): array => [new UserMessage('go'), new ToolResultMessage([$result('c1')]), new UserMessage('next')], ['lookup:found']],
    // The same result stored again is sent once.
    'a result whose id names a call of an earlier message only' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1')]),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
        new AssistantMessage('', [$call('c2')]),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('again'),
    ], ['lookup:found']],
    'a call with an id answered twice' => [fn (): array => $turn([$call('c1')], [$result('c1'), $result('c1')]), ['lookup:found']],
    'same-name calls answered out of order' => [fn (): array => $turn([$call('c1'), $call('c2')], [$result('c2', 'lookup', 'two'), $result('c1', 'lookup', 'one')]), ['lookup:one', 'lookup:two']],
    'more results for a name than calls of it' => [fn (): array => $turn([$call('c1'), $call('c2', 'other')], [$result('zz'), $result('yy')]), ['lookup:found', 'lookup:found']],
    // The window a result pairs in opens at a message that makes calls; a
    // user turn that is not a tool result closes it.
    'a result after a user turn that follows its call' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1')]),
        new UserMessage('in between'),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
    ], ['lookup:found']],
    'a result after a text reply, with no call made before it' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('Thinking.'),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
    ], ['lookup:found']],
    'a result after a text reply, once a user turn closed the window' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1')]),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('more'),
        new AssistantMessage('Thinking.'),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
    ], ['lookup:found']],
    'a call answered again across a text reply' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1')]),
        new ToolResultMessage([$result('c1')]),
        new AssistantMessage('Done with that.'),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
    ], ['lookup:found']],
    'more results for same-name calls with no id than calls of it' => [fn (): array => $turn([$call(''), $call('', 'lookup', 'b')], [$result(''), $result(''), $result('')]), ['lookup:found']],
];

it('sends name-paired results that answer no call as they are stored, when nothing runs', function (string $provider, string $path, Closure $shape, array $wire): void {
    [$count, $refusal, $names] = namePairingSend($provider, $path, $shape());

    expect($refusal)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    expect($count)->toBe(1);
    expect($names)->toBe($wire);
})->with($namePairingCells)->with($asStored);

$refused = [
    'a call with an empty name' => [fn (): array => $turn([$call('c1', '')], [$result('c1')]), 'invalid_tool_call_id'],
    'a result with an empty name' => [fn (): array => $turn([$call('c1')], [$result('c1', '')]), 'invalid_tool_call_id'],
    'a call whose name is only invisible characters' => [fn (): array => $turn([$call('c1', "\u{200B}")], [$result('c1')]), 'invalid_tool_call_id'],
];

it('refuses a name-paired call or result whose name is empty', function (string $provider, string $path, Closure $shape, string $code): void {
    [$sent, $refusal] = namePairingSend($provider, $path, $shape());

    expect($refusal)->toBe($code);
    expect($sent)->toBe(0);
})->with($namePairingCells)->with($refused);

$sent = [
    // As Gemini's own responses record parallel calls of one tool: the id is the tool name.
    'parallel same-name calls whose id is the tool name' => [fn (): array => $turn(
        [$call('weather', 'weather', 'Paris'), $call('weather', 'weather', 'Rome')],
        [$result('weather', 'weather', 'sun'), $result('weather', 'weather', 'rain')],
    ), ['weather:sun', 'weather:rain']],
    'same-name calls with distinct ids answered in order' => [fn (): array => $turn(
        [$call('gm_1'), $call('gm_2')],
        [$result('gm_1', 'lookup', 'one'), $result('gm_2', 'lookup', 'two')],
    ), ['lookup:one', 'lookup:two']],
    'a result whose id names no call, under the name of one' => [fn (): array => $turn([$call('c1')], [$result('zz')]), ['lookup:found']],
    'a result with no id for a call with one' => [fn (): array => $turn([$call('c1')], [$result('')]), ['lookup:found']],
    // A reply in text makes no call and leaves the window open.
    'a result across a text reply that made no call' => [fn (): array => [
        new UserMessage('go'),
        new AssistantMessage('', [$call('c1')]),
        new AssistantMessage('Waiting for approval.'),
        new ToolResultMessage([$result('c1')]),
        new UserMessage('next'),
    ], ['lookup:found']],
    'distinct tools answered in any order' => [fn (): array => $turn(
        [$call('c1'), $call('c2', 'other')],
        [$result('c2', 'other', 'two'), $result('c1', 'lookup', 'one')],
    ), ['other:two', 'lookup:one']],
    // As Ollama records parallel calls of one tool: no id at all.
    'parallel same-name calls with no id, answered in order' => [fn (): array => $turn(
        [$call(''), $call('', 'lookup', 'b')],
        [$result('', 'lookup', 'one'), $result('', 'lookup', 'two')],
    ), ['lookup:one', 'lookup:two']],
    'two same-name calls with no id, one of them answered' => [fn (): array => $turn([$call(''), $call('', 'lookup', 'b')], [$result('')]), ['lookup:found']],
    'two same-name calls whose id is the tool name, one of them answered' => [fn (): array => $turn(
        [$call('weather', 'weather', 'Paris'), $call('weather', 'weather', 'Rome')],
        [$result('weather', 'weather', 'sun')],
    ), ['weather:sun']],
];

it('sends name-paired results that answer the calls of the message before them', function (string $provider, string $path, Closure $shape, array $wire): void {
    [$count, $refusal, $names] = namePairingSend($provider, $path, $shape());

    expect($refusal)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
    expect($count)->toBe(1);
    expect($names)->toBe($wire);
})->with($namePairingCells)->with($sent);
