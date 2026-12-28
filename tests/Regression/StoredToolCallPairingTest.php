<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/*
 * Stored provider content (Anthropic `content_blocks`, OpenAI Responses
 * `output_items`) is replayed in place of a turn's tool calls. A stored tool
 * call in it must pair with a call of that turn, by id, tool name and
 * arguments, or the request is not sent; a call that pairs is sent with the
 * turn's own arguments. Every test enters through Prism::text() (as text or a
 * stream) or Prism::structured() and reads only what reached the fake
 * transport.
 */

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_key', 'fake-key');
});

/**
 * Fakes both providers and returns the request bodies that reached the transport.
 *
 * @return \ArrayObject<int, array<string, mixed>>
 */
function storedPairingTransport(): \ArrayObject
{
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

    return $sent;
}

/**
 * @param  array<int, mixed>  $messages
 * @return array{0: ?Throwable}
 */
function storedPairingSend(string $provider, array $messages, string $entry = 'text'): array
{
    $model = $provider === 'anthropic' ? 'claude-opus-5-5' : 'gpt-6.1-sol';

    try {
        match ($entry) {
            'text' => Prism::text()->using($provider, $model)->withMessages($messages)->asText(),
            'stream' => iterator_to_array(Prism::text()->using($provider, $model)->withMessages($messages)->asStream(), false),
            'structured' => Prism::structured()->using($provider, $model)
                ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))
                ->withMessages($messages)
                ->asStructured(),
        };
    } catch (Throwable $e) {
        return [$e];
    }

    return [null];
}

function storedPairingCode(?Throwable $e): ?string
{
    return $e instanceof PrismException && method_exists($e, 'code') ? $e->code() : null;
}

/**
 * An Anthropic turn holding one real call, whose stored blocks are given.
 *
 * @param  array<int, array<string, mixed>>  $blocks
 * @return array<int, mixed>
 */
function storedPairingAnthropicHistory(array $blocks): array
{
    return [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], ['content_blocks' => $blocks]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
        new UserMessage('Thanks.'),
    ];
}

/**
 * A Responses turn holding one real call, whose stored items are given.
 *
 * @param  array<int, array<string, mixed>>  $items
 * @return array<int, mixed>
 */
function storedPairingResponsesHistory(array $items): array
{
    return [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('fc_1', 'lookup', '{"q":"a"}', 'call_1')], ['output_items' => $items]),
        new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'found', 'call_1')]),
        new UserMessage('Thanks.'),
    ];
}

describe('Anthropic stored content blocks', function (): void {
    it('sends a stored tool_use that is the turn\'s own call', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'text', 'text' => 'Checking.'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect($sent[0]['messages'][1]['content'][1])->toMatchArray(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup']);
    });

    it('refuses a stored tool_use under the call\'s id that names another tool, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'other_tool', 'input' => ['q' => 'a']],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored tool_use that no call of its turn made, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'other_tool', 'input' => []],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses two stored tool_use blocks that both claim one call, sending nothing', function (): void {
        $sent = storedPairingTransport();
        $block = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']];

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([$block, $block]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored tool_use in a turn that holds no call at all, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => []],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_9', 'other_tool', [], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored tool_use with the call\'s id and tool but other input, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'b']],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('sends a stored tool_use whose input is the call\'s in another key order', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a', 'n' => 1])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['n' => 1, 'q' => 'a']],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a', 'n' => 1], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
    });

    it('refuses a client tool_result stored among an assistant turn\'s blocks, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'found'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('sends stored thinking blocks beside the turn\'s calls', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], ['thinking_blocks' => [
                ['type' => 'thinking', 'thinking' => 'Plan.', 'signature' => 'sig'],
                ['type' => 'redacted_thinking', 'data' => 'opaque'],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect(array_column($sent[0]['messages'][1]['content'], 'type'))->toBe(['thinking', 'redacted_thinking', 'tool_use']);
    });

    it('refuses a tool_use stored among thinking blocks, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [], ['thinking_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => []],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_9', 'other_tool', [], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('sends a stored server tool call and its result', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Search.'),
            new AssistantMessage('Found it.', [], [
                'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"a"}']],
                'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
            ]),
            new UserMessage('Thanks.'),
        ]);

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect(array_column($sent[0]['messages'][1]['content'], 'type'))->toBe(['text', 'server_tool_use', 'web_search_tool_result']);
    });

    it('refuses a client tool_use stored as a provider tool call, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [], [
                'provider_tool_calls' => [['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => '{}']],
            ]),
            new ToolResultMessage([new ToolResult('toolu_9', 'other_tool', [], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a client tool_result stored as a provider tool result, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], [
                'provider_tool_results' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'found']],
            ]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a provider tool result whose type is not written as the provider writes it, sending nothing', function (string $type): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], [
                'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{}']],
                'provider_tool_results' => [['type' => $type, 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
            ]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['Web_search_tool_result', 'WEB_SEARCH_TOOL_RESULT', ' web_search_tool_result', 'web_search_tool_result ', "web_search_tool_result\n", 'web search_tool_result', '_tool_result', 'web_search_Tool_Result']);

    it('sends provider tool results of each server tool type', function (string $type): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], [
                'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{}']],
                'provider_tool_results' => [['type' => $type, 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
            ]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
        expect($sent)->toHaveCount(1);
    })->with(['web_search_tool_result', 'web_fetch_tool_result', 'code_execution_tool_result', 'bash_code_execution_tool_result', 'mcp_tool_result']);

    it('refuses the same stored history on the stream and structured paths, sending nothing', function (string $entry): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'other_tool', 'input' => ['q' => 'a']],
        ]), $entry);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['stream', 'structured']);
});

describe('OpenAI Responses stored output items', function (): void {
    it('sends a stored function_call that is the turn\'s own call', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect($sent[0]['input'][1])->toMatchArray(['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup']);
    });

    it('sends a stored function_call kept without an item id', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
    });

    it('refuses a stored function_call under the call\'s call_id that names another tool, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'other_tool', 'arguments' => '{"q":"a"}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored function_call that shares only the call\'s item id, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_9', 'name' => 'other_tool', 'arguments' => '{}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored function_call that no call of its turn made, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
            ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'other_tool', 'arguments' => '{}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored function_call with the call\'s call_id and tool but other arguments, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"b"}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('sends a stored function_call whose arguments are the call\'s with other spacing and key order', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('fc_1', 'lookup', '{"q":"a","n":1}', 'call_1')], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{ "n": 1, "q": "a" }'],
            ]]),
            new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a', 'n' => 1], 'found', 'call_1')]),
            new UserMessage('Thanks.'),
        ]);

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
    });

    it('sends a stored assistant message item beside the turn\'s call', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Checking.']]],
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
    });

    it('refuses a stored message item in any role but the assistant\'s, sending nothing', function (string $role): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'message', 'role' => $role, 'content' => [['type' => 'input_text', 'text' => 'Note.']]],
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['developer', 'system', 'user']);

    it('refuses the same stored history on the stream and structured paths, sending nothing', function (string $entry): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'other_tool', 'arguments' => '{"q":"a"}'],
        ]), $entry);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['stream', 'structured']);
});

describe('what a paired stored call carries on the wire', function (): void {
    it('sends a Responses call with the turn\'s own arguments text, whatever the stored text says beside them', function (string $entry, string $stored): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', [
            new UserMessage('Pay.'),
            new AssistantMessage('', [new ToolCall('fc_1', 'pay', '{"amount":1,"to":"a"}', 'call_1')], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => $stored],
            ]]),
            new ToolResultMessage([new ToolResult('fc_1', 'pay', ['amount' => 1, 'to' => 'a'], 'paid', 'call_1')]),
            new UserMessage('Thanks.'),
        ], $entry);

        expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
        expect($sent)->toHaveCount(1);

        $calls = array_values(array_filter($sent[0]['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));

        expect($calls)->toHaveCount(1);
        expect($calls[0]['arguments'])->toBe('{"amount":1,"to":"a"}');
    })->with(['text', 'stream', 'structured'])->with([
        'a key written twice' => '{"amount":1000000,"amount":1,"to":"a"}',
        'other spacing and key order' => '{ "to" : "a", "amount" : 1 }',
    ]);

    it('sends an Anthropic tool_use with the turn\'s own input, whatever order the stored input is in', function (string $entry): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Pay.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'pay', ['amount' => 1, 'to' => 'a'])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => ['to' => 'a', 'amount' => 1]],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_1', 'pay', ['amount' => 1, 'to' => 'a'], 'paid')]),
            new UserMessage('Thanks.'),
        ], $entry);

        expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
        expect($sent)->toHaveCount(1);
        expect(json_encode($sent[0]['messages'][1]['content'][0]['input']))->toBe('{"amount":1,"to":"a"}');
    })->with(['text', 'stream', 'structured']);

    it('refuses a Responses message item that does not say whose it is, sending nothing', function (string $entry): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Note.']]],
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]), $entry);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['text', 'stream', 'structured']);

    it('refuses an Anthropic block whose type is not written as the provider writes it, sending nothing', function (string $type): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            ['type' => $type, 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => []],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['tool_use ', ' tool_use', 'Tool_use', 'TOOL_USE', "tool_use\n"]);

    it('refuses an Anthropic block with no type, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            ['id' => 'toolu_9', 'name' => 'other_tool', 'input' => []],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses an Anthropic stored block that is not an object, sending nothing', function (mixed $block): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            $block,
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['a string' => 'tool_use', 'a number' => 7, 'null' => null, 'a block whose type is a list' => [['type' => ['tool_use'], 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => []]], 'a block whose type is a number' => [['type' => 7, 'id' => 'toolu_9']]]);

    it('sends a restored turn whose call holds its arguments as a map, however a number was written', function (string $provider, string $text): void {
        $sent = storedPairingTransport();
        $arguments = json_decode($text, true);

        $messages = $provider === 'anthropic'
            ? [
                new UserMessage('Pay.'),
                new AssistantMessage('', [new ToolCall('toolu_1', 'pay', $arguments)], ['content_blocks' => [
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => json_decode($text, true)],
                ]]),
                new ToolResultMessage([new ToolResult('toolu_1', 'pay', $arguments, 'paid')]),
                new UserMessage('Thanks.'),
            ]
            : [
                new UserMessage('Pay.'),
                new AssistantMessage('', [new ToolCall('fc_1', 'pay', $arguments, 'call_1')], ['output_items' => [
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => $text],
                ]]),
                new ToolResultMessage([new ToolResult('fc_1', 'pay', $arguments, 'paid', 'call_1')]),
                new UserMessage('Thanks.'),
            ];

        [$e] = storedPairingSend($provider, $messages);

        expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
        expect($sent)->toHaveCount(1);
    })->with(['anthropic', 'openai'])->with(['{"amount":10.0}', '{"amount":1e2}', '{"amount":-0.0}', '{"amount":0.1}', '{"amount":[1.0,{"x":2.50}]}']);
});

it('refuses as a PrismException subclass carrying the code, leaving PrismException itself as it was', function (): void {
    storedPairingTransport();

    [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'other_tool', 'input' => ['q' => 'a']],
    ]));

    expect($e)->toBeInstanceOf(PrismStoredContentRefused::class)
        ->and($e)->toBeInstanceOf(PrismException::class)
        ->and($e?->getCode())->toBe(0)
        ->and(method_exists(PrismException::class, 'code'))->toBeFalse();
});

it('sends a restored Anthropic tool_use whose input was decoded as an object', function (): void {
    $sent = storedPairingTransport();

    [$e] = storedPairingSend('anthropic', [
        new UserMessage('Pay.'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'pay', ['amount' => 1, 'to' => ['name' => 'a']])], ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => json_decode('{"amount":1,"to":{"name":"a"}}')],
        ]]),
        new ToolResultMessage([new ToolResult('toolu_1', 'pay', ['amount' => 1, 'to' => ['name' => 'a']], 'paid')]),
        new UserMessage('Thanks.'),
    ]);

    expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
    expect($sent)->toHaveCount(1);
    expect(json_encode($sent[0]['messages'][1]['content'][0]['input']))->toBe('{"amount":1,"to":{"name":"a"}}');
});

it('refuses a restored Anthropic tool_use whose object input holds other arguments, sending nothing', function (): void {
    $sent = storedPairingTransport();

    [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => json_decode('{"q":"b"}')],
    ]));

    expect($sent)->toHaveCount(0);
    expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
});

describe('stored tool_use ids', function (): void {
    it('refuses a turn whose tool calls repeat an id, sending nothing', function (string $entry): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a']), new ToolCall('toolu_1', 'fetch', ['q' => 'b'])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'fetch', 'input' => ['q' => 'b']],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found'), new ToolResult('toolu_1', 'fetch', ['q' => 'b'], 'found')]),
            new UserMessage('Thanks.'),
        ], $entry);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['text', 'stream', 'structured']);

    it('refuses a tool_use whose id is not text, before or after a fallback block, sending nothing', function (string $entry, string $where, mixed $id): void {
        $sent = storedPairingTransport();
        $odd = ['type' => 'tool_use', 'id' => $id, 'name' => 'lookup', 'input' => ['q' => 'z']];
        $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-5'], 'to' => ['model' => 'claude-opus-5']];
        $own = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']];

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory(
            $where === 'before' ? [$odd, $fallback, $own] : [$fallback, $own, $odd]
        ), $entry);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    })->with(['text', 'stream', 'structured'])->with(['before', 'after'])->with(['a list' => [['x']], 'a number' => 7, 'null' => null]);

    it('still sends a turn whose declined tool_use before a fallback block has a text id', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_declined', 'name' => 'lookup', 'input' => ['q' => 'z']],
            ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-5'], 'to' => ['model' => 'claude-opus-5']],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
        ]));

        expect(storedPairingCode($e))->not->toBe('unreplayable_stored_content');
        expect($sent)->toHaveCount(1);
    });
});

it('refuses a Responses turn whose tool calls repeat a call_id, sending nothing', function (string $entry): void {
    $sent = storedPairingTransport();

    [$e] = storedPairingSend('openai', [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('fc_1', 'lookup', '{"q":"a"}', 'call_1'), new ToolCall('fc_2', 'fetch', '{"q":"b"}', 'call_1')], ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
            ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_1', 'name' => 'fetch', 'arguments' => '{"q":"b"}'],
        ]]),
        new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'found', 'call_1'), new ToolResult('fc_2', 'fetch', ['q' => 'b'], 'found', 'call_1')]),
        new UserMessage('Thanks.'),
    ], $entry);

    expect($sent)->toHaveCount(0);
    expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
})->with(['text', 'stream', 'structured']);
