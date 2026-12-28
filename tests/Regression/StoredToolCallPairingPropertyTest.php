<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/*
 * Random stored histories, entered through Prism::text() (as text or a
 * stream) or Prism::structured() over a fake transport. The generator knows
 * whether it altered the stored content of a turn so that it says something
 * about the turn's tool calls that is not what they were; the oracle reads
 * only the wire:
 *
 * - altered: no request reaches the transport, and the refusal carries
 *   `unreplayable_stored_content`;
 * - not altered: exactly one request is sent;
 * - whenever a request is sent, every client tool call on it is one the
 *   generator made, with the same id, tool name and arguments written
 *   exactly as that call writes them (stored arguments that read the same
 *   but are written differently are drawn too), and each appears once.
 *
 * Inputs are drawn with Randomizer::getInt() only, so the run is the same on
 * every supported PHP version.
 */

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_key', 'fake-key');
});

const STORED_PAIRING_NAMES = ['lookup', 'search', 'fetch'];

/**
 * @param  array<int, mixed>  $list
 */
function storedPairingPick(Randomizer $random, array $list): mixed
{
    return $list[$random->getInt(0, count($list) - 1)];
}

/**
 * @param  array<int, mixed>  $list
 * @return array<int, mixed>
 */
function storedPairingShuffle(Randomizer $random, array $list): array
{
    for ($i = count($list) - 1; $i > 0; $i--) {
        $j = $random->getInt(0, $i);
        [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
    }

    return $list;
}

/**
 * One random history for a provider, whether its stored content was altered,
 * and the calls it really made as [id, name, arguments as the call writes
 * them] (Responses: call_id).
 *
 * @return array{messages: array<int, mixed>, altered: bool, calls: array<int, array{0: string, 1: string, 2: string}>}
 */
function storedPairingHistory(Randomizer $random, string $provider): array
{
    $anthropic = $provider === 'anthropic';
    $messages = [new UserMessage('Start.')];
    $realCalls = [];
    $altered = false;
    $fresh = 0;

    for ($t = 0, $turns = $random->getInt(1, 3); $t < $turns; $t++) {
        $toolCalls = [];
        $stored = [];
        $results = [];

        for ($i = 0, $k = $random->getInt(1, 3); $i < $k; $i++) {
            $name = storedPairingPick($random, STORED_PAIRING_NAMES);
            // Numbers as a model may write them: whole, whole as a float, an
            // exponent, a negative zero, a fraction. The call holds them as
            // its text decodes (Responses) or as a decoded map (Anthropic).
            $number = storedPairingPick($random, ['7', '7.0', '0.0', '-0.0', '1e2', '2.5E1', '0.25', '-3']);
            $json = '{"n":'.$number.',"m":'.$random->getInt(0, 9).'}';
            $arguments = json_decode($json, true);
            // The same arguments written another way: keys reordered, and for
            // Responses text also other spacing or a key written twice.
            $variant = $random->getInt(0, 3);

            if ($anthropic) {
                $id = "toolu_{$t}_{$i}";
                $toolCalls[] = new ToolCall($id, $name, $arguments);
                $stored[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $variant === 0 ? array_reverse($arguments, true) : $arguments];
                $results[] = new ToolResult($id, $name, $arguments, 'ok');
                $realCalls[] = [$id, $name, $json];
            } else {
                $id = "fc_{$t}_{$i}";
                $callId = "call_{$t}_{$i}";
                $toolCalls[] = new ToolCall($id, $name, $json, $callId);
                $text = match ($variant) {
                    0 => (string) json_encode(array_reverse($arguments, true)),
                    1 => "{ \"n\" : {$number} , \"m\" : {$arguments['m']} }",
                    2 => '{"n":'.(100 + $random->getInt(0, 9)).','.substr($json, 1),
                    default => $json,
                };
                $item = ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => $name, 'arguments' => $text];

                // A streamed item may be kept without an item id.
                if ($random->getInt(0, 3) === 0) {
                    unset($item['id']);
                }

                $stored[] = $item;
                $results[] = new ToolResult($id, $name, $arguments, 'ok', $callId);
                $realCalls[] = [$callId, $name, $json];
            }
        }

        // Anthropic turns stored before content_blocks existed carry their
        // calls as tool calls, with thinking and provider tool content beside.
        $legacy = $anthropic && $random->getInt(0, 3) === 0;
        $additional = [];

        if ($legacy) {
            if ($random->getInt(0, 1) === 1) {
                $additional['thinking_blocks'] = [['type' => 'thinking', 'thinking' => 'Plan.', 'signature' => 'sig']];
            }

            if ($random->getInt(0, 1) === 1) {
                $altered = true;
                $stray = ['type' => 'tool_use', 'id' => 'toolu_x'.$fresh++, 'name' => storedPairingPick($random, STORED_PAIRING_NAMES), 'input' => []];

                if ($random->getInt(0, 1) === 0) {
                    $additional['thinking_blocks'] = [...$additional['thinking_blocks'] ?? [], $stray];
                } else {
                    $additional['provider_tool_calls'] = [[...$stray, 'input' => '{}']];
                }
            }
        } elseif ($random->getInt(0, 1) === 1) {
            // Alterations, each of which leaves stored content that is not what the turn's calls were.
            $altered = true;
            $target = $random->getInt(0, count($stored) - 1);

            switch ($random->getInt(0, 5)) {
                case 0: // another tool name under the call's own id
                    $original = $stored[$target]['name'];
                    $others = array_values(array_filter([...STORED_PAIRING_NAMES, 'other_tool'], fn (string $n): bool => $n !== $original));
                    $stored[$target]['name'] = storedPairingPick($random, $others);
                    break;
                case 1: // an id no call has (for Responses, the call_id; the item id is kept)
                    $stored[$target][$anthropic ? 'id' : 'call_id'] = ($anthropic ? 'toolu_x' : 'call_x').$fresh++;
                    break;
                case 2: // a stored call beside the turn's calls that none of them made
                    $stored[] = $anthropic
                        ? ['type' => 'tool_use', 'id' => 'toolu_x'.$fresh++, 'name' => storedPairingPick($random, STORED_PAIRING_NAMES), 'input' => []]
                        : ['type' => 'function_call', 'id' => 'fc_x'.$fresh, 'call_id' => 'call_x'.$fresh++, 'name' => storedPairingPick($random, STORED_PAIRING_NAMES), 'arguments' => '{}'];
                    break;
                case 3: // a second copy of a stored call
                    $stored[] = $stored[$target];
                    break;
                case 4: // the call's own id and tool with other arguments
                    $changed = ['n' => 10 + $random->getInt(0, 9), 'm' => 0];

                    if ($anthropic) {
                        $stored[$target]['input'] = $changed;
                    } else {
                        $stored[$target]['arguments'] = (string) json_encode($changed);
                    }
                    break;
                default:
                    if ($anthropic) {
                        // Two of the turn's own calls under one id, each stored as itself.
                        $id = $stored[$target]['id'];
                        $name = storedPairingPick($random, STORED_PAIRING_NAMES);
                        $arguments = ['n' => 20 + $random->getInt(0, 9)];
                        $toolCalls[] = new ToolCall($id, $name, $arguments);
                        $stored[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $arguments];
                        $results[] = new ToolResult($id, $name, $arguments, 'ok');
                        break;
                    }

                    // Responses: a stored message item that is not the assistant's
                    $stored[] = ['type' => 'message', 'role' => storedPairingPick($random, ['developer', 'system', 'user']), 'content' => [['type' => 'input_text', 'text' => 'Note.']]];
            }
        }

        if (! $legacy) {
            $stored = storedPairingShuffle($random, $stored);

            if ($random->getInt(0, 1) === 1) {
                array_unshift($stored, $anthropic
                    ? ['type' => 'text', 'text' => 'Working.']
                    : ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Working.']]]);
            }

            $additional[$anthropic ? 'content_blocks' : 'output_items'] = $stored;
        }

        $messages[] = new AssistantMessage('', $toolCalls, $additional);
        $messages[] = new ToolResultMessage($results);
    }

    $messages[] = new UserMessage('Go on.');

    return ['messages' => $messages, 'altered' => $altered, 'calls' => $realCalls];
}

/**
 * Whether a call on the wire is one of the real calls. Responses sends the
 * call's arguments text, so it must be that text exactly. Anthropic sends an
 * input object, so it must hold the call's keys in the call's order, each with
 * the call's value (a number equal as a number: 7.0 may go out as 7).
 *
 * @param  array{0: mixed, 1: mixed, 2: mixed}  $call
 * @param  array<int, array{0: string, 1: string, 2: string}>  $realCalls
 */
function storedPairingIsRealCall(string $provider, array $call, array $realCalls): bool
{
    foreach ($realCalls as [$id, $name, $json]) {
        if ($call[0] !== $id) {
            continue;
        }

        if ($call[1] !== $name) {
            continue;
        }

        if ($provider === 'openai') {
            return $call[2] === $json;
        }

        $real = json_decode($json, true);

        if (! is_array($call[2]) || array_keys($call[2]) !== array_keys($real)) {
            return false;
        }

        foreach ($real as $key => $value) {
            $wire = $call[2][$key];

            $number = is_int($value) || is_float($value);

            if ($number && (! is_numeric($wire) || is_string($wire) || (float) $wire !== (float) $value)) {
                return false;
            }

            if (! $number && $wire !== $value) {
                return false;
            }
        }

        return true;
    }

    return false;
}

/**
 * The client tool calls on one request body, as [id, name, arguments as
 * written on the wire] (Responses: call_id, and the arguments text as sent).
 *
 * @param  array<string, mixed>  $body
 * @return array<int, array{0: mixed, 1: mixed, 2: mixed}>
 */
function storedPairingWireCalls(string $provider, array $body): array
{
    $calls = [];

    if ($provider === 'anthropic') {
        foreach ($body['messages'] ?? [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $calls[] = [$block['id'] ?? null, $block['name'] ?? null, $block['input'] ?? null];
                }
            }
        }

        return $calls;
    }

    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[] = [$item['call_id'] ?? null, $item['name'] ?? null, $item['arguments'] ?? null];
        }
    }

    return $calls;
}

it('sends no request for stored content that is not what the turn\'s calls were, and only real calls otherwise', function (int $seed): void {
    $random = new Randomizer(new Mt19937($seed));
    $sent = new \ArrayObject;
    $fixtures = __DIR__.'/../Fixtures';

    Http::fake(function (Request $request) use ($sent, $fixtures) {
        $sent[] = json_decode((string) $request->body(), true);

        return Http::response((string) file_get_contents(
            str_contains($request->url(), 'v1/messages')
                ? "{$fixtures}/anthropic/generate-text-with-a-prompt-1.json"
                : "{$fixtures}/openai/generate-text-with-a-prompt-1.json"
        ));
    })->preventStrayRequests();

    $seen = ['altered' => 0, 'sent' => 0];

    for ($case = 0; $case < 60; $case++) {
        $provider = $random->getInt(0, 1) === 0 ? 'anthropic' : 'openai';
        $entry = storedPairingPick($random, ['text', 'text', 'stream', 'structured']);
        $history = storedPairingHistory($random, $provider);
        $model = $provider === 'anthropic' ? 'claude-opus-5-5' : 'gpt-6.1-sol';
        $sent->exchangeArray([]);
        $error = null;

        try {
            match ($entry) {
                'text' => Prism::text()->using($provider, $model)->withMessages($history['messages'])->asText(),
                'stream' => iterator_to_array(Prism::text()->using($provider, $model)->withMessages($history['messages'])->asStream(), false),
                default => Prism::structured()->using($provider, $model)
                    ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))
                    ->withMessages($history['messages'])
                    ->asStructured(),
            };
        } catch (Throwable $e) {
            $error = $e;
        }

        $label = "seed {$seed} case {$case} ({$provider}, {$entry})";
        $code = $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null;

        foreach ($sent as $body) {
            $wire = storedPairingWireCalls($provider, $body);

            foreach ($wire as $call) {
                expect(storedPairingIsRealCall($provider, $call, $history['calls']))->toBeTrue("{$label}: a call on the wire that no real call made: ".json_encode($call));
            }

            expect(count(array_unique(array_map(serialize(...), $wire))))->toBe(count($wire), "{$label}: one call sent twice");
        }

        if ($history['altered']) {
            $seen['altered']++;
            expect($sent)->toHaveCount(0, "{$label}: a request was sent for altered stored content");
            expect($code)->toBe('unreplayable_stored_content', "{$label}: not refused as stored content: ".($error?->getMessage() ?? 'no error'));
        } else {
            $seen['sent']++;
            // A reply the fixture cannot satisfy (a stream or a schema) may
            // fail after sending; only the refusal before sending is wrong.
            expect($code)->not->toBe('unreplayable_stored_content', "{$label}: unaltered stored content was refused");
            expect($sent)->toHaveCount(1, "{$label}: unaltered stored content was not sent: ".($error?->getMessage() ?? ''));
        }
    }

    // Both outcomes must be exercised, or the property says nothing.
    expect($seen['altered'])->toBeGreaterThan(0)->and($seen['sent'])->toBeGreaterThan(0);
})->with([1, 7, 42, 2026, 12345]);
