<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolCallEvent;

// OpenAI Chat Completions and Groq: a server can break a streamed call off and
// state it again, or repeat the tool's name in every piece of one call.

/**
 * Streams one call in `$pieces` (the text of its arguments, each with the
 * tool's name), then text.
 *
 * @param  list<string>  $pieces
 * @return array{ran: list<string>, calls: list<object>}
 */
function callStatedAgain(string $provider, array $pieces, bool $withIndex): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
    $piece = fn (string $arguments): array => ['tool_calls' => [[...($withIndex ? ['index' => 0] : []), 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]];
    $call = implode('', array_map(fn (string $arguments): string => $chunk($piece($arguments), null), $pieces)).$chunk([], 'tool_calls')."data: [DONE]\n\n";
    $text = $chunk(['content' => 'done'], null).$chunk([], 'stop')."data: [DONE]\n\n";
    Http::swap(new Factory);
    Http::fake(['*' => Http::sequence([
        Http::response($call, 200, ['Content-Type' => 'text/event-stream']),
        Http::response($text, 200, ['Content-Type' => 'text/event-stream']),
    ])]);
    $ran = [];
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'ok';
    });
    $events = iterator_to_array(Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(2)->withPrompt('go')->asStream(), false);

    return [
        'ran' => $ran,
        'calls' => array_values(array_map(fn (ToolCallEvent $event): object => $event->toolCall, array_filter($events, fn (object $event): bool => $event instanceof ToolCallEvent))),
    ];
}

it('runs no tool with arguments made of two statements of a call', function (string $provider, bool $withIndex, array $pieces): void {
    $turn = callStatedAgain($provider, $pieces, $withIndex);

    expect($turn['calls'])->toHaveCount(1)
        ->and($turn['calls'][0]->hasMalformedArguments())->toBeTrue()
        ->and($turn['ran'])->toBe([]);
})->with(['openai', 'groq'])->with(['with an index' => [true], 'without an index' => [false]])->with([
    'broken off in a value' => [['{"to":"An', '{"to":"Bob"}']],
    'broken off before a value' => [['{"to":', '{"to":"Bob"}']],
    'broken off after a value' => [['{"to":"Ann"', '{"to":"Bob"}']],
]);

it('keeps the arguments of a call whose 2,000 pieces all name the tool', function (string $provider, bool $withIndex): void {
    $to = str_repeat('Ann and ', 249).'Bob';
    $pieces = str_split('{"to":"'.$to.'"}');
    $turn = callStatedAgain($provider, $pieces, $withIndex);

    expect(count($pieces))->toBeGreaterThanOrEqual(2000)
        ->and($turn['ran'])->toBe([$to]);
})->with(['openai', 'groq'])->with(['with an index' => [true], 'without an index' => [false]]);
