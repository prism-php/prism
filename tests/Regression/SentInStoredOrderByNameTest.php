<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * Gemini, Vertex and Ollama pair a result with its call by the tool's name.
 * A stored conversation whose results do not all pair is sent in the order it
 * is stored where no tool runs, the results of one tool in the order of its
 * calls where each has one. It is refused before an approved tool runs.
 */

/** @return array{code: ?string, ran: list<string>, orders: list<list<string>>} */
function pairedByNameSend(string $provider, string $path, array $messages): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $provider, $path) {
        $bodies[] = json_decode((string) $request->body(), true);
        $reply = $provider === 'ollama'
            ? ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => '{"v":"OK"}'], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"v":"OK"}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];
        $line = (string) json_encode($reply);

        return Http::response($path !== 'stream' ? $line : ($provider === 'ollama' ? "{$line}\n" : "data: {$line}\n\n"), 200, ['Content-Type' => $path === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = function (string $name) use (&$ran) {
        return Tool::as($name)->for('t')->withStringParameter('to', 't')->using(function (string $to) use ($name, &$ran): string {
            $ran[] = "{$name} {$to}";

            return "NOW_{$to}";
        });
    };
    $tools = [$tool('look'), $tool('pay')->requiresApproval()];

    try {
        if ($path === 'structured') {
            Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('v', 'v')], ['v']))->withTools($tools)->withMaxSteps(3)->withMessages($messages)->asStructured();
        } else {
            $pending = Prism::text()->using($provider, 'm')->withTools($tools)->withMaxSteps(3)->withMessages($messages);
            $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
        }
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    return ['code' => $code, 'ran' => $ran, 'orders' => array_map(pairedByNameOrder(...), $bodies)];
}

/** What a request holds, in its order: calls, results and texts. */
function pairedByNameOrder(array $body): array
{
    $order = [];

    foreach ($body['contents'] ?? $body['messages'] as $message) {
        if (($message['role'] ?? null) === 'tool') {
            $order[] = "result {$message['tool_name']} {$message['content']}";

            continue;
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $order[] = "call {$call['function']['name']} {$call['function']['arguments']['to']}";
        }

        foreach ($message['parts'] ?? [['text' => $message['content'] ?? '']] as $part) {
            $line = match (true) {
                isset($part['functionCall']) => "call {$part['functionCall']['name']} {$part['functionCall']['args']['to']}",
                isset($part['functionResponse']) => "result {$part['functionResponse']['name']} ".json_decode((string) $part['functionResponse']['response']['content']),
                default => $part['text'] ?? '',
            };

            if ($line !== '') {
                $order[] = $line;
            }
        }
    }

    return $order;
}

function pairedByNameCall(string $tool, string $to): ToolCall
{
    return new ToolCall("call_{$to}", $tool, ['to' => $to]);
}

function pairedByNameResult(string $tool, string $to, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult("call_{$to}", $tool, ['to' => $to], $text)]);
}

/** A question about a payment, and what was decided. */
function pairedByNameAsks(string $to, bool ...$decided): array
{
    return [
        new AssistantMessage('', [pairedByNameCall('pay', $to)], [], [new ToolApprovalRequest("apr_{$to}", "call_{$to}", ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        ...array_map(fn (bool $yes): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse("apr_{$to}", $yes)]), array_values($decided)),
    ];
}

dataset('paired by name', function (): iterable {
    foreach (['gemini', 'vertex', 'ollama'] as $provider) {
        foreach (['text', 'stream', 'structured'] as $path) {
            yield "{$provider} {$path}" => [$provider, $path];
        }
    }
});

// The structured handler of Ollama calls no tools and reads no decisions.
dataset('paired by name, resumes', function (): iterable {
    foreach (['gemini', 'vertex', 'ollama'] as $provider) {
        foreach ($provider === 'ollama' ? ['text', 'stream'] : ['text', 'stream', 'structured'] as $path) {
            yield "{$provider} {$path}" => [$provider, $path];
        }
    }
});

const PAIRED_BY_NAME_MAY = 'Tool call has no stored result, it may have run';

dataset('stored without a pair', [
    'a result under another name' => [
        fn (): array => [new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('other', 'Ann', 'SEEN'), new UserMessage('NEXT')],
        ['call look Ann', 'result other SEEN', 'NEXT'],
    ],
    'two results for one call' => [
        fn (): array => [new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('look', 'Ann', 'ONE'), pairedByNameResult('look', 'Ann', 'TWO'), new UserMessage('NEXT')],
        ['call look Ann', 'result look ONE', 'result look TWO', 'NEXT'],
    ],
    'a no, then one result' => [
        fn (): array => [...pairedByNameAsks('Ann', false), pairedByNameResult('pay', 'Ann', PAIRED_BY_NAME_MAY), new AssistantMessage('FINE'), new UserMessage('WAIT'), pairedByNameResult('pay', 'Ann', 'PAID'), new UserMessage('NEXT')],
        ['call pay Ann', 'result pay '.PAIRED_BY_NAME_MAY, 'FINE', 'WAIT', 'result pay PAID', 'NEXT'],
    ],
    'a yes, then two different results' => [
        fn (): array => [...pairedByNameAsks('Ann', true), pairedByNameResult('pay', 'Ann', PAIRED_BY_NAME_MAY), new AssistantMessage('FINE'), new UserMessage('WAIT'), pairedByNameResult('pay', 'Ann', 'PAID'), pairedByNameResult('pay', 'Ann', 'OTHER'), new UserMessage('NEXT')],
        ['call pay Ann', 'result pay '.PAIRED_BY_NAME_MAY, 'FINE', 'WAIT', 'result pay PAID', 'result pay OTHER', 'NEXT'],
    ],
]);

it('sends a stored conversation without a pair for each result in its order', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, [new UserMessage('GO'), ...$chat()]);

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [['GO', ...$order]]]);
})->with('paired by name')->with('stored without a pair');

it('refuses it before an approved tool runs', function (string $provider, string $path, Closure $chat): void {
    $sent = pairedByNameSend($provider, $path, [new UserMessage('GO'), ...$chat(), ...pairedByNameAsks('Bob', true)]);

    expect([$sent['ran'], $sent['orders']])->toBe([[], []])
        ->and($sent['code'])->toBeIn(['duplicate_tool_call_id', 'unresolved_tool_result']);
})->with('paired by name, resumes')->with('stored without a pair');

it('runs the approved tool once where every result has its call', function (string $provider, string $path): void {
    $sent = pairedByNameSend($provider, $path, [
        new UserMessage('GO'), new AssistantMessage('', [pairedByNameCall('look', 'Ann')]), pairedByNameResult('look', 'Ann', 'SEEN'), new UserMessage('NEXT'), ...pairedByNameAsks('Bob', true),
    ]);

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, ['pay Bob'], [['GO', 'call look Ann', 'result look SEEN', 'NEXT', 'call pay Bob', 'result pay NOW_Bob']]]);
})->with('paired by name, resumes');

// A step asks for several payments. Bob's was refused, the others ran. In the
// turn before it stands a result that fits no call.
const PAIRED_BY_NAME_GAVE = ['Ann' => 'PAID_Ann', 'Bob' => 'REFUSED_Bob', 'Cid' => 'PAID_Cid', 'Dan' => 'PAID_Dan', 'Zoe' => 'NO_CALL'];
const PAIRED_BY_NAME_BEFORE = ['GO', 'call look Eve', 'result look SEEN', 'result other STRAY', 'THEN'];

/** @return list<object> */
function pairedByNameBefore(object ...$after): array
{
    return [
        new UserMessage('GO'), new AssistantMessage('', [pairedByNameCall('look', 'Eve')]), pairedByNameResult('look', 'Eve', 'SEEN'), pairedByNameResult('other', 'Zoe', 'STRAY'), new UserMessage('THEN'),
        ...array_values($after),
    ];
}

function pairedByNamePays(string ...$to): AssistantMessage
{
    $to = array_values($to);

    return new AssistantMessage(
        '',
        array_map(fn (string $one): ToolCall => pairedByNameCall('pay', $one), $to),
        [],
        array_map(fn (string $one): ToolApprovalRequest => new ToolApprovalRequest("apr_{$one}", "call_{$one}", ToolApprovalRequest::ARGUMENTS_AS_SENT), $to),
    );
}

function pairedByNameDecided(): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse('apr_Ann', true), new ToolApprovalResponse('apr_Bob', false, PAIRED_BY_NAME_GAVE['Bob'])]);
}

/** One tool message with the results of these payments. */
function pairedByNameGave(string ...$to): ToolResultMessage
{
    return new ToolResultMessage(array_map(fn (string $one): ToolResult => new ToolResult("call_{$one}", 'pay', ['to' => $one], PAIRED_BY_NAME_GAVE[$one]), array_values($to)));
}

/** The same, in a message class of the application. */
function pairedByNameOwn(string ...$to): ToolResultMessage
{
    return new class(pairedByNameGave(...$to)->toolResults) extends ToolResultMessage {};
}

/** @param  array<string, list<string>>  $ids  the ids of each call, by whom it looks at */
function pairedByNameLooks(array $ids): AssistantMessage
{
    return new AssistantMessage('', array_map(fn (string $to, array $of): ToolCall => new ToolCall($of[0], 'look', ['to' => $to], $of[1] ?? null), array_keys($ids), array_values($ids)));
}

/** @param  array<string, string>  $ids  the one id each result has */
function pairedByNameSaw(array $ids): ToolResultMessage
{
    return new ToolResultMessage(array_map(fn (string $to, string $id): ToolResult => new ToolResult($id, 'look', ['to' => $to], "SEEN_{$to}"), array_keys($ids), array_values($ids)));
}

/** What ends such a send: the code of a refusal, the class of another error, or nothing. */
function pairedByNameError(string $provider, string $path, array $messages): ?string
{
    try {
        return pairedByNameSend($provider, $path, $messages)['code'];
    } catch (Throwable $e) {
        return $e::class;
    }
}

it('sends the refusal in the place of the refused call when the other call ran and another result fits no call', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, pairedByNameBefore(...$chat()));

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [[...PAIRED_BY_NAME_BEFORE, ...$order]]]);
})->with('paired by name, resumes')->with([
    'the refused call first' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'the refused call second' => [
        fn (): array => [pairedByNamePays('Ann', 'Bob'), pairedByNameDecided(), pairedByNameGave('Ann')],
        ['call pay Ann', 'call pay Bob', 'result pay PAID_Ann', 'result pay REFUSED_Bob'],
    ],
    'a user message before the decisions' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), new UserMessage('WAIT'), pairedByNameDecided(), pairedByNameGave('Ann')],
        ['call pay Bob', 'call pay Ann', 'WAIT', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'a user message at the end' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann'), new UserMessage('WAIT')],
        ['call pay Bob', 'call pay Ann', 'WAIT', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'a result of no call in the step' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann', 'Zoe')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'result pay NO_CALL'],
    ],
    'the other result under the second id of its call' => [
        fn (): array => [
            new AssistantMessage('', [new ToolCall('call_Bob', 'pay', ['to' => 'Bob'], 'item_Bob'), new ToolCall('call_Ann', 'pay', ['to' => 'Ann'], 'item_Ann')], [], pairedByNamePays('Bob', 'Ann')->toolApprovalRequests),
            pairedByNameDecided(),
            new ToolResultMessage([new ToolResult('item_Ann', 'pay', ['to' => 'Ann'], 'PAID_Ann')]),
        ],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
]);

it('sends the stored results of a step in the order of its calls when another result fits no call', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, pairedByNameBefore(...$chat(), ...[new UserMessage('NEXT')]));

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [[...PAIRED_BY_NAME_BEFORE, ...$order, 'NEXT']]]);
})->with('paired by name')->with([
    'the refused call first' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann', 'Bob')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'the refused call first, the results in two messages' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann'), pairedByNameGave('Bob')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'the refused call second' => [
        fn (): array => [pairedByNamePays('Ann', 'Bob'), pairedByNameDecided(), pairedByNameGave('Ann', 'Bob')],
        ['call pay Ann', 'call pay Bob', 'result pay PAID_Ann', 'result pay REFUSED_Bob'],
    ],
    'a user message before the results' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), new UserMessage('WAIT'), pairedByNameGave('Ann', 'Bob')],
        ['call pay Bob', 'call pay Ann', 'WAIT', 'result pay REFUSED_Bob', 'result pay PAID_Ann'],
    ],
    'a user message before the results, and a new step after them' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), new UserMessage('WAIT'), pairedByNameGave('Ann', 'Bob'), pairedByNamePays('Dan', 'Cid'), pairedByNameGave('Cid', 'Dan')],
        ['call pay Bob', 'call pay Ann', 'WAIT', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'call pay Dan', 'call pay Cid', 'result pay PAID_Dan', 'result pay PAID_Cid'],
    ],
    'two steps with a user message between them' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann', 'Bob'), new UserMessage('WAIT'), pairedByNamePays('Dan', 'Cid'), pairedByNameGave('Cid', 'Dan')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'WAIT', 'call pay Dan', 'call pay Cid', 'result pay PAID_Dan', 'result pay PAID_Cid'],
    ],
    'a reply in text before the results' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob'], 'Ann' => ['call_Ann']]), new AssistantMessage('FINE'), pairedByNameSaw(['Ann' => 'call_Ann', 'Bob' => 'call_Bob'])],
        ['call look Bob', 'call look Ann', 'FINE', 'result look SEEN_Bob', 'result look SEEN_Ann'],
    ],
    'calls with equal ids' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['look'], 'Ann' => ['look']]), pairedByNameSaw(['Ann' => 'look', 'Bob' => 'look'])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Bob', 'result look SEEN_Ann'],
    ],
    'calls without an id' => [
        fn (): array => [pairedByNameLooks(['Bob' => [''], 'Ann' => ['']]), pairedByNameSaw(['Ann' => '', 'Bob' => ''])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Bob', 'result look SEEN_Ann'],
    ],
    'results under the second ids of their calls' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob', 'item_Bob'], 'Ann' => ['call_Ann', 'item_Ann']]), pairedByNameSaw(['Ann' => 'item_Ann', 'Bob' => 'item_Bob'])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Bob', 'result look SEEN_Ann'],
    ],
    'one result under the second id of its call' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob', 'item_Bob'], 'Ann' => ['call_Ann', 'item_Ann']]), pairedByNameSaw(['Ann' => 'item_Ann', 'Bob' => 'call_Bob'])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Bob', 'result look SEEN_Ann'],
    ],
]);

it('sends a result that fits no call of the step behind those of its calls', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, pairedByNameBefore(...$chat(), ...[new UserMessage('NEXT')]));

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [[...PAIRED_BY_NAME_BEFORE, ...$order, 'NEXT']]]);
})->with('paired by name')->with([
    'a result of no call' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Ann', 'Zoe', 'Bob')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'result pay NO_CALL'],
    ],
    'a result of no call before the others' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Zoe', 'Bob', 'Ann')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'result pay NO_CALL'],
    ],
    'two results of no call' => [
        fn (): array => [pairedByNamePays('Bob', 'Ann'), pairedByNameDecided(), pairedByNameGave('Zoe', 'Ann', 'Cid', 'Bob')],
        ['call pay Bob', 'call pay Ann', 'result pay REFUSED_Bob', 'result pay PAID_Ann', 'result pay NO_CALL', 'result pay PAID_Cid'],
    ],
    'a result of the step before' => [
        fn (): array => [new AssistantMessage('', [pairedByNameCall('look', 'Bob'), pairedByNameCall('look', 'Ann')]), pairedByNameResult('look', 'Bob', 'SEEN_Bob'), new UserMessage('WAIT'), new AssistantMessage('', [pairedByNameCall('look', 'Cid'), pairedByNameCall('look', 'Dan')]), pairedByNameResult('look', 'Dan', 'SEEN_Dan'), pairedByNameResult('look', 'Cid', 'SEEN_Cid'), pairedByNameResult('look', 'Ann', 'SEEN_Ann')],
        ['call look Bob', 'call look Ann', 'result look SEEN_Bob', 'WAIT', 'call look Cid', 'call look Dan', 'result look SEEN_Cid', 'result look SEEN_Dan', 'result look SEEN_Ann'],
    ],
]);

it('sends the results of a step in the stored order when its calls do not have one each', function (string $provider, string $path, Closure $chat, array $order): void {
    $sent = pairedByNameSend($provider, $path, pairedByNameBefore(...$chat(), ...[new UserMessage('NEXT')]));

    expect([$sent['code'], $sent['ran'], $sent['orders']])->toBe([null, [], [[...PAIRED_BY_NAME_BEFORE, ...$order, 'NEXT']]]);
})->with('paired by name')->with([
    'two different results of one call' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob'], 'Ann' => ['call_Ann']]), pairedByNameResult('look', 'Ann', 'ONE'), pairedByNameResult('look', 'Ann', 'TWO'), pairedByNameResult('look', 'Bob', 'SEEN_Bob')],
        ['call look Bob', 'call look Ann', 'result look ONE', 'result look TWO', 'result look SEEN_Bob'],
    ],
    'an exact copy of the result of one call' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob'], 'Ann' => ['call_Ann']]), pairedByNameResult('look', 'Ann', 'SEEN_Ann'), pairedByNameResult('look', 'Ann', 'SEEN_Ann'), pairedByNameResult('look', 'Bob', 'SEEN_Bob')],
        ['call look Bob', 'call look Ann', 'result look SEEN_Ann', 'result look SEEN_Ann', 'result look SEEN_Bob'],
    ],
    'a result of no call, and a call without a result' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob'], 'Ann' => ['call_Ann']]), pairedByNameSaw(['Zoe' => 'call_Zoe', 'Ann' => 'call_Ann'])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Zoe', 'result look SEEN_Ann'],
    ],
    'a result under a second id that another call has as its own' => [
        fn (): array => [pairedByNameLooks(['Cid' => ['call_Cid']]), pairedByNameSaw(['Cid' => 'call_Cid']), new UserMessage('WAIT'), pairedByNameLooks(['Bob' => ['call_Bob', 'call_Cid'], 'Ann' => ['call_Ann']]), pairedByNameSaw(['Ann' => 'call_Ann', 'Bob' => 'call_Cid'])],
        ['call look Cid', 'result look SEEN_Cid', 'WAIT', 'call look Bob', 'call look Ann', 'result look SEEN_Ann', 'result look SEEN_Bob'],
    ],
    'a result under the second id of two calls' => [
        fn (): array => [pairedByNameLooks(['Bob' => ['call_Bob', 'item'], 'Ann' => ['call_Ann', 'item']]), pairedByNameSaw(['Ann' => 'item', 'Bob' => 'call_Bob'])],
        ['call look Bob', 'call look Ann', 'result look SEEN_Ann', 'result look SEEN_Bob'],
    ],
]);

it('moves results between two tool messages of a step and leaves the rest of each where it is', function (): void {
    $first = new ToolResultMessage(pairedByNameGave('Ann', 'Zoe')->toolResults, [new ToolApprovalResponse('apr_Ann', true)]);
    $second = new ToolResultMessage(pairedByNameGave('Bob')->toolResults, [new ToolApprovalResponse('apr_Bob', false)]);
    $first->withProviderOptions(['at' => 'first']);
    $second->withProviderOptions(['at' => 'second']);
    $wait = new UserMessage('WAIT');

    [$one, $between, $two] = array_slice(ReplayableMessages::asStored(pairedByNameBefore(pairedByNamePays('Bob', 'Ann'), $first, $wait, $second), ToolCallIds::BY_NAME), -3);

    expect(array_map(fn (ToolResultMessage $message): array => [array_column($message->toolResults, 'result'), $message->toolApprovalResponses, $message->providerOptions()], [$one, $two]))->toBe([
        [['REFUSED_Bob', 'PAID_Ann'], $first->toolApprovalResponses, ['at' => 'first']],
        [['NO_CALL'], $second->toolApprovalResponses, ['at' => 'second']],
    ])->and($between)->toBe($wait);
});

it('keeps the cache hint of a tool message whose results change places', function (string $provider, ToolResultMessage $results, UserMessage $next, array $cached, array $sent, string $ttl): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    $bodies = [];
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(str_contains((string) $request->url(), 'cachedContents')
            ? ['name' => 'cachedContents/one']
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'OK']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]);
    });

    Prism::text()->using($provider, 'm')->withProviderOptions(['cacheStablePrefix' => true])->withMessages(pairedByNameBefore(pairedByNamePays('Bob', 'Ann'), $results, $next))->asText();

    expect(array_map(pairedByNameOrder(...), $bodies))->toBe([[...PAIRED_BY_NAME_BEFORE, 'call pay Bob', 'call pay Ann', ...$cached], $sent])
        ->and($bodies[0]['ttl'])->toBe($ttl);
})->with([
    'gemini, not to be cached' => fn (): array => ['gemini', pairedByNameGave('Ann', 'Bob')->withCacheHint(CacheStability::Volatile), new UserMessage('NEXT'), [], ['result pay REFUSED_Bob', 'result pay PAID_Ann', 'NEXT'], '3600s'],
    'gemini, to be cached for two hours' => fn (): array => ['gemini', pairedByNameGave('Ann', 'Bob')->withCacheHint(CacheStability::Stable, '2h'), (new UserMessage('NEXT'))->withCacheHint(CacheStability::Volatile), ['result pay REFUSED_Bob', 'result pay PAID_Ann'], ['NEXT'], '7200s'],
    'vertex, to be cached for two hours' => fn (): array => ['vertex', pairedByNameGave('Ann', 'Bob')->withCacheHint(CacheStability::Stable, '2h'), (new UserMessage('NEXT'))->withCacheHint(CacheStability::Volatile), ['result pay REFUSED_Bob', 'result pay PAID_Ann'], ['NEXT'], '7200s'],
]);

it('leaves a step with a message class of the application as it is stored', function (Closure $results): void {
    $messages = pairedByNameBefore(pairedByNamePays('Bob', 'Ann'), ...$results());

    expect(ReplayableMessages::asStored($messages, ToolCallIds::BY_NAME))->toBe($messages);
})->with([
    'all results in it' => [fn (): array => [pairedByNameOwn('Ann', 'Bob')]],
    'one result in it' => [fn (): array => [pairedByNameGave('Ann'), pairedByNameOwn('Bob')]],
]);

it('sends no request with a message class of the application', function (string $provider, string $path, Closure $before): void {
    $messages = [...$before(), pairedByNamePays('Bob', 'Ann'), pairedByNameOwn('Ann', 'Bob'), new UserMessage('NEXT')];

    expect(pairedByNameError($provider, $path, $messages))->toBe(Exception::class);
    Http::assertNothingSent();
})->with('paired by name')->with([
    'where every result has its call' => [fn (): array => [new UserMessage('GO')]],
    'where another result fits no call' => [fn (): array => pairedByNameBefore()],
]);

dataset('paired by name, damaged', [
    'null as a message' => [fn (array $messages): array => [...$messages, null], TypeError::class],
    'an array as a message' => [fn (array $messages): array => [...$messages, ['type' => 'user', 'content' => 'NEXT']], TypeError::class],
    'null as a call' => [fn (array $messages): array => [...$messages, new AssistantMessage('', [null])], ErrorException::class],
    'another object as a call' => [fn (array $messages): array => [...$messages, new AssistantMessage('', [(object) ['id' => 'call_Zoe', 'name' => 'pay']])], ErrorException::class],
]);

it('leaves a list with an entry that is no message or no call as it is stored', function (Closure $damaged): void {
    $messages = $damaged(pairedByNameBefore(pairedByNamePays('Bob', 'Ann'), pairedByNameGave('Ann', 'Bob'), new UserMessage('NEXT')));

    expect(ReplayableMessages::asStored($messages, ToolCallIds::BY_NAME))->toBe($messages);
})->with('paired by name, damaged');

// The structured handler of Ollama does not look for waiting calls, so there
// the message map is the first to read the entry.
it('sends no request for such a list', function (string $provider, string $path, Closure $damaged, string $error): void {
    $messages = $damaged(pairedByNameBefore(pairedByNamePays('Bob', 'Ann'), pairedByNameGave('Ann', 'Bob'), new UserMessage('NEXT')));

    expect(pairedByNameError($provider, $path, $messages))->toBe("{$provider} {$path}" === 'ollama structured' ? TypeError::class : $error);
    Http::assertNothingSent();
})->with('paired by name')->with('paired by name, damaged');
