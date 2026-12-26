<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

/*
 * Azure's v1 address is read without the HTTP client. Its pieces are read like
 * those of every other streamed Chat Completions reply.
 */

/** An `https` transport in this process. It opens no connection and refuses any other address. */
class AzurePiecesTransport
{
    /** @var resource|null */
    public $context;

    public static string $reply = '';

    public static int $opened = 0;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        self::$opened++;

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr(self::$reply, $this->position, $count);
        $this->position += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$reply);
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/**
 * @param  array<mixed>  $between  the choices of a chunk, or a whole event as text
 * @param  list<string>  $ends  the kind of each error event, then how the stream ended
 * @return array{failed: ?string, ran: list<string>, text: string, opened: int}
 */
function azurePiecesSend(array $between, bool $alone = false, array &$ends = []): array
{
    config()->set('prism.providers.azure.api_key', 'k');
    config()->set('prism.providers.azure.url', 'https://offline.invalid/openai/v1');
    config()->set('prism.providers.azure.api_version', 'v1');
    Http::fake()->preventStrayRequests();

    $chunks = $alone ? $between : [
        [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '']]]], 'finish_reason' => null]],
        ...$between,
        [['index' => 0, 'delta' => (object) [], 'finish_reason' => 'tool_calls']],
    ];
    AzurePiecesTransport::$opened = 0;
    AzurePiecesTransport::$reply = implode('', array_map(fn (mixed $choices): string => is_string($choices) && str_starts_with($choices, 'data:') ? $choices."\n\n" : 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', 'choices' => $choices])."\n\n", $chunks))."data: [DONE]\n\n";

    $ran = [];
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't', false)->using(function (string $to = '') use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $failed = null;
    $text = '';

    stream_wrapper_unregister('https');
    stream_wrapper_register('https', AzurePiecesTransport::class);

    try {
        foreach (Prism::text()->using('azure', 'm')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
            $text .= $event instanceof TextDeltaEvent ? $event->delta : '';
            $ends = [...$ends, ...match (true) {
                $event instanceof ErrorEvent => [$event->errorType],
                $event instanceof StreamEndEvent => [$event->finishReason->name],
                default => [],
            }];
        }
    } catch (PrismStreamDecodeException $e) {
        $failed = $e::class;
    } catch (PrismException $e) {
        $failed = $e->getMessage() === 'Maximum tool call chain depth exceeded' ? 'step limit' : $e::class;
    } finally {
        stream_wrapper_restore('https');
    }

    Http::assertNothingSent();

    return ['failed' => $failed, 'ran' => $ran, 'text' => $text, 'opened' => AzurePiecesTransport::$opened];
}

function azurePiecesChoice(array $function, mixed $index = 0, ?string $content = null): array
{
    return ['index' => $index, 'delta' => ['content' => $content, 'tool_calls' => [['index' => 0, 'function' => $function]]], 'finish_reason' => null];
}

it('fails the v1 stream with a piece that cannot be read, and runs nothing', function (mixed $choices): void {
    expect(azurePiecesSend([$choices]))->toBe(['failed' => PrismStreamDecodeException::class, 'ran' => [], 'text' => '', 'opened' => 1]);
})->with([
    'the choices are a text' => ['x'],
    'the calls are a text' => [[['index' => 0, 'delta' => ['tool_calls' => '{"to":"Bob"}'], 'finish_reason' => null]]],
    'the arguments in another spelling' => [[azurePiecesChoice(['Arguments' => '{"to":"Bob"}'])]],
    'an index that is a text' => [[azurePiecesChoice(['arguments' => '{"to":"Bob"}'], '0')]],
    'two choices with the index 0' => [[azurePiecesChoice(['arguments' => '{"to":"Bob"}']), azurePiecesChoice(['arguments' => '{"to":"Eve"}'])]],
]);

it('runs the call of the v1 stream once with the arguments of the first choice', function (array $between): void {
    expect(azurePiecesSend($between))->toBe(['failed' => 'step limit', 'ran' => ['Bob'], 'text' => '', 'opened' => 1]);
})->with([
    'the first choice alone' => [[[azurePiecesChoice(['arguments' => '{"to":"Bob"}'])]]],
    'another choice before it in the chunk' => [[[azurePiecesChoice(['arguments' => '{"to":"Eve"}'], 1, 'OTHER'), azurePiecesChoice(['arguments' => '{"to":"Bob"}'])]]],
    'another choice in a chunk of its own' => [[[azurePiecesChoice(['arguments' => '{"to":"Eve"}'], 1, 'OTHER')], [azurePiecesChoice(['arguments' => '{"to":"Bob"}'])]]],
]);

it('fails the v1 stream with an event that is no object, and runs nothing', function (string $event): void {
    expect(azurePiecesSend(['data: '.$event, [azurePiecesChoice(['arguments' => '{"to":"Bob"}'])]]))->toBe(['failed' => PrismStreamDecodeException::class, 'ran' => [], 'text' => '', 'opened' => 1]);
})->with(['"x"', '1', 'true', 'false', '[1]', '[{"choices":[]}]', '{"choices":', 'x']);

it('goes on after an event of the v1 stream that says nothing', function (string $event): void {
    expect(azurePiecesSend(['data: '.$event, [azurePiecesChoice(['arguments' => '{"to":"Bob"}'])]]))->toBe(['failed' => 'step limit', 'ran' => ['Bob'], 'text' => '', 'opened' => 1]);
})->with(['null', '""', '{}', '[]', '']);

it('ends a v1 stream that gave only another choice with an error', function (): void {
    $ends = [];
    $sent = azurePiecesSend([[azurePiecesChoice(['name' => 'pay', 'arguments' => '{"to":"Eve"}'], 1, 'OTHER')], [['index' => 1, 'delta' => (object) [], 'finish_reason' => 'tool_calls']]], true, $ends);

    expect([$sent, $ends])->toBe([['failed' => null, 'ran' => [], 'text' => '', 'opened' => 1], ['incomplete_stream', 'Error']]);
});
