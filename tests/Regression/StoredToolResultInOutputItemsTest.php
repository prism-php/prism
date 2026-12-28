<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A client tool result stored inside a provider's output items is refused:
 * an assistant turn never carries one, so the request is not sent, and a
 * resume carrying one runs no tool. The oracle reads the requests sent, the
 * refusal code and the tool's invocations.
 */

function strOutputs(): array
{
    return [
        'id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
        'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"answer":"x"}', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

/**
 * @param  list<array<string, mixed>>  $items
 * @return array{0: ?string, 1: int, 2: int}
 */
function strSend(string $path, array $items, bool $resume): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response(strOutputs())]);
    $runs = 0;
    $tool = Tool::as('lookup')->for('Look up')->withStringParameter('q', 'Query')->using(function (string $q) use (&$runs): string {
        $runs++;

        return 'found';
    });
    $call = new ToolCall('fc_1', 'lookup', ['q' => 'a'], 'call_1');

    $messages = $resume
        ? [
            new UserMessage('go'),
            new AssistantMessage('', [$call], ['output_items' => $items], [new ToolApprovalRequest('apr_1', 'fc_1')]),
            new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        ]
        : [
            new UserMessage('go'),
            new AssistantMessage('', [$call], ['output_items' => $items]),
            new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'found', 'call_1')]),
            new UserMessage('next'),
        ];

    $pending = $path === 'structured'
        ? Prism::structured()->using('openai', 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using('openai', 'm');
    $pending->withTools([$resume ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withMessages($messages);

    try {
        match ($path) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
        $code = null;
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return [$code, Http::recorded()->count(), $runs];
}

function strCallItem(): array
{
    return ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}', 'status' => 'completed'];
}

it('refuses a client tool result stored inside output items, sending nothing', function (string $path, string $shape): void {
    $items = match ($shape) {
        'beside its call' => [strCallItem(), ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'found']],
        'before its call' => [['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'found'], strCallItem()],
        'naming no call' => [strCallItem(), ['type' => 'function_call_output', 'call_id' => 'call_9', 'output' => 'other']],
        'beside the assistant text' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hi']]], strCallItem(), ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'found']],
    };

    [$code, $requests] = strSend($path, $items, false);

    expect($code)->toBe('unreplayable_stored_content')
        ->and($requests)->toBe(0);
})->with(['text', 'structured', 'stream'])->with(['beside its call', 'before its call', 'naming no call', 'beside the assistant text']);

it('runs no tool for a resume whose stored output items hold a client tool result', function (string $path): void {
    [$code, $requests, $runs] = strSend($path, [strCallItem(), ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'found']], true);

    expect($code)->toBe('unreplayable_stored_content')
        ->and($requests)->toBe(0)
        ->and($runs)->toBe(0);
})->with(['text', 'structured', 'stream']);

it('still sends stored output items that hold no client tool result', function (string $path): void {
    [$code, $requests] = strSend($path, [strCallItem()], false);

    expect($requests)->toBe(1)
        ->and($code)->not->toBe('unreplayable_stored_content');
})->with(['text', 'structured']);
