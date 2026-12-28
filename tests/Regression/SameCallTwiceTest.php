<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\ToolCall;

// Gemini, Vertex AI and Ollama state a call by its name and arguments. Whether two equal
// calls in one reply are meant is for the application to decide: its admission
// hook sees the step before any call runs.

/** @return array{code: ?string, ran: list<string>, requests: int} */
function sameCallTwice(string $provider, bool $stream, ?Closure $hook): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    $requests = 0;
    $ran = [];
    $code = null;
    $reply = function (bool $calls) use ($provider): array {
        if ($provider === 'ollama') {
            $call = ['function' => ['name' => 'pay', 'arguments' => ['to' => 'Bob']]];

            return ['model' => 'm', 'created_at' => '2026-01-01T00:00:00Z', 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1, 'message' => ['role' => 'assistant', 'content' => $calls ? '' : 'DONE', ...($calls ? ['tool_calls' => [$call, $call]] : [])]];
        }

        $call = ['functionCall' => ['name' => 'pay', 'args' => ['to' => 'Bob']]];

        return ['candidates' => [['content' => ['role' => 'model', 'parts' => $calls ? [$call, $call] : [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]];
    };
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $reply, $provider, $stream) {
        $body = $reply($requests === 0);
        $requests++;

        return $stream
            ? Http::response(($provider === 'ollama' ? '' : 'data: ').json_encode($body).($provider === 'ollama' ? "\n" : "\n\n"), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($body, 200);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'PAID';
    });
    $pending = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('GO');
    $pending = $hook instanceof Closure ? $pending->withStepAdmission($hook) : $pending;

    try {
        $stream ? iterator_to_array($pending->asStream(), false) : $pending->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return ['code' => $code, 'ran' => $ran, 'requests' => $requests];
}

/** An application's check: a step with two calls of one name and one set of arguments is not admitted. */
function sameCallRefused(array $calls): ?string
{
    $seen = array_map(fn (ToolCall $call): string => (string) json_encode([$call->name, $call->arguments()]), $calls);

    return count($seen) === count(array_unique($seen)) ? null : 'same_call_twice';
}

it('runs two equal calls of one reply where the application has no check', function (string $provider, bool $stream): void {
    expect(sameCallTwice($provider, $stream, null))->toBe(['code' => null, 'ran' => ['Bob', 'Bob'], 'requests' => 2]);
})->with(['gemini', 'ollama', 'vertex'])->with(['whole' => [false], 'streamed' => [true]]);

it('runs neither of two equal calls where the check of the application compares names and arguments', function (string $provider, bool $stream): void {
    expect(sameCallTwice($provider, $stream, sameCallRefused(...)))->toBe(['code' => 'same_call_twice', 'ran' => [], 'requests' => 1]);
})->with(['gemini', 'ollama', 'vertex'])->with(['whole' => [false], 'streamed' => [true]]);
