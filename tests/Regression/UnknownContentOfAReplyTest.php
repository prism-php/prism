<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// Content of a reply that Prism does not know. Anthropic gets such a block back
// as it is stored. The OpenAI Responses API gets back messages, reasoning and
// function calls only. Read from the bodies of the requests.

it('sends a stored block of a type it does not know as it is stored, anthropic', function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    $body = null;
    Http::fake(function ($request) use (&$body) {
        $body = json_decode((string) $request->body(), true);

        return Http::response(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
    $blocks = [['type' => 'text', 'text' => 'Hello'], ['type' => 'future_block', 'id' => 'fb_1', 'data' => ['a' => 1, 'b' => ['c']]]];

    Prism::text()->using('anthropic', 'm')->withMessages([
        new UserMessage('go'), new AssistantMessage('Hello', [], ['content_blocks' => $blocks]), new UserMessage('next'),
    ])->asText();

    expect($body['messages'][1])->toBe(['role' => 'assistant', 'content' => $blocks]);
});

const UNKNOWN_CONTENT_ITEM = ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed', 'action' => ['type' => 'search', 'query' => 'q']];
const UNKNOWN_CONTENT_MESSAGE = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hello', 'annotations' => []]]];

/** @param  list<array<string, mixed>>  $output */
function unknownContentResponse(array $output): array
{
    return ['id' => 'resp_1', 'object' => 'response', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
}

it('leaves out an item of a reply that is no message, reasoning or function call, without an error, responses', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(unknownContentResponse(count($bodies) === 1
            ? [UNKNOWN_CONTENT_ITEM, UNKNOWN_CONTENT_MESSAGE, ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'mail', 'arguments' => '{"to":"Ann"}']]
            : [UNKNOWN_CONTENT_MESSAGE]));
    });
    $mail = Tool::as('mail')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'ok';
    });

    Prism::text()->using('openai', 'm')->withTools([$mail])->withMaxSteps(3)->withPrompt('go')->asText();

    expect([$ran, count($bodies)])->toBe([['Ann'], 2])
        ->and(array_values(array_filter(array_column($bodies[1]['input'], 'type'))))->toBe(['message', 'function_call', 'function_call_output'])
        ->and(array_map(fn (array $item): array => [$item['role'] ?? $item['type'], $item['content'][0]['text'] ?? $item['arguments'] ?? $item['output'] ?? null], $bodies[1]['input']))
        ->toBe([['user', 'go'], ['assistant', 'Hello'], ['function_call', '{"to":"Ann"}'], ['function_call_output', 'ok']]);
});

it('leaves out a stored item that is no message, reasoning or function call, without an error, responses', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $body = null;
    Http::fake(function ($request) use (&$body) {
        $body = json_decode((string) $request->body(), true);

        return Http::response(unknownContentResponse([UNKNOWN_CONTENT_MESSAGE]));
    });

    Prism::text()->using('openai', 'm')->withMessages([
        new UserMessage('go'), new AssistantMessage('Hello', [], ['output_items' => [UNKNOWN_CONTENT_ITEM, UNKNOWN_CONTENT_MESSAGE]]), new UserMessage('next'),
    ])->asText();

    expect($body['input'])->toHaveCount(3)
        ->and($body['input'][1]['type'])->toBe('message')
        ->and($body['input'][1]['content'][0]['text'])->toBe('Hello');
});
