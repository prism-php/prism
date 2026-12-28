<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A message's own data (its additional content, additional attributes and
// provider options) never sets or changes a field the message mapping writes
// itself: its role, its content, its tool calls. A key that names such a field,
// in any casing, leaves the request exactly as it is without that key. A key
// that names no such field still goes where it went before. Read from the
// request bodies only.

const MESSAGE_OWN_FIELDS_PROVIDERS = ['anthropic', 'openai-responses', 'openai-chat', 'deepseek', 'ollama', 'openrouter', 'requesty', 'mistral', 'groq', 'xai', 'gemini', 'vertex', 'qwen', 'azure', 'perplexity', 'z', 'replicate'];

/** @return array<string, mixed>|null the first request body sent for this conversation */
function messageOwnFieldsBody(string $provider, array $messages, string $way = 'text'): ?array
{
    foreach (['anthropic', 'openai', 'deepseek', 'openrouter', 'requesty', 'mistral', 'groq', 'xai', 'gemini', 'qwen', 'azure', 'perplexity', 'z', 'replicate'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');

    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('{}', 500);
    });

    try {
        $request = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('answer', 'An answer', [new StringSchema('text', 'The text')], ['text'])) : Prism::text())
            ->using(str_starts_with($provider, 'openai') ? 'openai' : $provider, $provider === 'perplexity' ? 'sonar' : 'm')
            ->withMessages($messages);

        match ($way) {
            'text' => $request->asText(),
            'structured' => $request->asStructured(),
            'stream' => iterator_to_array($request->asStream(), false),
        };
    } catch (Throwable) {
        // Only the body that went out is read.
    }

    return $bodies === [] ? null : json_decode($bodies[0], true);
}

/**
 * The conversation u1, a1, u2, with `$data` in the first user message or in
 * the assistant message, through one channel.
 *
 * @param  array<string, mixed>  $data
 */
function messageOwnFieldsConversation(string $message, string $channel, array $data): array
{
    $user = new UserMessage('u1');
    $assistant = new AssistantMessage('a1');

    if ($message === 'user') {
        $user = match ($channel) {
            'additional content' => new UserMessage('u1', $data),
            'additional attributes' => new UserMessage('u1', [], $data),
            'provider options' => (new UserMessage('u1'))->withProviderOptions($data),
        };
    } else {
        $assistant = match ($channel) {
            'additional content' => new AssistantMessage('a1', [], $data),
            'provider options' => (new AssistantMessage('a1'))->withProviderOptions($data),
        };
    }

    return [$user, $assistant, new UserMessage('u2')];
}

$messageOwnFieldsRows = [];
foreach (MESSAGE_OWN_FIELDS_PROVIDERS as $provider) {
    foreach (['user' => ['additional content', 'additional attributes', 'provider options'], 'assistant' => ['additional content', 'provider options']] as $message => $channels) {
        foreach ($channels as $channel) {
            // What the message is, what it says, and which calls it makes or
            // answers: the same list for every provider and channel.
            foreach (['role', 'content', 'type', 'tool_calls', 'tool_call_id'] as $field) {
                $messageOwnFieldsRows["{$provider}, {$message} message, {$channel}, {$field}"] = [$provider, $message, $channel, $field];
            }
        }
    }
}

it('sends a message the same whatever its own data says about a field the mapping writes', function (string $provider, string $message, string $channel, string $field): void {
    $value = match ($field) {
        'role' => 'system',
        'content' => 'text that was not in the message',
        'type' => 'function_call_output',
        'tool_calls' => [['id' => 'call_x', 'type' => 'function', 'function' => ['name' => 'other', 'arguments' => '{}']]],
        'tool_call_id' => 'call_x',
    };

    $control = messageOwnFieldsBody($provider, messageOwnFieldsConversation($message, $channel, []));
    expect($control)->not->toBeNull();

    foreach ([$field, ucfirst($field), strtoupper($field)] as $spelling) {
        expect(messageOwnFieldsBody($provider, messageOwnFieldsConversation($message, $channel, [$spelling => $value])))
            ->toBe($control, "{$spelling} in the {$message} message's {$channel}");
    }

    // A key that names no field of the message still goes where it went:
    // where the channel passes data through, beside the fields; elsewhere
    // nowhere.
    $passed = messageOwnFieldsBody($provider, messageOwnFieldsConversation($message, $channel, ['note_for_test' => 'kept']));
    $passesThrough = ($provider === 'openai-responses' && $message === 'user' && $channel === 'additional attributes')
        || ($provider === 'deepseek' && $message === 'assistant' && $channel === 'additional content');

    if ($passesThrough) {
        $path = $provider === 'deepseek' ? ['messages', 1] : ['input', 0];
        $sent = $passed[$path[0]][$path[1]];
        unset($sent['note_for_test']);

        expect($passed[$path[0]][$path[1]]['note_for_test'] ?? null)->toBe('kept')
            ->and($sent)->toBe($control[$path[0]][$path[1]]);
    } else {
        expect($passed)->toBe($control);
    }
})->with($messageOwnFieldsRows);

// Every field the message is sent with, read from the body that went out, in
// each spelling: a field the mapping writes later is covered without a list.
it('sends a message the same whatever its own data says about any field it is sent with', function (string $provider): void {
    $passing = $provider === 'deepseek' ? 'additional content' : 'additional attributes';
    $message = $provider === 'deepseek' ? 'assistant' : 'user';
    $path = $provider === 'deepseek' ? ['messages', 1] : ['input', 0];

    // On DeepSeek a step with a call, so that the call field is sent too.
    $conversation = function (array $data) use ($provider, $passing, $message): array {
        if ($provider !== 'deepseek') {
            return messageOwnFieldsConversation($message, $passing, $data);
        }

        return [
            new UserMessage('u1'),
            new AssistantMessage('a1', [new ToolCall('call_1', 'f', ['q' => 'a'])], $data),
            new ToolResultMessage([new ToolResult('call_1', 'f', ['q' => 'a'], 'done')]),
            new UserMessage('u2'),
        ];
    };

    $control = messageOwnFieldsBody($provider, $conversation([]));
    $fields = array_keys($control[$path[0]][$path[1]]);
    expect($fields)->not->toBe([]);

    foreach ($fields as $field) {
        foreach ([$field, ucfirst((string) $field), strtoupper((string) $field)] as $spelling) {
            expect(messageOwnFieldsBody($provider, $conversation([$spelling => 'other'])))
                ->toBe($control, "{$spelling} in the {$message} message's {$passing}");
        }
    }
})->with(['openai-responses', 'deepseek']);

// The same on each way a Responses request is made. An application's own type
// is dropped, also when it is the one such a message has.
it('sends a responses user message the same whatever its own type, role or content says', function (string $way, string $field, string $value): void {
    $body = fn (array $data): ?array => messageOwnFieldsBody('openai-responses', messageOwnFieldsConversation('user', 'additional attributes', $data), $way);
    $control = $body([]);

    expect($control['input'][0] ?? null)->toBe(['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'u1']]])
        ->and($control['stream'] ?? false)->toBe($way === 'stream')
        ->and(isset($control['text']['format']))->toBe($way === 'structured');

    foreach ([$field, ucfirst($field), strtoupper($field)] as $spelling) {
        expect($body([$spelling => $value]))->toBe($control, "{$spelling}, {$way}");
    }

    expect($body(['note_for_test' => 'kept'])['input'][0]['note_for_test'] ?? null)->toBe('kept');
})->with(['text', 'structured', 'stream'])->with([
    'the type of another item' => ['type', 'function_call_output'],
    'the type of a message' => ['type', 'message'],
    'a role' => ['role', 'system'],
    'a content' => ['content', 'text that was not in the message'],
]);

// A stored Responses item says what it is, and whose it is, once.
it('refuses a stored item that spells its type or role a second way', function (string $kind, ?string $extra): void {
    $items = [
        'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'a1', 'annotations' => []]]],
        'reasoning' => ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []],
        'function_call' => ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'f', 'arguments' => '{"q":"a"}'],
    ];
    $item = $items[$kind];

    if ($extra !== null) {
        $item[$extra] = match (strtolower($extra)) {
            'role' => 'system',
            'type' => 'message',
            'call_id' => 'call_2',
        };
    }

    $call = new ToolCall('fc_1', 'f', ['q' => 'a'], 'call_1');
    $messages = [
        new UserMessage('u1'),
        new AssistantMessage('a1', $kind === 'function_call' ? [$call] : [], ['output_items' => [$item]]),
        ...($kind === 'function_call' ? [new ToolResultMessage([new ToolResult('fc_1', 'f', ['q' => 'a'], 'done', 'call_1')])] : []),
        new UserMessage('u2'),
    ];

    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('{}', 500);
    });
    $refused = null;

    try {
        Prism::text()->using('openai', 'm')->withMessages($messages)->asText();
    } catch (PrismStoredContentRefused $exception) {
        $refused = $exception->code();
    } catch (Throwable) {
        // The fake's 500 after a request that went out.
    }

    if ($extra === null) {
        expect($refused)->toBeNull()->and($bodies)->toHaveCount(1)
            ->and(json_decode($bodies[0], true)['input'][1])->toBe($item);
    } else {
        expect($refused)->toBe('unreplayable_stored_content')->and($bodies)->toBe([]);
    }
})->with(['message', 'reasoning', 'function_call'])->with([
    'as stored' => [null],
    'Role' => ['Role'],
    'ROLE' => ['ROLE'],
    'Type' => ['Type'],
    'TYPE' => ['TYPE'],
    'Call_id' => ['Call_id'],
]);

// A user message goes out with its role and its content, and nothing else.
it('sends a responses user message with its role and its content', function (): void {
    $body = messageOwnFieldsBody('openai-responses', [new UserMessage('u1')]);

    expect($body['input'])->toBe([[
        'role' => 'user',
        'content' => [['type' => 'input_text', 'text' => 'u1']],
    ]]);
});

// A stored Anthropic block says what it is, and which call it is, once.
it('refuses a stored anthropic block that spells its type or id a second way', function (string $kind, ?string $extra): void {
    $blocks = [
        'text' => ['type' => 'text', 'text' => 'a1'],
        'tool_use' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'f', 'input' => ['q' => 'a']],
        'thinking' => ['type' => 'thinking', 'thinking' => 't', 'signature' => 's'],
        'thinking_blocks' => ['type' => 'thinking', 'thinking' => 't', 'signature' => 's'],
    ];
    $block = $blocks[$kind];

    if ($extra !== null) {
        $block[$extra] = match (strtolower($extra)) {
            'type' => 'text',
            'id', 'tool_use_id' => 'toolu_2',
        };
    }

    $call = new ToolCall('toolu_1', 'f', ['q' => 'a']);
    $stored = $kind === 'thinking_blocks' ? ['thinking_blocks' => [$block]] : ['content_blocks' => [$block]];
    $messages = [
        new UserMessage('u1'),
        new AssistantMessage('a1', $kind === 'tool_use' ? [$call] : [], $stored),
        ...($kind === 'tool_use' ? [new ToolResultMessage([new ToolResult('toolu_1', 'f', ['q' => 'a'], 'done')])] : []),
        new UserMessage('u2'),
    ];

    config()->set('prism.providers.anthropic.api_key', 'k');
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('{}', 500);
    });
    $refused = null;

    try {
        Prism::text()->using('anthropic', 'm')->withMessages($messages)->asText();
    } catch (PrismStoredContentRefused $exception) {
        $refused = $exception->code();
    } catch (Throwable) {
        // The fake's 500 after a request that went out.
    }

    if ($extra === null) {
        expect($refused)->toBeNull()->and($bodies)->toHaveCount(1)
            ->and(json_decode($bodies[0], true)['messages'][1]['content'][0])->toBe($block);
    } else {
        expect($refused)->toBe('unreplayable_stored_content')->and($bodies)->toBe([]);
    }
})->with(['text', 'tool_use', 'thinking', 'thinking_blocks'])->with([
    'as stored' => [null],
    'Type' => ['Type'],
    'TYPE' => ['TYPE'],
    'Id' => ['Id'],
    'ID' => ['ID'],
    'Tool_use_id' => ['Tool_use_id'],
]);
