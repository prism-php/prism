<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

// On the OpenAI Responses API an approval names its call by the item id. Two
// calls of one reply that share it cannot be told apart by their approvals:
// both are asked about, neither runs, and the model is told. Their call ids
// differ, so the request can still be sent.

it('runs two approved calls of a reply only when each has an item id of its own', function (string $secondItemId, array $ran, array $told): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');

    $call = fn (string $id, string $callId, string $to): array => ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => 'pay', 'arguments' => json_encode(['to' => $to]), 'status' => 'completed'];
    $calls = [$call('fc_1', 'call_1', 'Bob'), $call($secondItemId, 'call_2', 'Eve')];
    $text = [['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];
    $bodies = new ArrayObject;
    $paid = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $calls, $text) {
        $bodies[] = $request->body();

        return Http::response(['id' => 'resp_'.count($bodies), 'model' => 'm', 'status' => 'completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'output' => count($bodies) === 1 ? $calls : $text]);
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($paid): string {
        $paid[] = $to;

        return "paid {$to}";
    });
    $send = fn (array $messages): array => Prism::text()->using('openai', 'm')->withTools([$pay])->withMaxSteps(3)->withMessages($messages)->asText()->messages->all();

    $held = $send([new UserMessage('go')]);
    $asked = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $held));

    expect([count($asked), count($paid), count($bodies)])->toBe([2, 0, 1]);

    $send([...$held, new ToolResultMessage([], array_map(fn (ToolApprovalRequest $request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $asked))]);

    $outputs = array_column(array_filter(json_decode((string) ($bodies[1] ?? ''), true)['input'] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');

    expect([$paid->getArrayCopy(), count($bodies), $outputs])->toBe([$ran, 2, $told], (string) json_encode([$paid->getArrayCopy(), count($bodies), $outputs]));
})->with([
    'the same item id' => ['fc_1', [], [
        'call_1' => 'Tool call was not run because another call in this step has the same id',
        'call_2' => 'Tool call was not run because another call in this step has the same id',
    ]],
    'separate item ids' => ['fc_2', ['Bob', 'Eve'], ['call_1' => 'paid Bob', 'call_2' => 'paid Eve']],
]);
