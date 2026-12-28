<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\FixtureResponse;

// xAI numbers the tool calls of a response from "0", so a later step's call
// can arrive under an id an earlier step's call holds. On xAI alone such a
// call, or one repeating an id of its own response, is given an id of its own
// when it arrives ("call_" and 32 lower-case hex digits, distinct from every
// id of the response and the history), runs, and is answered under it. A
// stored xAI conversation whose steps each hold "0" is sent as it is: a result
// answers a call of its own step. Within one step an id still names one call.
// Every check reads what ran and what was sent.

/** @return array{0: list<string>, 1: list<array{0: string, 1: string}>} the call ids, and each result's id and content, in the order sent */
function xaiIdsOnWire(mixed $node): array
{
    $calls = [];
    $answers = [];

    foreach (is_array($node) ? ($node['messages'] ?? []) : [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[] = (string) ($call['id'] ?? '');
        }
        if (($message['role'] ?? null) === 'tool') {
            $answers[] = [(string) ($message['tool_call_id'] ?? ''), (string) ($message['content'] ?? '')];
        }
    }

    return [$calls, $answers];
}

function xaiTools(array &$ran): array
{
    return [
        Tool::as('get_weather')->for('weather')->withStringParameter('city', 'city')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "get_weather:{$city}";

                return 'cold';
            }),
        Tool::as('search_games')->for('games')->withStringParameter('city', 'city')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "search_games:{$city}";

                return '3pm';
            }),
    ];
}

/** @param list<list<array{0: string, 1: string}>> $steps each step's calls, id and tool name */
function xaiStream(array $steps): array
{
    $bodies = [];

    foreach ($steps as $calls) {
        $wire = array_map(fn (array $c, int $i): array => ['index' => $i, 'id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[1], 'arguments' => '{"city":"Detroit"}']], $calls, array_keys($calls));
        $bodies[] = 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => $wire], 'finish_reason' => null]]])."\n\n"
            .'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]])."\n\ndata: [DONE]\n\n";
    }

    $bodies[] = 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => null]]])."\n\n"
        .'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n";

    return $bodies;
}

beforeEach(function (): void {
    config()->set('prism.providers.xai.api_key', 'k');
});

it('runs a later step whose xAI call arrives under the id an earlier step holds, under an id of its own', function (): void {
    FixtureResponse::fakeResponseSequence('chat/completions', 'xai/generate-text-with-multiple-tools');
    $ran = [];

    $response = Prism::text()->using('xai', 'grok-beta')->withTools(xaiTools($ran))->withMaxSteps(4)->withPrompt('go')->asText();

    [$calls, $answers] = xaiIdsOnWire(json_decode((string) Http::recorded()[2][0]->body(), true));

    expect($ran)->toBe(['search_games:Detroit', 'get_weather:Detroit'])
        ->and(Http::recorded())->toHaveCount(3)
        ->and($calls)->toHaveCount(2)
        ->and($calls[0])->toBe('0')
        ->and($calls[1])->toMatch('/\Acall_[0-9a-f]{32}\z/')
        ->and($answers)->toBe([['0', '3pm'], [$calls[1], 'cold']])
        ->and($response->steps[1]->toolCalls[0]->id)->toBe($calls[1]);
});

it('runs a streamed later step whose xAI call reuses an earlier id, and two calls of one response sharing one, each under an id of its own', function (array $steps, array $expected): void {
    $type = ['Content-Type' => 'text/event-stream'];
    $sequence = Http::sequence();
    foreach (xaiStream($steps) as $body) {
        $sequence->push($body, 200, $type);
    }
    Http::fake(['*' => $sequence])->preventStrayRequests();
    $ran = [];

    iterator_count(Prism::text()->using('xai', 'm')->withTools(xaiTools($ran))->withMaxSteps(4)->withPrompt('go')->asStream());

    [$calls, $answers] = xaiIdsOnWire(json_decode((string) Http::recorded()->last()[0]->body(), true));

    expect($ran)->toBe($expected)
        ->and(Http::recorded())->toHaveCount(count($steps) + 1)
        ->and($calls[0])->toBe('0')
        ->and(array_slice($calls, 1))->each->toMatch('/\Acall_[0-9a-f]{32}\z/')
        ->and(array_unique($calls))->toHaveCount(count($calls))
        ->and(array_column($answers, 0))->toBe($calls);
})->with([
    'a later step' => [[[['0', 'search_games']], [['0', 'get_weather']]], ['search_games:Detroit', 'get_weather:Detroit']],
    'one response' => [[[['0', 'search_games'], ['0', 'get_weather']]], ['search_games:Detroit', 'get_weather:Detroit']],
]);

it('sends a stored xAI conversation whose steps each hold the id "0", as it is', function (string $path): void {
    $sent = [];
    Http::fake(function ($request) use (&$sent) {
        $sent[] = json_decode((string) $request->body(), true);

        return Http::response(['error' => ['message' => 'stop']], 400);
    });

    try {
        $pending = Prism::text()->using('xai', 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('0', 'search_games', ['city' => 'Detroit'])]),
            new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
            new AssistantMessage('', [new ToolCall('0', 'get_weather', ['city' => 'Detroit'])]),
            new ToolResultMessage([new ToolResult('0', 'get_weather', ['city' => 'Detroit'], 'cold')]),
            new UserMessage('again'),
        ]);
        $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable) {
        // The scripted 400 ends the request once it is sent.
    }

    expect($sent)->toHaveCount(1)
        ->and(xaiIdsOnWire($sent[0]))->toBe([['0', '0'], [['0', '3pm'], ['0', 'cold']]]);
})->with(['text', 'stream']);

it('sends a stored xAI step whose two calls share an id as it is stored, when nothing runs', function (string $path): void {
    Http::fake(fn () => Http::response(['error' => ['message' => 'stop']], 400));
    $code = null;

    try {
        $pending = Prism::text()->using('xai', 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('0', 'search_games', ['city' => 'Detroit']), new ToolCall('0', 'get_weather', ['city' => 'Detroit'])]),
            new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
            new UserMessage('again'),
        ]);
        $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    expect(Http::recorded()->count())->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with(['text', 'stream']);

it('sends a stored xAI result that could answer either step\'s "0", when nothing runs', function (string $path, array $after): void {
    Http::fake(fn () => Http::response(['error' => ['message' => 'stop']], 400));
    $code = null;

    try {
        $pending = Prism::text()->using('xai', 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('0', 'search_games', ['city' => 'Detroit'])]),
            ...$after,
            new UserMessage('again'),
        ]);
        $path === 'stream' ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    expect(Http::recorded()->count())->toBe(1)->and($code)->not->toBeIn(['unresolved_tool_result', 'duplicate_tool_call_id']);
})->with(['text', 'stream'])->with([
    'two results after the later step' => [[
        new AssistantMessage('', [new ToolCall('0', 'search_games', ['city' => 'Detroit'])]),
        new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
        new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
    ]],
    'a result again across a reply in text' => [[
        new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
        new AssistantMessage('ok'),
        new ToolResultMessage([new ToolResult('0', 'search_games', ['city' => 'Detroit'], '3pm')]),
    ]],
]);
