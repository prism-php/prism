<?php

declare(strict_types=1);

namespace Tests\Generation;

use Closure;
use Generator;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\StreamStepHandler;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Providers\Mistral\Handlers\Structured as MistralStructured;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAIStream;
use Prism\Prism\Providers\OpenAI\Handlers\Text as OpenAIText;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Tests\Fixtures\FixtureResponse;

class ScriptedTextHandler implements TextStepHandler
{
    /** @var array<int, array<int, Message>> */
    public array $sentMessages = [];

    /** @var array<int, string|ToolChoice|null> */
    public array $toolChoices = [];

    /**
     * @param  StepResult[]  $results
     */
    public function __construct(protected array $results) {}

    public function step(Request $request, StepContext $context): StepResult
    {
        $this->sentMessages[] = $request->messages();
        $this->toolChoices[] = $request->toolChoice();

        return array_shift($this->results);
    }
}

class ScriptedStreamHandler implements StreamStepHandler
{
    /**
     * @param  StepResult[]  $results
     * @param  int[]  $startEvents
     */
    public function __construct(protected array $results, protected array $startEvents = []) {}

    /**
     * @return Generator<int, StreamEvent, mixed, StepResult>
     */
    public function step(Request $request, StepContext $context): Generator
    {
        $result = array_shift($this->results);
        $startEvents = array_shift($this->startEvents) ?? 1;

        for ($i = 0; $i < $startEvents; $i++) {
            yield new StreamStartEvent(EventID::generate(), time(), 'model', 'scripted');
        }

        yield new TextDeltaEvent(EventID::generate(), time(), $result->text, $result->messageId);

        return $result;
    }
}

function loopRequest(int $maxSteps, string|ToolChoice|null $toolChoice = null): Request
{
    $pending = Prism::text()
        ->using(Provider::OpenAI, 'model')
        ->withPrompt('What is the weather?')
        ->withTools([
            Tool::as('weather')->for('Weather')->withStringParameter('city', 'City')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withMaxSteps($maxSteps);

    if ($toolChoice !== null) {
        $pending->withToolChoice($toolChoice);
    }

    return $pending->toRequest();
}

function toolStep(Continuation $continuation = Continuation::Continue): StepResult
{
    $toolCalls = [new ToolCall('call_1', 'weather', ['city' => 'Detroit'])];

    return new StepResult(
        message: new AssistantMessage('', $toolCalls, ['replay' => 'data']),
        finishReason: FinishReason::ToolCalls,
        continuation: $continuation,
        toolCalls: $toolCalls,
        executableToolCalls: $toolCalls,
        usage: new Usage(10, 5, cacheReadInputTokens: 3),
    );
}

function finalStep(): StepResult
{
    return new StepResult(
        message: new AssistantMessage('It is sunny.'),
        finishReason: FinishReason::Stop,
        text: 'It is sunny.',
        usage: new Usage(20, 7),
    );
}

arch('the loop does not know about any provider')
    ->expect('Prism\Prism\Generation')
    ->not->toUse('Prism\Prism\Providers');

it('runs tools and sends their results with the next step', function (): void {
    $handler = new ScriptedTextHandler([toolStep(), finalStep()]);

    (new GenerationLoop)->text($handler, loopRequest(3));

    $sent = $handler->sentMessages[1];

    expect(array_map(class_basename(...), $sent))->toBe(['UserMessage', 'AssistantMessage', 'ToolResultMessage'])
        ->and($sent[1]->additionalContent)->toBe(['replay' => 'data'])
        ->and($sent[2]->toolResults[0]->result)->toBe('Sunny in Detroit');
});

it('returns the last answer with the steps and usage of the whole generation', function (): void {
    $response = (new GenerationLoop)->text(new ScriptedTextHandler([toolStep(), finalStep()]), loopRequest(3));

    expect($response->text)->toBe('It is sunny.')
        ->and($response->messages->last()->content)->toBe('It is sunny.')
        ->and($response->steps)->toHaveCount(2)
        ->and($response->steps[0]->toolResults[0]->result)->toBe('Sunny in Detroit')
        ->and($response->usage->promptTokens)->toBe(30);
});

it('stops forcing a tool once one has been called', function (): void {
    $handler = new ScriptedTextHandler([toolStep(), finalStep()]);

    (new GenerationLoop)->text($handler, loopRequest(3, ToolChoice::Any));

    expect($handler->toolChoices)->toBe([ToolChoice::Any, ToolChoice::Auto]);
});

it('does not run tool calls a step only records', function (): void {
    $toolCalls = [new ToolCall('call_1', 'weather', ['city' => 'Detroit'])];
    $cutOff = new StepResult(
        message: new AssistantMessage('Let me check'),
        finishReason: FinishReason::Length,
        toolCalls: $toolCalls,
    );

    $response = (new GenerationLoop)->text(new ScriptedTextHandler([$cutOff]), loopRequest(3));

    expect($response->steps[0]->toolCalls)->toBe($toolCalls)
        ->and($response->steps[0]->toolResults)->toBe([]);
});

it('continues a paused step without a tool result message', function (): void {
    $paused = new StepResult(
        message: new AssistantMessage('Searching'),
        finishReason: FinishReason::Pause,
        continuation: Continuation::Continue,
    );
    $handler = new ScriptedTextHandler([$paused, finalStep()]);

    (new GenerationLoop)->text($handler, loopRequest(3, ToolChoice::Any));

    expect(array_map(class_basename(...), $handler->sentMessages[1]))->toBe(['UserMessage', 'AssistantMessage'])
        ->and($handler->toolChoices[1])->toBe(ToolChoice::Any);
});

it('stops when a step ends in tool calls but has none to run', function (): void {
    $hostedCall = new StepResult(
        message: new AssistantMessage('Searched the web'),
        finishReason: FinishReason::ToolCalls,
        continuation: Continuation::Continue,
        text: 'Searched the web',
    );
    $handler = new ScriptedTextHandler([$hostedCall, finalStep()]);

    $response = (new GenerationLoop)->text($handler, loopRequest(3));

    expect($handler->sentMessages)->toHaveCount(1)
        ->and($response->text)->toBe('Searched the web');
});

it('sends one request when an OpenAI answer ends in a hosted web search', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'resp_1',
        'model' => 'gpt-4o',
        'status' => 'completed',
        'usage' => ['input_tokens' => 1, 'output_tokens' => 2],
        'output' => [
            ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Sunny.', 'annotations' => []]]],
            ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed', 'action' => ['type' => 'search', 'query' => 'weather']],
        ],
    ])])->preventStrayRequests();

    $response = (new OpenAIText(Http::baseUrl('https://example.test')))->handle(loopRequest(3));

    Http::assertSentCount(1);
    expect($response->text)->toBe('Sunny.');
});

it('stops at the step limit after running the tools', function (): void {
    $handler = new ScriptedTextHandler([toolStep(), finalStep()]);

    $response = (new GenerationLoop)->text($handler, loopRequest(1));

    expect($response->steps)->toHaveCount(1)
        ->and($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->toolResults)->toHaveCount(1);
});

it('gives a step that requires another one exactly one past the limit', function (int $maxSteps, int $expectedSteps): void {
    $handler = new ScriptedTextHandler([
        toolStep(Continuation::ContinuePastLimit), toolStep(Continuation::ContinuePastLimit), toolStep(Continuation::ContinuePastLimit), finalStep(),
    ]);

    $response = (new GenerationLoop)->text($handler, loopRequest($maxSteps));

    expect($response->steps)->toHaveCount($expectedSteps);
})->with([
    'a limit of two' => [2, 3],
    'a limit of zero still allows the first step' => [0, 2],
]);

it('adds the step events and one start and end event to a stream', function (): void {
    $handler = new ScriptedStreamHandler([toolStep(), finalStep()]);

    $events = iterator_to_array((new GenerationLoop)->stream($handler, loopRequest(3)));

    expect(array_map(class_basename(...), $events))->toBe([
        'StreamStartEvent',
        'StepStartEvent', 'TextDeltaEvent', 'ToolResultEvent', 'StepFinishEvent',
        'StepStartEvent', 'TextDeltaEvent', 'StepFinishEvent',
        'StreamEndEvent',
    ]);

    $end = end($events);

    expect($end)->toBeInstanceOf(StreamEndEvent::class)
        ->and($end->finishReason)->toBe(FinishReason::Stop)
        ->and($end->usage->toArray())->toBe([
            'prompt_tokens' => 30,
            'completion_tokens' => 12,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => 3,
            'thought_tokens' => null,
        ]);
});

it('forwards one start event when a response sends it twice', function (): void {
    $handler = new ScriptedStreamHandler([finalStep()], startEvents: [2]);

    $events = iterator_to_array((new GenerationLoop)->stream($handler, loopRequest(1)));

    expect(array_map(class_basename(...), $events))->toBe([
        'StreamStartEvent', 'StepStartEvent', 'TextDeltaEvent', 'StepFinishEvent', 'StreamEndEvent',
    ]);
});

it('forwards the start event of a later step when the first step had none', function (): void {
    $handler = new ScriptedStreamHandler([toolStep(), finalStep()], startEvents: [0, 1]);

    $events = iterator_to_array((new GenerationLoop)->stream($handler, loopRequest(3)));

    expect(array_map(class_basename(...), $events))->toBe([
        'StepStartEvent', 'TextDeltaEvent', 'ToolResultEvent', 'StepFinishEvent',
        'StreamStartEvent',
        'StepStartEvent', 'TextDeltaEvent', 'StepFinishEvent',
        'StreamEndEvent',
    ]);
});

it('sends the next request only when the stream is read past the finished step', function (): void {
    FixtureResponse::fakeResponseSequence('v1/responses', 'openai/stream-with-tools-responses');

    $events = Prism::text()
        ->using(Provider::OpenAI, 'gpt-4o')
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->withTools([
            Tool::as('weather')->for('Weather')->withStringParameter('city', 'City')
                ->using(fn (string $city): string => "Sunny in {$city}"),
            Tool::as('search')->for('Search')->withStringParameter('query', 'Query')
                ->using(fn (string $query): string => "Results for {$query}"),
        ])
        ->withMaxSteps(3)
        ->asStream();

    while (! $events->current() instanceof StepFinishEvent) {
        $events->next();
    }

    Http::assertSentCount(1);

    $events->next();

    Http::assertSentCount(2);
});

it('refuses a handler that still overrides how tools run, before sending a request', function (Closure $generate, string $method): void {
    Http::fake()->preventStrayRequests();

    expect($generate)->toThrow(PrismException::class, "defines {$method}(), but GenerationLoop runs the tools");

    Http::assertNothingSent();
})->with([
    'text' => [
        fn (): Response => (new class(Http::baseUrl('https://example.test')) extends OpenAIText
        {
            protected function callTools(array $tools, array $toolCalls): array
            {
                return [];
            }
        })->handle(loopRequest(2)),
        'callTools',
    ],
    'structured' => [
        fn (): \Prism\Prism\Structured\Response => (new class(Http::baseUrl('https://example.test')) extends MistralStructured
        {
            protected function callTools(array $tools, array $toolCalls): array
            {
                return [];
            }
        })->handle(
            Prism::structured()
                ->using(Provider::Mistral, 'model')
                ->withSchema(new ObjectSchema('answer', 'The answer', []))
                ->withPrompt('What is the weather?')
                ->toRequest()
        ),
        'callTools',
    ],
    'stream' => [
        fn (): array => iterator_to_array((new class(Http::baseUrl('https://example.test')) extends OpenAIStream
        {
            protected function callToolsAndYieldEvents(array $tools, array $toolCalls, string $messageId, array &$toolResults): Generator
            {
                yield from [];
            }
        })->handle(loopRequest(2))),
        'callToolsAndYieldEvents',
    ],
]);
