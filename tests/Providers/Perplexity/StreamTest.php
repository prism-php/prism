<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\CitationEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.perplexity.api_key', env('PERPLEXITY_API_KEY', 'pplx'));
});

it('can generate text with a basic stream', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'perplexity/stream-basic-text');

    $response = Prism::text()
        ->using(Provider::Perplexity, 'sonar')
        ->withPrompt('Who are you?')
        ->asStream();

    $text = '';
    $events = [];

    foreach ($response as $event) {
        $events[] = $event;

        if ($event instanceof TextDeltaEvent) {
            $text .= $event->delta;
        }
    }

    expect($events)->not->toBeEmpty();

    /**
     * @var StreamEndEvent $lastEvent
     */
    $lastEvent = end($events);

    expect($lastEvent)->toBeInstanceOf(StreamEndEvent::class)
        ->and($lastEvent->usage)->not->toBeNull()
        ->and($lastEvent->usage->promptTokens)->toBe(4)
        ->and($lastEvent->usage->completionTokens)->toBe(97)
        ->and($lastEvent->finishReason)->toBe(FinishReason::Stop)
        ->and($lastEvent->citations)->toHaveCount(1)
        ->and($lastEvent->citations[0]->outputText)->toBe($text)
        ->and($lastEvent->citations[0]->citations)->toHaveCount(17)
        ->and($lastEvent->citations[0]->citations[0]->source)->toBe('https://www.simpplr.com/glossary/ai-assistant/')
        ->and(collect($events)->whereInstanceOf(CitationEvent::class))->toHaveCount(17)
        ->and(collect($events)->whereInstanceOf(StreamEndEvent::class))->toHaveCount(1)
        ->and(collect($events)->whereInstanceOf(StepStartEvent::class))->toHaveCount(1)
        ->and(collect($events)->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop)
        ->and(collect($events)->whereInstanceOf(StepFinishEvent::class)->sole()->usage->toArray())->toBe($lastEvent->usage->toArray())
        ->and($text)->not->toBeEmpty();

    Http::assertSent(static function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['stream'] === true;
    });
});

function perplexityStreamSse(array ...$chunks): string
{
    return collect($chunks)
        ->map(fn (array $chunk): string => 'data: '.json_encode($chunk)."\n\n")
        ->implode('');
}

/**
 * @return array<string, mixed>
 */
function perplexityStreamChunk(string $content, ?string $finishReason = null, string $object = 'chat.completion.chunk'): array
{
    return [
        'id' => 'pplx-stream',
        'model' => 'sonar',
        'object' => $object,
        'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 9, 'total_tokens' => 13],
        'choices' => [array_filter([
            'index' => 0,
            'delta' => ['role' => 'assistant', 'content' => $content],
            'finish_reason' => $finishReason,
        ], fn (mixed $value): bool => $value !== null)],
    ];
}

/**
 * @return Collection<int, StreamEvent>
 */
function perplexityStream(): Collection
{
    return collect(iterator_to_array(Prism::text()
        ->using(Provider::Perplexity, 'sonar')
        ->withPrompt('Who are you?')
        ->asStream(), false));
}

it('uses the latest citation list and joins source details by URL', function (): void {
    $first = 'https://sources.example/first';
    $second = 'https://sources.example/second';
    $text = 'First [1], second [2].';
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            [...perplexityStreamChunk($text), 'citations' => [$first]],
            [...perplexityStreamChunk('', 'stop'), 'citations' => [$first, $second]],
            [
                ...perplexityStreamChunk('', 'stop', 'chat.completion.done'),
                'citations' => [$first, $second],
                'search_results' => [
                    ['url' => $second, 'title' => 'Second result', 'snippet' => 'Second excerpt'],
                    ['url' => $first, 'title' => 'First result'],
                ],
            ],
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();
    $citationEvents = $events->whereInstanceOf(CitationEvent::class)->values();
    $textComplete = $events->whereInstanceOf(TextCompleteEvent::class)->sole();
    $end = $events->whereInstanceOf(StreamEndEvent::class)->sole();

    expect($citationEvents)->toHaveCount(2)
        ->and($citationEvents[0]->messageId)->toBe($textComplete->messageId)
        ->and($citationEvents[0]->citation->sourceType)->toBe(CitationSourceType::Url)
        ->and($citationEvents[0]->citation->source)->toBe($first)
        ->and($citationEvents[0]->citation->sourceTitle)->toBe('First result')
        ->and($citationEvents[0]->citation->additionalContent)->toBe(['citationIndex' => 1])
        ->and($citationEvents[1]->citation->source)->toBe($second)
        ->and($citationEvents[1]->citation->sourceTitle)->toBe('Second result')
        ->and($citationEvents[1]->citation->sourceText)->toBe('Second excerpt')
        ->and($citationEvents[1]->citation->additionalContent)->toBe(['citationIndex' => 2])
        ->and($end->citations[0]->outputText)->toBe($text)
        ->and($end->citations[0]->citations)->toBe($citationEvents->pluck('citation')->all());
});

it('uses search result positions when there is no explicit citation list', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse([
            ...perplexityStreamChunk('According to [2].', 'stop'),
            'search_results' => [
                ['title' => 'No URL'],
                ['url' => 'https://sources.example/second', 'title' => 'Second result'],
            ],
        ]), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();
    $citation = $events->whereInstanceOf(CitationEvent::class)->sole()->citation;

    expect($citation->source)->toBe('https://sources.example/second')
        ->and($citation->additionalContent)->toBe(['citationIndex' => 2]);
});

it('ends the stream once when more than one chunk carries a finish reason', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am Sonar.'),
            perplexityStreamChunk('', 'stop'),
            perplexityStreamChunk('', 'stop', 'chat.completion.done'),
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();

    expect($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->usage->toArray())->toBe([
            'prompt_tokens' => 4,
            'completion_tokens' => 9,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => null,
            'thought_tokens' => null,
        ])
        ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop)
        ->and($events->whereInstanceOf(TextCompleteEvent::class))->toHaveCount(1)
        ->and($events->last())->toBeInstanceOf(StreamEndEvent::class);
});

it('ends with a step finish and Stop when the stream closes without a finish reason', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am'),
            perplexityStreamChunk(' Sonar.'),
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();

    expect($events->whereInstanceOf(TextDeltaEvent::class)->map->delta->implode(''))->toBe('I am Sonar.')
        ->and($events->whereInstanceOf(TextCompleteEvent::class))->toHaveCount(1)
        ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop)
        ->and($events->last())->toBeInstanceOf(StreamEndEvent::class);
});

it('ends the step and the stream with Length when the response hits the token limit', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am'),
            perplexityStreamChunk(' Son', 'length'),
            perplexityStreamChunk('', 'length', 'chat.completion.done'),
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();

    expect($events->map(fn (StreamEvent $event): string => $event::class)->values()->all())->toBe([
        StreamStartEvent::class,
        StepStartEvent::class,
        TextStartEvent::class,
        TextDeltaEvent::class,
        TextDeltaEvent::class,
        TextCompleteEvent::class,
        StepFinishEvent::class,
        StreamEndEvent::class,
    ])
        ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Length)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Length);
});

it('ends the step and the stream with Error after an unrecoverable error chunk', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am'),
            ['error' => ['type' => 'server_error', 'message' => 'generation failed']],
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();

    expect($events->map(fn (StreamEvent $event): string => $event::class)->values()->all())->toBe([
        StreamStartEvent::class,
        StepStartEvent::class,
        TextStartEvent::class,
        TextDeltaEvent::class,
        ErrorEvent::class,
        TextCompleteEvent::class,
        StepFinishEvent::class,
        StreamEndEvent::class,
    ])
        ->and($events->whereInstanceOf(ErrorEvent::class)->sole()->message)->toBe('generation failed')
        ->and($events->whereInstanceOf(ErrorEvent::class)->sole()->recoverable)->toBeFalse()
        ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Error)
        ->and($events->whereInstanceOf(StepFinishEvent::class)->sole()->usage->toArray())->toBe([
            'prompt_tokens' => 4,
            'completion_tokens' => 9,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => null,
            'thought_tokens' => null,
        ])
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Error)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->usage->toArray())->toBe($events->whereInstanceOf(StepFinishEvent::class)->sole()->usage->toArray());
});

it('keeps Error when a finish reason arrives after an unrecoverable error chunk', function (): void {
    Http::fake([
        '*' => Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am'),
            ['error' => ['type' => 'server_error', 'message' => 'generation failed']],
            perplexityStreamChunk('', 'stop', 'chat.completion.done'),
        ), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = perplexityStream();

    expect($events->whereInstanceOf(StepFinishEvent::class)->sole()->finishReason)->toBe(FinishReason::Error)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Error)
        ->and($events->last())->toBeInstanceOf(StreamEndEvent::class);
});

it('passes the stream option to the HTTP client', function (): void {
    $options = [];

    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response(perplexityStreamSse(
            perplexityStreamChunk('I am Sonar.', 'stop'),
        ), 200, ['Content-Type' => 'text/event-stream']);
    })->preventStrayRequests();

    perplexityStream();

    expect($options['stream'] ?? false)->toBeTrue();
});
