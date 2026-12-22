<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * An id that differs from another only by what a reader cannot see (a space
 * at either end, a control character anywhere) is not one to pair on: it is
 * refused before anything is sent, whether the caller or the provider chose it.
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

dataset('replay ids a reader cannot tell apart', [
    'leading space' => [' call_1'],
    'trailing space' => ['call_1 '],
    'trailing tab' => ["call_1\t"],
    'trailing newline' => ["call_1\n"],
    'trailing next line (U+0085)' => ["call_1\u{0085}"],
    'trailing no-break space' => ["call_1\u{00A0}"],
    'trailing ideographic space' => ["call_1\u{3000}"],
    'trailing zero-width space' => ["call_1\u{200B}"],
    'leading byte order mark' => ["\u{FEFF}call_1"],
    'NUL inside' => ["call\u{0000}_1"],
    'escape inside' => ["call\u{001B}_1"],
    'DEL inside' => ["call\u{007F}_1"],
    'C1 inside' => ["call\u{009B}_1"],
    'trailing left-to-right mark (U+200E)' => ["call_1\u{200E}"],
    'right-to-left mark inside (U+200F)' => ["call\u{200F}_1"],
    'right-to-left override inside (U+202E)' => ["call\u{202E}_1"],
    'left-to-right isolate inside (U+2066)' => ["call\u{2066}_1"],
    'arabic letter mark inside (U+061C)' => ["call\u{061C}_1"],
    'line separator inside (U+2028)' => ["call\u{2028}_1"],
    'paragraph separator inside (U+2029)' => ["call\u{2029}_1"],
    'trailing soft hyphen (U+00AD)' => ["call_1\u{00AD}"],
    'trailing combining grapheme joiner (U+034F)' => ["call_1\u{034F}"],
    'trailing hangul filler (U+3164)' => ["call_1\u{3164}"],
    'trailing variation selector (U+FE0F)' => ["call_1\u{FE0F}"],
    'trailing variation selector supplement (U+E0100)' => ["call_1\u{E0100}"],
    'trailing tag character (U+E0020)' => ["call_1\u{E0020}"],
    'leading word joiner (U+2060)' => ["\u{2060}call_1"],
    'trailing mongolian vowel separator (U+180E)' => ["call_1\u{180E}"],
]);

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

it('refuses a replayed id with space at an end or a control character, sending nothing', function (string $id): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withMessages([
            new UserMessage('Weather?'),
            new AssistantMessage('', [new ToolCall($id, 'weather', ['city' => 'Paris'])]),
            new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Paris'], 'sunny')]),
        ])->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('invalid_tool_call_id')
        ->and(Http::recorded())->toHaveCount(0);
})->with('replay ids a reader cannot tell apart');

it('runs no tool of a provider step whose call id has space at an end or a control character', function (string $id): void {
    Http::fake(['*' => Http::sequence()
        ->push(replayIdResponse([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => $id, 'name' => 'weather', 'arguments' => '{"city":"Paris"}']]))
        ->push(replayIdText()),
    ]);
    Http::preventStrayRequests();
    $ran = 0;
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withMaxSteps(3)
            ->withTools([Tool::as('weather')->for('Weather')->withStringParameter('city', 'City')->using(function () use (&$ran): string {
                $ran++;

                return 'sunny';
            })])
            ->withPrompt('Weather?')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('invalid_tool_call_id')
        ->and($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(1);
})->with('replay ids a reader cannot tell apart');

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
