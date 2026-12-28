<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// The request is written once before an approved tool runs. Here: structured
// output, texts that are not a message's own, media, message classes of an
// application, a request in which no tool runs, and every handler.

/** Bytes of a picture: no text, and never sent as one. */
const WRITTEN_PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

class WrittenOwnUserMessage extends UserMessage {}

class WrittenOwnAssistantMessage extends AssistantMessage {}

class WrittenOwnToolMessage extends ToolResultMessage {}

/** One whole reply that ends the conversation. */
function writtenReply(string $format): array
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    return match ($format) {
        'anthropic' => ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]],
        'responses' => ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [
            ['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]],
        ]],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        default => ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1], 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $text]]]],
    };
}

/**
 * Sends the same messages twice, as an app does after a failure, or once when
 * the request goes out. With `$approved` false both calls are denied.
 *
 * @return array{ran: int, bodies: list<string>, codes: list<?string>}
 */
function writtenPlay(string $format, bool $structured, string $place, string $text, bool $approved = true): array
{
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');

    $bodies = new ArrayObject;
    $ran = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $format) {
        $bodies[] = $request->body();

        return Http::response(writtenReply($format));
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q')->using(fn (string $q): string => 'found');

    $responses = $format === 'responses';
    $found = $responses ? new ToolCall('fc_0', 'find', ['q' => 'a'], 'call_0') : new ToolCall('call_0', 'find', ['q' => 'a']);
    $first = $responses ? new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1') : new ToolCall('call_1', 'pay', ['to' => 'Bob']);
    $second = $responses ? new ToolCall('fc_2', 'pay', ['to' => 'Eve'], 'call_2') : new ToolCall('call_2', 'pay', ['to' => 'Eve']);
    $media = match ($place) {
        'the text of a document' => [Document::fromText($text)],
        'a piece of a document' => [Document::fromChunks(['one', $text])],
        'the title of a document' => [Document::fromText('one', $text)],
        'an image given as base64' => [Image::fromBase64($text, 'image/png')],
        'an image' => [Image::fromRawContent($text, 'image/png')],
        default => [],
    };
    $user = $place === 'an own user message' ? WrittenOwnUserMessage::class : UserMessage::class;
    $assistant = $place === 'an own assistant message' ? WrittenOwnAssistantMessage::class : AssistantMessage::class;
    $tool = str_starts_with($place, 'an own tool message') ? WrittenOwnToolMessage::class : ToolResultMessage::class;
    $output = match ($place) {
        'a stored list' => [$text],
        'an own tool message without a call id' => $text,
        default => 'found',
    };
    $messages = [
        new $user($place === 'a user message' ? $text : 'go', $media),
        new $assistant('', [$found]),
        new $tool([new ToolResult($found->id, 'find', ['q' => 'a'], $output, $place === 'an own tool message without a call id' ? null : $found->resultId)]),
        new AssistantMessage('', [$first, $second], [], [new ToolApprovalRequest('apr_1', $first->id), new ToolApprovalRequest('apr_2', $second->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $approved), new ToolApprovalResponse('apr_2', false, $place === 'the reason of a denial' ? $text : 'no')]),
    ];
    $codes = [];

    foreach ([1, 2] as $send) {
        $request = $structured
            ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
            : Prism::text();
        $request = $request->using(['anthropic' => 'anthropic', 'gemini' => 'gemini'][$format] ?? 'openai', 'm')
            ->withTools([$pay, $find])->withMaxSteps(3)->withMessages($messages);

        if ($place === 'an option of the request') {
            $request->withProviderOptions(['effort' => $text]);
        }

        try {
            $structured ? $request->asStructured() : $request->asText();
            $codes[] = null;

            break;
        } catch (Throwable $exception) {
            $codes[] = method_exists($exception, 'code') ? $exception->code() : class_basename($exception);
        }
    }

    return ['ran' => count($ran), 'bodies' => $bodies->getArrayCopy(), 'codes' => $codes];
}

function writtenExpectRefused(array $seen, string $code = 'unwritable_request'): void
{
    expect([$seen['ran'], count($seen['bodies']), $seen['codes']])->toBe([0, 0, [$code, $code]], "ran {$seen['ran']}, ".json_encode($seen['codes']));
}

function writtenExpectSent(array $seen): void
{
    expect([$seen['ran'], count($seen['bodies']), $seen['codes']])->toBe([1, 1, [null]], "ran {$seen['ran']}, ".json_encode($seen['codes']))
        ->and($seen['bodies'][0])->toContain('paid Bob');
}

$places = [
    'anthropic, structured, a user message' => ['anthropic', true, 'a user message'],
    'responses, structured, a user message' => ['responses', true, 'a user message'],
    'responses, structured, a stored list' => ['responses', true, 'a stored list'],
    'gemini, structured, a user message' => ['gemini', true, 'a user message'],
    'anthropic, structured, the reason of a denial' => ['anthropic', true, 'the reason of a denial'],
    'anthropic, text, the reason of a denial' => ['anthropic', false, 'the reason of a denial'],
    'responses, text, the reason of a denial' => ['responses', false, 'the reason of a denial'],
    'chat, text, the reason of a denial' => ['chat', false, 'the reason of a denial'],
    'anthropic, text, the text of a document' => ['anthropic', false, 'the text of a document'],
    'anthropic, text, a piece of a document' => ['anthropic', false, 'a piece of a document'],
    'anthropic, text, the title of a document' => ['anthropic', false, 'the title of a document'],
    'anthropic, text, an option of the request' => ['anthropic', false, 'an option of the request'],
    'anthropic, text, an image given as base64' => ['anthropic', false, 'an image given as base64'],
    'responses, text, an own tool message without a call id' => ['responses', false, 'an own tool message without a call id'],
];

it('runs no approved tool when a request with this text cannot be written', function (string $format, bool $structured, string $place): void {
    writtenExpectRefused(writtenPlay($format, $structured, $place, "caf\xE9"));
})->with($places);

it('runs an approved tool once when the same text can be written', function (string $format, bool $structured, string $place): void {
    writtenExpectSent(writtenPlay($format, $structured, $place, $place === 'an image given as base64' ? WRITTEN_PIXEL : 'café'));
})->with($places);

it('runs an approved tool once beside an image, whose bytes are no text', function (string $format): void {
    $seen = writtenPlay($format, false, 'an image', base64_decode(WRITTEN_PIXEL));

    writtenExpectSent($seen);
    expect(str_replace('\/', '/', $seen['bodies'][0]))->toContain(WRITTEN_PIXEL);
})->with(['anthropic', 'responses', 'chat', 'gemini']);

// No message map of the package sends a message class of an application. The
// error says so, and it comes before the tool runs.
it('runs no approved tool when no message map takes the class of a message', function (string $format, string $place): void {
    writtenExpectRefused(writtenPlay($format, false, $place, 'café'), 'Exception');
})->with(['anthropic', 'responses', 'chat', 'gemini'])->with(['an own user message', 'an own assistant message', 'an own tool message']);

it('fails as it always has where no approved tool runs', function (string $format, string $place, string $error): void {
    writtenExpectRefused(writtenPlay($format, false, $place, "caf\xE9", approved: false), $error);
})->with([
    'anthropic, a user message' => ['anthropic', 'a user message', 'InvalidArgumentException'],
    'responses, a user message' => ['responses', 'a user message', 'InvalidArgumentException'],
    'responses, a stored list' => ['responses', 'a stored list', 'JsonException'],
    'chat, an own user message' => ['chat', 'an own user message', 'Exception'],
]);

/** Every handler that resolves approvals. @return iterable<string, array{string, string}> */
function writtenHandlers(): iterable
{
    foreach ([
        'Anthropic' => ['Text', 'Structured', 'Stream'],
        'Azure' => ['Text', 'Stream'],
        'DeepSeek' => ['Text', 'Stream'],
        'Gemini' => ['Text', 'Structured', 'Stream'],
        'Groq' => ['Text', 'Stream'],
        'Mistral' => ['Text', 'Structured', 'Stream'],
        'Ollama' => ['Text', 'Stream'],
        'OpenAI' => ['Text', 'Structured', 'Stream', 'ChatCompletions\Text', 'ChatCompletions\Stream'],
        'OpenRouter' => ['Text', 'Structured', 'Stream'],
        'Qwen' => ['Text', 'Stream'],
        'Requesty' => ['Text', 'Structured', 'Stream'],
        'Vertex' => ['Text', 'Structured', 'Stream'],
        'XAI' => ['Text', 'Stream'],
        'Z' => ['Text', 'Stream'],
    ] as $provider => $handlers) {
        foreach ($handlers as $handler) {
            yield "{$provider} {$handler}" => [strtolower($provider), "Prism\\Prism\\Providers\\{$provider}\\Handlers\\{$handler}"];
        }
    }
}

it('tells on every handler which request cannot be written', function (string $provider, string $handler): void {
    expect(class_exists($handler))->toBeTrue();

    $codes = [];

    foreach (["caf\xE9", 'café'] as $text) {
        $pending = str_ends_with($handler, 'Structured')
            ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
            : Prism::text();
        $request = $pending->using($provider, 'm')->withMessages([new UserMessage($text)])->toRequest();

        try {
            ReplayPreflight::check($handler, $request);
            $codes[] = null;
        } catch (Throwable $exception) {
            $codes[] = method_exists($exception, 'code') ? $exception->code() : class_basename($exception);
        }
    }

    expect($codes)->toBe(['unwritable_request', null], (string) json_encode($codes));
})->with(writtenHandlers(...));
