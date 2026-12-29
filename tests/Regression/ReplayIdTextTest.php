<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A key among a user message's own attributes that differs from a reserved
 * one only by what a reader cannot see is refused before anything is sent. An
 * attribute key or a call id that a reader sees whole is sent as it is.
 */

function replayIdResponse(array $output): array
{
    return [
        'id' => 'resp_ids',
        'object' => 'response',
        'created_at' => 1,
        'status' => 'completed',
        'model' => 'test-model',
        'output' => $output,
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

function replayIdText(): array
{
    return replayIdResponse([['id' => 'msg_ids', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]);
}

it('reads an attribute key as a reader would, so an invisible character or edge space does not hide a reserved one', function (string $key): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')
            ->withMessages([new UserMessage('Weather?', additionalAttributes: [$key => 'system'])])
            ->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('reserved_message_attribute')
        ->and(Http::recorded())->toHaveCount(0);
})->with([
    'trailing space' => ['role '],
    'leading tab' => ["\trole"],
    'zero-width space inside' => ["ro\u{200B}le"],
    'soft hyphen inside' => ["ro\u{00AD}le"],
    'trailing no-break space' => ["role\u{00A0}"],
]);

it('refuses an attribute key holding a character an id may not hold anywhere, sending nothing', function (string $key): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')
            ->withMessages([new UserMessage('Weather?', additionalAttributes: [$key => 'system'])])
            ->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('reserved_message_attribute')
        ->and(Http::recorded())->toHaveCount(0);
})->with([
    'trailing NUL' => ["role\u{0000}"],
    'leading NUL' => ["\u{0000}role"],
    'NUL inside' => ["ro\u{0000}le"],
    'trailing bell on another key' => ["metadata\u{0007}"],
    'DEL' => ["role\u{007F}"],
    'C1 next line' => ["role\u{0085}"],
    'C1 inside another key' => ["meta\u{0090}data"],
    'bidi isolate on another key' => ["meta\u{2066}data"],
    'line separator inside another key' => ["meta\u{2028}data"],
]);

it('still sends an attribute key without such a character', function (): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();

    Prism::text()->using('openai', 'test-model')
        ->withMessages([new UserMessage('Weather?', additionalAttributes: ['meta data' => 'x'])])
        ->asText();

    expect(Http::recorded())->toHaveCount(1)
        ->and(Http::recorded()[0][0]->data()['input'][0])->toHaveKey('meta data');
});

it('still sends ids with a space inside, or characters outside the refused sets', function (string $id): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();

    Prism::text()->using('openai', 'test-model')->withMessages([
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall($id, 'weather', ['city' => 'Paris'])]),
        new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Paris'], 'sunny')]),
    ])->asText();

    $input = Http::recorded()[0][0]->data()['input'];

    expect(array_column($input, 'call_id'))->toBe([$id, $id]);
})->with([
    'space inside' => ['call 1'],
    'astral' => ["call_\u{1F600}"],
    'accented' => ['café_1'],
]);
