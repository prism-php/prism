<?php

declare(strict_types=1);

namespace Prism\tests\Providers\GMI;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.gmi.api_key', env('GMI_API_KEY', 'gmi-test-key'));
});

it('can generate text with a basic stream', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'gmi/stream-basic-text');

    $response = Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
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

    expect($text)->toBe("Hello! I'm DeepSeek V4 Flash, served on GMI Cloud.");

    expect($events[0])->toBeInstanceOf(StreamStartEvent::class);
    expect($events[0]->provider)->toBe('gmi');
    expect($events[0]->model)->toBe('deepseek-ai/DeepSeek-V4-Flash');

    $lastEvent = end($events);
    expect($lastEvent)->toBeInstanceOf(StreamEndEvent::class);
    expect($lastEvent->finishReason)->toBe(FinishReason::Stop);
    expect($lastEvent->usage->promptTokens)->toBe(9);
    expect($lastEvent->usage->completionTokens)->toBe(16);

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://api.gmi-serving.com/v1/chat/completions'
            && $body['stream'] === true
            && $body['model'] === 'deepseek-ai/DeepSeek-V4-Flash';
    });
});

it('emits step start and step finish events', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'gmi/stream-basic-text');

    $events = iterator_to_array(Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withPrompt('Who are you?')
        ->asStream(), false);

    $eventTypes = array_map(get_class(...), $events);

    expect(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepStartEvent))->toHaveCount(1);
    expect(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepFinishEvent))->toHaveCount(1);

    expect(array_search(StreamStartEvent::class, $eventTypes))
        ->toBeLessThan(array_search(StepStartEvent::class, $eventTypes));
    expect(array_search(StepStartEvent::class, $eventTypes))
        ->toBeLessThan(array_search(StepFinishEvent::class, $eventTypes));
    expect(array_search(StepFinishEvent::class, $eventTypes))
        ->toBeLessThan(array_search(StreamEndEvent::class, $eventTypes));
});

it('can generate text using tools with streaming', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'gmi/stream-with-tools');

    $tools = [
        Tool::as('get_weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => "The weather will be 75° and sunny in {$city}"),
    ];

    $response = Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withTools($tools)
        ->withMaxSteps(4)
        ->withPrompt('What is the weather in Detroit?')
        ->asStream();

    $text = '';
    $events = [];
    $toolCallEvents = [];
    $toolResultEvents = [];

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
    }

    expect($toolCallEvents)->toHaveCount(1);
    expect($toolCallEvents[0]->toolCall->id)->toBe('chatcmpl-tool-a1b2c3d4e5f60718');
    expect($toolCallEvents[0]->toolCall->name)->toBe('get_weather');
    expect($toolCallEvents[0]->toolCall->arguments())->toBe(['city' => 'Detroit']);

    expect($toolResultEvents)->toHaveCount(1);
    expect($toolResultEvents[0]->toolResult->result)->toBe('The weather will be 75° and sunny in Detroit');

    expect($text)->toBe('The weather in Detroit will be 75° and sunny.');

    expect(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StreamStartEvent))->toHaveCount(1);
    expect(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepStartEvent))->toHaveCount(2);
    expect(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StepFinishEvent))->toHaveCount(2);

    $streamEndEvents = array_values(array_filter($events, fn (StreamEvent $e): bool => $e instanceof StreamEndEvent));
    expect($streamEndEvents)->toHaveCount(1);
    expect($streamEndEvents[0]->finishReason)->toBe(FinishReason::Stop);
    expect($streamEndEvents[0]->usage->promptTokens)->toBe(452);
    expect($streamEndEvents[0]->usage->completionTokens)->toBe(34);

    Http::assertSentCount(2);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0]);

    expect($requests[0]->data()['tools'][0]['function']['name'])->toBe('get_weather');
    expect($requests[1]->data()['messages'][2])->toBe([
        'role' => 'tool',
        'tool_call_id' => 'chatcmpl-tool-a1b2c3d4e5f60718',
        'content' => 'The weather will be 75° and sunny in Detroit',
    ]);
});

it('can handle reasoning content in streaming', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'gmi/stream-with-reasoning');

    $events = collect(iterator_to_array(Prism::text()
        ->using(Provider::GMI, 'zai-org/GLM-5.2-FP8')
        ->withPrompt('What is 4 * 8?')
        ->asStream(), false));

    $thinking = $events->whereInstanceOf(ThinkingEvent::class)->map(fn (ThinkingEvent $e): string => $e->delta)->implode('');
    $text = $events->whereInstanceOf(TextDeltaEvent::class)->map(fn (TextDeltaEvent $e): string => $e->delta)->implode('');

    expect($thinking)->toBe('The user asks for 4 * 8. Four times eight is thirty-two, so the answer is 32.');
    expect($text)->toBe('4 * 8 = 32.');

    $expectedUsage = ['prompt_tokens' => 24, 'completion_tokens' => 48, 'cache_write_input_tokens' => null, 'cache_read_input_tokens' => 96, 'thought_tokens' => 31];

    expect($events->whereInstanceOf(StepFinishEvent::class)->sole()->usage->toArray())->toBe($expectedUsage)
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->usage->toArray())->toBe($expectedUsage);
});

it('forwards provider options when streaming without turning streaming off', function (): void {
    FixtureResponse::fakeStreamResponses('chat/completions', 'gmi/stream-basic-text');

    $response = Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withProviderOptions(['top_k' => 40, 'stream' => false])
        ->withPrompt('Who are you?')
        ->asStream();

    foreach ($response as $event) {
        // Consume the stream
    }

    Http::assertSent(function (Request $request): bool {
        expect($request->data()['top_k'])->toBe(40);
        expect($request->data()['stream'])->toBeTrue();

        return true;
    });
});
