<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/**
 * An openai-compatible provider configured for the Responses format sends
 * stored tool calls and results under the same rules as OpenAI: every output
 * answers a call the request carries, under a call id that is not empty, or
 * the request does not go out at all, and no tool runs. A result whose call_id
 * is of no call goes out as it is stored where no tool runs before the request.
 *
 * The check reads only what went over the wire and how often the tool ran.
 */
beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers', array_merge((array) config('prism.providers'), [
        'lm' => ['driver' => 'openai-compatible', 'url' => 'https://compat.test/v1', 'api_format' => 'responses'],
    ]));
});

/**
 * @return array{sent: list<array<string, mixed>>, ran: int, refused: ?string}
 */
function compatibleResponsesSend(string $path, ?string $resultId, ?string $itemCallId, ?string $answeredAs, bool $withItems): array
{
    $sent = [];
    $ran = 0;

    Http::fake(function (Request $request) use (&$sent, $path) {
        $sent[] = json_decode((string) $request->body(), true);

        if ($path === 'stream') {
            return Http::response(implode('', [
                "data: {\"type\":\"response.created\",\"response\":{\"id\":\"resp_n\",\"model\":\"local-model\",\"created_at\":1}}\n\n",
                "data: {\"type\":\"response.output_text.delta\",\"delta\":\"Done.\"}\n\n",
                "data: {\"type\":\"response.completed\",\"response\":{\"id\":\"resp_n\",\"model\":\"local-model\",\"status\":\"completed\",\"usage\":{\"input_tokens\":1,\"output_tokens\":1}}}\n\n",
            ]), 200, ['Content-Type' => 'text/event-stream']);
        }

        $text = $path === 'structured' ? '{"answer":"Done."}' : 'Done.';

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'local-model',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]]]);
    });

    $tool = (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran++;

            return 'Sunny';
        });

    $item = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'name' => 'weather'];

    if ($itemCallId !== null) {
        $item['call_id'] = $itemCallId;
    }

    $messages = [
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId)], $withItems ? ['output_items' => [$item]] : []),
        new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', $answeredAs)]),
        new UserMessage('Again?'),
    ];

    $refused = null;

    try {
        if ($path === 'structured') {
            Prism::structured()->using('lm', 'local-model')->withSchema(new ObjectSchema('out', 'Out', [new StringSchema('answer', 'Answer')], ['answer']))
                ->withTools([$tool])->withMessages($messages)->asStructured();
        } elseif ($path === 'stream') {
            foreach (Prism::text()->using('lm', 'local-model')->withTools([$tool])->withMessages($messages)->asStream() as $event) {
                // drained
            }
        } else {
            Prism::text()->using('lm', 'local-model')->withTools([$tool])->withMessages($messages)->asText();
        }
    } catch (Throwable $failure) {
        $refused = $failure::class;
    }

    return ['sent' => $sent, 'ran' => $ran, 'refused' => $refused];
}

/**
 * The call ids of the function calls and outputs a request body carries.
 *
 * @param  array<string, mixed>  $body
 * @return array{calls: list<mixed>, outputs: list<mixed>}
 */
function compatibleResponsesWireIds(array $body): array
{
    $calls = [];
    $outputs = [];

    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[] = $item['call_id'] ?? null;
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $outputs[] = $item['call_id'] ?? null;
        }
    }

    return ['calls' => $calls, 'outputs' => $outputs];
}

dataset('compatible responses paths', ['text', 'structured', 'stream']);

dataset('compatible responses shapes', [
    'own id, item names it, result names it, with items' => [null, 'fc_1', 'fc_1', true],
    'own id, item names it, result names it, no items' => [null, 'fc_1', 'fc_1', false],
    'own id, item has no call id, with items' => [null, null, 'fc_1', true],
    'own id, item has no call id, no items' => [null, null, 'fc_1', false],
    'own id, result has no call id, with items' => [null, 'fc_1', null, true],
    'own id, result has no call id, no items' => [null, 'fc_1', null, false],
    'own id, item names another call, with items' => [null, 'call_9', 'fc_1', true],
    'own id, item names another call, no items' => [null, 'call_9', 'fc_1', false],
    'call id, all name it, with items' => ['call_1', 'call_1', 'call_1', true],
    'call id, all name it, no items' => ['call_1', 'call_1', 'call_1', false],
]);

it('sends a compatible Responses request only with every output answering a call it carries', function (string $path, ?string $resultId, ?string $itemCallId, ?string $answeredAs, bool $withItems): void {
    $outcome = compatibleResponsesSend($path, $resultId, $itemCallId, $answeredAs, $withItems);

    expect($outcome['ran'])->toBe(0);

    foreach ($outcome['sent'] as $body) {
        $ids = compatibleResponsesWireIds($body);

        foreach ([...$ids['calls'], ...$ids['outputs']] as $id) {
            expect(is_string($id) && $id !== '')->toBeTrue('a tool item went out with no call id: '.json_encode($ids));
        }

        foreach ($ids['outputs'] as $id) {
            expect(in_array($id, $ids['calls'], true))->toBeTrue('an output went out answering no call it carries: '.json_encode($ids));
        }
    }
})->with('compatible responses paths')->with('compatible responses shapes');

it('sends a result whose call_id is of no call as it is stored, and runs nothing', function (string $path, ?string $resultId, bool $withItems): void {
    $callId = $resultId ?? 'fc_1';
    $outcome = compatibleResponsesSend($path, $resultId, $callId, 'call_9', $withItems);

    expect($outcome['ran'])->toBe(0)
        ->and($outcome['refused'])->toBeNull()
        ->and(array_map(compatibleResponsesWireIds(...), $outcome['sent']))->toBe([['calls' => [$callId], 'outputs' => ['call_9']]]);
})->with('compatible responses paths')->with([
    'own id, with items' => [null, true],
    'own id, no items' => [null, false],
    'call id, with items' => ['call_1', true],
    'call id, no items' => ['call_1', false],
]);

it('still sends the well-formed compatible Responses histories', function (string $path, ?string $resultId, ?string $itemCallId, ?string $answeredAs, bool $withItems): void {
    $outcome = compatibleResponsesSend($path, $resultId, $itemCallId, $answeredAs, $withItems);

    expect($outcome['refused'])->toBeNull()
        ->and($outcome['sent'])->toHaveCount(1)
        ->and(compatibleResponsesWireIds($outcome['sent'][0]))->toBe(['calls' => [$itemCallId], 'outputs' => [$itemCallId]])
        ->and($outcome['ran'])->toBe(0);
})->with('compatible responses paths')->with([
    'own id, item names it, result names it, with items' => [null, 'fc_1', 'fc_1', true],
    'call id, all name it, with items' => ['call_1', 'call_1', 'call_1', true],
    'call id, all name it, no items' => ['call_1', 'call_1', 'call_1', false],
]);
