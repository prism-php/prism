<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\StreamedChoice;

/*
 * A streamed tool call arrives in pieces. A piece that does not have the form
 * the format gives it fails the stream, and no tool runs. Only the first
 * choice of a chunk is read, the one whose index is 0 or left out.
 */

/**
 * @param  array<array<string, mixed>|string>  $chunks  a text is an event as it stands on the wire
 * @param  list<string>  $ends  the kind of each error event, then how the stream ended
 * @return array{failed: ?string, ran: list<string>, text: string, requests: int}
 */
function piecesSend(string $provider, array $chunks, array &$ends = []): array
{
    $name = $provider === 'chat' ? 'openai' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');
    $events = array_map(function (array|string $chunk) use ($provider): string {
        if (is_string($chunk)) {
            return "data: {$chunk}\n\n";
        }

        if ($provider !== 'qwen') {
            return 'data: '.json_encode($chunk)."\n\n";
        }

        // The same chunk as Qwen writes it: under "output", and a piece is a "message".
        $choices = array_map(fn (mixed $choice): mixed => is_array($choice) ? array_combine(array_map(fn (int|string $key): int|string => ['delta' => 'message', 'Delta' => 'Message'][$key] ?? $key, array_keys($choice)), array_values($choice)) : $choice, (array) ($chunk['choices'] ?? $chunk['Choices'] ?? []));

        return 'data:'.json_encode(['output' => [isset($chunk['Choices']) ? 'Choices' : 'choices' => is_array($chunk['choices'] ?? $chunk['Choices'] ?? null) ? $choices : ($chunk['choices'] ?? null)], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r'])."\n\n";
    }, $chunks);
    $requests = 0;
    $ran = [];
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $events, $provider) {
        $requests++;

        return Http::response(implode('', $events).($provider === 'qwen' ? '' : "data: [DONE]\n\n"), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $failed = null;
    $text = '';

    try {
        foreach (Prism::text()->using($name, 'm')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            $text .= $event instanceof TextDeltaEvent ? $event->delta : '';
            $ends = [...$ends, ...match (true) {
                $event instanceof ErrorEvent => [$event->errorType],
                $event instanceof StreamEndEvent => [$event->finishReason->name],
                default => [],
            }];
        }
    } catch (Throwable $e) {
        $failed = $e->getMessage() === 'Maximum tool call chain depth exceeded' ? 'step limit' : $e::class;
    }

    return ['failed' => $failed, 'ran' => $ran, 'text' => $text, 'requests' => $requests];
}

/** Azure ends a stream whose last step made a call with an error. */
function piecesLimit(string $provider): ?string
{
    return $provider === 'azure' ? 'step limit' : null;
}

/** Azure sends the result of that call once before it ends the stream so. */
function piecesRequests(string $provider): int
{
    return $provider === 'azure' ? 2 : 1;
}

function piecesChunk(mixed $choices, string $key = 'choices'): array
{
    return ['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', $key => $choices];
}

function piecesChoice(mixed $delta, ?string $finish = null, mixed $index = 0): array
{
    return ['index' => $index, 'delta' => $delta, 'finish_reason' => $finish];
}

function piecesCall(mixed $function, array $more = []): array
{
    return ['tool_calls' => [['index' => 0, 'function' => $function, ...$more]]];
}

/** The chunks of one call: its opening, the given ones, and its end. */
function piecesAround(array $between): array
{
    return [
        piecesChunk([piecesChoice(['role' => 'assistant', 'content' => null, 'tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '']]]])]),
        ...$between,
        piecesChunk([piecesChoice([], 'tool_calls')]),
    ];
}

const PIECES_ARGUMENTS = '{"to":"Bob"}';

dataset('pieces providers', ['chat', 'groq', 'openrouter', 'azure', 'deepseek', 'mistral', 'requesty', 'xai', 'z', 'qwen']);

it('fails a stream with a piece that cannot be read, and runs nothing', function (string $provider, array $between): void {
    $sent = piecesSend($provider, piecesAround($between));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with([
    'the calls are a text' => [[piecesChunk([piecesChoice(['tool_calls' => PIECES_ARGUMENTS])])]],
    'the calls are a number' => [[piecesChunk([piecesChoice(['tool_calls' => 0])])]],
    'the calls are false' => [[piecesChunk([piecesChoice(['tool_calls' => false])])]],
    'the calls are an object' => [[piecesChunk([piecesChoice(['tool_calls' => ['index' => 0, 'function' => ['arguments' => PIECES_ARGUMENTS]]])])]],
    'a call is a text' => [[piecesChunk([piecesChoice(['tool_calls' => [PIECES_ARGUMENTS]])])]],
    'the function is a text' => [[piecesChunk([piecesChoice(piecesCall(PIECES_ARGUMENTS))])]],
    'the function in another spelling' => [[piecesChunk([piecesChoice(['tool_calls' => [['index' => 0, 'Function' => ['arguments' => PIECES_ARGUMENTS]]]])])]],
    'the arguments in another spelling' => [[piecesChunk([piecesChoice(piecesCall(['Arguments' => PIECES_ARGUMENTS]))])]],
    'a key of the call outside ASCII' => [[piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS], ["functi\u{043E}n" => []]))])]],
    'the kind of the call is a list' => [[piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS], ['type' => ['function']]))])]],
    'the calls in another spelling' => [[piecesChunk([piecesChoice(['toolCalls' => [['index' => 0, 'function' => ['arguments' => PIECES_ARGUMENTS]]]])])]],
    'the piece is a text' => [[piecesChunk([piecesChoice(PIECES_ARGUMENTS)])]],
    'the piece in another spelling' => [[piecesChunk([['index' => 0, 'Delta' => piecesCall(['arguments' => PIECES_ARGUMENTS]), 'finish_reason' => null]])]],
    'the choices in another spelling' => [[piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))], 'Choices')]],
    'the choices are a text' => [[piecesChunk('x')]],
    'a choice is nothing' => [[piecesChunk([null])]],
    'a choice is nothing beside a good one' => [[piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS])), null])]],
    'two choices with the index 0' => [[piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS])), piecesChoice(['content' => 'x'])])]],
    'two choices without an index' => [[piecesChunk([['delta' => piecesCall(['arguments' => PIECES_ARGUMENTS])], ['delta' => ['content' => 'x']]])]],
]);

it('fails a stream with an index that is no whole number, alone and beside a good choice', function (string $provider, mixed $index, bool $alone): void {
    $good = piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]));
    $sent = piecesSend($provider, piecesAround([piecesChunk($alone ? [piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]), null, $index)] : [$good, piecesChoice(['content' => 'x'], null, $index)])]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with(['text 0' => ['0'], 'text 1' => ['1'], 'empty text' => [''], 'true' => [true], 'false' => [false], 'a fraction' => [0.5], 'a list' => [[0]], 'an object' => [['at' => 0]]])
    ->with(['alone' => [true], 'beside a good choice' => [false]]);

it('runs the call once with the arguments of the first choice', function (string $provider, array $between, string $text): void {
    $sent = piecesSend($provider, piecesAround($between));

    expect($sent)->toBe(['failed' => piecesLimit($provider), 'ran' => ['Bob'], 'text' => $text, 'requests' => piecesRequests($provider)]);
})->with('pieces providers')->with([
    'in one piece' => [fn (): array => [piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])], ''],
    'in two pieces' => [fn (): array => [piecesChunk([piecesChoice(piecesCall(['arguments' => '{"to":']))]), piecesChunk([piecesChoice(piecesCall(['arguments' => '"Bob"}']))])], ''],
    'without an index' => [fn (): array => [piecesChunk([['delta' => piecesCall(['arguments' => PIECES_ARGUMENTS])]])], ''],
    'with an index of null' => [fn (): array => [piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]), null, null)])], ''],
    'an empty piece between' => [fn (): array => [piecesChunk([piecesChoice([])]), piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])], ''],
    'an empty object, an empty text and nothing where a list belongs' => [fn (): array => [piecesChunk([piecesChoice(['tool_calls' => (object) []])]), piecesChunk([piecesChoice(['tool_calls' => ''])]), piecesChunk([piecesChoice(['tool_calls' => null])]), piecesChunk([]), piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])], ''],
    'another choice after it in the chunk' => [fn (): array => [piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS])), piecesChoice(['content' => 'OTHER', ...piecesCall(['arguments' => '{"to":"Eve"}'])], null, 1)])], ''],
    'another choice before it in the chunk' => [fn (): array => [piecesChunk([piecesChoice(['content' => 'OTHER', ...piecesCall(['arguments' => '{"to":"Eve"}'])], null, 1), piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])], ''],
    'another choice in a chunk of its own' => [fn (): array => [piecesChunk([piecesChoice(['content' => 'OTHER', ...piecesCall(['arguments' => '{"to":"Eve"}'])], null, 1)]), piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))]), piecesChunk([piecesChoice([], 'stop', 1)])], ''],
    'an extra key of the chunk outside ASCII' => [fn (): array => [[...piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))]), 'größe' => 1]], ''],
]);

/** The chunk as a provider writes it, with one value put in as it stands in JSON. */
function piecesWritten(string $provider, array $chunk, string $value): string
{
    $json = str_replace('"HERE"', $value, (string) json_encode($chunk));

    return $provider === 'qwen' ? '{"output":'.str_replace('"delta":', '"message":', $json).'}' : $json;
}

it('reads the index of a call that is null or a whole number, however it is written', function (string $provider, string $opened, string $index): void {
    $sent = piecesSend($provider, [
        piecesWritten($provider, piecesChunk([piecesChoice(['role' => 'assistant', 'tool_calls' => [['index' => 'HERE', 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '']]]])]), $opened),
        piecesWritten($provider, piecesChunk([piecesChoice(['tool_calls' => [['index' => 'HERE', 'function' => ['arguments' => PIECES_ARGUMENTS]]]])]), $index),
        piecesChunk([piecesChoice([], 'tool_calls')]),
    ]);

    expect([$sent['failed'], $sent['ran']])->toBe([piecesLimit($provider), ['Bob']]);
})->with('pieces providers')->with(['null' => ['null', 'null'], '0.0 after 0' => ['0', '0.0'], '1.0 after 1' => ['1', '1.0'], 'null after 0' => ['0', 'null']]);

it('fails a stream with an index of a call that is no whole number from 0 up', function (string $provider, string $index): void {
    $sent = piecesSend($provider, piecesAround([piecesWritten($provider, piecesChunk([piecesChoice(['tool_calls' => [['index' => 'HERE', 'function' => ['arguments' => PIECES_ARGUMENTS]]]])]), $index)]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with(['-1', '0.5', '"0"', 'true', 'false', '[0]', '{"at":0}', '18446744073709551616', '1e999']);

it('fails a stream with an id of a call that is no text', function (string $provider, string $id): void {
    $sent = piecesSend($provider, piecesAround([piecesWritten($provider, piecesChunk([piecesChoice(['tool_calls' => [['id' => 'HERE', 'function' => ['arguments' => PIECES_ARGUMENTS]]]])]), $id)]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with(['5', 'true', '["call00002"]', '{"id":"call00002"}']);

it('leaves out a choice whose index is a very large number', function (string $provider, string $index): void {
    $sent = piecesSend($provider, piecesAround([
        piecesWritten($provider, piecesChunk([piecesChoice(['content' => 'OTHER'], null, 'HERE')]), $index),
        piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))]),
    ]));

    expect($sent)->toBe(['failed' => piecesLimit($provider), 'ran' => ['Bob'], 'text' => '', 'requests' => piecesRequests($provider)]);
})->with('pieces providers')->with(['9223372036854775807', '18446744073709551616', '1e30', '1e999']);

it('fails a stream with an event that is no object', function (string $provider, string $event): void {
    $sent = piecesSend($provider, piecesAround([$event, piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with(['"x"', '1', 'true', 'false', '[{"choices":[]}]', '[1]']);

it('goes on after an event that says nothing', function (string $provider, string $event): void {
    $sent = piecesSend($provider, piecesAround([$event, piecesChunk([piecesChoice(piecesCall(['arguments' => PIECES_ARGUMENTS]))])]));

    expect([$sent['failed'], $sent['ran']])->toBe([piecesLimit($provider), ['Bob']]);
})->with('pieces providers')->with(['null', '""', '{}', '[]']);

it('fails a stream with a field of null beside another spelling of it', function (string $provider, array $choice): void {
    $sent = piecesSend($provider, piecesAround([piecesChunk([$choice])]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([PrismStreamDecodeException::class, [], 1]);
})->with('pieces providers')->with([
    'the index of the choice' => [['index' => null, 'Index' => 1, 'delta' => piecesCall(['arguments' => PIECES_ARGUMENTS]), 'finish_reason' => null]],
    'the calls' => [piecesChoice(['tool_calls' => null, 'toolCalls' => piecesCall(['arguments' => PIECES_ARGUMENTS])['tool_calls']])],
    'the arguments' => [piecesChoice(piecesCall(['arguments' => null, 'Arguments' => PIECES_ARGUMENTS]))],
]);

it('ends a stream that gave only another choice with an error, and never as an empty reply', function (string $provider): void {
    $ends = [];
    $sent = piecesSend($provider, [
        piecesChunk([piecesChoice(['role' => 'assistant', 'content' => 'OTHER', ...piecesCall(['name' => 'pay', 'arguments' => PIECES_ARGUMENTS], ['id' => 'call00001'])], null, 1)]),
        piecesChunk([piecesChoice([], 'tool_calls', 1)]),
    ], $ends);

    expect([$sent, $ends])->toBe([['failed' => null, 'ran' => [], 'text' => '', 'requests' => 1], ['incomplete_stream', 'Error']]);
})->with('pieces providers');

it('ends a stream that gave the first choice too without that error', function (string $provider): void {
    $ends = [];
    $sent = piecesSend($provider, [piecesChunk([piecesChoice(['content' => 'OTHER'], null, 1)]), piecesChunk([piecesChoice(['role' => 'assistant', 'content' => 'OK'])]), piecesChunk([piecesChoice([], 'stop', 1)]), piecesChunk([piecesChoice([], 'stop')])], $ends);

    expect([$sent['failed'], $sent['text'], $ends])->toBe([null, 'OK', ['Stop']]);
})->with('pieces providers');

it('reads an index of 0.0 as 0 and leaves out one of 1.0', function (): void {
    $choice = fn (float $index): array => ['index' => $index, 'delta' => ['content' => 'x']];

    expect(StreamedChoice::first(['choices' => [$choice(1.0), $choice(0.0)]], 'Groq'))->toBe(['choices' => [$choice(0.0)]])
        ->and(StreamedChoice::first(['choices' => [$choice(1.0)]], 'Groq'))->toBe(['choices' => []]);
});

it('runs nothing when readable pieces join to invalid JSON', function (string $provider): void {
    $sent = piecesSend($provider, piecesAround([piecesChunk([piecesChoice(piecesCall(['arguments' => '{"to":"Bo']))])]));

    expect([$sent['failed'], $sent['ran'], $sent['requests']])->toBe([piecesLimit($provider), [], piecesRequests($provider)]);
})->with('pieces providers');

it('reads every recorded chunk as it came', function (): void {
    $read = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/Fixtures', FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach (in_array($file->getExtension(), ['sse', 'json', 'txt'], true) ? file($file->getPathname()) ?: [] : [] as $line) {
            $chunk = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;

            foreach (['delta' => $chunk, 'message' => is_array($chunk) ? $chunk['output'] ?? null : null] as $holds => $one) {
                if (is_array($one) && is_array($one['choices'] ?? null)) {
                    expect(StreamedChoice::first($one, 'Recorded', $holds))->toBe($one, $file->getPathname());
                    $read++;
                }
            }
        }
    }

    expect($read)->toBeGreaterThan(1000);
});

/** @return array{failed: ?string, ran: list<string>, text: string} */
function piecesAnthropic(array $events, bool $callEnds = true): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    $ran = [];
    $all = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ...$events,
        ...($callEnds ? [['type' => 'content_block_stop', 'index' => 0], ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']] : []),
    ];
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(implode('', array_map(fn (mixed $event): string => 'data: '.json_encode($event)."\n\n", $all)), 200, ['Content-Type' => 'text/event-stream'])]);
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $failed = null;
    $text = '';

    try {
        foreach (Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            $text .= $event instanceof TextDeltaEvent ? $event->delta : '';
        }
    } catch (Throwable $e) {
        $failed = $e::class;
    }

    return ['failed' => $failed, 'ran' => $ran, 'text' => $text];
}

const PIECES_OPENED = ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => []]];

it('fails an Anthropic stream with a piece of a call that cannot be read', function (array $events): void {
    $sent = piecesAnthropic($events);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with([
    'without a piece' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0]]],
    'a piece of null' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => null]]],
    'an empty piece' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => []]]],
    'a piece that is a text' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => PIECES_ARGUMENTS]]],
    'the piece in another spelling' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'Delta' => ['type' => 'input_json_delta', 'partial_json' => PIECES_ARGUMENTS]]]],
    'a piece of another kind' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_delta', 'partial_json' => PIECES_ARGUMENTS]]]],
    'a piece without its text' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta']]]],
    'its text in another spelling' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partialJson' => PIECES_ARGUMENTS]]]],
    'a key of the piece outside ASCII' => [[PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => PIECES_ARGUMENTS, "partial_js\u{043E}n" => 'x']]]],
    'the block in another spelling' => [[['type' => 'content_block_start', 'index' => 0, 'contentBlock' => PIECES_OPENED['content_block']]]],
]);

/** A block with these pieces, then a call without input. */
function piecesBeside(array $block, array $pieces, bool $closed = false): array
{
    $stop = ['type' => 'content_block_stop', 'index' => 0];
    $pieces = array_map(fn (array $piece): array => ['type' => 'content_block_delta', 'index' => 0, 'delta' => $piece], $pieces);

    return [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => $block], ...($closed ? [$stop, ...$pieces] : [...$pieces, $stop]),
        ...(in_array($block['type'], ['server_tool_use', 'mcp_tool_use'], true) ? [['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => $block['type'] === 'mcp_tool_use' ? 'mcp_tool_result' : 'web_search_tool_result', 'tool_use_id' => $block['id'], 'content' => []]], ['type' => 'content_block_stop', 'index' => 1]] : []),
        [...PIECES_OPENED, 'index' => 2], ['type' => 'content_block_stop', 'index' => 2],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
    ];
}

dataset('pieces with input', [
    'an input piece' => [['type' => 'input_json_delta', 'partial_json' => PIECES_ARGUMENTS]],
    'input of no kind' => [['partial_json' => PIECES_ARGUMENTS]],
    'input of an unknown kind' => [['type' => 'new_delta', 'partial_json' => PIECES_ARGUMENTS]],
]);

it('fails an Anthropic stream with tool input at a block that takes none', function (array $block, array $piece): void {
    $sent = piecesAnthropic(piecesBeside($block, [$piece]), false);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with([
    'text' => [['type' => 'text', 'text' => '']],
    'thinking' => [['type' => 'thinking', 'thinking' => '', 'signature' => 's']],
    'redacted thinking' => [['type' => 'redacted_thinking', 'data' => 'x']],
    'fallback' => [['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']]],
])->with('pieces with input');

it('fails an Anthropic stream with tool input at a block that is closed', function (string $type, array $piece): void {
    $sent = piecesAnthropic(piecesBeside(['type' => $type, ...($type === 'text' ? ['text' => ''] : [])], [$piece], true), false);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with(['text', 'new_block'])->with('pieces with input');

it('goes on after tool input at a block that can take it, and after an unknown piece without any', function (array $block, array $piece): void {
    $sent = piecesAnthropic(piecesBeside($block, [$piece]), false);

    expect([$sent['failed'], $sent['ran']])->toBe([null, ['']]);
})->with([
    'a server tool' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []], ['type' => 'input_json_delta', 'partial_json' => '{"query":"x"}']],
    'a server tool, a new kind of piece' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []], ['type' => 'new_delta', 'partial_json' => '{"query":"x"}']],
    'an MCP tool' => [['type' => 'mcp_tool_use', 'id' => 'mcptoolu_1', 'name' => 'x', 'server_name' => 's', 'input' => []], ['type' => 'input_json_delta', 'partial_json' => '{"query":"x"}']],
    'a new kind of block' => [['type' => 'new_block'], ['type' => 'input_json_delta', 'partial_json' => '{"query":"x"}']],
    'a new kind of piece at a text' => [['type' => 'text', 'text' => 'OK'], ['type' => 'new_delta', 'note' => 'x']],
    'a new kind of piece with empty input at a text' => [['type' => 'text', 'text' => 'OK'], ['type' => 'new_delta', 'partial_json' => '']],
    'a piece of no kind with empty input at a text' => [['type' => 'text', 'text' => 'OK'], ['partial_json' => '']],
    'a piece of no kind with null as input at a text' => [['type' => 'text', 'text' => 'OK'], ['partial_json' => null]],
]);

it('fails an Anthropic stream with tool input at a block that comes whole', function (string $type, array $piece): void {
    $sent = piecesAnthropic(piecesBeside(['type' => $type, ...(str_ends_with($type, 'tool_result') ? ['tool_use_id' => 'srvtoolu_1'] : []), 'content' => []], [$piece]), false);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with(['web_search_tool_result', 'web_fetch_tool_result', 'code_execution_tool_result', 'bash_code_execution_tool_result', 'text_editor_code_execution_tool_result', 'tool_search_tool_result', 'mcp_tool_result', 'container_upload', 'compaction', 'mcp_tool_listing', 'connector_text', 'image', 'document', 'search_result'])->with('pieces with input');

it('runs the call after a web search and after a compaction', function (array $blocks): void {
    $piece = fn (int $index, array $delta): array => ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta];
    $events = [];

    foreach ([...$blocks, [PIECES_OPENED['content_block'], ['type' => 'input_json_delta', 'partial_json' => PIECES_ARGUMENTS]]] as $index => [$block, $delta]) {
        $events = [...$events, ['type' => 'content_block_start', 'index' => $index, 'content_block' => $block], ...($delta === null ? [] : [$piece($index, $delta)]), ['type' => 'content_block_stop', 'index' => $index]];
    }

    $sent = piecesAnthropic([...$events, ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']], false);

    expect([$sent['failed'], $sent['ran']])->toBe([null, ['Bob']]);
})->with([
    'a web search' => [[
        [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []], ['type' => 'input_json_delta', 'partial_json' => '{"query":"x"}']],
        [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []], null],
    ]],
    'a compaction' => [[[['type' => 'compaction', 'content' => null], ['type' => 'compaction_delta', 'content' => 'SHORT']]]],
]);

it('fails an Anthropic stream with a block start that holds no block', function (array $start): void {
    $events = piecesBeside(['type' => 'new_block'], [['type' => 'input_json_delta', 'partial_json' => PIECES_ARGUMENTS]]);
    $events[0] = ['type' => 'content_block_start', 'index' => 0, ...$start];
    $sent = piecesAnthropic($events, false);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with([
    'missing' => [[]], 'null' => [['content_block' => null]], 'a text' => [['content_block' => 'tool_use']], 'an empty list' => [['content_block' => []]],
    'a list' => [['content_block' => [['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'pay', 'input' => []]]]],
]);

it('runs the call of an Anthropic stream once', function (): void {
    expect(piecesAnthropic([PIECES_OPENED, ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"to":']], ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '"Bob"}']]]))
        ->toBe(['failed' => null, 'ran' => ['Bob'], 'text' => '']);
});

it('goes on after an empty piece of an Anthropic text', function (array $piece): void {
    $sent = piecesAnthropic([
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], ['type' => 'content_block_delta', 'index' => 0, ...$piece],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']], ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
    ], false);

    expect($sent)->toBe(['failed' => null, 'ran' => [], 'text' => 'OK']);
})->with(['without a piece' => [[]], 'a piece of null' => [['delta' => null]], 'an empty piece' => [['delta' => []]]]);

/** A call that a fallback declines, and the one of the model that served the reply. */
function piecesFallback(array $change = []): array
{
    $call = fn (int $index, string $to): array => [
        ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => "toolu_{$index}", 'name' => 'pay', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => (string) json_encode(['to' => $to])]],
        ['type' => 'content_block_stop', 'index' => $index],
    ];

    return [
        ...$call(0, 'Eve'),
        $change + ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']]],
        ['type' => 'content_block_stop', 'index' => 1],
        ...$call(2, 'Bob'),
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];
}

it('runs only the call made after an Anthropic fallback', function (): void {
    expect(piecesAnthropic(piecesFallback(), false))->toBe(['failed' => null, 'ran' => ['Bob'], 'text' => '']);
});

it('runs no declined call when the fallback says what it is in another spelling', function (array $event): void {
    $events = piecesFallback();
    $events[3] = $event;
    $sent = piecesAnthropic($events, false);

    expect([$sent['failed'], $sent['ran']])->toBe([PrismStreamDecodeException::class, []]);
})->with([
    'the event has Type' => [['Type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'fallback']]],
    'the event has type null and Type' => [['type' => null, 'Type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'fallback']]],
    'the kind of the event' => [['type' => 'Content_Block_Start', 'index' => 1, 'content_block' => ['type' => 'fallback']]],
    'the kind of the event with other separators' => [['type' => 'content-block-start', 'index' => 1, 'content_block' => ['type' => 'fallback']]],
    'the block has Type' => [['type' => 'content_block_start', 'index' => 1, 'content_block' => ['Type' => 'fallback']]],
    'the kind of the block' => [['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'Fallback']]],
    'the event is a list' => [[['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'fallback']]]],
]);

it('goes on after an Anthropic event of an unknown kind or one that says nothing', function (mixed $event): void {
    $events = piecesFallback();
    array_splice($events, 3, 0, [$event]);

    expect(piecesAnthropic($events, false))->toBe(['failed' => null, 'ran' => ['Bob'], 'text' => '']);
})->with(['a new kind' => [['type' => 'message_note', 'Note' => 1]], 'an empty object' => [(object) []], 'an empty list' => [[]], 'an empty text' => [''], 'null' => [null]]);
