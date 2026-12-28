<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;

// An Ollama stream may send the calls of one response in one chunk or spread
// over several. Every call in the response is reported, runs, and is answered
// in the next request, however the chunks fall. The next request is compared
// with a recording of the same calls.

/**
 * @param  list<list<array{0: string, 1: ?int}>>  $chunks  per chunk, the calls it carries: [q, function.index or null]
 * @return array{bodies: list<string>, calls: list<string>, ran: list<string>, results: list<string>}
 */
function ollamaStreamCallsRun(array $chunks): array
{
    config()->set('prism.providers.ollama.url', 'http://ollama.test');

    $line = fn (array $data): string => json_encode($data)."\n";
    $part = ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done' => false];
    $done = ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1];

    $first = '';
    foreach ($chunks as $calls) {
        $first .= $line($part + ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => array_map(
            fn (array $c): array => ['function' => ($c[1] === null ? [] : ['index' => $c[1]]) + ['name' => 'lookup', 'arguments' => ['q' => $c[0]]]],
            $calls,
        )]]);
    }
    $first .= $line($done + ['message' => ['role' => 'assistant', 'content' => '']]);
    $final = $line($part + ['message' => ['role' => 'assistant', 'content' => 'done']]).$line($done + ['message' => ['role' => 'assistant', 'content' => '']]);

    $ran = [];
    $tool = Tool::as('lookup')->for('look')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return "found {$q}";
    });
    $bodies = [];
    $responses = [$first, $final];
    Http::fake(function (Request $request) use (&$bodies, &$responses) {
        $bodies[] = $request->body();

        return Http::response(array_shift($responses) ?? '', 200, ['Content-Type' => 'application/x-ndjson']);
    });

    $calls = [];
    $results = [];
    foreach (Prism::text()->using('ollama', 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->asStream() as $event) {
        if ($event instanceof ToolCallEvent) {
            $calls[] = $event->toolCall->id;
        }

        if ($event instanceof ToolResultEvent) {
            $results[] = $event->toolResult->toolCallId;
        }
    }

    return ['bodies' => $bodies, 'calls' => $calls, 'ran' => $ran, 'results' => $results];
}

$ollamaChunkings = [
    'one call in one chunk' => [[[['a', 0]]], ['a']],
    'two calls in one chunk' => [[[['a', 0], ['b', 1]]], ['a', 'b']],
    'two calls in two chunks, each with its index' => [[[['a', 0]], [['b', 1]]], ['a', 'b']],
    'two calls in two chunks, with no index' => [[[['a', null]], [['b', null]]], ['a', 'b']],
];

it('reports, runs and answers every call in the response', function (array $chunks, array $expected): void {
    $run = ollamaStreamCallsRun($chunks);
    $answered = array_values(array_map(
        fn (array $m): mixed => $m['content'] ?? null,
        array_filter(json_decode($run['bodies'][1] ?? '{}', true)['messages'] ?? [], fn (array $m): bool => ($m['role'] ?? null) === 'tool'),
    ));

    expect($run['ran'])->toBe($expected)
        ->and($run['calls'])->toHaveCount(count($expected))
        ->and(array_unique($run['calls']))->toHaveCount(count($expected))
        ->and($run['results'])->toBe($run['calls'])
        ->and($run['bodies'])->toHaveCount(2)
        ->and($answered)->toBe(array_map(fn (string $q): string => "found {$q}", $expected));
})->with($ollamaChunkings);

it('sends the next request as recorded for the same calls, however the chunks fall', function (array $chunks, array $expected): void {
    // Recorded: one call in one chunk, and two calls in the final chunk.
    $recording = count($expected) === 1 ? 'ollama-stream-calls/one-in-one.json' : 'by-name-loop/ollama-stream.json';
    $recorded = json_decode((string) file_get_contents(__DIR__."/../Fixtures/{$recording}"), true);

    expect(ollamaStreamCallsRun($chunks)['bodies'])->toBe($recorded['bodies']);
})->with($ollamaChunkings);
