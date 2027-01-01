<?php

declare(strict_types=1);

namespace Tests\Providers\Ollama;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Usage;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.ollama.url', env('OLLAMA_URL', 'http://localhost:11434'));
});

it('can generate text with a basic stream', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-basic-text');

    $response = Prism::text()
        ->using('ollama', 'granite3-dense:8b')
        ->withPrompt('Who are you?')
        ->asStream();

    $text = '';
    $events = [];
    $model = null;
    $hasStreamEndEvent = false;

    foreach ($response as $event) {
        $events[] = $event;

        if ($event instanceof StreamStartEvent) {
            $model = $event->model;
        }

        if ($event instanceof TextDeltaEvent) {
            $text .= $event->delta;
        }

        if ($event instanceof StreamEndEvent) {
            $hasStreamEndEvent = true;
            expect($event->finishReason)->toBe(FinishReason::Stop);
        }
    }

    expect($events)->not->toBeEmpty();
    expect($text)->not->toBeEmpty();
    expect($model)->toBe('granite3-dense:8b');
    expect($hasStreamEndEvent)->toBeTrue();
});

it('can generate text using tools with streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-tools');

    $tools = [
        Tool::as('weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => "The weather will be 75° and sunny in {$city}"),

        Tool::as('search')
            ->for('useful for searching current events or data')
            ->withStringParameter('query', 'The detailed search query')
            ->using(fn (string $query): string => 'The tigers game is at 3pm today'),
    ];

    $response = Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools($tools)
        ->withMaxSteps(6)
        ->withPrompt('What time is the tigers game today in Detroit and should I wear a coat?')
        ->asStream();

    $text = '';
    $events = [];
    $toolCallEvents = [];
    $toolResultEvents = [];
    $finishReasonFound = false;

    foreach ($response as $event) {
        $events[] = $event;

        if ($event instanceof TextDeltaEvent) {
            $text .= $event->delta;
        }

        if ($event instanceof ToolCallEvent) {
            $toolCallEvents[] = $event;
        }

        if ($event instanceof ToolResultEvent) {
            $toolResultEvents[] = $event;
        }

        if ($event instanceof StreamEndEvent) {
            $finishReasonFound = true;
            expect($event->finishReason)->toBe(FinishReason::Stop);
        }
    }

    expect($events)->not->toBeEmpty();
    expect($text)->not->toBeEmpty();

    // The model asked for both tools in the first step. The second step was recorded when only the
    // last of them ran, so it asks for the weather again.
    expect(array_map(fn (ToolCallEvent $event): string => $event->toolCall->name, $toolCallEvents))
        ->toBe(['weather', 'search', 'weather']);
    expect($toolResultEvents)->toHaveCount(3);

    // For the basic tools test, validate completion state
    expect($finishReasonFound)->toBeTrue();

    // Verify only one StreamStartEvent and one StreamEndEvent
    $streamStartEvents = array_filter($events, fn (StreamEvent $event): bool => $event instanceof StreamStartEvent);
    $streamEndEvents = array_filter($events, fn (StreamEvent $event): bool => $event instanceof StreamEndEvent);
    expect($streamStartEvents)->toHaveCount(1);
    expect($streamEndEvents)->toHaveCount(1);

    // These recordings predate prompt_eval_cached_count, so the cache bucket stays null
    expect(array_values($streamEndEvents)[0]->usage->toArray())->toBe([
        'prompt_tokens' => 787,
        'completion_tokens' => 646,
        'cache_write_input_tokens' => null,
        'cache_read_input_tokens' => null,
        'thought_tokens' => null,
    ]);

    $stepUsage = collect($events)
        ->whereInstanceOf(StepFinishEvent::class)
        ->map(fn (StepFinishEvent $event): array => [$event->usage->promptTokens, $event->usage->completionTokens])
        ->values()
        ->all();

    expect($stepUsage)->toBe([[218, 306], [263, 152], [306, 188]]);
});

it('runs every tool call of a streamed step, each sent in its own chunk', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-two-tool-calls');

    $tools = [
        Tool::as('weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => "The weather will be 75° and sunny in {$city}"),

        Tool::as('search')
            ->for('useful for searching current events or data')
            ->withStringParameter('query', 'The detailed search query')
            ->using(fn (string $query): string => 'The tigers game is at 3pm today'),
    ];

    $events = iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools($tools)
        ->withMaxSteps(3)
        ->withPrompt('What time is the tigers game today in Detroit and should I wear a coat?')
        ->asStream(), false);

    $toolResults = collect($events)->whereInstanceOf(ToolResultEvent::class)->values();

    expect($toolResults->map(fn (ToolResultEvent $event): string => $event->toolResult->toolName)->all())
        ->toBe(['weather', 'search']);

    Http::assertSentCount(2);

    $toolMessages = collect(Http::recorded()[1][0]->data()['messages'])->where('role', 'tool');
    expect($toolMessages)->toHaveCount(2);
});

it('runs both tool calls when Ollama numbers each of them 0', function (bool $sharedChunk): void {
    $call = fn (string $name, array $arguments): array => ['function' => ['index' => 0, 'name' => $name, 'arguments' => $arguments]];
    $chunk = fn (array ...$toolCalls): string => json_encode([
        'model' => 'qwen3:14b',
        'message' => [
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => $toolCalls,
        ],
        'done' => false,
    ])."\n";
    $done = json_encode([
        'model' => 'qwen3:14b',
        'message' => ['role' => 'assistant', 'content' => ''],
        'done_reason' => 'stop',
        'done' => true,
    ])."\n";

    $weather = $call('weather', ['city' => 'Detroit']);
    $search = $call('search', ['query' => 'tigers game time']);

    Http::fakeSequence()
        ->push(($sharedChunk ? $chunk($weather, $search) : $chunk($weather).$chunk($search)).$done)
        ->push($done);

    $events = iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('weather')
                ->for('useful when you need to search for current weather conditions')
                ->withStringParameter('city', 'The city that you want the weather for')
                ->using(fn (string $city): string => "Sunny in {$city}"),
            Tool::as('search')
                ->for('useful for searching current events or data')
                ->withStringParameter('query', 'The detailed search query')
                ->using(fn (string $query): string => "Results for {$query}"),
        ])
        ->withMaxSteps(2)
        ->withPrompt('What time is the tigers game and what is the weather?')
        ->asStream(), false);

    $results = collect($events)
        ->whereInstanceOf(ToolResultEvent::class)
        ->map(fn (ToolResultEvent $event): array => [$event->toolResult->toolName, $event->toolResult->result])
        ->values()
        ->all();

    expect($results)->toBe([
        ['weather', 'Sunny in Detroit'],
        ['search', 'Results for tigers game time'],
    ]);
})->with([
    'a chunk for each call' => [false],
    'both calls in one chunk' => [true],
]);

it('gives each streamed tool call without an id its own id', function (array $sentId): void {
    $call = fn (string $city): array => [...$sentId, 'function' => ['name' => 'weather', 'arguments' => ['city' => $city]]];
    $toolCalls = json_encode(['message' => ['content' => '', 'tool_calls' => [$call('Detroit'), $call('Chicago')]], 'done' => false])."\n";
    $done = json_encode(['message' => ['content' => ''], 'done_reason' => 'stop', 'done' => true])."\n";

    Http::fakeSequence()->push($toolCalls.$done)->push($done);

    $events = collect(iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('weather')
                ->for('useful when you need to search for current weather conditions')
                ->withStringParameter('city', 'The city that you want the weather for')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withMaxSteps(2)
        ->withPrompt('What is the weather in Detroit and Chicago?')
        ->asStream(), false));

    [$detroit, $chicago] = $events->whereInstanceOf(ToolCallEvent::class)->pluck('toolCall.id')->all();

    expect($detroit)->not->toBe('')
        ->and($chicago)->not->toBe('')
        ->and($chicago)->not->toBe($detroit)
        ->and($events->whereInstanceOf(ToolResultEvent::class)->pluck('toolResult.result', 'toolResult.toolCallId')->all())->toBe([
            $detroit => 'Sunny in Detroit',
            $chicago => 'Sunny in Chicago',
        ]);
})->with([
    'no id' => [[]],
    'an empty id' => [['id' => '']],
]);

it('gives the events of each step a message id of their own', function (): void {
    $toolCall = json_encode(['message' => ['content' => 'Let me check.', 'tool_calls' => [['function' => ['name' => 'weather', 'arguments' => ['city' => 'Detroit']]]]], 'done' => false])."\n";
    $answer = json_encode(['message' => ['content' => 'It is sunny.'], 'done' => false])."\n";
    $done = json_encode(['message' => ['content' => ''], 'done_reason' => 'stop', 'done' => true])."\n";

    Http::fakeSequence()->push($toolCall.$done)->push($answer.$done);

    $events = collect(iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('weather')
                ->for('useful when you need to search for current weather conditions')
                ->withStringParameter('city', 'The city that you want the weather for')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withMaxSteps(2)
        ->withPrompt('What is the weather in Detroit?')
        ->asStream(), false));

    [$firstText, $secondText] = $events->whereInstanceOf(TextDeltaEvent::class)->pluck('messageId')->all();

    expect($firstText)->not->toBe('')
        ->and($secondText)->not->toBe('')
        ->and($secondText)->not->toBe($firstText)
        ->and($events->whereInstanceOf(ToolResultEvent::class)->sole()->messageId)->toBe($firstText);
});

it('throws a PrismRateLimitedException with a 429 response code', function (): void {
    Http::fake([
        '*' => Http::response(
            status: 429,
        ),
    ])->preventStrayRequests();

    $response = Prism::text()
        ->using('ollama', 'granite3-dense:8b')
        ->withPrompt('Who are you?')
        ->asStream();

    foreach ($response as $chunk) {
        // Don't remove me rector!
    }
})->throws(PrismRateLimitedException::class);

it('includes think parameter when thinking is enabled for streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-thinking-enabled');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss')
        ->withPrompt('Test prompt')
        ->withProviderOptions(['thinking' => true])
        ->asStream();

    // Consume the stream to trigger the HTTP request
    foreach ($response as $chunk) {
        break;
    }

    Http::assertSent(function (Request $request): true {
        $body = $request->data();
        expect($body)->toHaveKey('think');
        expect($body['think'])->toBe(true);

        return true;
    });
});

it('does not include think parameter when not provided for streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-without-thinking');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss')
        ->withPrompt('Test prompt')
        ->asStream();

    // Consume the stream to trigger the HTTP request
    foreach ($response as $chunk) {
        break;
    }

    Http::assertSent(function (Request $request): true {
        $body = $request->data();
        expect($body)->not->toHaveKey('think');

        return true;
    });
});

it('includes keep_alive parameter when provided for streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-without-thinking');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss')
        ->withPrompt('Test prompt')
        ->withProviderOptions(['keep_alive' => '5m'])
        ->asStream();

    // Consume the stream to trigger the HTTP request
    foreach ($response as $chunk) {
        break;
    }

    Http::assertSent(function (Request $request): true {
        $body = $request->data();
        expect($body)->toHaveKey('keep_alive');
        expect($body['keep_alive'])->toBe('5m');

        return true;
    });
});

it('supports numeric keep_alive values for streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-without-thinking');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss')
        ->withPrompt('Test prompt')
        ->withProviderOptions(['keep_alive' => -1])
        ->asStream();

    // Consume the stream to trigger the HTTP request
    foreach ($response as $chunk) {
        break;
    }

    Http::assertSent(function (Request $request): true {
        $body = $request->data();
        expect($body)->toHaveKey('keep_alive');
        expect($body['keep_alive'])->toBe(-1);

        return true;
    });
});

it('does not include keep_alive parameter when not provided for streaming', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-without-thinking');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss')
        ->withPrompt('Test prompt')
        ->asStream();

    // Consume the stream to trigger the HTTP request
    foreach ($response as $chunk) {
        break;
    }

    Http::assertSent(function (Request $request): true {
        $body = $request->data();
        expect($body)->not->toHaveKey('keep_alive');

        return true;
    });
});

it('emits thinking chunks when provider sends thinking field', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-thinking');

    $response = Prism::text()
        ->using('ollama', 'gpt-oss:20b')
        ->withPrompt('Should I bring a jacket?')
        ->asStream();

    $sawThinking = false;
    $sawText = false;
    $thinkingTexts = [];
    $finalText = '';
    $lastFinishReason = null;

    foreach ($response as $event) {
        if ($event instanceof ThinkingEvent) {
            $sawThinking = true;
            $thinkingTexts[] = $event->delta;
        }

        if ($event instanceof TextDeltaEvent) {
            $sawText = true;
            $finalText .= $event->delta;
        }

        if ($event instanceof StreamEndEvent) {
            $lastFinishReason = $event->finishReason;
        }
    }

    expect($sawThinking)->toBeTrue();
    expect($sawText)->toBeTrue();
    expect($thinkingTexts)->not->toBeEmpty();
    expect($finalText)->toContain('Here is the answer:');
    expect($lastFinishReason)->toBe(FinishReason::Stop);
});

it('emits step start and step finish events', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-basic-text');

    $response = Prism::text()
        ->using('ollama', 'granite3-dense:8b')
        ->withPrompt('Who are you?')
        ->asStream();

    $events = [];

    foreach ($response as $event) {
        $events[] = $event;
    }

    // Check for StepStartEvent after StreamStartEvent
    $stepStartEvents = array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepStartEvent);
    expect($stepStartEvents)->toHaveCount(1);

    // Check for StepFinishEvent before StreamEndEvent
    $stepFinishEvents = array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepFinishEvent);
    expect($stepFinishEvents)->toHaveCount(1);

    // Verify order: StreamStart -> StepStart -> ... -> StepFinish -> StreamEnd
    $eventTypes = array_map(get_class(...), $events);
    $streamStartIndex = array_search(StreamStartEvent::class, $eventTypes);
    $stepStartIndex = array_search(StepStartEvent::class, $eventTypes);
    $stepFinishIndex = array_search(StepFinishEvent::class, $eventTypes);
    $streamEndIndex = array_search(StreamEndEvent::class, $eventTypes);

    expect($streamStartIndex)->toBeLessThan($stepStartIndex);
    expect($stepStartIndex)->toBeLessThan($stepFinishIndex);
    expect($stepFinishIndex)->toBeLessThan($streamEndIndex);
});

it('emits multiple step events with tool calls', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-tools');

    $tools = [
        Tool::as('weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => "The weather will be 75° and sunny in {$city}"),
        Tool::as('search')
            ->for('useful for searching current events or data')
            ->withStringParameter('query', 'The detailed search query')
            ->using(fn (string $query): string => 'The tigers game is at 3pm today'),
    ];

    $response = Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools($tools)
        ->withMaxSteps(6)
        ->withPrompt('What is the weather in Detroit?')
        ->asStream();

    $events = [];

    foreach ($response as $event) {
        $events[] = $event;
    }

    // With tool calls, we should have multiple step start/finish pairs
    $stepStartEvents = array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepStartEvent);
    $stepFinishEvents = array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepFinishEvent);

    // At least 2 steps: one for tool call, one for final response
    expect(count($stepStartEvents))->toBeGreaterThanOrEqual(2);
    expect(count($stepFinishEvents))->toBeGreaterThanOrEqual(2);

    // Verify step start/finish pairs are balanced
    expect(count($stepStartEvents))->toBe(count($stepFinishEvents));
});

it('sends StreamEndEvent using tools with streaming and max steps = 1', function (): void {
    FixtureResponse::fakeStreamResponses('api/chat', 'ollama/stream-with-tools');

    $tools = [
        Tool::as('weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => "The weather will be 75° and sunny in {$city}"),
        Tool::as('search')
            ->for('useful for searching current events or data')
            ->withStringParameter('query', 'The detailed search query')
            ->using(fn (string $query): string => 'The tigers game is at 3pm today'),
    ];

    $response = Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools($tools)
        ->withMaxSteps(1)
        ->withPrompt('What is the weather in Detroit?')
        ->asStream();

    $events = [];

    foreach ($response as $event) {
        $events[] = $event;
    }

    expect($events)->not->toBeEmpty();

    $lastEvent = end($events);
    expect($lastEvent)->toBeInstanceOf(StreamEndEvent::class)
        ->and($lastEvent->finishReason)->toBe(FinishReason::ToolCalls)
        ->and(collect($events)->whereInstanceOf(StreamEndEvent::class))->toHaveCount(1)
        ->and(collect($events)->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::ToolCalls);
});

function ollamaGatingStreamBody(array ...$chunks): string
{
    return collect($chunks)
        ->map(fn (array $chunk): string => json_encode($chunk)."\n")
        ->implode('');
}

/**
 * @return array<string, mixed>
 */
function ollamaGatingToolChunk(?string $doneReason = null): array
{
    return array_filter([
        'model' => 'qwen3:14b',
        'created_at' => '2025-06-09T17:58:55.337823Z',
        'message' => [
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => [['function' => ['name' => 'get_weather', 'arguments' => ['city' => 'Detroit']]]],
        ],
        'done_reason' => $doneReason,
        'done' => $doneReason !== null,
    ], fn (mixed $value): bool => $value !== null);
}

/**
 * @return array<string, mixed>
 */
function ollamaGatingDoneChunk(?string $doneReason): array
{
    return array_filter([
        'model' => 'qwen3:14b',
        'created_at' => '2025-06-09T17:58:57.192416Z',
        'message' => ['role' => 'assistant', 'content' => ''],
        'done_reason' => $doneReason,
        'done' => true,
        'prompt_eval_count' => 10,
        'eval_count' => 5,
    ], fn (mixed $value): bool => $value !== null);
}

/**
 * @return array<string, mixed>
 */
function ollamaGatingThinkingDoneChunk(string $doneReason): array
{
    return [
        ...ollamaGatingDoneChunk($doneReason),
        'message' => ['role' => 'assistant', 'content' => '', 'thinking' => 'Done thinking.'],
    ];
}

/**
 * @return Collection<int, StreamEvent>
 */
function ollamaGatingStream(int &$calls, int $maxSteps = 3): Collection
{
    return collect(iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('get_weather')
                ->for('Get the weather for a city')
                ->withStringParameter('city', 'The city')
                ->using(function (string $city) use (&$calls): string {
                    $calls++;

                    return "Sunny in {$city}";
                }),
        ])
        ->withMaxSteps($maxSteps)
        ->withPrompt('What is the weather in Detroit?')
        ->asStream(), false));
}

describe('tool execution gating', function (): void {
    it('never runs tool calls when the turn does not complete normally', function (array $chunks, FinishReason $finishReason): void {
        Http::fake([
            '*' => Http::response(ollamaGatingStreamBody(...$chunks), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);
        $streamEnds = $events->whereInstanceOf(StreamEndEvent::class);

        expect($calls)->toBe(0)
            ->and($events->whereInstanceOf(ToolResultEvent::class))->toBeEmpty()
            ->and($streamEnds)->toHaveCount(1)
            ->and($streamEnds->first()->finishReason)->toBe($finishReason)
            ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe($finishReason);

        Http::assertSentCount(1);
    })->with([
        'length after the tool call' => [[ollamaGatingToolChunk(), ollamaGatingDoneChunk('length')], FinishReason::Length],
        'length on the tool call chunk' => [[ollamaGatingToolChunk('length')], FinishReason::Length],
        'done without a reason' => [[ollamaGatingToolChunk(), ollamaGatingDoneChunk(null)], FinishReason::Unknown],
        'stream ends before done' => [[ollamaGatingToolChunk()], FinishReason::Stop],
        'length on a thinking chunk' => [[ollamaGatingToolChunk(), ollamaGatingThinkingDoneChunk('length')], FinishReason::Length],
    ]);

    it('runs tool calls once when the turn completes normally', function (array $chunks): void {
        Http::fake([
            '*' => Http::sequence()
                ->push(ollamaGatingStreamBody(...$chunks), 200)
                ->push(ollamaGatingStreamBody(ollamaGatingDoneChunk('stop')), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);
        $streamEnds = $events->whereInstanceOf(StreamEndEvent::class);

        expect($calls)->toBe(1)
            ->and($events->whereInstanceOf(ToolResultEvent::class))->toHaveCount(1)
            ->and($streamEnds)->toHaveCount(1)
            ->and($streamEnds->first()->finishReason)->toBe(FinishReason::Stop)
            ->and($events->whereInstanceOf(StepFinishEvent::class)->map->finishReason->values()->all())
            ->toBe([FinishReason::ToolCalls, FinishReason::Stop]);

        Http::assertSentCount(2);
    })->with([
        'stop after the tool call' => [[ollamaGatingToolChunk(), ollamaGatingDoneChunk('stop')]],
        'stop on the tool call chunk' => [[ollamaGatingToolChunk('stop')]],
        'stop on a thinking chunk' => [[ollamaGatingToolChunk(), ollamaGatingThinkingDoneChunk('stop')]],
    ]);

    it('reports ToolCalls when max steps ends the stream on a tool call', function (array $chunks): void {
        Http::fake([
            '*' => Http::response(ollamaGatingStreamBody(...$chunks), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls, maxSteps: 1);

        expect($calls)->toBe(1)
            ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::ToolCalls)
            ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::ToolCalls)
            ->and($events->last())->toBeInstanceOf(StreamEndEvent::class);

        Http::assertSentCount(1);
    })->with([
        'stop after the tool call' => [[ollamaGatingToolChunk(), ollamaGatingDoneChunk('stop')]],
        'stop on the tool call chunk' => [[ollamaGatingToolChunk('stop')]],
        'stop on a thinking chunk' => [[ollamaGatingToolChunk(), ollamaGatingThinkingDoneChunk('stop')]],
    ]);
});

describe('usage', function (): void {
    it('takes prompt_eval_cached_count out of the prompt and sums each step once', function (): void {
        $toolDone = [...ollamaGatingToolChunk('stop'), 'prompt_eval_count' => 120, 'prompt_eval_cached_count' => 0, 'eval_count' => 30];
        $finalDone = [...ollamaGatingDoneChunk('stop'), 'prompt_eval_count' => 160, 'prompt_eval_cached_count' => 128, 'eval_count' => 12];

        Http::fake([
            '*' => Http::sequence()
                ->push(ollamaGatingStreamBody($toolDone))
                ->push(ollamaGatingStreamBody($finalDone)),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);

        expect($calls)->toBe(1)
            ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->usage->toArray())->toBe([
                'prompt_tokens' => 152,
                'completion_tokens' => 42,
                'cache_write_input_tokens' => null,
                'cache_read_input_tokens' => 128,
                'thought_tokens' => null,
            ])
            ->and($events->whereInstanceOf(StepFinishEvent::class)->map(fn (StepFinishEvent $event): array => [$event->usage->promptTokens, $event->usage->cacheReadInputTokens, $event->usage->completionTokens])->values()->all())
            ->toBe([[120, 0, 30], [32, 128, 12]]);
    });

    it('reports every step when max steps ends the stream on a tool call', function (): void {
        Http::fake([
            '*' => Http::sequence()
                ->push(ollamaGatingStreamBody([...ollamaGatingToolChunk('stop'), 'prompt_eval_count' => 120, 'eval_count' => 30]))
                ->push(ollamaGatingStreamBody([...ollamaGatingToolChunk('stop'), 'prompt_eval_count' => 170, 'prompt_eval_cached_count' => 64, 'eval_count' => 25])),
        ])->preventStrayRequests();

        $events = collect(iterator_to_array(Prism::text()
            ->using('ollama', 'qwen3:14b')
            ->withTools([Tool::as('get_weather')->for('Get the weather')->withStringParameter('city', 'The city')->using(fn (string $city): string => "Sunny in {$city}")])
            ->withMaxSteps(2)
            ->withPrompt('What is the weather in Detroit?')
            ->asStream(), false));

        expect($events->whereInstanceOf(StreamEndEvent::class))->toHaveCount(1)
            ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->usage->toArray())->toBe([
                'prompt_tokens' => 226,
                'completion_tokens' => 55,
                'cache_write_input_tokens' => null,
                'cache_read_input_tokens' => 64,
                'thought_tokens' => null,
            ]);
    });
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function ollamaMessageChunk(array $message): array
{
    return [
        'model' => 'qwen3:14b',
        'created_at' => '2025-06-09T17:58:56.000000Z',
        'message' => ['role' => 'assistant', 'content' => '', ...$message],
        'done' => false,
    ];
}

describe('content blocks', function (): void {
    it('completes every text and thinking block it starts exactly once', function (array $responses, array $expected): void {
        $sequence = Http::sequence();

        foreach ($responses as $chunks) {
            $sequence->push(ollamaGatingStreamBody(...$chunks), 200);
        }

        Http::fake(['*' => $sequence])->preventStrayRequests();

        $calls = 0;

        expect(ollamaGatingStream($calls)->map(fn (StreamEvent $event): string => class_basename($event))->values()->all())->toBe($expected);
    })->with([
        'thinking and text before tool calls' => [
            [
                [
                    ollamaMessageChunk(['thinking' => 'Thinking it over.']),
                    ollamaMessageChunk(['content' => 'Let me check.']),
                    ollamaGatingToolChunk(),
                    ollamaGatingDoneChunk('stop'),
                ],
                [ollamaGatingDoneChunk('stop')],
            ],
            ['StreamStartEvent', 'StepStartEvent', 'ThinkingStartEvent', 'ThinkingEvent', 'ThinkingCompleteEvent', 'TextStartEvent', 'TextDeltaEvent', 'TextCompleteEvent', 'ToolCallEvent', 'ToolResultEvent', 'StepFinishEvent', 'StepStartEvent', 'StepFinishEvent', 'StreamEndEvent'],
        ],
        'thinking when the stream closes early' => [
            [[ollamaMessageChunk(['thinking' => 'Thinking it over.'])]],
            ['StreamStartEvent', 'StepStartEvent', 'ThinkingStartEvent', 'ThinkingEvent', 'ThinkingCompleteEvent', 'StepFinishEvent', 'StreamEndEvent'],
        ],
        'text when the stream closes early' => [
            [[ollamaMessageChunk(['content' => 'Sunny.'])]],
            ['StreamStartEvent', 'StepStartEvent', 'TextStartEvent', 'TextDeltaEvent', 'TextCompleteEvent', 'StepFinishEvent', 'StreamEndEvent'],
        ],
    ]);
});

describe('in-stream errors', function (): void {
    it('ends the step and the stream with Error when Ollama sends an error line', function (): void {
        Http::fake([
            '*' => Http::response(ollamaGatingStreamBody(
                ollamaMessageChunk(['content' => 'Sunny']),
                ['error' => 'an error was encountered while running the model'],
                ollamaGatingDoneChunk('stop'),
            ), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);
        $error = $events->whereInstanceOf(ErrorEvent::class)->sole();

        expect($events->map(fn (StreamEvent $event): string => class_basename($event))->values()->all())->toBe([
            'StreamStartEvent', 'StepStartEvent', 'TextStartEvent', 'TextDeltaEvent', 'ErrorEvent', 'TextCompleteEvent', 'StepFinishEvent', 'StreamEndEvent',
        ])
            ->and([$error->message, $error->recoverable])->toBe(['an error was encountered while running the model', false])
            ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Error)
            ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Error);
    });
});

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function ollamaMixedToolChunk(array $message, ?string $doneReason = null): array
{
    $chunk = ollamaGatingToolChunk($doneReason);
    $chunk['message'] = [...$chunk['message'], ...$message];

    return $chunk;
}

dataset('ollama mixed tool chunk messages', [
    'text' => [['content' => 'Let me check.'], ['TextStartEvent', 'TextDeltaEvent', 'TextCompleteEvent'], 'Let me check.'],
    'thinking' => [['thinking' => 'Weighing the forecast.'], ['ThinkingStartEvent', 'ThinkingEvent', 'ThinkingCompleteEvent'], ''],
    'thinking and text' => [
        ['thinking' => 'Weighing the forecast.', 'content' => 'Let me check.'],
        ['ThinkingStartEvent', 'ThinkingEvent', 'ThinkingCompleteEvent', 'TextStartEvent', 'TextDeltaEvent', 'TextCompleteEvent'],
        'Let me check.',
    ],
]);

describe('chunks that carry text and a tool call together', function (): void {
    it('streams the text before the tool call, runs the tool once and replays the text', function (array $message, array $blocks, string $text, bool $doneOnMixedChunk): void {
        $chunks = $doneOnMixedChunk
            ? [ollamaMixedToolChunk($message, 'stop')]
            : [ollamaMixedToolChunk($message), ollamaGatingDoneChunk('stop')];

        Http::fake([
            '*' => Http::sequence()
                ->push(ollamaGatingStreamBody(...$chunks), 200)
                ->push(ollamaGatingStreamBody(ollamaGatingDoneChunk('stop')), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);
        $replayed = collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'assistant');

        expect($events->map(fn (StreamEvent $event): string => class_basename($event))->values()->all())->toBe([
            'StreamStartEvent', 'StepStartEvent', ...$blocks, 'ToolCallEvent', 'ToolResultEvent', 'StepFinishEvent', 'StepStartEvent', 'StepFinishEvent', 'StreamEndEvent',
        ])
            ->and($events->whereInstanceOf(TextDeltaEvent::class)->map->delta->implode(''))->toBe($text)
            ->and($calls)->toBe(1)
            ->and($events->whereInstanceOf(StepFinishEvent::class)->map->finishReason->values()->all())->toBe([FinishReason::ToolCalls, FinishReason::Stop])
            ->and($replayed['content'] ?? '')->toBe($text)
            ->and($replayed['tool_calls'])->toHaveCount(1);

        Http::assertSentCount(2);
    })->with('ollama mixed tool chunk messages')->with([
        'done on a later chunk' => [false],
        'done on the same chunk' => [true],
    ]);

    it('keeps the text and never runs the tool when the chunk ends with a non-tool finish', function (array $message, array $blocks, string $text): void {
        Http::fake([
            '*' => Http::response(ollamaGatingStreamBody(ollamaMixedToolChunk($message, 'length')), 200),
        ])->preventStrayRequests();

        $calls = 0;
        $events = ollamaGatingStream($calls);

        expect($events->map(fn (StreamEvent $event): string => class_basename($event))->values()->all())->toBe([
            'StreamStartEvent', 'StepStartEvent', ...$blocks, 'StepFinishEvent', 'StreamEndEvent',
        ])
            ->and($events->whereInstanceOf(TextDeltaEvent::class)->map->delta->implode(''))->toBe($text)
            ->and($calls)->toBe(0)
            ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Length)
            ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Length);

        Http::assertSentCount(1);
    })->with('ollama mixed tool chunk messages');
});

it('reports no usage for a later step that sends none', function (): void {
    Http::fake([
        '*' => Http::sequence()
            ->push(ollamaGatingStreamBody(ollamaGatingToolChunk(), ollamaGatingDoneChunk('stop')))
            ->push(ollamaGatingStreamBody([...ollamaMessageChunk(['content' => 'Sunny.']), 'done' => true, 'done_reason' => 'stop'])),
    ])->preventStrayRequests();

    $calls = 0;
    $events = ollamaGatingStream($calls);
    $stepUsages = $events->whereInstanceOf(StepFinishEvent::class)->map(fn (StepFinishEvent $event): ?array => $event->usage instanceof Usage ? [$event->usage->promptTokens, $event->usage->completionTokens] : null)->values()->all();
    $total = $events->whereInstanceOf(StreamEndEvent::class)->sole()->usage;

    expect($stepUsages)->toBe([[10, 5], null])
        ->and([$total->promptTokens, $total->completionTokens])->toBe([10, 5]);
});

it('refuses a step limit below one before sending a stream request', function (): void {
    Http::fake(['*' => Http::response('')])->preventStrayRequests();

    expect(function (): void {
        $calls = 0;
        ollamaGatingStream($calls, maxSteps: 0);
    })->toThrow(PrismException::class, 'Maximum tool call chain depth exceeded');

    Http::assertNothingSent();
});
