<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A resume whose request would be refused runs no tool: the refusal comes
 * before any approved call executes, so a retry of the same resume runs
 * nothing either. A resume that can be sent runs each approved call once per
 * send. The oracle counts the tool's real invocations and the requests sent.
 */

function rbrAnthropicText(string $text = 'Done.'): array
{
    return ['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

function rbrResponsesText(string $text = 'Done.'): array
{
    return [
        'id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
        'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

function rbrGeminiText(string $text = 'Done.'): array
{
    return ['candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2], 'modelVersion' => 'm'];
}

function rbrChatText(string $text = 'Done.'): array
{
    return ['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

function rbrConfigure(): void
{
    foreach (['anthropic', 'openai', 'gemini', 'groq', 'mistral', 'xai', 'deepseek', 'openrouter'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', 'responses');
}

function rbrFake(string $provider, string $path): void
{
    $text = $path === 'structured' ? '{"answer":"x"}' : 'Done.';
    Http::fake(['*' => Http::response(match ($provider) {
        'anthropic' => rbrAnthropicText($text),
        'openai' => rbrResponsesText($text),
        'gemini' => rbrGeminiText($text),
        default => rbrChatText($text),
    })]);
}

/**
 * @param  list<mixed>  $messages
 * @param  list<SystemMessage>  $system
 * @param  array<string, int>  $ran
 * @param  list<string>  $gated
 */
function rbrSend(string $provider, string $path, array $messages, array &$ran, array $system = [], array $gated = ['gate_a', 'gate_b']): ?string
{
    $tools = array_map(function (string $name) use (&$ran, $gated): \Prism\Prism\Tool {
        $ran[$name] ??= 0;
        $tool = Tool::as($name)->for('Gate')->withStringParameter('token', 'Token')->using(function (string $token) use (&$ran, $name): string {
            $ran[$name]++;

            return 'ran:'.$token;
        });

        return in_array($name, $gated, true) ? $tool->requiresApproval() : $tool;
    }, ['gate_a', 'gate_b']);

    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    $pending->withTools($tools)->withMaxSteps(3)->withMessages($messages);

    if ($system !== []) {
        $pending->withSystemPrompts($system);
    }

    try {
        match ($path) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (Throwable $e) {
        return $e::class.':'.(method_exists($e, 'code') && is_string($e->code()) ? $e->code() : '');
    }

    return null;
}

function rbrCall(string $provider, string $name = 'gate_a', string $token = 'a', string $n = '1'): ToolCall
{
    return $provider === 'openai'
        ? new ToolCall("fc_{$n}", $name, ['token' => $token], "call_{$n}")
        : new ToolCall("toolu_{$n}", $name, ['token' => $token]);
}

/**
 * A step that stopped for one gated call, with that call approved.
 *
 * @param  array<string, mixed>  $stored
 * @return list<mixed>
 */
function rbrResume(string $provider, array $stored = [], array $extra = []): array
{
    $call = rbrCall($provider);

    return [
        new UserMessage('go'),
        ...$extra,
        new AssistantMessage('', [$call], $stored, [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

/**
 * The stored provider content of the step, with the call's arguments changed.
 *
 * @return array<string, mixed>
 */
function rbrStoredDiffering(string $provider): array
{
    return $provider === 'openai'
        ? ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'gate_a', 'arguments' => '{"token":"other"}', 'status' => 'completed']]]
        : ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'gate_a', 'input' => ['token' => 'other']]]];
}

/**
 * @param  list<mixed>  $messages
 * @param  list<SystemMessage>  $system
 */
function rbrExpectNothingRuns(string $provider, string $path, array $messages, array $system = []): void
{
    rbrConfigure();
    rbrFake($provider, $path);
    $ran = [];

    $first = rbrSend($provider, $path, $messages, $ran, $system);
    $ranAfterFirst = array_sum($ran);
    $retry = rbrSend($provider, $path, $messages, $ran, $system);

    expect($first)->not->toBeNull()
        ->and($ranAfterFirst)->toBe(0)
        ->and($retry)->toBe($first)
        ->and(array_sum($ran))->toBe(0)
        ->and(Http::recorded())->toHaveCount(0);
}

it('runs no tool for a resume refused for its stored tool call, nor on its retry', function (string $provider, string $path): void {
    rbrExpectNothingRuns($provider, $path, rbrResume($provider, rbrStoredDiffering($provider)));
})->with(['anthropic', 'openai'])->with(['text', 'structured', 'stream']);

it('runs no tool for a resume refused for a system message among the messages, nor on its retry (Anthropic)', function (string $path): void {
    rbrExpectNothingRuns('anthropic', $path, rbrResume('anthropic', [], [new SystemMessage('extra')]));
})->with(['text', 'structured', 'stream']);

it('runs no tool for a resume refused for two system prompts, nor on its retry (Gemini)', function (string $path): void {
    rbrExpectNothingRuns('gemini', $path, rbrResume('gemini'), [new SystemMessage('one'), new SystemMessage('two')]);
})->with(['text', 'structured', 'stream']);

it('runs an approved call once per send of a resume that can be sent', function (string $provider, string $path): void {
    rbrConfigure();
    rbrFake($provider, $path);
    $ran = [];
    $stored = in_array($provider, ['anthropic', 'openai'], true)
        ? ($provider === 'openai'
            ? ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'gate_a', 'arguments' => '{"token":"a"}', 'status' => 'completed']]]
            : ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'gate_a', 'input' => ['token' => 'a']]]])
        : [];
    $messages = rbrResume($provider, $stored);

    $first = rbrSend($provider, $path, $messages, $ran);
    $ranAfterFirst = $ran['gate_a'];
    $requestsAfterFirst = Http::recorded()->count();
    $second = rbrSend($provider, $path, $messages, $ran);

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and($ranAfterFirst)->toBe(1)
        ->and($requestsAfterFirst)->toBeGreaterThan(0)
        ->and($ran)->toBe(['gate_a' => 2, 'gate_b' => 0])
        ->and(Http::recorded()->count())->toBeGreaterThan($requestsAfterFirst);
})->with([
    'anthropic text' => ['anthropic', 'text'], 'anthropic structured' => ['anthropic', 'structured'],
    'openai text' => ['openai', 'text'], 'openai structured' => ['openai', 'structured'],
    'gemini text' => ['gemini', 'text'], 'gemini structured' => ['gemini', 'structured'],
    'mistral text' => ['mistral', 'text'], 'mistral structured' => ['mistral', 'structured'],
    'openrouter text' => ['openrouter', 'text'], 'openrouter structured' => ['openrouter', 'structured'],
    'groq text' => ['groq', 'text'], 'xai text' => ['xai', 'text'], 'deepseek text' => ['deepseek', 'text'],
]);
