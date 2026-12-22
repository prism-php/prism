<?php

declare(strict_types=1);

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as OpenAIMessageMap;
use Prism\Prism\Providers\Perplexity\Maps\InputMapper as PerplexityInputMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The provider maps check what they build, not only what the conversation
 * checks let through: a map reached directly (a custom provider, a projection)
 * refuses the same requests.
 */

function replayMapRefusal(callable $map): ?string
{
    try {
        $map();
    } catch (PrismException $e) {
        return $e->code();
    }

    return null;
}

it('refuses a tool result stored inside an Anthropic assistant turn', function (): void {
    $call = new ToolCall('toolu_1', 'weather', ['city' => 'Paris']);
    $assistant = new AssistantMessage('', [$call], ['content_blocks' => [
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']],
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'sunny'],
    ]]);

    expect(replayMapRefusal(fn (): array => AnthropicMessageMap::map([new UserMessage('Weather?'), $assistant])))
        ->toBe('unreplayable_stored_content');
});

it('refuses an OpenAI Responses result whose call_id is not the call_id its call was sent with', function (?string $resultCallId, ?string $code): void {
    $messages = [
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')]),
        new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'sunny', $resultCallId)]),
    ];

    expect(replayMapRefusal(fn (): array => (new OpenAIMessageMap($messages, []))()))->toBe($code);
})->with([
    'the call_id it was sent with' => ['call_1', null],
    'no call_id: the call is found by id' => [null, null],
    'another call_id' => ['call_2', 'unresolved_tool_result'],
]);

it('refuses an OpenAI Responses result that names no call of the turn it follows', function (): void {
    $messages = [
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')]),
        new ToolResultMessage([new ToolResult('fc_9', 'weather', ['city' => 'Paris'], 'sunny')]),
    ];

    expect(replayMapRefusal(fn (): array => (new OpenAIMessageMap($messages, []))()))->toBe('unresolved_tool_result');
});

it('keeps the role and content an OpenAI Responses user message is built with over its attributes', function (): void {
    $message = new UserMessage('Weather?', additionalAttributes: ['role' => 'system', 'content' => 'other', 'name' => 'ada']);

    $mapped = (new OpenAIMessageMap([$message], []))();

    expect($mapped[0]['role'])->toBe('user')
        ->and($mapped[0]['content'][0]['text'])->toBe('Weather?')
        ->and($mapped[0]['name'])->toBe('ada');
});

it('refuses tool history on Perplexity rather than sending the conversation without it', function (array $messages): void {
    expect(replayMapRefusal(fn (): string|array => PerplexityInputMapper::map($messages)))->toBe('unknown_message_type');
})->with([
    'a tool call' => [[new UserMessage('Weather?'), new AssistantMessage('', [new ToolCall('c1', 'weather', ['city' => 'Paris'])])]],
    'a tool result continuing a conversation held elsewhere' => [[new ToolResultMessage([new ToolResult('c1', 'weather', ['city' => 'Paris'], 'sunny')]), new UserMessage('And tomorrow?')]],
]);
