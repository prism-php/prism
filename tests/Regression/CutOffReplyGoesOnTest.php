<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A reply that ended at its length limit can hold a call without arguments.
 * The call does not run and nobody is asked about it. The messages of the
 * response hold what was said and leave the call out, so the conversation
 * goes on.
 */
function cutOffReply(string $provider, string $kind): array
{
    $says = $kind === 'last' ? 'DONE' : 'PART';
    $call = $kind !== 'last';
    $cut = $kind === 'cut';
    $input = $cut ? (object) [] : ['to' => 'Bob'];
    $arguments = $cut ? '' : '{"to":"Bob"}';

    return match ($provider) {
        'ollama' => ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => $says, ...($call ? ['tool_calls' => [['function' => ['name' => 'pay', 'arguments' => $input]]]] : [])], 'done_reason' => $cut ? 'length' : 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $says], ...($call ? [['functionCall' => ['name' => 'pay', 'args' => $input]]] : [])]], 'finishReason' => $cut ? 'MAX_TOKENS' : 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
        'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $says], ...($call ? [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'pay', 'input' => $input]] : [])], 'stop_reason' => $cut ? 'max_tokens' : ($call ? 'tool_use' : 'end_turn'), 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => $cut ? 'incomplete' : 'completed', 'incomplete_details' => $cut ? ['reason' => 'content_filter'] : null, 'output' => [
            ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $says, 'annotations' => []]]],
            ...($call ? [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => $cut ? 'incomplete' : 'completed', 'name' => 'pay', 'arguments' => $arguments]] : []),
        ], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        default => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $says, ...($call ? ['tool_calls' => [['id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]] : [])], 'finish_reason' => $cut ? 'length' : ($call ? 'tool_calls' : 'stop')]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
    };
}

/** @return array{send: Closure, bodies: ArrayObject<int, string>, ran: ArrayObject<int, string>} */
function cutOffSetUp(string $provider, bool $gated, string $first): array
{
    $name = in_array($provider, ['chat', 'responses'], true) ? 'openai' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', $provider === 'chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $bodies = new ArrayObject;
    $ran = new ArrayObject;
    Http::swap(new Factory);
    Http::fake(function ($request) use ($bodies, $provider, $first) {
        $bodies->append((string) $request->body());

        return Http::response(cutOffReply($provider, count($bodies) === 1 ? $first : 'last'));
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use ($ran): string {
        $ran->append($to);

        return "PAID {$to}";
    });
    $send = fn (array $messages): Response => Prism::text()->using($name, 'm')->withTools([$gated ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withMessages($messages)->asText();

    return ['send' => $send, 'bodies' => $bodies, 'ran' => $ran];
}

dataset('cut off providers', ['chat', 'openrouter', 'groq', 'mistral', 'deepseek', 'xai', 'z', 'requesty', 'ollama', 'gemini', 'anthropic', 'responses']);

it('leaves the call of a cut-off reply out of the messages and goes on', function (string $provider, bool $gated): void {
    ['send' => $send, 'bodies' => $bodies, 'ran' => $ran] = cutOffSetUp($provider, $gated, 'cut');
    $cut = $send([new UserMessage('GO')]);
    $kept = $cut->messages->all();

    expect([count($ran), count($bodies), $cut->text])->toBe([0, 1, 'PART'])
        ->and($cut->finishReason)->toBeIn([FinishReason::Length, FinishReason::ContentFilter])
        ->and(array_map(fn (object $message): array => $message instanceof AssistantMessage ? [$message->content, count($message->toolCalls), count($message->toolApprovalRequests)] : [$message::class], $kept))->toBe([[UserMessage::class], ['PART', 0, 0]]);

    $next = $send([...$kept, new UserMessage('NEXT')]);

    expect([count($ran), count($bodies), $next->text])->toBe([0, 2, 'DONE'])
        ->and($bodies[1])->toContain('PART')->toContain('NEXT')
        ->and($bodies[1])->not->toContain('call_1')
        ->and($bodies[1])->not->toContain('call00001')
        ->and($bodies[1])->not->toContain('"tool_calls"');
})->with('cut off providers')->with(['needs no approval' => [false], 'needs approval' => [true]]);

it('runs the call of a finished reply once', function (string $provider): void {
    ['send' => $send, 'bodies' => $bodies, 'ran' => $ran] = cutOffSetUp($provider, false, 'whole');
    $reply = $send([new UserMessage('GO')]);

    expect([$ran->getArrayCopy(), count($bodies), $reply->text])->toBe([['Bob'], 2, 'DONE'])
        ->and($bodies[1])->toContain('PAID Bob');
})->with('cut off providers');

it('asks about the call of a finished reply that needs approval', function (string $provider): void {
    ['send' => $send, 'bodies' => $bodies, 'ran' => $ran] = cutOffSetUp($provider, true, 'whole');
    $asked = $send([new UserMessage('GO')])->messages->last();

    expect([count($ran), count($bodies)])->toBe([0, 1])
        ->and($asked)->toBeInstanceOf(AssistantMessage::class)
        ->and([count($asked->toolCalls), count($asked->toolApprovalRequests)])->toBe([1, 1]);
})->with('cut off providers');
