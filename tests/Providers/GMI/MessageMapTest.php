<?php

declare(strict_types=1);

use Prism\Prism\Providers\GMI\Maps\MessageMap;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

it('maps user messages', function (): void {
    $messageMap = new MessageMap(
        messages: [
            new UserMessage('Who are you?'),
        ],
        systemPrompts: []
    );

    expect($messageMap())->toBe([[
        'role' => 'user',
        'content' => [
            ['type' => 'text', 'text' => 'Who are you?'],
        ],
    ]]);
});

it('maps user messages with images from base64', function (): void {
    $messageMap = new MessageMap(
        messages: [
            new UserMessage('Who are you?', [
                Image::fromBase64(base64_encode(file_get_contents('tests/Fixtures/diamond.png')), 'image/png'),
            ]),
        ],
        systemPrompts: []
    );

    $mappedMessage = $messageMap();

    expect(data_get($mappedMessage, '0.content.1.type'))->toBe('image_url');
    expect(data_get($mappedMessage, '0.content.1.image_url.url'))
        ->toBe('data:image/png;base64,'.base64_encode(file_get_contents('tests/Fixtures/diamond.png')));
});

it('maps user messages with images from url', function (): void {
    $messageMap = new MessageMap(
        messages: [
            new UserMessage('Who are you?', [
                Image::fromUrl('https://prismphp.com/storage/diamond.png'),
            ]),
        ],
        systemPrompts: []
    );

    expect(data_get($messageMap(), '0.content.1'))->toBe([
        'type' => 'image_url',
        'image_url' => ['url' => 'https://prismphp.com/storage/diamond.png'],
    ]);
});

it('maps assistant message with tool calls and reasoning content', function (): void {
    $messageMap = new MessageMap(
        messages: [
            new AssistantMessage('', [
                new ToolCall('chatcmpl-tool-1234', 'search', ['query' => 'Laravel collection methods']),
            ], ['reasoning_content' => 'I should search the docs.']),
        ],
        systemPrompts: []
    );

    expect($messageMap())->toBe([[
        'role' => 'assistant',
        'tool_calls' => [[
            'id' => 'chatcmpl-tool-1234',
            'type' => 'function',
            'function' => [
                'name' => 'search',
                'arguments' => json_encode(['query' => 'Laravel collection methods']),
            ],
        ]],
        'reasoning_content' => 'I should search the docs.',
    ]]);
});

it('maps tool result messages', function (): void {
    $messageMap = new MessageMap(
        messages: [
            new ToolResultMessage([
                new ToolResult('chatcmpl-tool-1234', 'search', ['query' => 'Laravel collection methods'], '[search results]'),
            ]),
        ],
        systemPrompts: []
    );

    expect($messageMap())->toBe([[
        'role' => 'tool',
        'tool_call_id' => 'chatcmpl-tool-1234',
        'content' => '[search results]',
    ]]);
});

it('maps system prompts before the messages', function (): void {
    $messageMap = new MessageMap(
        messages: [new UserMessage('Who are you?')],
        systemPrompts: [
            new SystemMessage('MODEL ADOPTS ROLE of [PERSONA: Nyx the Cthulhu]'),
        ]
    );

    expect($messageMap())->toBe([
        ['role' => 'system', 'content' => 'MODEL ADOPTS ROLE of [PERSONA: Nyx the Cthulhu]'],
        ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Who are you?']]],
    ]);
});
