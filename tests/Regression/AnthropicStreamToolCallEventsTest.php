<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;

// A streamed Anthropic message reports as calls only the tool_use blocks the
// serving model made: those after the last fallback block. They are reported
// once the message is complete (message_stop), so a block a later fallback
// declines is never announced, and a message that ends in an error or is cut
// short announces none. Every check reads the events a consumer receives.

function asteSse(array $blocks, ?string $stop, bool $finished = true, bool $error = false): string
{
    $e = fn (string $type, array $data): string => "event: {$type}\ndata: ".json_encode(['type' => $type, ...$data])."\n\n";
    $out = $e('message_start', ['message' => ['model' => 'claude-opus-5-5', 'id' => 'msg_aste', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]);

    foreach ($blocks as $i => [$start, $deltas]) {
        $out .= $e('content_block_start', ['index' => $i, 'content_block' => $start]);

        foreach ($deltas as $delta) {
            $out .= $e('content_block_delta', ['index' => $i, 'delta' => $delta]);
        }

        $out .= $e('content_block_stop', ['index' => $i]);
    }

    if ($error) {
        return $out.$e('error', ['error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]);
    }

    if ($stop !== null) {
        $out .= $e('message_delta', ['delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]]);
    }

    return $finished ? $out.$e('message_stop', []) : $out;
}

function asteToolUse(string $id, string $city): array
{
    return [['type' => 'tool_use', 'id' => $id, 'name' => 'get_weather', 'input' => []], [['type' => 'input_json_delta', 'partial_json' => json_encode(['city' => $city])]]];
}

function asteText(string $text): array
{
    return [['type' => 'text', 'text' => ''], [['type' => 'text_delta', 'text' => $text]]];
}

function asteFallback(): array
{
    return [['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-5'], 'to' => ['model' => 'claude-opus-5']], []];
}

/** @return array{events: list<StreamEvent>, ran: list<string>} */
function asteRun(string $body, int $maxSteps = 3): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::fakeSequence()
        ->push($body, 200, ['Content-Type' => 'text/event-stream'])
        ->whenEmpty(Http::response(asteSse([asteText('Done.')], 'end_turn'), 200, ['Content-Type' => 'text/event-stream']));
    $ran = [];
    $tool = Tool::as('get_weather')->for('Weather')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "sunny in {$city}";
        });
    $events = [];

    try {
        foreach (Prism::text()->using('anthropic', 'claude-opus-5-5')->withTools([$tool])->withMaxSteps($maxSteps)
            ->withPrompt('Weather?')->withProviderOptions(['fallbacks' => 'default'])->asStream() as $event) {
            $events[] = $event;
        }
    } catch (Throwable) {
        // A stream that fails is judged by the events it delivered.
    }

    return ['events' => $events, 'ran' => $ran];
}

/** @param list<StreamEvent> $events */
function asteCallIds(array $events): array
{
    return array_values(array_map(fn (ToolCallEvent $e): string => $e->toolCall->id, array_filter($events, fn (StreamEvent $e): bool => $e instanceof ToolCallEvent)));
}

it('reports as calls only the tool_use blocks after the last fallback', function (): void {
    $run = asteRun(asteSse([
        [['type' => 'thinking', 'thinking' => '', 'signature' => ''], [['type' => 'thinking_delta', 'thinking' => 'Plan.'], ['type' => 'signature_delta', 'signature' => 'sig']]],
        asteToolUse('toolu_t1', 'Berlin'),
        asteFallback(),
        asteText('Paris then.'),
        asteToolUse('toolu_t2', 'Paris'),
    ], 'tool_use'));

    expect(asteCallIds($run['events']))->toBe(['toolu_t2'])
        ->and($run['ran'])->toBe(['Paris']);

    $calls = StreamedMessages::fromEvents($run['events'])
        ->filter(fn (mixed $m): bool => $m instanceof AssistantMessage)
        ->flatMap(fn (AssistantMessage $m): array => array_map(fn (ToolCall $c): string => $c->id, $m->toolCalls))
        ->values()->all();

    expect($calls)->toBe(['toolu_t2']);
});

it('reports a call once its message is complete, after every block of it', function (): void {
    $run = asteRun(asteSse([asteToolUse('toolu_t1', 'Paris'), asteText('Checking.')], 'tool_use'));
    $events = $run['events'];
    $callAt = array_key_first(array_filter($events, fn (StreamEvent $e): bool => $e instanceof ToolCallEvent));
    $textDoneAt = array_key_first(array_filter($events, fn (StreamEvent $e): bool => $e instanceof TextCompleteEvent));

    expect(asteCallIds($events))->toBe(['toolu_t1'])
        ->and($callAt)->toBeGreaterThan($textDoneAt);
});

it('reports no call from a message that ends in an error or is cut short', function (string $how): void {
    $run = asteRun(asteSse([asteText('Checking.'), asteToolUse('toolu_t1', 'Paris')], $how === 'cut short' ? 'tool_use' : null, finished: false, error: $how === 'error'));

    expect(asteCallIds($run['events']))->toBe([])
        ->and($run['ran'])->toBe([])
        ->and(array_filter($run['events'], fn (StreamEvent $e): bool => $e instanceof ErrorEvent))->not->toBe([]);
})->with(['error', 'cut short']);

it('reports the same events for a stream with no fallback, calls after the blocks', function (): void {
    $run = asteRun(asteSse([asteText('Checking both.'), asteToolUse('toolu_a', 'Paris'), asteToolUse('toolu_b', 'Rome')], 'tool_use'));
    $names = array_map(class_basename(...), $run['events']);

    expect(asteCallIds($run['events']))->toBe(['toolu_a', 'toolu_b'])
        ->and($run['ran'])->toBe(['Paris', 'Rome'])
        ->and(array_count_values($names))->toMatchArray(['ToolCallEvent' => 2, 'ToolResultEvent' => 2, 'TextCompleteEvent' => 2, 'StepFinishEvent' => 2]);
});

it('reports server tools as provider tool events, never as calls', function (): void {
    $run = asteRun(asteSse([
        [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []], [['type' => 'input_json_delta', 'partial_json' => '{"query":"weather"}']]],
        [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'url' => 'https://example.com', 'title' => 'W', 'encrypted_content' => 'x', 'page_age' => null]]], []],
        [['type' => 'redacted_thinking', 'data' => 'opaque'], []],
        asteText('It is sunny.'),
    ], 'end_turn'));

    expect(array_map(class_basename(...), $run['events']))->toBe([
        'StreamStartEvent', 'StepStartEvent', 'ProviderToolEvent', 'ProviderToolEvent', 'ProviderToolEvent',
        'TextStartEvent', 'TextDeltaEvent', 'TextCompleteEvent', 'StepFinishEvent', 'StreamEndEvent',
    ])->and($run['ran'])->toBe([]);
});
