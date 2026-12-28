<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A call whose arguments could not be read is sent with none once it has its
 * result. A result belongs to the newest call before it with its id, so it
 * says nothing about an earlier call that has the same id. Every row reads
 * the requests that went out.
 */

/**
 * The result of one send: the refusal, or each call of the request with its
 * arguments, and each result.
 *
 * @param  list<object>  $messages
 * @return array{code: ?string, sent: list<list<string>>}
 */
function repeatedIdSend(string $provider, string $mode, array $messages): array
{
    foreach (['gemini', 'xai', 'anthropic'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $sent = [];
    $code = null;
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$sent, $provider) {
        $said = [];

        foreach (($body = json_decode((string) $request->body()))->contents ?? $body->messages as $message) {
            foreach ($message->tool_calls ?? [] as $call) {
                $arguments = $call->function->arguments;
                $said[] = 'call '.(is_string($arguments) ? $arguments : json_encode($arguments));
            }

            if (($message->role ?? null) === 'tool') {
                $said[] = "result {$message->content}";
            }

            foreach ($message->parts ?? (is_array($message->content ?? null) ? $message->content : []) as $part) {
                if (isset($part->functionCall)) {
                    $said[] = 'call '.json_encode($part->functionCall->args ?? new stdClass);
                } elseif (isset($part->functionResponse)) {
                    $said[] = 'result '.trim((string) $part->functionResponse->response->content, '"');
                } elseif (($part->type ?? null) === 'tool_use') {
                    $said[] = 'call '.json_encode($part->input);
                } elseif (($part->type ?? null) === 'tool_result') {
                    $said[] = "result {$part->content}";
                }
            }
        }

        $sent[] = $said;

        return Http::response(['error' => $provider === 'ollama' ? 'stop here' : ['type' => 'x', 'message' => 'stop here']], 400);
    });
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())->using($provider, 'm')->withMessages($messages);

    try {
        match ($mode) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        // The 400 ends every request that went out; a refusal has no request.
        $code = $sent === [] ? $e->code() : null;
    }

    return ['code' => $code, 'sent' => $sent];
}

/** @return list<object> */
function repeatedIdChat(string $first, string $second, bool $answered): array
{
    return [
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall($first, 'pay', '{"to": "Bo')]),
        ...($answered ? [new ToolResultMessage([new ToolResult($first, 'pay', [], 'NOT_READ')])] : []),
        new UserMessage('AGAIN'),
        new AssistantMessage('', [new ToolCall($second, 'pay', ['to' => 'Ann'])]),
        new ToolResultMessage([new ToolResult($second, 'pay', ['to' => 'Ann'], 'PAID_Ann')]),
        new UserMessage('NEXT'),
    ];
}

// These formats take an id again in a later turn: the tool's name, none, or
// one the server counts from the start in every reply.
dataset('repeated id formats', ['gemini' => ['gemini', 'pay'], 'vertex' => ['vertex', 'pay'], 'ollama' => ['ollama', 'pay'], 'ollama without an id' => ['ollama', ''], 'xai' => ['xai', 'call_0']]);
dataset('repeated id modes', ['text', 'structured', 'stream']);

it('refuses an unanswered call it cannot read, also when a later call with the same id has a result', function (string $provider, string $id, string $mode): void {
    expect(repeatedIdSend($provider, $mode, repeatedIdChat($id, $id, false)))->toBe(['code' => 'malformed_tool_call_arguments', 'sent' => []]);
})->with('repeated id formats')->with('repeated id modes');

it('sends each call with its own arguments when the earlier one has its own result', function (string $provider, string $id, string $mode): void {
    expect(repeatedIdSend($provider, $mode, repeatedIdChat($id, $id, true)))->toBe(['code' => null, 'sent' => [['call {}', 'result NOT_READ', 'call {"to":"Ann"}', 'result PAID_Ann']]]);
})->with('repeated id formats')->with('repeated id modes');

it('refuses an unanswered call it cannot read the same way under an id of its own', function (string $provider, string $id, string $mode): void {
    expect(repeatedIdSend($provider, $mode, repeatedIdChat('call_other', $id === '' ? 'call_2' : $id, false)))->toBe(['code' => 'malformed_tool_call_arguments', 'sent' => []]);
})->with('repeated id formats')->with('repeated id modes');
