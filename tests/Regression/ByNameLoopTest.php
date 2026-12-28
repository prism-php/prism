<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A model on a format that pairs tool results by name may call one tool
// several times in a step, and gives no id (or the same one) for each call.
// Such a step runs every call, and the loop goes on: the next request is sent.
// Each call Prism reports carries an id of its own, so a caller can tell the
// calls apart. The wire bytes are compared with a recording.

function byNameLoopBodies(string $cell): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');

    [$provider, $path] = explode('/', $cell);
    $gemini = $provider !== 'ollama';
    $call = fn (string $q, int $i): array => $gemini
        ? ['functionCall' => ['name' => 'lookup', 'args' => ['q' => $q]]]
        : ['function' => ['index' => $i, 'name' => 'lookup', 'arguments' => ['q' => $q]]];
    $usage = ['promptTokenCount' => 1, 'candidatesTokenCount' => 1];

    if ($gemini) {
        $first = ['candidates' => [['content' => ['role' => 'model', 'parts' => [$call('a', 0), $call('b', 1)]], 'finishReason' => 'STOP']], 'usageMetadata' => $usage];
        $final = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $path === 'structured' ? '{"a":"done"}' : 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => $usage];
        $body = fn (array $data): string => $path === 'stream' ? 'data: '.json_encode($data)."\n\n" : json_encode($data);
    } else {
        $done = ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1];
        $first = $done + ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [$call('a', 0), $call('b', 1)]]];
        $final = $done + ['message' => ['role' => 'assistant', 'content' => 'done']];
        $body = fn (array $data): string => json_encode($data)."\n";
    }

    $ran = [];
    $tool = Tool::as('lookup')->for('look')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return "found {$q}";
    });
    $bodies = [];
    $responses = [$body($first), $body($final)];
    Http::fake(function (Request $request) use (&$bodies, &$responses) {
        $bodies[] = $request->body();

        return Http::response(array_shift($responses) ?? '', 200, ['Content-Type' => 'application/json']);
    });

    $calls = [];
    $results = [];
    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
        : Prism::text()->using($provider, 'm');
    $pending = $pending->withTools([$tool])->withMaxSteps(3)->withPrompt('go');

    if ($path === 'stream') {
        foreach ($pending->asStream() as $event) {
            if ($event instanceof ToolCallEvent) {
                $calls[] = $event->toolCall->id;
            }

            if ($event instanceof ToolResultEvent) {
                $results[] = [$event->toolResult->toolCallId, $event->toolResult->result];
            }
        }
    } else {
        $response = $path === 'structured' ? $pending->asStructured() : $pending->asText();
        $calls = array_map(fn (ToolCall $c): string => $c->id, $response->steps[0]->toolCalls);
        $results = array_map(fn (ToolResult $r): array => [$r->toolCallId, $r->result], $response->steps[0]->toolResults);
    }

    return ['bodies' => $bodies, 'calls' => $calls, 'results' => $results];
}

$byNameCells = ['gemini/text', 'gemini/structured', 'gemini/stream', 'vertex/text', 'vertex/stream', 'ollama/text', 'ollama/stream'];

it('runs every call of a step that calls one tool twice, and sends the next request as recorded', function (string $cell): void {
    $run = byNameLoopBodies($cell);
    $recorded = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/by-name-loop/'.str_replace('/', '-', $cell).'.json'), true);

    expect($run['bodies'])->toHaveCount(2)
        ->and($run['bodies'])->toBe($recorded['bodies'])
        ->and(array_column($run['results'], 1))->toBe(['found a', 'found b']);
})->with($byNameCells);

it('gives each call of such a step an id of its own, the one its result answers', function (string $cell): void {
    $run = byNameLoopBodies($cell);
    $prefix = str_starts_with($cell, 'ollama') ? 'ol_' : (str_starts_with($cell, 'vertex') && str_ends_with($cell, 'stream') ? 'vx_' : 'gm_');

    expect($run['calls'])->toHaveCount(2)
        ->and(array_unique($run['calls']))->toHaveCount(2)
        ->and($run['calls'][0])->toStartWith($prefix)
        ->and($run['calls'][1])->toStartWith($prefix)
        ->and(array_column($run['results'], 0))->toBe($run['calls']);
})->with($byNameCells);
