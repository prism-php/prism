<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * Checking a resume before it runs leaves no trace: a resume that can be sent
 * runs its approved call once, reports one tool result per call, records one
 * telemetry tool invocation, sends one request, writes nothing to the cache,
 * and leaves the caller's messages exactly as they were. A refused resume
 * reports nothing at all.
 */

function rbrsResume(string $provider, bool $refused): array
{
    [$a, $b] = $provider === 'openai'
        ? [new ToolCall('fc_1', 'gate_a', ['token' => 'a'], 'call_1'), new ToolCall('fc_2', 'gate_b', ['token' => 'b'], 'call_2')]
        : [new ToolCall('toolu_1', 'gate_a', ['token' => 'a']), new ToolCall('toolu_2', 'gate_b', ['token' => 'b'])];
    $entries = array_map(fn (ToolCall $call): array => $provider === 'openai'
        ? ['type' => 'function_call', 'id' => $call->id, 'call_id' => $call->resultId, 'name' => $call->name, 'arguments' => json_encode($refused && $call->name === 'gate_b' ? ['token' => 'other'] : $call->arguments()), 'status' => 'completed']
        : ['type' => 'tool_use', 'id' => $call->id, 'name' => $call->name, 'input' => $refused && $call->name === 'gate_b' ? ['token' => 'other'] : $call->arguments()], [$a, $b]);

    return [
        new UserMessage('go'),
        new AssistantMessage('', [$a, $b], [$provider === 'openai' ? 'output_items' : 'content_blocks' => $entries], [new ToolApprovalRequest('apr_1', $a->id), new ToolApprovalRequest('apr_2', $b->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', false, 'no')]),
    ];
}

/**
 * @return array{runs: int, results: int, invoked: int, requests: int, error: ?string, before: string, after: string}
 */
function rbrsRun(string $provider, string $path, bool $refused): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.telemetry.enabled', true);
    Event::fake([ToolInvoked::class]);
    Cache::spy();

    $fixture = fn (string $file): string => (string) file_get_contents(dirname(__DIR__).'/Fixtures/'.$file);
    Http::fake(['*' => match (true) {
        $path === 'stream' && $provider === 'anthropic' => Http::response($fixture('anthropic/stream-basic-text-1.sse'), 200, ['Content-Type' => 'text/event-stream']),
        $path === 'stream' => Http::response($fixture('openai/stream-basic-text-responses-1.json'), 200, ['Content-Type' => 'text/event-stream']),
        $provider === 'anthropic' => Http::response(['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $path === 'structured' ? '{"answer":"x"}' : 'Done.']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
        default => Http::response(['id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $path === 'structured' ? '{"answer":"x"}' : 'Done.', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]),
    }]);

    $runs = 0;
    $tools = array_map(function (string $name) use (&$runs): \Prism\Prism\Tool {
        return Tool::as($name)->for('Gate')->withStringParameter('token', 'Token')
            ->using(function (string $token) use (&$runs): string {
                $runs++;

                return 'ran:'.$token;
            })->requiresApproval();
    }, ['gate_a', 'gate_b']);

    $messages = rbrsResume($provider, $refused);
    $before = serialize($messages);
    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    $pending->withTools($tools)->withMaxSteps(3)->withMessages($messages);
    $results = 0;
    $error = null;

    try {
        if ($path === 'stream') {
            foreach ($pending->asStream() as $event) {
                $results += $event instanceof ToolResultEvent ? 1 : 0;
            }
        } else {
            $response = $path === 'structured' ? $pending->asStructured() : $pending->asText();
            $results = count($response->toolResults);
        }
    } catch (Throwable $e) {
        $error = $e::class;
    }

    return [
        'runs' => $runs,
        'results' => $results,
        'invoked' => Event::dispatched(ToolInvoked::class)->count(),
        'requests' => Http::recorded()->count(),
        'error' => $error,
        'before' => $before,
        'after' => serialize($messages),
    ];
}

it('leaves no trace of checking a resume that can be sent', function (string $provider, string $path): void {
    $run = rbrsRun($provider, $path, false);

    expect($run['runs'])->toBe(1)
        ->and($run['invoked'])->toBe(1)
        ->and($run['requests'])->toBe(1)
        ->and($run['after'])->toBe($run['before']);

    if ($path === 'stream') {
        expect($run['results'])->toBe(2);
    }

    Cache::shouldNotHaveReceived('put');
    Cache::shouldNotHaveReceived('add');
    Cache::shouldNotHaveReceived('forever');
    Cache::shouldNotHaveReceived('remember');
})->with(['anthropic', 'openai'])->with(['text', 'structured', 'stream']);

it('reports nothing for a refused resume, and leaves the caller\'s messages as they were', function (string $provider, string $path): void {
    $run = rbrsRun($provider, $path, true);

    expect($run['error'])->not->toBeNull()
        ->and($run['runs'])->toBe(0)
        ->and($run['results'])->toBe(0)
        ->and($run['invoked'])->toBe(0)
        ->and($run['requests'])->toBe(0)
        ->and($run['after'])->toBe($run['before']);

    Cache::shouldNotHaveReceived('put');
    Cache::shouldNotHaveReceived('add');
    Cache::shouldNotHaveReceived('forever');
    Cache::shouldNotHaveReceived('remember');
})->with(['anthropic', 'openai'])->with(['text', 'structured', 'stream']);
