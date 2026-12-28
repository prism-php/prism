<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Tests\Fixtures\FixtureResponse;

/*
 * An Anthropic call that arrives without an id is given one, and a Responses
 * call without an item id goes by its call_id. A Responses call with neither
 * is refused before anything runs.
 *
 * Every row reads what ran and the ids in the bodies of the requests.
 */

/**
 * @param  array<string, mixed>  $ids  the id fields the call arrives with
 * @return array{ran: list<string>, bodies: list<array<string, mixed>>, error: ?Throwable}
 */
function withoutIdSend(string $format, string $way, array $ids): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $item = ['type' => 'function_call', ...$ids, 'name' => 'pay', 'arguments' => '{"to":"Bob"}', 'status' => 'completed'];
    $block = ['type' => 'tool_use', ...$ids, 'name' => 'pay', 'input' => ['to' => 'Bob']];
    $reply = fn (array $content, string $stop): array => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $content, 'stop_reason' => $stop, 'usage' => $usage];
    $output = fn (array $items): array => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $items, 'usage' => $usage];
    $text = '{"a":"done"}';
    $replies = $format === 'anthropic'
        ? [$reply([$block], 'tool_use'), $reply([['type' => 'text', 'text' => $text]], 'end_turn')]
        : [$output([$item]), $output([['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]])];

    if ($way === 'stream') {
        $events = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
        $open = ['type' => 'message_start', 'message' => [...$reply([], ''), 'stop_reason' => null]];
        $replies = [
            $events([$open, ['type' => 'content_block_start', 'index' => 0, 'content_block' => [...$block, 'input' => (object) []]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"to":"Bob"}']],
                ['type' => 'content_block_stop', 'index' => 0], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]),
            $events([$open, ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
                ['type' => 'content_block_stop', 'index' => 0], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']]),
        ];
    }

    $ran = $bodies = [];
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $replies, $way) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response($replies[count($bodies) - 1], 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('Pay')->withStringParameter('to', 'to')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'paid';
    });
    $request = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a'])) : Prism::text())
        ->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go');
    $error = null;

    try {
        match ($way) {
            'stream' => iterator_count($request->asStream()),
            'structured' => $request->asStructured(),
            'text' => $request->asText(),
        };
    } catch (Throwable $e) {
        $error = $e;
    }

    return ['ran' => $ran, 'bodies' => $bodies, 'error' => $error];
}

it('gives an Anthropic call that has no id one', function (string $way, array $ids): void {
    $sent = withoutIdSend('anthropic', $way, $ids);

    expect($sent['error'])->toBeNull()
        ->and($sent['ran'])->toBe(['Bob'])
        ->and($sent['bodies'])->toHaveCount(2);

    $blocks = array_merge(...array_map(fn (array $message): array => is_array($message['content']) ? $message['content'] : [], $sent['bodies'][1]['messages']));
    $calls = array_column(array_filter($blocks, fn (array $block): bool => $block['type'] === 'tool_use'), 'id');
    $results = array_column(array_filter($blocks, fn (array $block): bool => $block['type'] === 'tool_result'), 'tool_use_id');

    expect($calls)->toHaveCount(1)
        ->and($calls[0])->toMatch('/^[a-zA-Z0-9_-]+$/')
        ->and($results)->toBe($calls);
})->with(['text', 'structured', 'stream'])->with(['absent' => [[]], 'null' => [['id' => null]], 'empty' => [['id' => '']]]);

it('pairs a Responses call that has no item id by its call_id', function (string $way, array $ids): void {
    $sent = withoutIdSend('responses', $way, [...$ids, 'call_id' => 'call_1']);
    $input = $sent['bodies'][1]['input'] ?? [];
    $pairs = array_values(array_filter($input, fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')));

    expect($sent['error'])->toBeNull()
        ->and($sent['ran'])->toBe(['Bob'])
        ->and(array_column($pairs, 'type'))->toBe(['function_call', 'function_call_output'])
        ->and(array_column($pairs, 'call_id'))->toBe(['call_1', 'call_1']);
})->with(['text', 'structured'])->with(['absent' => [[]], 'null' => [['id' => null]]]);

it('refuses a Responses call that has no id at all', function (string $way): void {
    $sent = withoutIdSend('responses', $way, []);

    expect($sent['error'])->toBeInstanceOf(PrismException::class)
        ->and(method_exists($sent['error'], 'code') ? $sent['error']->code() : null)->toBe('invalid_tool_call_id')
        ->and($sent['ran'])->toBe([])
        ->and($sent['bodies'])->toHaveCount(1);
})->with(['text', 'structured']);

it('sends two recorded calls and their results under the call_ids they arrived with', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    FixtureResponse::fakeResponseSequence('v1/responses', 'openai/gpt6-stream-commentary-tools');
    $tool = Tool::as('get_weather')->for('Weather')->withStringParameter('city', 'City')->using(fn (string $city): string => $city);
    iterator_count(Prism::text()->using('openai', 'gpt-6.1-sol')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->asStream());

    $input = json_decode((string) Http::recorded()[1][0]->body(), true)['input'];
    $pairs = array_values(array_filter($input, fn (array $item): bool => str_starts_with($item['type'] ?? '', 'function_call')));

    // The items as recorded: the provider's own lines are the expectation.
    $recorded = [];

    foreach (file(dirname(__DIR__).'/Fixtures/openai/gpt6-stream-commentary-tools-1.json') ?: [] as $line) {
        $event = json_decode(substr($line, 6), true);

        if (($event['type'] ?? null) === 'response.output_item.done' && $event['item']['type'] === 'function_call') {
            $recorded[] = $event['item'];
        }
    }

    // The order of the fields of an object says nothing.
    $sorted = fn (array $items): array => array_map(function (array $item): array {
        ksort($item);

        return $item;
    }, $items);

    expect($recorded)->toHaveCount(2)
        ->and(array_map(fn (array $item): string => substr((string) $item['id'], 0, 3), $recorded))->toBe(['fc_', 'fc_'])
        ->and($sorted(array_slice($pairs, 0, 2)))->toBe($sorted($recorded))
        ->and(array_slice($pairs, 2))->toBe([
            ['type' => 'function_call_output', 'call_id' => 'call_9XZrHVWeYdSdyLpGJczIok1d', 'output' => 'Detroit'],
            ['type' => 'function_call_output', 'call_id' => 'call_LELisaCXtPpRoKvbM4434ouZ', 'output' => 'Chicago'],
        ]);
});

it('sends no item id for a Responses call that arrived without one', function (string $way): void {
    $sent = withoutIdSend('responses', $way, ['call_id' => 'call_1']);

    expect($sent['bodies'])->toHaveCount(2);
    $calls = array_values(array_filter($sent['bodies'][1]['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));

    expect($calls)->toHaveCount(1)
        ->and($calls[0])->not->toHaveKey('id');
})->with(['text', 'structured']);
