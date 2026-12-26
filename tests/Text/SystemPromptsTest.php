<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// The system prompts go ahead of the chat, so only a SystemMessage may stand
// among them. Read from what is thrown and what is sent.

/** @return array{thrown: ?string, sent: int, body: string} */
function systemPromptsPlay(string $path, array $prompts): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies) {
        $bodies[] = $request->body();

        return Http::response(['id' => 'r', 'status' => 'completed', 'model' => 'm', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => '{"a":"b"}', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
    $thrown = null;

    try {
        $path === 'structured'
            ? Prism::structured()->using('openai', 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))->withSystemPrompts($prompts)->withPrompt('go')->asStructured()
            : Prism::text()->using('openai', 'm')->withSystemPrompts($prompts)->withPrompt('go')->asText();
    } catch (Throwable $exception) {
        $thrown = $exception instanceof PrismException ? $exception->getMessage() : $exception::class;
    }

    return ['thrown' => $thrown, 'sent' => count($bodies), 'body' => implode("\n", $bodies->getArrayCopy())];
}

it('refuses anything but a system message among the system prompts', function (string $path, Closure $entry): void {
    $played = systemPromptsPlay($path, [new SystemMessage('first'), $entry()]);

    expect($played)->toBe(['thrown' => 'withSystemPrompts() takes only SystemMessage objects.', 'sent' => 0, 'body' => ''], (string) json_encode($played));
})->with(['text', 'structured'])->with([
    'a user message' => [fn (): UserMessage => new UserMessage('other')],
    'an assistant message' => [fn (): AssistantMessage => new AssistantMessage('other')],
    'a tool result message' => [fn (): ToolResultMessage => new ToolResultMessage([])],
    'a text' => [fn (): string => 'other'],
]);

it('sends the same list without the other entry', function (string $path): void {
    $played = systemPromptsPlay($path, [new SystemMessage('first'), new SystemMessage('second')]);

    expect($played['thrown'])->toBeNull()
        ->and($played['sent'])->toBe(1)
        ->and($played['body'])->toContain('first')->toContain('second');
})->with(['text', 'structured']);

it('keeps the prompts it had when it refuses a list', function (): void {
    $pending = Prism::text()->using('openai', 'm')->withSystemPrompts([new SystemMessage('first')])->withPrompt('go');

    expect(fn () => $pending->withSystemPrompts([new UserMessage('other')]))->toThrow(PrismException::class)
        ->and($pending->toRequest()->systemPrompts())->toHaveCount(1);
});

it('takes an empty list', function (string $path): void {
    expect(systemPromptsPlay($path, []))->toMatchArray(['thrown' => null, 'sent' => 1]);
})->with(['text', 'structured']);
