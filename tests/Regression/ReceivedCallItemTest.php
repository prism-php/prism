<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

/*
 * On OpenAI Responses the next request holds a call's item as the provider
 * sent it: its own fields, in its order, and no field it did not send. Read:
 * the text of the second request, and what the tool was given.
 */

/** @return array{ran: list<string>, bodies: list<string>} */
function receivedItemSend(bool $stream, array $item, bool $finishedItem): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    $response = fn (array $output): array => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $done = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'DONE', 'annotations' => []]]];

    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $stream, $item, $finishedItem, $sse, $response, $done) {
        $bodies[] = (string) $request->body();
        $first = count($bodies) === 1;

        if (! $stream) {
            return Http::response($response([$first ? $item : $done]));
        }

        $place = ['output_index' => 0, 'item_id' => $item['id']];

        return Http::response($sse($first ? [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '']],
            ['type' => 'response.function_call_arguments.done', ...$place, 'arguments' => $item['arguments']],
            ...($finishedItem ? [['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item]] : []),
            ['type' => 'response.completed', 'response' => $response($finishedItem ? [$item] : [])],
        ] : [
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'DONE'],
            ['type' => 'response.completed', 'response' => $response([$done])],
        ]), 200, ['Content-Type' => 'text/event-stream']);
    });

    $request = Prism::text()->using('openai', 'm')->withMaxSteps(2)->withPrompt('GO')
        ->withTools([Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
            $ran[] = $to;

            return 'PAID';
        })]);
    $stream ? iterator_count($request->asStream()) : $request->asText();

    return ['ran' => $ran, 'bodies' => $bodies];
}

/** The call items of a request, as text, so that the order of the fields counts. */
function receivedItemsSent(string $body): array
{
    return array_map(json_encode(...), array_values(array_filter(json_decode($body, true)['input'] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call')));
}

it('sends a received call item back with the fields it came with', function (bool $stream, array $item): void {
    $sent = receivedItemSend($stream, $item, finishedItem: true);

    expect($sent['ran'])->toBe(['Ann'])
        ->and($sent['bodies'])->toHaveCount(2)
        ->and(receivedItemsSent($sent['bodies'][1]))->toBe([json_encode($item)]);
})->with(['whole' => [false], 'streamed' => [true]])->with([
    'with a status' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'pay', 'arguments' => '{"to":"Ann"}']],
    'with a status, in another order' => [['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"to":"Ann"}', 'call_id' => 'call_1', 'name' => 'pay']],
    'without a status' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"Ann"}']],
    'without a status, in another order' => [['arguments' => '{"to":"Ann"}', 'call_id' => 'call_1', 'name' => 'pay', 'type' => 'function_call', 'id' => 'fc_1']],
]);

it('sends an item for a streamed call that came without a finished one', function (): void {
    $sent = receivedItemSend(true, ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"Ann"}'], finishedItem: false);

    expect($sent['ran'])->toBe(['Ann'])
        ->and($sent['bodies'])->toHaveCount(2)
        ->and(array_map(fn (string $item): array => json_decode($item, true), receivedItemsSent($sent['bodies'][1])))->toEqual([
            ['type' => 'function_call', 'status' => 'completed', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"Ann"}'],
        ]);
});
