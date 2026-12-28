<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Batch\BatchRequestItem;
use Prism\Prism\Events\Telemetry\GenerationFailed;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// The connection error an app gets names the provider and cURL's number, and
// holds no part of the url: not in its text, in an earlier error, in its
// properties or in its stack trace.

beforeEach(function (): void {
    $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');
    config()->set('prism.request_timeout', 2);

    foreach (['openai', 'mistral', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.url", 'http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/v1');
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
    StreamDeadline::useClock(null);
});

/** @return list<string> the places in the error, and in every error before it, that hold a part of the url */
function connectionErrorHolds(Throwable $error): array
{
    $strings = function (mixed $value) use (&$strings): string {
        return match (true) {
            is_array($value) => implode("\n", array_map($strings, [...array_keys($value), ...array_values($value)])),
            is_scalar($value) => (string) $value,
            default => '',
        };
    };
    $holds = [];

    for ($each = $error, $depth = 0; $each instanceof Throwable; $each = $each->getPrevious(), $depth++) {
        $parts = [
            'message' => $each->getMessage(),
            'properties' => $strings(get_object_vars($each)),
            'trace text' => $each->getTraceAsString(),
            'trace arguments' => $strings(array_map(fn (array $frame): array => $frame['args'] ?? [], $each->getTrace())),
        ];

        foreach ($parts as $part => $text) {
            if (preg_match('/DUMMY|127\.0\.0\.1/', $text) === 1) {
                $holds[] = "{$depth} {$part}";
            }
        }
    }

    return $holds;
}

function connectionErrorFrom(Closure $request): Throwable
{
    try {
        $result = $request();

        if ($result instanceof Generator) {
            iterator_to_array($result, false);
        }
    } catch (Throwable $error) {
        return $error;
    }

    test()->fail('The request did not fail.');
}

/** The error is Laravel's, says one of the texts, has none before it and holds nothing of the url. */
function connectionErrorExpect(Throwable $error, string ...$texts): void
{
    $seen = [
        'class' => $error::class,
        'message' => $error->getMessage(),
        'previous' => $error->getPrevious() instanceof Throwable ? $error->getPrevious()::class : null,
        'holds' => connectionErrorHolds($error),
    ];

    expect($seen)->toBe([
        'class' => ConnectionException::class,
        'message' => in_array($seen['message'], $texts, true) ? $seen['message'] : $texts[0],
        'previous' => null,
        'holds' => [],
    ], (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
}

/** @return array<string, array{0: string, 1: Closure(ArrayObject<string, mixed>): mixed}> the provider's name and the request, by what is asked for */
function connectionErrorRequests(): array
{
    $schema = new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']);

    return [
        'text' => ['OpenAI', fn (ArrayObject $options) => Prism::text()->using('openai', 'm')->withClientOptions((array) $options)->withPrompt('go')->asText()],
        'structured' => ['OpenAI', fn (ArrayObject $options) => Prism::structured()->using('openai', 'm')->withClientOptions((array) $options)->withSchema($schema)->withPrompt('go')->asStructured()],
        'stream' => ['OpenAI', fn (ArrayObject $options) => Prism::text()->using('openai', 'm')->withClientOptions((array) $options)->withPrompt('go')->asStream()],
        'embeddings' => ['OpenAI', fn (ArrayObject $options) => Prism::embeddings()->using('openai', 'm')->withClientOptions((array) $options)->fromInput('go')->asEmbeddings()],
        'image' => ['OpenAI', fn (ArrayObject $options) => Prism::image()->using('openai', 'm')->withClientOptions((array) $options)->withPrompt('go')->generate()],
        'moderation' => ['OpenAI', fn (ArrayObject $options) => Prism::moderation()->using('openai', 'm')->withClientOptions((array) $options)->withInput('go')->asModeration()],
        'text to speech' => ['OpenAI', fn (ArrayObject $options) => Prism::audio()->using('openai', 'm')->withClientOptions((array) $options)->withInput('go')->withVoice('v')->asAudio()],
        'speech to text' => ['OpenAI', fn (ArrayObject $options) => Prism::audio()->using('openai', 'm')->withClientOptions((array) $options)->withInput(Audio::fromBase64(base64_encode('a'), 'audio/mpeg'))->asText()],
        'file upload' => ['OpenAI', fn (ArrayObject $options) => Prism::files()->using('openai')->withClientOptions((array) $options)->upload('a', 'a.txt')],
        'file list' => ['OpenAI', fn (ArrayObject $options) => Prism::files()->using('openai')->withClientOptions((array) $options)->list()],
        'file metadata' => ['OpenAI', fn (ArrayObject $options) => Prism::files()->using('openai')->withClientOptions((array) $options)->getMetadata('f')],
        'file delete' => ['OpenAI', fn (ArrayObject $options) => Prism::files()->using('openai')->withClientOptions((array) $options)->delete('f')],
        'file download' => ['OpenAI', fn (ArrayObject $options) => Prism::files()->using('openai')->withClientOptions((array) $options)->download('f')],
        'batch create' => ['OpenAI', fn (ArrayObject $options) => Prism::batch()->using('openai')->withClientOptions((array) $options)->create([new BatchRequestItem('a', Prism::text()->using('openai', 'm')->withPrompt('go')->toRequest())])],
        'batch retrieve' => ['OpenAI', fn (ArrayObject $options) => Prism::batch()->using('openai')->withClientOptions((array) $options)->retrieve('b')],
        'batch list' => ['OpenAI', fn (ArrayObject $options) => Prism::batch()->using('openai')->withClientOptions((array) $options)->list()],
        'batch results' => ['OpenAI', fn (ArrayObject $options) => Prism::batch()->using('openai')->withClientOptions((array) $options)->getResults('b')],
        'batch cancel' => ['OpenAI', fn (ArrayObject $options) => Prism::batch()->using('openai')->withClientOptions((array) $options)->cancel('b')],
        'fim' => ['Mistral', fn (ArrayObject $options) => Prism::fim()->using('mistral', 'm')->withClientOptions((array) $options)->withPrompt('go')->asText()],
        'ocr' => ['Mistral', fn (ArrayObject $options) => Prism::provider('mistral')->ocr('m', Document::fromUrl('https://example.test/a.pdf'))],
        'gemini cache' => ['Gemini', fn (ArrayObject $options) => Prism::provider('gemini')->cache('m', [new UserMessage('go')])],
    ];
}

it('says that the connection failed without quoting the url', function (string $request): void {
    [$provider, $send] = connectionErrorRequests()[$request];
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect to 127.0.0.1 for http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/v1?key=DUMMYKEY')]);

    $error = connectionErrorFrom(fn () => $send(new ArrayObject));

    connectionErrorExpect($error, "The connection to {$provider} failed (cURL error 7).");
})->with(array_keys(connectionErrorRequests()));

it('says so for a real connection, whatever the url holds', function (string $request, string $case): void {
    Http::allowStrayRequests();
    // Accepts connections and never answers.
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = $case === 'timeout' ? explode(':', (string) stream_socket_get_name($silent, false))[1] : '9';
    config()->set('prism.providers.openai.url', "http://DUMMYUSER:DUMMYPASS@127.0.0.1:{$port}/v1");

    [$provider, $send] = connectionErrorRequests()[$request];
    // In an object, so that no argument of this row itself holds the key.
    $options = new ArrayObject(['query' => ['key' => 'DUMMYKEY'], 'timeout' => 1]);
    $error = connectionErrorFrom(fn () => $send($options));
    fclose($silent);

    // A stream may be sent without cURL, and has no number then.
    $number = $case === 'timeout' ? 28 : 7;

    connectionErrorExpect($error, "The connection to {$provider} failed (cURL error {$number}).", ...($request === 'stream' ? ["The connection to {$provider} failed."] : []));
})->with(['text', 'structured', 'stream', 'embeddings'])->with(['refused', 'timeout']);

it('takes only a number from the library', function (ArrayObject $text, string $expected): void {
    // In an object, so that no argument of this row itself holds the text.
    Http::fake(['*' => Http::failedConnection($text['text'])]);

    connectionErrorExpect(connectionErrorFrom(fn () => connectionErrorRequests()['text'][1](new ArrayObject)), $expected);
})->with([
    'a number' => [new ArrayObject(['text' => 'cURL error 28: Operation timed out']), 'The connection to OpenAI failed (cURL error 28).'],
    'no number' => [new ArrayObject(['text' => 'Connection refused for URI http://DUMMYUSER@127.0.0.1']), 'The connection to OpenAI failed.'],
    'text in its place' => [new ArrayObject(['text' => 'cURL error DUMMY: x']), 'The connection to OpenAI failed.'],
    'a number further on' => [new ArrayObject(['text' => 'See http://DUMMY cURL error 28: x']), 'The connection to OpenAI failed.'],
]);

it('lets a retry callback see the error of the library, and gives the app the replaced one', function (string $path): void {
    Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out for http://127.0.0.1/v1')]);
    $seen = [];
    $pending = Prism::text()->using('openai', 'm')->withPrompt('go')->withClientRetry(3, 0, function (Throwable $error) use (&$seen): bool {
        $seen[] = [$error::class, $error->getMessage()];

        return count($seen) < 2;
    });

    $error = connectionErrorFrom(fn () => $path === 'stream' ? $pending->asStream() : $pending->asText());

    expect($seen)->toBe(array_fill(0, 2, [ConnectionException::class, 'cURL error 28: Operation timed out for http://127.0.0.1/v1']));
    connectionErrorExpect($error, 'The connection to OpenAI failed (cURL error 28).');
})->with(['text', 'stream']);

it('retries a connection error and goes on', function (): void {
    Http::fakeSequence()
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push(['id' => 'r', 'status' => 'completed', 'model' => 'm', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);

    $response = Prism::text()->using('openai', 'm')->withPrompt('go')->withClientRetry(2, 0)->asText();

    expect($response->text)->toBe('done');
    Http::assertSentCount(2);
});

it('leaves a connection error of the app alone', function (): void {
    Http::fake(['*' => Http::response(['id' => 'r', 'status' => 'completed', 'model' => 'm', 'output' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'pay', 'arguments' => '{}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
    $own = new ConnectionException('cURL error 7: the app could not reach its own service');

    $error = connectionErrorFrom(fn () => Prism::text()->using('openai', 'm')
        ->withTools([Tool::as('pay')->for('d')->using(fn (): string => 'paid')])
        ->withStepAdmission(fn () => throw $own)
        ->withMaxSteps(2)->withPrompt('go')->asText());

    expect($error)->toBe($own);
});

it('leaves a connection error of the app alone when an approval check throws it', function (): void {
    Http::fake(['*' => Http::response(['id' => 'r', 'status' => 'completed', 'model' => 'm', 'output' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'pay', 'arguments' => '{}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
    $own = new ConnectionException('cURL error 7: the app could not reach its own service');

    $error = connectionErrorFrom(fn () => Prism::text()->using('openai', 'm')
        ->withTools([Tool::as('pay')->for('d')->using(fn (): string => 'paid')->requiresApproval(fn () => throw $own)])
        ->withMaxSteps(2)->withPrompt('go')->asText());

    expect($error)->toBe($own);
});

it('keeps the connection error under a passed deadline, without the url', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function () use (&$now) {
        $now = 9.0;

        return Http::failedConnection('cURL error 28: Operation timed out for http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/v1?key=DUMMYKEY')(new Illuminate\Http\Client\Request(new Request('POST', 'http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/v1?key=DUMMYKEY')));
    }]);

    $error = connectionErrorFrom(fn () => Prism::text()->using('openai', 'm')->withClientOptions(['stream_deadline' => 5])->withPrompt('go')->asStream());

    expect($error)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($error->deadlineSeconds)->toBe(5.0)
        ->and($error->elapsedSeconds)->toBe(9.0)
        ->and($error->getPrevious())->toBeInstanceOf(Throwable::class);
    connectionErrorExpect($error->getPrevious(), 'The connection to OpenAI failed (cURL error 28).');
    expect(connectionErrorHolds($error))->toBe([]);
});

it('gives telemetry the replaced error', function (): void {
    config()->set('prism.telemetry.enabled', true);
    $failed = [];
    app('events')->listen(GenerationFailed::class, function (GenerationFailed $event) use (&$failed): void {
        $failed[] = $event->exception;
    });
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect for http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/v1')]);

    connectionErrorFrom(fn () => Prism::text()->using('openai', 'm')->withPrompt('go')->asStream());

    expect($failed)->toHaveCount(1);
    connectionErrorExpect($failed[0], 'The connection to OpenAI failed (cURL error 7).');
});
