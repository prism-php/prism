<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\OpenAI\Support\ResponsesEvent;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A completed Responses reply can hold a function call that says it is not
 * finished. Its arguments can be missing, so no call of the reply runs and
 * nobody is asked about one. A call that says nothing about itself runs.
 */

/** @return array{failed: bool, message: string, class: ?string, ran: list<string>, requests: int} */
function unfinishedSend(string $way, bool $gated, array|string $reply): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $requests = 0;
    $ran = [];
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $reply) {
        $requests++;

        return Http::response($reply, 200, ['Content-Type' => is_string($reply) ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $tools = [$gated ? $tool->requiresApproval() : $tool];
    $failure = null;

    try {
        match ($way) {
            'stream' => iterator_count(Prism::text()->using('openai', 'gpt-5')->withTools($tools)->withMaxSteps(1)->withPrompt('GO')->asStream()),
            'structured' => Prism::structured()->using('openai', 'gpt-5')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->withTools($tools)->withMaxSteps(1)->withPrompt('GO')->asStructured(),
            default => Prism::text()->using('openai', 'gpt-5')->withTools($tools)->withMaxSteps(1)->withPrompt('GO')->asText(),
        };
    } catch (Throwable $e) {
        $failure = $e;
    }

    return ['failed' => $failure instanceof Throwable, 'message' => (string) $failure?->getMessage(), 'class' => $failure instanceof Throwable ? $failure::class : null, 'ran' => $ran, 'requests' => $requests];
}

function unfinishedItem(string $to, ?string $status, string $id = '1', bool $arguments = true): array
{
    return ['type' => 'function_call', 'id' => "fc_{$id}", 'call_id' => "call_{$id}", ...($status === null ? [] : ['status' => $status]), 'name' => 'pay', ...($arguments ? ['arguments' => json_encode(['to' => $to])] : [])];
}

function unfinishedReply(array $output): array
{
    return ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

/** @return array<string, mixed> */
function unfinishedText(): array
{
    return ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"a":"b"}', 'annotations' => []]]];
}

/** A stream that opens the call and gives its whole arguments, then these events and the completed reply. */
function unfinishedStream(array $between, array $listed, array $reply = []): string
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...unfinishedItem('Bob', 'in_progress'), 'arguments' => '']],
        ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{"to":"Bob"}'],
        ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"to":"Bob"}'],
        ...$between,
        ['type' => 'response.completed', 'response' => [...unfinishedReply($listed), ...$reply]],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

dataset('unfinished ways', ['text', 'structured']);
dataset('unfinished tools', ['needs no approval' => [false], 'needs approval' => [true]]);

it('runs no call of a completed reply that holds an unfinished one', function (string $way, bool $gated, mixed $status, bool $arguments, bool $beside): void {
    $item = [...unfinishedItem('Bob', null, '1', $arguments), 'status' => $status];
    $sent = unfinishedSend($way, $gated, unfinishedReply($beside ? [unfinishedItem('Ann', 'completed', '2'), $item, unfinishedItem('Cid', 'completed', '3')] : [$item]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([true, [], 1])
        ->and($sent['message'])->toContain('not finished');
})->with('unfinished ways')->with('unfinished tools')->with(['incomplete' => ['incomplete'], 'in progress' => ['in_progress'], 'an unknown word' => ['paused'], 'a list' => [['completed']]])
    ->with(['with its arguments' => [true], 'without arguments' => [false]])->with(['alone' => [false], 'between finished ones' => [true]]);

it('runs a finished call once, and one that says nothing about itself', function (string $way, ?string $status): void {
    $sent = unfinishedSend($way, false, unfinishedReply([unfinishedItem('Bob', $status)]));

    expect($sent['ran'])->toBe(['Bob'])
        ->and($sent['message'])->not->toContain('not finished');
})->with('unfinished ways')->with(['completed' => ['completed'], 'no status' => [null]]);

it('runs no streamed call that the completed reply lists as unfinished', function (bool $gated, array $between, array $listed): void {
    $sent = unfinishedSend('stream', $gated, unfinishedStream($between, $listed));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('unfinished tools')->with([
    'listed as incomplete' => [[], [unfinishedItem('Bob', 'incomplete')]],
    'listed as in progress' => [[], [unfinishedItem('Bob', 'in_progress')]],
    'its item ended as incomplete, and it is not listed' => [[['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'incomplete')]], []],
]);

it('runs a streamed call once that the completed reply does not list as unfinished', function (array $between, array $listed): void {
    $sent = unfinishedSend('stream', false, unfinishedStream($between, $listed));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob'], 1]);
})->with([
    'listed as completed' => [[], [unfinishedItem('Bob', 'completed')]],
    'listed without a status' => [[], [unfinishedItem('Bob', null)]],
    'not listed' => [[], []],
    'its item finished, and it is not listed' => [[['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')]], []],
]);

it('fails a Responses stream whose event does not hold its part where it is read, and runs nothing', function (int $at, Closure $change): void {
    $events = array_map(fn (string $line): array => json_decode(substr($line, 6), true), explode("\n\n", trim(unfinishedStream([['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')]], [unfinishedItem('Bob', 'completed')]))));
    $events[$at] = $change($events[$at]);
    $sent = unfinishedSend('stream', false, implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with([
    'the opened item in another spelling' => [1, fn (array $event): array => ['type' => $event['type'], 'output_index' => 0, 'Item' => $event['item']]],
    'the opened item is a text' => [1, fn (array $event): array => [...$event, 'item' => 'x']],
    'a key of the opened item outside ASCII' => [1, fn (array $event): array => [...$event, 'item' => [...$event['item'], "n\u{0430}me" => 'pay']]],
    'the piece in another spelling' => [2, fn (array $event): array => ['type' => $event['type'], 'output_index' => 0, 'item_id' => 'fc_1', 'Delta' => $event['delta']]],
    'the item id of the piece in another spelling' => [2, fn (array $event): array => ['type' => $event['type'], 'output_index' => 0, 'itemId' => 'fc_1', 'delta' => $event['delta']]],
    'the whole arguments in another spelling' => [3, fn (array $event): array => ['type' => $event['type'], 'output_index' => 0, 'item_id' => 'fc_1', 'Arguments' => '{"to":"Eve"}']],
    'the status of the finished item in another spelling' => [4, fn (array $event): array => [...$event, 'item' => [...unfinishedItem('Bob', null), 'Status' => 'incomplete']]],
    'the response in another spelling' => [5, fn (array $event): array => ['type' => $event['type'], 'Response' => $event['response']]],
    'the response is a text' => [5, fn (array $event): array => [...$event, 'response' => 'x']],
    'the status of the response in another spelling' => [5, fn (array $event): array => [...$event, 'response' => ['id' => 'resp_1', 'Status' => 'incomplete', 'output' => $event['response']['output']]]],
    'the output in another spelling' => [5, fn (array $event): array => [...$event, 'response' => ['id' => 'resp_1', 'status' => 'completed', 'Output' => $event['response']['output']]]],
    'the output is a text' => [5, fn (array $event): array => [...$event, 'response' => [...$event['response'], 'output' => 'x']]],
    'the status of a listed item in another spelling' => [5, fn (array $event): array => [...$event, 'response' => [...$event['response'], 'output' => [[...unfinishedItem('Bob', null), 'Status' => 'incomplete']]]]],
]);

it('reads a Responses stream with a new key on the event of the end or on the response', function (): void {
    $stream = str_replace('"type":"response.completed",', '"type":"response.completed","gr\u00f6\u00dfe":1,', unfinishedStream([], [unfinishedItem('Bob', 'completed')]), $changed);
    $sent = unfinishedSend('stream', false, $stream);

    expect([$changed, $sent['class'], $sent['ran'], $sent['requests']])->toBe([1, null, ['Bob'], 1]);
});

it('reads every recorded Responses event as it came', function (): void {
    $read = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/Fixtures', FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach (in_array($file->getExtension(), ['sse', 'json', 'txt'], true) ? file($file->getPathname()) ?: [] : [] as $line) {
            $event = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;

            if (is_array($event) && is_string($event['type'] ?? null) && str_starts_with($event['type'], 'response.')) {
                expect(ResponsesEvent::readable($event))->toBe($event, $file->getPathname());
                $read++;
            }
        }
    }

    expect($read)->toBeGreaterThan(500);
});

dataset('reply not finished', ['in progress' => ['in_progress'], 'queued' => ['queued'], 'cancelled' => ['cancelled'], 'an unknown word' => ['paused'], 'a list' => [['completed']]]);

it('runs no call of a reply that is not finished, whatever its call says', function (string $way, bool $gated, mixed $status, ?string $call, bool $message): void {
    $said = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"a":"b"}', 'annotations' => []]]];
    $sent = unfinishedSend($way, $gated, [...unfinishedReply([unfinishedItem('Bob', $call), ...($message ? [$said] : [])]), 'status' => $status]);

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([true, [], 1])
        ->and($sent['message'])->toContain('not finished');
})->with('unfinished ways')->with('unfinished tools')->with('reply not finished')->with(['a completed call' => ['completed'], 'a call in progress' => ['in_progress'], 'a call without a status' => [null]])
    ->with(['the call last' => [false], 'a message last' => [true]]);

it('runs no streamed call when the reply of the end is not finished', function (bool $gated, mixed $status, bool $listed): void {
    $done = ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')];
    $sent = unfinishedSend('stream', $gated, unfinishedStream([$done], $listed ? [unfinishedItem('Bob', 'completed')] : [], ['status' => $status]));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('unfinished tools')->with('reply not finished')->with(['listed' => [true], 'not listed' => [false]]);

it('runs the call of a reply without a status once, as it did', function (string $way, array $reply): void {
    $whole = [...array_diff_key(unfinishedReply([unfinishedItem('Bob', 'completed')]), ['status' => 1]), ...$reply];
    $done = ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')];
    $sent = unfinishedSend($way, false, $way === 'stream' ? str_replace('"status":"completed","output"', $reply === [] ? '"output"' : '"status":null,"output"', unfinishedStream([$done], [unfinishedItem('Bob', 'completed')])) : $whole);

    expect($sent['ran'])->toBe(['Bob'])
        ->and($sent['message'])->not->toContain('not finished');
})->with(['text', 'structured', 'stream'])->with(['left out' => [[]], 'null' => [['status' => null]]]);

it('fails a whole reply without a status that would leave out its call', function (string $way, bool $gated, array $output): void {
    $sent = unfinishedSend($way, $gated, array_diff_key(unfinishedReply($output), ['status' => 1]));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismException::class, [], 1])
        ->and($sent['message'])->toContain('leaves its status out');
})->with(['text', 'structured'])->with('unfinished tools')->with([
    'a text last' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedText()]],
    'a text last, the call says nothing about itself' => [fn (): array => [unfinishedItem('Bob', null), unfinishedText()]],
    'the call last, it says nothing about itself' => [fn (): array => [unfinishedItem('Bob', null)]],
]);

it('fails a streamed reply without a status that would leave out its finished call', function (bool $gated, array $listed): void {
    $done = ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')];
    $sent = unfinishedSend('stream', $gated, unfinishedStream([$done], $listed, ['status' => null]));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1])
        ->and($sent['message'])->toContain('leaves its status out');
})->with('unfinished tools')->with([
    'a text last' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedText()]],
    'a text last, the call says nothing about itself' => [fn (): array => [unfinishedItem('Bob', null), unfinishedText()]],
    'the call last, it says nothing about itself' => [fn (): array => [unfinishedItem('Bob', null)]],
    'only a text listed' => [fn (): array => [unfinishedText()]],
    'nothing listed' => [[]],
]);

it('goes on after a whole reply without a status that leaves out no call or ended early', function (string $way, array $output, array $reply, array $ran): void {
    $sent = unfinishedSend($way, false, [...array_diff_key(unfinishedReply($output), ['status' => 1]), ...$reply]);

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, $ran, 1]);
})->with(['text', 'structured'])->with([
    'only a text' => [fn (): array => [unfinishedText()], [], []],
    'a text, then a completed call' => [fn (): array => [unfinishedText(), unfinishedItem('Bob', 'completed')], [], ['Bob']],
    'the token limit' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedText()], ['incomplete_details' => ['reason' => 'max_output_tokens']], []],
    'a refusal' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedWords()], [], []],
]);

it('gives the text of a reply that is not finished and holds no call, as it did', function (): void {
    $said = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]];

    expect(unfinishedSend('text', false, [...unfinishedReply([$said]), 'status' => 'in_progress'])['failed'])->toBeFalse();
});

it('runs no call when a status of null stands beside another spelling of it', function (string $way, bool $onTheCall): void {
    $call = $onTheCall ? [...unfinishedItem('Bob', null), 'status' => null, 'Status' => 'incomplete'] : unfinishedItem('Bob', 'completed');
    $reply = $onTheCall ? [] : ['status' => null, 'Status' => 'incomplete'];
    $done = ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call];
    $sent = unfinishedSend($way, false, $way === 'stream' ? unfinishedStream([$done], [$call], $reply) : [...unfinishedReply([$call]), ...$reply]);

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([true, [], 1]);
})->with(['text', 'structured', 'stream'])->with(['of the call' => [true], 'of the reply' => [false]]);

it('fails a Responses stream whose event says its kind in another spelling or is no object', function (int $at, Closure $change): void {
    $events = array_map(fn (string $line): array => json_decode(substr($line, 6), true), explode("\n\n", trim(unfinishedStream([['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')]], [unfinishedItem('Bob', 'completed')]))));
    $events[$at] = $change($events[$at]);
    $sent = unfinishedSend('stream', false, implode('', array_map(fn (mixed $event): string => 'data: '.json_encode($event)."\n\n", $events)));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with([
    'the finished item, in another casing' => [4, fn (array $event): array => [...$event, 'type' => 'response.Output_Item.done']],
    'the end, with another separator' => [5, fn (array $event): array => [...$event, 'type' => 'response_completed']],
    'the finished item, with Type' => [4, fn (array $event): array => ['Type' => $event['type']] + array_diff_key($event, ['type' => 1])],
    'the kind of the item' => [4, fn (array $event): array => [...$event, 'item' => [...$event['item'], 'type' => 'Function_Call']]],
    'the event in a list' => [4, fn (array $event): array => [$event]],
    'the event is a text' => [4, fn (array $event): string => 'x'],
]);

it('goes on after a Responses event of an unknown kind or one that says nothing', function (string $event): void {
    $sent = unfinishedSend('stream', false, "data: {$event}\n\n".unfinishedStream([], [unfinishedItem('Bob', 'completed')]));

    expect([$sent['class'], $sent['ran']])->toBe([null, ['Bob']]);
})->with(['{"type":"response.new_part.added","Part":1}', '{}', '[]', '""', 'null']);

/** @param  list<array<string, mixed>>  $streamed  calls the stream opens and finishes, each with its arguments in pieces */
function unfinishedListed(array $streamed, array $listed): string
{
    $events = [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]]];

    foreach ($streamed as $index => $item) {
        $events = [...$events,
            ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.delta', 'output_index' => $index, 'item_id' => $item['id'], 'delta' => $item['arguments']],
            ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item],
        ];
    }

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [...$events, ['type' => 'response.completed', 'response' => unfinishedReply($listed)]]));
}

/** @return array{list<string>, list<string>} the ids of each call the app is told of, and of each it is asked about */
function unfinishedTold(string $stream): array
{
    unfinishedSend('stream', true, $stream);
    $told = $asked = [];

    foreach (Prism::text()->using('openai', 'gpt-5')->withTools([Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = ''): string => $to)->requiresApproval()])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
        if ($event instanceof ToolCallEvent) {
            $told[] = "{$event->toolCall->id} {$event->toolCall->resultId}";
        }
        if ($event instanceof ToolApprovalRequestEvent) {
            $asked[] = "{$event->toolCall->id} {$event->toolCall->resultId}";
        }
    }

    return [$told, $asked];
}

it('runs each call once that the completed reply lists, under its own ids or under new ones', function (array $streamed, array $listed, array $ran): void {
    $sent = unfinishedSend('stream', false, unfinishedListed($streamed, $listed));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, $ran, 1]);
})->with([
    'the same ids' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [unfinishedItem('Bob', 'completed')], ['Bob']],
    'new ids' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [unfinishedItem('Bob', 'completed', '8')], ['Bob']],
    'new ids and other spacing' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [[...unfinishedItem('Bob', 'completed', '8'), 'arguments' => '{ "to" : "B\\u006fb" }']], ['Bob']],
    'two equal calls, both under new ids' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '2')], fn (): array => [unfinishedItem('Bob', 'completed', '8'), unfinishedItem('Bob', 'completed', '9')], ['Bob', 'Bob']],
    'two calls, one under its own ids and one under new ones' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '2')], fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '9')], ['Bob', 'Ann']],
    'two calls under new ids, in another order' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '2')], fn (): array => [unfinishedItem('Ann', 'completed', '8'), unfinishedItem('Bob', 'completed', '9')], ['Bob', 'Ann']],
    'only the list has the second' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '2')], ['Bob', 'Ann']],
    'only the list has any' => [[], fn (): array => [unfinishedItem('Bob', 'completed')], ['Bob']],
    'only the stream has the second' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '2')], fn (): array => [unfinishedItem('Bob', 'completed')], ['Bob', 'Ann']],
]);

it('runs nothing when a streamed and a listed call are left that say different things', function (bool $gated, array $streamed, array $listed): void {
    $sent = unfinishedSend('stream', $gated, unfinishedListed($streamed, $listed));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('unfinished tools')->with([
    'other arguments' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [unfinishedItem('Eve', 'completed', '8')]],
    'another name' => [fn (): array => [unfinishedItem('Bob', 'completed')], fn (): array => [[...unfinishedItem('Bob', 'completed', '8'), 'name' => 'mail']]],
    'one of two' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Ann', 'completed', '2')], fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Eve', 'completed', '8')]],
]);

it('tells of a call and asks about it once, under the ids it was streamed with', function (): void {
    expect(unfinishedTold(unfinishedListed([unfinishedItem('Bob', 'completed')], [unfinishedItem('Bob', 'completed', '8')])))->toBe([['fc_1 call_1'], ['fc_1 call_1']]);
});

/**
 * Calls that are opened as {fc_n, call_n} and finished as an item of its own.
 *
 * @param  list<array{0: int, 1: array<string, mixed>, 2: array<string, mixed>, 3?: int}>  $calls  output index, opened, finished, and the finished item's index when it is another
 */
function unfinishedRenamed(array $calls, array $listed, bool $done = true, string $places = 'both', bool $status = true): string
{
    $events = [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]]];
    $opens = in_array($places, ['both', 'the opening'], true);
    $ends = in_array($places, ['both', 'the finished item'], true);

    foreach ($calls as [$index, $opened]) {
        $at = $opens ? ['output_index' => $index] : [];
        $events = [...$events,
            ['type' => 'response.output_item.added', ...$at, 'item' => [...$opened, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.delta', ...$at, 'item_id' => $opened['id'], 'delta' => $opened['arguments']],
            ...($done ? [['type' => 'response.function_call_arguments.done', ...$at, 'item_id' => $opened['id'], 'arguments' => $opened['arguments']]] : []),
        ];
    }

    foreach ($calls as $call) {
        $events[] = ['type' => 'response.output_item.done', ...($ends ? ['output_index' => $call[3] ?? $call[0]] : []), 'item' => $call[2]];
    }

    $reply = unfinishedReply($listed);

    if (! $status) {
        unset($reply['status']);
    }

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [...$events, ['type' => 'response.completed', 'response' => $reply]]));
}

it('runs a call once that is finished under other ids than it was opened with', function (string $places, bool $done, array $listed): void {
    $stream = unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')]], $listed, $done, $places);
    $sent = unfinishedSend('stream', false, $stream);

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob'], 1])
        ->and(unfinishedTold($stream))->toBe([['fc_1 call_1'], ['fc_1 call_1']]);
})->with(['both', 'neither'])->with(['with the finished arguments' => [true], 'without them' => [false]])->with([
    'nothing listed' => [[]],
    'listed as opened' => [fn (): array => [unfinishedItem('Bob', 'completed')]],
    'listed as finished' => [fn (): array => [unfinishedItem('Bob', 'completed', '7')]],
    'listed under new ids' => [fn (): array => [unfinishedItem('Bob', 'completed', '8')]],
]);

it('runs nothing when it cannot be said which opened call a finished item is, or when the two differ', function (array $calls, bool $done, string $places): void {
    $sent = unfinishedSend('stream', false, unfinishedRenamed($calls, [], $done, $places));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with([
    'other arguments' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Eve', 'completed', '7')]]],
    'another name' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), [...unfinishedItem('Bob', 'completed', '7'), 'name' => 'mail']]]],
    'two of each at one place' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')], [0, unfinishedItem('Bob', 'completed', '2'), unfinishedItem('Bob', 'completed', '8')]]],
])->with(['with the finished arguments' => [true], 'without them' => [false]])->with(['both', 'neither']);

it('runs each of two calls once', function (array $calls): void {
    $sent = unfinishedSend('stream', false, unfinishedRenamed($calls, []));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob', 'Bob'], 1]);
})->with([
    'under their own ids, at two places' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed')], [1, unfinishedItem('Bob', 'completed', '2'), unfinishedItem('Bob', 'completed', '2')]]],
    'under their own ids, at one place' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed')], [0, unfinishedItem('Bob', 'completed', '2'), unfinishedItem('Bob', 'completed', '2')]]],
    'finished under other ids, at two places' => [fn (): array => [[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')], [1, unfinishedItem('Bob', 'completed', '2'), unfinishedItem('Bob', 'completed', '8')]]],
]);

it('runs nothing when a call is finished under other ids and then under its own', function (): void {
    $stream = unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')]], []);
    $own = 'data: '.json_encode(['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')])."\n\n";
    $sent = unfinishedSend('stream', false, str_replace('data: {"type":"response.completed"', $own.'data: {"type":"response.completed"', $stream));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
});

dataset('unfinished places', ['at two places' => ['both'], 'only the opening has a place' => ['the opening'], 'only the finished item has a place' => ['the finished item']]);

it('runs nothing when one call was only opened, another only finished, and the completed reply does not list both', function (bool $gated, string $places, bool $done, array $listed, bool $status): void {
    $sent = unfinishedSend('stream', $gated, unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7'), $places === 'both' ? 1 : 0]], $listed, $done, $places, $status));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('unfinished tools')->with('unfinished places')->with(['with the finished arguments' => [true], 'without them' => [false]])->with([
    'nothing listed' => [[], true],
    'only the opened one listed' => [fn (): array => [unfinishedItem('Bob', 'completed')], true],
    'only the finished one listed' => [fn (): array => [unfinishedItem('Bob', 'completed', '7')], true],
    'one listed under new ids' => [fn (): array => [unfinishedItem('Bob', 'completed', '8')], true],
    'one listed in a reply without a status' => [fn (): array => [unfinishedItem('Bob', 'completed', '7')], false],
]);

it('runs both when one call was only opened, another only finished, and the completed reply lists both', function (string $places, array $listed): void {
    $sent = unfinishedSend('stream', false, unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7'), $places === 'both' ? 1 : 0]], $listed, true, $places));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob', 'Bob'], 1]);
})->with('unfinished places')->with([
    'under their own ids' => [fn (): array => [unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')]],
    'under new ids' => [fn (): array => [unfinishedItem('Bob', 'completed', '8'), unfinishedItem('Bob', 'completed', '9')]],
]);

it('runs the call when only one of the two kinds is there', function (bool $opened): void {
    $lines = explode("\n\n", unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'completed', '7')]], []));
    $kept = array_filter($lines, fn (string $line): bool => $opened ? ! str_contains($line, 'response.output_item.done') : ! str_contains($line, 'fc_1'));
    $sent = unfinishedSend('stream', false, implode("\n\n", $kept));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob'], 1]);
})->with(['only opened' => [true], 'only finished' => [false]]);

it('runs nothing when an item ends unfinished under other ids than the call was opened with', function (bool $gated, string $places, int $at): void {
    $sent = unfinishedSend('stream', $gated, unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'incomplete', '7'), $at]], [], true, $places));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('unfinished tools')->with(['at the same place' => ['both', 0], 'at another place' => ['both', 1], 'without places' => ['neither', 0]]);

it('runs the call once when the completed reply lists it as finished beside such an item', function (string $places, int $at): void {
    $sent = unfinishedSend('stream', false, unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), unfinishedItem('Bob', 'incomplete', '7'), $at]], [unfinishedItem('Bob', 'completed')], true, $places));

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob'], 1]);
})->with(['at the same place' => ['both', 0], 'at another place' => ['both', 1], 'without places' => ['neither', 0]]);

/** @return array<string, mixed> */
function unfinishedWords(): array
{
    return ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => 'I cannot help.']]];
}

/** The same stream in which the model also declines, before the reply of the end. */
function unfinishedDeclined(string $stream): string
{
    $words = ['type' => 'response.refusal.delta', 'output_index' => 5, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => 'I cannot help.'];

    return str_replace('data: {"type":"response.completed"', 'data: '.json_encode($words)."\n\n".'data: {"type":"response.completed"', $stream);
}

/** @return array{?string, list<string>, ?FinishReason, mixed, list<string>} error, what ran, how it ended, the refusal, the calls the app is told of */
function unfinishedEnd(bool $gated, string $stream): array
{
    $sent = unfinishedSend('stream', $gated, $stream);
    $end = null;
    $told = [];

    try {
        foreach (Prism::text()->using('openai', 'gpt-5')->withTools([Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = ''): string => $to)->requiresApproval($gated)])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            if ($event instanceof ToolCallEvent) {
                $told[] = $event->toolCall->id;
            }
            if ($event instanceof StreamEndEvent) {
                $end = $event;
            }
        }
    } catch (Throwable) {
    }

    return [$sent['class'], $sent['ran'], $end?->finishReason, $end?->additionalContent['refusal'] ?? null, $told];
}

/** A stream that opens one call and does not finish it. */
function unfinishedOpened(string $form, array $listed = [], array $more = []): string
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...unfinishedItem('Bob', 'in_progress'), 'arguments' => '']],
        ...($form === 'nothing' ? [] : [['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{"to":"Bob"}']]),
        ...($form === 'the finished arguments' ? [['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"to":"Bob"}']] : []),
        ...$more,
        ['type' => 'response.completed', 'response' => unfinishedReply($listed)],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

it('ends with the refusal and drops a call that was only opened', function (bool $gated, string $form, array $more): void {
    expect(unfinishedEnd($gated, unfinishedDeclined(unfinishedOpened($form, [], $more))))
        ->toBe([null, [], FinishReason::Refusal, 'I cannot help.', $form === 'the finished arguments' ? ['fc_1'] : []]);
})->with('unfinished tools')->with(['nothing', 'pieces', 'the finished arguments'])->with([
    'alone' => [[]],
    'its item ends unfinished' => [fn (): array => [['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'incomplete')]]],
    'an item under other ids ends unfinished' => [fn (): array => [['type' => 'response.output_item.done', 'output_index' => 1, 'item' => unfinishedItem('Bob', 'incomplete', '7')]]],
]);

it('ends with the refusal also when only the completed reply holds its words', function (bool $gated, string $form): void {
    [$class, $ran, $reason] = unfinishedEnd($gated, unfinishedOpened($form, [unfinishedWords()]));

    expect([$class, $ran, $reason])->toBe([null, [], FinishReason::Refusal]);
})->with('unfinished tools')->with(['nothing', 'pieces', 'the finished arguments']);

it('ends with the refusal when another call was finished and never opened', function (bool $gated): void {
    $other = ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => unfinishedItem('Ann', 'completed', '7')];

    expect(unfinishedEnd($gated, unfinishedDeclined(unfinishedOpened('the finished arguments', [], [$other]))))
        ->toBe([null, [], FinishReason::Refusal, 'I cannot help.', ['fc_1', 'fc_7']]);
})->with('unfinished tools');

it('still fails a declined reply that lists its call as unfinished', function (bool $gated): void {
    [$class, $ran] = unfinishedEnd($gated, unfinishedDeclined(unfinishedOpened('the finished arguments', [unfinishedItem('Bob', 'incomplete')])));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with('unfinished tools');

it('still fails a reply without a refusal whose call was only opened', function (bool $gated, string $form): void {
    [$class, $ran] = unfinishedEnd($gated, unfinishedOpened($form));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with('unfinished tools')->with(['nothing', 'pieces']);

/** The same stream whose completed reply names a reason why it stopped. */
function unfinishedLimited(string $stream, string $reason = 'max_output_tokens', bool $status = true): string
{
    $stream = str_replace('"object":"response"', '"object":"response","incomplete_details":{"reason":"'.$reason.'"}', $stream);

    return $status ? $stream : str_replace('"model":"gpt-5","status":"completed"', '"model":"gpt-5"', $stream);
}

it('ends with the token limit and drops a call that was only opened', function (bool $gated, string $form, bool $status): void {
    expect(unfinishedEnd($gated, unfinishedLimited(unfinishedOpened($form), status: $status)))
        ->toBe([null, [], FinishReason::Length, null, $form === 'the finished arguments' ? ['fc_1'] : []]);
})->with('unfinished tools')->with(['nothing', 'pieces', 'the finished arguments'])->with(['completed' => [true], 'no status' => [false]]);

it('ends with the refusal when a reply names the token limit too', function (string $form): void {
    foreach ([unfinishedDeclined(unfinishedOpened($form)), unfinishedOpened($form, [unfinishedWords()])] as $stream) {
        [$class, $ran, $reason] = unfinishedEnd(false, unfinishedLimited($stream));

        expect([$class, $ran, $reason])->toBe([null, [], FinishReason::Refusal]);
    }
})->with(['nothing', 'pieces', 'the finished arguments']);

it('runs a finished or listed call of a completed reply that names the token limit', function (string $form, array $listed, array $more, array $ran): void {
    [$class, $did, $reason] = unfinishedEnd(false, unfinishedLimited(unfinishedOpened($form, $listed, $more)));

    expect([$class, $did, $reason])->toBe([null, $ran, FinishReason::ToolCalls]);
})->with([
    'listed' => ['pieces', fn (): array => [unfinishedItem('Bob', 'completed')], [], ['Bob']],
    'finished' => ['pieces', [], fn (): array => [['type' => 'response.output_item.done', 'output_index' => 0, 'item' => unfinishedItem('Bob', 'completed')]], ['Bob']],
    'another one finished' => ['the finished arguments', [], fn (): array => [['type' => 'response.output_item.done', 'output_index' => 1, 'item' => unfinishedItem('Ann', 'completed', '7')]], ['Ann']],
]);

it('still fails a completed reply that names the token limit when its call is listed as unfinished', function (bool $gated): void {
    [$class, $ran] = unfinishedEnd($gated, unfinishedLimited(unfinishedOpened('the finished arguments', [unfinishedItem('Bob', 'incomplete')])));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with('unfinished tools');

it('still fails a completed reply with another reason whose call was only opened', function (string $form): void {
    [$class, $ran] = unfinishedEnd(false, unfinishedLimited(unfinishedOpened($form), 'content_filter'));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with(['nothing', 'pieces']);

it('still fails a stream that contradicts itself, however the reply ends', function (bool $limited, array $second): void {
    $stream = unfinishedOpened('pieces', [], [['type' => 'response.output_item.added', 'output_index' => 0, 'item' => $second]]);
    [$class, $ran] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with([
    'one place with two names' => [fn (): array => [...unfinishedItem('Bob', 'in_progress', '2'), 'name' => 'mail', 'arguments' => '']],
    'one item opened twice with other content' => [fn (): array => unfinishedItem('Eve', 'in_progress')],
    'one id for two calls' => [fn (): array => [...unfinishedItem('Bob', 'in_progress', '2'), 'call_id' => 'call_1', 'arguments' => '']],
]);

it('stores no dropped call, and the conversation goes on', function (bool $gated, bool $limited, bool $beside, array $stored): void {
    $more = $beside ? [
        ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => [...unfinishedItem('Ann', 'in_progress', '7'), 'arguments' => '']],
        ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => unfinishedItem('Ann', 'completed', '7')],
    ] : [];
    $stream = unfinishedOpened('the finished arguments', [], $more);
    unfinishedSend('stream', $gated, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = ''): string => $to)->requiresApproval($gated);
    $events = iterator_to_array(Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream(), false);
    $told = array_values(array_map(fn (ToolCallEvent $event): string => $event->toolCall->id, array_filter($events, fn (object $event): bool => $event instanceof ToolCallEvent)));
    $messages = StreamedMessages::fromEvents($events)->all();
    $calls = $items = [];

    foreach ($messages as $message) {
        if ($message instanceof AssistantMessage) {
            $calls = [...$calls, ...array_column($message->toolCalls, 'id')];
            $items = [...$items, ...array_column(array_filter($message->additionalContent['output_items'] ?? [], fn (array $item): bool => $item['type'] === 'function_call'), 'id')];
        }
    }

    expect($told)->toBe($beside ? ['fc_1', 'fc_7'] : ['fc_1'])
        ->and($calls)->toBe($stored)
        ->and(array_values(array_diff($items, $stored)))->toBe([]);

    if ($gated && $stored !== []) {
        return;
    }

    $wire = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$wire) {
        $wire = $request->data()['input'];

        return Http::response(unfinishedReply([['type' => 'message', 'id' => 'msg_2', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'OK', 'annotations' => []]]]]));
    });
    $text = Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMessages([new UserMessage('GO'), ...$messages, new UserMessage('AND')])->asText()->text;

    expect($text)->toBe('OK')
        ->and(array_column(array_filter($wire, fn (array $item): bool => ($item['type'] ?? null) === 'function_call'), 'call_id'))->toBe($stored === [] ? [] : ['call_7']);
})->with('unfinished tools')->with([
    'a refusal' => [false, false, []],
    'the token limit' => [true, false, []],
    'a refusal beside a finished call' => [false, true, []],
    'the token limit beside a finished call' => [true, true, ['fc_7']],
]);

it('keeps the call_id a call was opened with when the finished item has none', function (array $listed): void {
    $finished = array_diff_key(unfinishedItem('Bob', 'completed', '2'), ['call_id' => true]);
    $stream = unfinishedRenamed([[0, unfinishedItem('Bob', 'completed'), $finished]], $listed);
    $sent = unfinishedSend('stream', false, $stream);

    expect([$sent['class'], $sent['ran'], $sent['requests']])->toBe([null, ['Bob'], 1])
        ->and(unfinishedTold($stream))->toBe([['fc_1 call_1'], ['fc_1 call_1']]);
})->with([
    'nothing listed' => [[]],
    'listed as opened' => [fn (): array => [unfinishedItem('Bob', 'completed')]],
    'listed as finished' => [fn (): array => [array_diff_key(unfinishedItem('Bob', 'completed', '2'), ['call_id' => true])]],
]);

/** One call opened as fc_1 and one finished as fc_7, both at this place or without one. */
function unfinishedStrangers(?int $at, string $form, ?string $arguments, array $listed = []): string
{
    $place = $at === null ? [] : ['output_index' => $at];
    $finished = [...unfinishedItem('Bob', 'completed', '7'), 'arguments' => $arguments];
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', ...$place, 'item' => [...unfinishedItem('Bob', 'in_progress'), 'arguments' => '']],
        ...($form === 'pieces' ? [['type' => 'response.function_call_arguments.delta', ...$place, 'item_id' => 'fc_1', 'delta' => '{"to": "Bob"}']] : []),
        ...($form === 'the finished arguments' ? [['type' => 'response.function_call_arguments.done', ...$place, 'item_id' => 'fc_1', 'arguments' => '{"to": "Bob"}']] : []),
        ['type' => 'response.output_item.done', ...$place, 'item' => $finished],
        ['type' => 'response.completed', 'response' => unfinishedReply($listed)],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

it('fails when nothing was sent for the opened call and neither item has a place', function (bool $gated, ?string $arguments, array $listed): void {
    [$class, $ran] = unfinishedEnd($gated, unfinishedStrangers(null, 'nothing', $arguments, $listed));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with('unfinished tools')->with(['with arguments' => ['{"to":"Bob"}'], 'empty text' => [''], 'null' => [null]])
    ->with(['nothing listed' => [[]], 'the finished one listed' => [fn (): array => [unfinishedItem('Bob', 'completed', '7')]]]);

it('fails when the finished call without a place has no arguments and the opened one has', function (string $form): void {
    [$class, $ran] = unfinishedEnd(false, unfinishedStrangers(null, $form, ''));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with(['pieces', 'the finished arguments']);

it('runs the one call under its opening ids when the arguments sent for it are the finished ones', function (?int $at, string $form): void {
    $stream = unfinishedStrangers($at, $form, '{"to":"Bob"}');

    expect(unfinishedEnd(false, $stream))->toBe([null, ['Bob'], FinishReason::ToolCalls, null, ['fc_1']])
        ->and(unfinishedTold($stream)[0])->toBe(['fc_1 call_1']);
})->with([
    'pieces, no place' => [null, 'pieces'], 'the finished arguments, no place' => [null, 'the finished arguments'],
    'pieces, one place' => [0, 'pieces'], 'nothing sent, one place' => [0, 'nothing'],
]);

it('drops the opened call without a place when the model declines or stops at the token limit', function (bool $limited): void {
    $stream = unfinishedStrangers(null, 'nothing', '{"to":"Bob"}');

    expect(unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream)))
        ->toBe($limited ? [null, ['Bob'], FinishReason::ToolCalls, null, ['fc_7']] : [null, [], FinishReason::Refusal, 'I cannot help.', ['fc_7']]);
})->with(['the token limit' => [true], 'a refusal' => [false]]);

it('names a dropped call in the event that ends the step', function (bool $limited, bool $beside): void {
    $more = $beside ? [
        ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => [...unfinishedItem('Ann', 'in_progress', '7'), 'arguments' => '']],
        ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => unfinishedItem('Ann', 'completed', '7')],
    ] : [];
    $stream = unfinishedOpened('the finished arguments', [], $more);
    unfinishedSend('stream', false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(fn (string $to = ''): string => $to);
    $dropped = $written = [];

    foreach (Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
        if ($event instanceof StepFinishEvent) {
            $dropped = [...$dropped, ...$event->droppedToolCallIds];
            $written = [...$written, ...$event->toArray()['dropped_tool_call_ids'] ?? []];
        }
    }

    expect($dropped)->toBe(['fc_1'])->and($written)->toBe(['fc_1']);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with(['alone' => [false], 'beside a finished call' => [true]]);

/**
 * One call opened as fc_1 with these arguments and never finished, one finished
 * as fc_7 and never opened, and a whole one after them.
 *
 * @param  array{?int, ?int, ?int}  $places
 */
function unfinishedLost(array $places, string $sent, string $finished, array $listed = [], string $name = 'pay', string $form = 'pieces'): string
{
    [$first, $second, $third] = array_map(fn (?int $at): array => $at === null ? [] : ['output_index' => $at], $places);
    $opened = [...unfinishedItem('Bob', 'in_progress'), 'name' => $name];
    $last = unfinishedItem('Ann', 'completed', '3');
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', ...$first, 'item' => [...$opened, 'arguments' => $form === 'the opened item' ? $sent : '']],
        ...($form === 'pieces' ? [['type' => 'response.function_call_arguments.delta', ...$first, 'item_id' => 'fc_1', 'delta' => $sent]] : []),
        ...($form === 'the finished arguments' ? [['type' => 'response.function_call_arguments.done', ...$first, 'item_id' => 'fc_1', 'arguments' => $sent]] : []),
        ['type' => 'response.output_item.done', ...$second, 'item' => [...unfinishedItem('Bob', 'completed', '7'), 'arguments' => $finished]],
        ['type' => 'response.output_item.added', ...$third, 'item' => [...$last, 'arguments' => '', 'status' => 'in_progress']],
        ['type' => 'response.output_item.done', ...$third, 'item' => $last],
        ['type' => 'response.completed', 'response' => unfinishedReply($listed)],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

it('fails when the arguments of a dropped call could be those of a finished one without any', function (bool $limited, array $places, string $sent, string $form): void {
    $stream = unfinishedLost($places, $sent, '', form: $form);
    [$class, $ran] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $ran])->toBe([PrismStreamDecodeException::class, []]);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with([
    'no places' => [[null, null, null]], 'only the opened one has a place' => [[0, null, null]], 'only the finished one has a place' => [[null, 0, null]],
])->with(['whole' => ['{"to":"Bob"}'], 'cut off' => ['{"to":"Bo']])->with(['pieces', 'the finished arguments', 'the opened item']);

it('gives the finished calls when the arguments of the dropped one are not theirs', function (bool $limited, string $stream, array $ran): void {
    [$class, $did, $reason] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $did, $reason])->toBe($limited ? [null, $ran, FinishReason::ToolCalls] : [null, [], FinishReason::Refusal]);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with([
    'an empty object was sent' => [fn (): string => unfinishedLost([null, null, null], '{}', ''), ['', 'Ann']],
    'the finished one has arguments' => [fn (): string => unfinishedLost([null, null, null], '{"to":"Eve"}', '{"to":"Bob"}'), ['Bob', 'Ann']],
    'the finished one has an empty object' => [fn (): string => unfinishedLost([null, null, null], '{"to":"Eve"}', '{}'), ['', 'Ann']],
    'both have a place' => [fn (): string => unfinishedLost([0, 1, 2], '{"to":"Bob"}', ''), ['', 'Ann']],
    'another name' => [fn (): string => unfinishedLost([null, null, null], '{"to":"Bob"}', '', name: 'mail'), ['', 'Ann']],
    'both are listed' => [fn (): string => unfinishedLost([null, null, null], '{"to":"Bob"}', '', [unfinishedItem('Bob', 'completed'), [...unfinishedItem('Bob', 'completed', '7'), 'arguments' => ''], unfinishedItem('Ann', 'completed', '3')]), ['Bob', '', 'Ann']],
    'the list has the arguments of the finished one' => [fn (): string => unfinishedLost([null, null, null], '{"to":"Eve"}', '', [unfinishedItem('Bob', 'completed', '7'), unfinishedItem('Ann', 'completed', '3')]), ['Bob', 'Ann']],
]);

/** The events of a call that is opened as fc_1 without a place, then these events and the reply, which can list calls. */
function unfinishedBeside(array $events, array $listed, ?int $at = null): string
{
    $all = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', ...($at === null ? [] : ['output_index' => $at]), 'item' => [...unfinishedItem('Bob', 'in_progress'), 'arguments' => '']],
        ...$events,
        ['type' => 'response.completed', 'response' => unfinishedReply($listed)],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $all));
}

it('fails as well when the call without arguments is only listed', function (bool $limited, ?int $at, ?string $arguments): void {
    $piece = ['type' => 'response.function_call_arguments.delta', ...($at === null ? [] : ['output_index' => $at]), 'item_id' => 'fc_1', 'delta' => '{"to":"Bob"}'];
    $stream = unfinishedBeside([$piece], [[...unfinishedItem('Bob', 'completed', '7'), 'arguments' => $arguments], unfinishedItem('Ann', 'completed', '3')], $at);
    [$class, $ran] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $ran])->toBe($arguments === '{"to":"Eve"}' ? [null, $limited ? ['Eve', 'Ann'] : []] : [PrismStreamDecodeException::class, []]);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with(['no place' => [null], 'the place it is listed at' => [0], 'another place' => [4]])
    ->with(['empty text' => [''], 'null' => [null], 'its own arguments' => ['{"to":"Eve"}']]);

it('fails when the arguments of a dropped call name the place of a call that is given', function (bool $limited, bool $whole, bool $own): void {
    $given = unfinishedItem('Ann', 'completed', '3');
    $sent = ['output_index' => $own ? 1 : 0, 'item_id' => 'fc_1'];
    $stream = unfinishedBeside([
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$given, 'arguments' => '', 'status' => 'in_progress']],
        $whole ? ['type' => 'response.function_call_arguments.done', ...$sent, 'arguments' => '{"to":"Bob"}'] : ['type' => 'response.function_call_arguments.delta', ...$sent, 'delta' => '{"to":"Bob"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $given],
    ], [], $own ? 1 : null);
    [$class, $ran] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $ran])->toBe($own ? [null, $limited ? ['Ann'] : []] : [PrismStreamDecodeException::class, []]);
})->with(['the token limit' => [true], 'a refusal' => [false]])->with(['a piece' => [false], 'the finished arguments' => [true]])->with(['the place of the given call' => [false], 'its own place' => [true]]);

it('gives a finished call the arguments that came under its own id, beside a dropped call with others', function (bool $limited): void {
    $last = unfinishedItem('Ann', 'completed', '3');
    $stream = unfinishedBeside([
        ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '{"to":"Bob"}'],
        ['type' => 'response.output_item.done', 'item' => [...unfinishedItem('Eve', 'completed', '7'), 'arguments' => '']],
        ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_7', 'delta' => '{"to":"Eve"}'],
        ['type' => 'response.output_item.added', 'item' => [...$last, 'arguments' => '', 'status' => 'in_progress']],
        ['type' => 'response.output_item.done', 'item' => $last],
    ], []);
    [$class, $ran] = unfinishedEnd(false, $limited ? unfinishedLimited($stream) : unfinishedDeclined($stream));

    expect([$class, $ran])->toBe([null, $limited ? ['Eve', 'Ann'] : []]);
})->with(['the token limit' => [true], 'a refusal' => [false]]);
