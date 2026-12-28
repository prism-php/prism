<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A stored call without an id is refused where the provider pairs by id. The
 * error says how the conversation goes on, and it does.
 */
function emptyIdsSend(string $format, bool $stream, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $bodies = [];
    $message = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = (string) $request->body();

        // What a provider answers is not read here.
        return Http::response(['error' => ['message' => 'STOP HERE', 'type' => 'made_up']], 400);
    });

    try {
        $pending = Prism::text()->using($format === 'anthropic' ? 'anthropic' : 'openai', 'm')->withMessages($messages);
        $stream ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (PrismInvalidToolCallId $e) {
        $message = $e->getMessage();
    } catch (Throwable) {
        // The made-up provider refuses every request.
    }

    return [$message, $bodies];
}

function emptyIdsChat(string $format, array $ids): array
{
    $chat = [new UserMessage('GO')];

    foreach ($ids as $place => $id) {
        $chat[] = new AssistantMessage('', [new ToolCall($format === 'responses' ? "fc_{$place}" : $id, 'look', ['at' => "PLACE_{$place}"], $format === 'responses' ? $id : null)]);
        $chat[] = new ToolResultMessage([new ToolResult($format === 'responses' ? "fc_{$place}" : $id, 'look', ['at' => "PLACE_{$place}"], "SEEN_{$place}", $format === 'responses' ? $id : null)]);
    }

    return [...$chat, new UserMessage('NEXT')];
}

it('says how a conversation with such ids goes on, and sends it then', function (string $format, bool $stream, array $ids, string $says): void {
    [$message, $bodies] = emptyIdsSend($format, $stream, emptyIdsChat($format, $ids));

    expect($bodies)->toBe([])
        ->and((string) $message)->toContain($says)->toContain('send the conversation again');

    [$message, $bodies] = emptyIdsSend($format, $stream, emptyIdsChat($format, ['call_1', 'call_2']));

    expect($message)->toBeNull()
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('SEEN_0')->toContain('SEEN_1')->toContain('NEXT');
})->with(['chat', 'anthropic', 'responses'])->with(['whole' => [false], 'streamed' => [true]])->with([
    'an empty id' => [['', 'call_2'], 'give the call and its result one id'],
    'an id of a space' => [[' ', 'call_2'], 'give the call and its result one id'],
]);
