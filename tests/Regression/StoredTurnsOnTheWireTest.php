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

/*
 * What a request holds of a stored turn: nothing of one the app has removed
 * with its results, and both copies of one that is stored twice where another
 * call stands between them. Every row reads the bodies of the requests.
 */

/**
 * @param  list<object>  $messages
 * @return list<list<array<string, mixed>>> the messages of each request
 */
function storedTurnsSend(string $provider, string $mode, array $messages): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = [];
    // The request is what is read: the provider ends the turn with an error.
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR)['messages'];

        return Http::response(['error' => ['type' => 'x', 'message' => 'END_OF_ROW']], 400);
    });

    try {
        $pending = ($mode === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))
            : Prism::text())->using($provider, 'm')->withMessages($messages);
        match ($mode) {
            'structured' => $pending->asStructured(),
            'stream' => iterator_count($pending->asStream()),
            default => $pending->asText(),
        };
    } catch (Throwable) {
        // A refusal sends nothing, and the rows count the requests.
    }

    return $bodies;
}

it('sends a conversation once a turn with a declined call and its results are removed', function (string $release, string $mode): void {
    $record = json_decode((string) file_get_contents(__DIR__."/../Fixtures/anthropic/stored/fallback-turn-answered-{$release}.json"), true, 512, JSON_THROW_ON_ERROR);
    $kept = array_filter($record, fn (array $message): bool => ! in_array($message['type'], ['assistant', 'tool_result'], true));
    $bodies = storedTurnsSend('anthropic', $mode, [new UserMessage('GO'), ...$kept, new UserMessage('NEXT')]);

    expect($record)->toHaveCount(2)
        ->and($kept)->toBe([])
        ->and($bodies)->toHaveCount(1);

    $sent = json_encode($bodies[0], JSON_THROW_ON_ERROR);

    expect([substr_count($sent, 'GO'), substr_count($sent, 'NEXT')])->toBe([1, 1])
        ->and($sent)->not->toContain('tool_use')
        ->and($sent)->not->toContain('tool_result');
})->with(['v0.132.0', 'v0.156.2'])->with(['text', 'stream', 'structured']);

it('sends both copies of a turn, each with its result, where another call stands between them, chat', function (string $mode): void {
    $turn = fn (string $id, string $name, array|string $arguments, string $result): array => [
        new AssistantMessage('', [new ToolCall($id, $name, $arguments)]),
        new ToolResultMessage([new ToolResult($id, $name, [], $result)]),
    ];
    $bodies = storedTurnsSend('openai', $mode, [
        new UserMessage('GO'), ...$turn('call_1', 'pay', ']', 'Tool call arguments for tool pay are not valid JSON'),
        new UserMessage('NEXT'), ...$turn('call_2', 'mail', ['to' => 'Ann'], 'MAILED'),
        new UserMessage('THEN'), ...$turn('call_1', 'pay', [], 'Tool call was interrupted, it may have run'),
        new UserMessage('LAST'),
    ]);

    expect($bodies)->toHaveCount(1);

    $said = [];

    foreach ($bodies[0] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $said[] = "{$call['id']}: {$call['function']['name']}";
        }

        if ($message['role'] === 'tool') {
            $said[] = "{$message['tool_call_id']} -> {$message['content']}";
        }
    }

    expect($said)->toBe([
        'call_1: pay', 'call_1 -> Tool call arguments for tool pay are not valid JSON',
        'call_2: mail', 'call_2 -> MAILED',
        'call_1: pay', 'call_1 -> Tool call was interrupted, it may have run',
    ]);
})->with(['text', 'stream']);
