<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Two calls of one reply that arrive without an id, on the formats that pair a
// result with its call by the call's id: each gets an id, a question and a
// result of its own. A stored step with a call that has none is refused before
// anything runs, and goes on once each call has one.
// Read from what ran and from the bodies of the requests.

/** One reply: two calls of `pay` under these ids, or an answer in text. */
function twoNoIdReply(string $provider, bool $stream, ?array $ids): string
{
    $people = ['Ann', 'Bob'];
    $text = '{"a":"done"}';

    if ($provider === 'anthropic') {
        $blocks = $ids === null
            ? [['type' => 'text', 'text' => $text]]
            : array_map(fn (mixed $id, string $to): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'pay', 'input' => ['to' => $to]], $ids, $people);
        $stop = $ids === null ? 'end_turn' : 'tool_use';
        $reply = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $blocks, 'stop_reason' => $stop, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        if (! $stream) {
            return (string) json_encode($reply);
        }

        $events = [['type' => 'message_start', 'message' => [...$reply, 'content' => [], 'stop_reason' => null]]];

        foreach ($blocks as $index => $block) {
            $isCall = $block['type'] === 'tool_use';
            $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $isCall ? [...$block, 'input' => (object) []] : ['type' => 'text', 'text' => '']];
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => $isCall ? ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])] : ['type' => 'text_delta', 'text' => $text]];
            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }

        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
        $events[] = ['type' => 'message_stop'];

        return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    }

    $calls = $ids === null ? [] : array_map(fn (mixed $id, string $to, int $index): array => [
        ...($stream ? ['index' => $index] : []),
        'id' => $id,
        'type' => 'function',
        'function' => ['name' => 'pay', 'arguments' => json_encode(['to' => $to])],
    ], $ids, $people, [0, 1]);
    $message = ['role' => 'assistant', ...($ids === null ? ['content' => $text] : ['content' => null, 'tool_calls' => $calls])];
    $finish = $ids === null ? 'stop' : 'tool_calls';
    $as = $stream && $provider !== 'qwen' ? 'delta' : 'message';
    $wrap = fn (array $message, ?string $finish): string => (string) json_encode($provider === 'qwen'
        ? ['output' => ['choices' => [[$as => $message, 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
        : ['id' => 'c', 'object' => $stream ? 'chat.completion.chunk' : 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, $as => $message, 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

    return $stream
        ? 'data: '.$wrap($message, null)."\n\ndata: ".$wrap([], $finish)."\n\n".($provider === 'qwen' ? '' : "data: [DONE]\n\n")
        : $wrap($message, $finish);
}

/**
 * The first reply is the one given, every later one a text.
 *
 * @param  list<object>  $messages
 * @return array{ran: list<string>, bodies: list<array<string, mixed>>, code: ?string, calls: list<ToolCall>, questions: list<ToolApprovalRequest>}
 */
function twoNoIdSend(string $provider, string $way, array $messages, ?array $ids = null): array
{
    foreach (['anthropic', 'openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    $ran = $bodies = $calls = $questions = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $provider, $way, $ids) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(twoNoIdReply($provider, $way === 'stream', count($bodies) === 1 ? $ids : null), 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('Pay')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });

    try {
        $pending = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a'])) : Prism::text())
            ->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages);

        if ($way === 'stream') {
            foreach ($pending->asStream() as $event) {
                if ($event instanceof ToolApprovalRequestEvent) {
                    $calls[] = $event->toolCall;
                    $questions[] = $event->approvalRequest();
                }
            }
        } else {
            $step = ($way === 'structured' ? $pending->asStructured() : $pending->asText())->steps->last();
            $calls = $step->toolCalls;
            $questions = $step->toolApprovalRequests;
        }
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return ['ran' => $ran, 'bodies' => $bodies, 'code' => $code, 'calls' => $calls, 'questions' => $questions];
}

/**
 * Whom each call of a request pays, and the results sent under its id.
 *
 * @return array<string, list<string>>
 */
function twoNoIdOnWire(array $body): array
{
    $calls = $results = [];
    $read = function (array $node) use (&$read, &$calls, &$results): void {
        if (($node['type'] ?? null) === 'tool_use') {
            $calls[] = [$node['id'], $node['input']['to']];
        } elseif (isset($node['function']['arguments'])) {
            $calls[] = [$node['id'], json_decode((string) $node['function']['arguments'], true)['to']];
        } elseif (($node['type'] ?? null) === 'tool_result') {
            $results[] = [$node['tool_use_id'], json_encode($node['content'])];
        } elseif (($node['role'] ?? null) === 'tool') {
            $results[] = [$node['tool_call_id'], json_encode($node['content'])];
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $read($value);
            }
        }
    };
    $read($body);
    $read = [];

    foreach ($calls as [$id, $to]) {
        $read[$to] = [];

        foreach ($results as [$answers, $content]) {
            if ($answers === $id) {
                $read[$to] = [...$read[$to], ...array_values(array_filter(['paid Ann', 'paid Bob', 'Not today.', 'No approval response provided'], fn (string $text): bool => str_contains((string) $content, $text)))];
            }
        }
    }

    return $read;
}

$cells = [];

foreach (['anthropic', 'openai', 'groq', 'mistral', 'deepseek', 'xai', 'openrouter', 'z', 'requesty', 'qwen', 'azure'] as $provider) {
    // The others run no tools for a structured reply.
    foreach (['text', 'stream', ...(in_array($provider, ['anthropic', 'mistral', 'openrouter', 'requesty'], true) ? ['structured'] : [])] as $way) {
        $cells["{$provider}, {$way}"] = [$provider, $way];
    }
}

it('keeps two calls that arrive without an id apart, with their questions and results', function (string $provider, string $way, mixed $id, ?bool $first, ?bool $second): void {
    $asked = twoNoIdSend($provider, $way, [new UserMessage('go')], [$id, $id]);

    expect([$asked['code'], $asked['ran'], count($asked['bodies'])])->toBe([null, [], 1])
        ->and(array_map(fn (ToolCall $call): string => $call->arguments()['to'], $asked['calls']))->toBe(['Ann', 'Bob'])
        ->and(array_unique(array_map(fn (ToolCall $call): string => $call->id, $asked['calls'])))->toHaveCount(2)
        ->and(array_map(fn (ToolApprovalRequest $question): string => $question->toolCallId, $asked['questions']))->toBe(array_map(fn (ToolCall $call): string => $call->id, $asked['calls']))
        ->and(array_unique(array_map(fn (ToolApprovalRequest $question): string => $question->approvalId, $asked['questions'])))->toHaveCount(2);

    $answers = [];

    foreach ([$first, $second] as $place => $yes) {
        if ($yes !== null) {
            $answers[] = new ToolApprovalResponse($asked['questions'][$place]->approvalId, $yes, $yes ? null : 'Not today.');
        }
    }

    $sent = twoNoIdSend($provider, $way, [new UserMessage('go'), new AssistantMessage('', $asked['calls'], [], $asked['questions']), new ToolResultMessage([], $answers)]);
    $read = fn (string $to, ?bool $yes): array => [match ($yes) {
        true => "paid {$to}",
        false => 'Not today.',
        null => 'No approval response provided',
    }];

    expect([$sent['code'], $sent['ran']])->toBe([null, [...($first === true ? ['Ann'] : []), ...($second === true ? ['Bob'] : [])]])
        ->and(twoNoIdOnWire($sent['bodies'][0]))->toBe(['Ann' => $read('Ann', $first), 'Bob' => $read('Bob', $second)]);
})->with($cells)->with([
    'null' => [null],
    'an empty id' => [''],
])->with([
    'the first may' => [true, null],
    'the first may not, the second may' => [false, true],
    'both may' => [true, true],
]);

it('refuses a stored step in which a call has no id, and goes on once each call has one', function (string $provider, string $way, array $ids, string $stored): void {
    $chat = fn (string $ann, string $bob): array => [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall($ann, 'pay', ['to' => 'Ann']), new ToolCall($bob, 'pay', ['to' => 'Bob'])], [], [
            new ToolApprovalRequest('apr_ann', $ann, ToolApprovalRequest::ARGUMENTS_AS_SENT),
            new ToolApprovalRequest('apr_bob', $bob, ToolApprovalRequest::ARGUMENTS_AS_SENT),
        ]),
        match ($stored) {
            'the first may' => new ToolResultMessage([], [new ToolApprovalResponse('apr_ann', true)]),
            'the first has a result, the second may' => new ToolResultMessage([new ToolResult($ann, 'pay', ['to' => 'Ann'], 'paid Ann')], [new ToolApprovalResponse('apr_bob', true)]),
        },
    ];
    $refused = twoNoIdSend($provider, $way, $chat(...$ids));

    expect([$refused['code'], $refused['ran'], $refused['bodies']])->toBe(['invalid_tool_call_id', [], []]);

    $sent = twoNoIdSend($provider, $way, $chat('call00001', 'call00002'));

    expect([$sent['code'], $sent['ran']])->toBe([null, match ($stored) {
        'the first may' => ['Ann'],
        'the first has a result, the second may' => ['Bob'],
    }])->and(twoNoIdOnWire($sent['bodies'][0]))->toBe(['Ann' => ['paid Ann'], 'Bob' => [$stored === 'the first may' ? 'No approval response provided' : 'paid Bob']]);
})->with($cells)->with([
    'both ids are empty' => [['', '']],
    'the first id is empty' => [['', 'call00002']],
])->with(['the first may', 'the first has a result, the second may']);
