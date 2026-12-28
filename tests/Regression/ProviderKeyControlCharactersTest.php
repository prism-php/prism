<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;

/*
 * A key goes into a request header. Whitespace around it is no part of the
 * key, and one with a control character inside that a header does not take is
 * refused before a request is built. The refusal does not hold the key.
 */

const CONTROL_KEY_MARK = 'dummy-key-mark';

/** Holds the headers PHP's own https stream is opened with; opens nothing. */
class ControlKeyHttpsStream
{
    /** @var list<string> */
    public static array $headers = [];

    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$headers[] = (string) (stream_context_get_options($this->context)['http']['header'] ?? '');

        return false;
    }
}

/**
 * Every provider folder of the package.
 *
 * @return array<string, array{0: string}>
 */
function controlKeyProviders(): array
{
    $names = [];

    foreach (glob(dirname(__DIR__, 2).'/src/Providers/*', GLOB_ONLYDIR) ?: [] as $folder) {
        $class = basename($folder);

        if (is_file("{$folder}/{$class}.php")) {
            $names[strtolower($class)] = [strtolower($class)];
        }
    }

    return $names;
}

/** @param array<string, mixed> $overrides */
function controlKeySend(string $provider, #[SensitiveParameter] array $overrides = [], bool $stream = false): ?Throwable
{
    $kind = str_replace('own-', '', $provider);
    $model = $kind === 'perplexity' ? 'sonar' : 'm';
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        match (true) {
            $stream => iterator_count(Prism::text()->using($provider, $model, $overrides)->withPrompt('go')->asStream()),
            $kind === 'voyageai' => Prism::embeddings()->using($provider, $model, $overrides)->fromInput('go')->asEmbeddings(),
            $kind === 'elevenlabs' => Prism::audio()->using($provider, $model, $overrides)->withInput('go')->withVoice('v')->asAudio(),
            default => Prism::text()->using($provider, $model, $overrides)->withPrompt('go')->asText(),
        };
    } catch (Throwable $error) {
        return $error;
    }

    return null;
}

function controlKeyRefused(?Throwable $error, string $field): void
{
    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($error->getMessage())->toBe("That is not a valid provider {$field}: it must not contain control characters.");

    for (; $error instanceof Throwable; $error = $error->getPrevious()) {
        expect($error->getMessage())->not->toContain(CONTROL_KEY_MARK)
            ->and($error->getTraceAsString())->not->toContain(substr(CONTROL_KEY_MARK, 0, 9));

        // Every text the arguments of the trace hold, at any depth of their lists.
        $texts = [];
        $frames = $error->getTrace();
        array_walk_recursive($frames, function (mixed $value) use (&$texts): void {
            $texts[] = is_string($value) ? $value : '';
        });

        expect(array_filter($error->getTrace(), fn (array $frame): bool => array_key_exists('args', $frame)))->not->toBe([])
            ->and(array_values(array_filter($texts, fn (string $text): bool => str_contains($text, substr(CONTROL_KEY_MARK, 0, 9)))))->toBe([]);
    }
}

function controlKeyAzureStream(string $provider = 'azure'): ?Throwable
{
    ControlKeyHttpsStream::$headers = [];
    stream_wrapper_unregister('https');
    stream_wrapper_register('https', ControlKeyHttpsStream::class);
    $reporting = error_reporting(E_ALL & ~E_WARNING);

    try {
        return controlKeySend($provider, stream: true);
    } finally {
        error_reporting($reporting);
        stream_wrapper_restore('https');
    }
}

/** An app's own provider: it sets its header itself, and has methods of its own by these names. */
class ControlKeyAppProvider extends Provider
{
    use InitializesClient;

    public function __construct(#[SensitiveParameter] public readonly string $apiKey) {}

    #[Override]
    public function text(Request $request): Response
    {
        $this->baseClient()->withHeaders(['x-own-key' => $this->apiKey])->post('https://offline.invalid/own', ['a' => 1]);

        throw new LogicException('stop');
    }

    public function headerKey(int $size): int
    {
        return $size;
    }

    public function clean(): bool
    {
        return true;
    }
}

/**
 * Registers the provider's own class, constructed by the app with this key,
 * under the name it returns.
 */
function controlKeyOwnInstance(string $provider, string $key): string
{
    $built = app('prism-manager')->resolve($provider, [$provider === 'vertex' ? 'access_token' : 'api_key' => 'k']);
    $class = new ReflectionClass($built);
    $arguments = [];

    foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
        $name = $parameter->getName();
        $arguments[$name] = in_array($name, ['apiKey', 'accessToken'], true) ? $key : $class->getProperty($name)->getValue($built);
    }

    $own = $class->newInstanceArgs($arguments);
    app('prism-manager')->extend("own-{$provider}", fn (): object => $own);

    return "own-{$provider}";
}

beforeEach(function (): void {
    config()->set('prism.providers.azure.url', 'https://offline.invalid/openai/v1');
    config()->set('prism.providers.vertex.project_id', 'p');
    // Off, an error holds its arguments, and this file reads them too.
    $this->ignoreArguments = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArguments);
});

it('refuses a key with a line break inside', function (string $provider, bool $perCall): void {
    $field = $provider === 'vertex' ? 'access_token' : 'api_key';
    config()->set("prism.providers.{$provider}.{$field}", $perCall ? 'k' : CONTROL_KEY_MARK."\nx");

    controlKeyRefused(controlKeySend($provider, $perCall ? [$field => CONTROL_KEY_MARK."\nx"] : []), $field);
})->with(controlKeyProviders())->with(['configured' => [false], 'per call' => [true]]);

it('refuses the key of an openai-compatible entry with a line break inside', function (bool $perCall): void {
    config()->set('prism.providers.local', ['driver' => 'openai-compatible', 'url' => 'https://offline.invalid/v1', 'api_key' => $perCall ? 'k' : CONTROL_KEY_MARK."\nx"]);

    controlKeyRefused(controlKeySend('local', $perCall ? ['api_key' => CONTROL_KEY_MARK."\nx"] : []), 'api_key');
})->with(['configured' => [false], 'per call' => [true]]);

it('refuses a key with another control character inside', function (string $character): void {
    config()->set('prism.providers.openai.api_key', CONTROL_KEY_MARK.$character.'x');

    controlKeyRefused(controlKeySend('openai'), 'api_key');
})->with(['carriage return' => ["\r"], 'null' => ["\0"], 'escape' => ["\x1B"], 'delete' => ["\x7F"]]);

it('opens no stream of Azure with a key that has a line break inside', function (): void {
    config()->set('prism.providers.azure.api_key', CONTROL_KEY_MARK."\r\nX-Added: 1");
    $error = controlKeyAzureStream();

    expect(ControlKeyHttpsStream::$headers)->toBe([]);
    controlKeyRefused($error, 'api_key');
});

dataset('keys that are accepted', [
    'line break at the end' => [CONTROL_KEY_MARK."\n", CONTROL_KEY_MARK],
    'carriage return and line break at the end' => [CONTROL_KEY_MARK."\r\n", CONTROL_KEY_MARK],
    'space at the end' => [CONTROL_KEY_MARK.' ', CONTROL_KEY_MARK],
    'line break at the start' => ["\n".CONTROL_KEY_MARK, CONTROL_KEY_MARK],
    'tab inside' => [CONTROL_KEY_MARK."\tx", CONTROL_KEY_MARK."\tx"],
    'letter of two bytes' => [CONTROL_KEY_MARK."\u{E9}x", CONTROL_KEY_MARK."\u{E9}x"],
    'letter outside Latin-1' => [CONTROL_KEY_MARK."\u{142}x", CONTROL_KEY_MARK."\u{142}x"],
    'single byte above 0x7F' => [CONTROL_KEY_MARK."\xE9x", CONTROL_KEY_MARK."\xE9x"],
]);

it('sends a key without the whitespace around it', function (string $provider, string $key, string $sent): void {
    config()->set("prism.providers.{$provider}.".($provider === 'vertex' ? 'access_token' : 'api_key'), $key);
    controlKeySend($provider);

    expect(Http::recorded())->not->toBeEmpty();
    $headers = array_merge(...array_values(Http::recorded()[0][0]->headers()));

    expect(array_values(array_filter($headers, fn (string $value): bool => str_contains($value, CONTROL_KEY_MARK))))
        ->toBe([in_array($provider, ['anthropic', 'azure', 'elevenlabs', 'gemini'], true) ? $sent : "Bearer {$sent}"]);
})->with(controlKeyProviders())->with('keys that are accepted');

it('sends the key of an openai-compatible entry without the whitespace around it', function (string $key, string $sent): void {
    config()->set('prism.providers.local', ['driver' => 'openai-compatible', 'url' => 'https://offline.invalid/v1', 'api_key' => $key]);
    controlKeySend('local');

    expect(Http::recorded()[0][0]->header('Authorization'))->toBe(["Bearer {$sent}"]);
})->with('keys that are accepted');

it('opens the stream of Azure with a key without the whitespace around it', function (string $key, string $sent): void {
    config()->set('prism.providers.azure.api_key', $key);
    controlKeyAzureStream();

    expect(ControlKeyHttpsStream::$headers)->toBe([implode("\r\n", ['Content-Type: application/json', "api-key: {$sent}", 'Accept: text/event-stream'])]);
})->with('keys that are accepted');

it('does not read a configured key that a url of the call leaves behind', function (): void {
    config()->set('prism.providers.openai.api_key', CONTROL_KEY_MARK."\nx");
    controlKeySend('openai', ['url' => 'https://elsewhere.invalid/v1']);

    Http::assertSentCount(1);
    expect(Http::recorded()[0][0]->hasHeader('Authorization'))->toBeFalse();
});

it('hands a custom provider its key as configured', function (): void {
    $key = "-----BEGIN KEY-----\n".CONTROL_KEY_MARK."\n-----END KEY-----";
    config()->set('prism.providers.own', ['api_key' => $key]);
    $given = null;
    app('prism-manager')->extend('own', function ($app, array $config) use (&$given): never {
        $given = $config['api_key'];

        throw new LogicException('stop');
    });

    controlKeySend('own');

    expect($given)->toBe($key);
});

it('refuses a key with a line break inside for a provider the app constructs', function (string $provider): void {
    $name = controlKeyOwnInstance($provider, CONTROL_KEY_MARK."\nx");

    controlKeyRefused(controlKeySend($name), $provider === 'vertex' ? 'access_token' : 'api_key');
})->with(controlKeyProviders());

it('sends a key without the line break at its end for a provider the app constructs', function (string $provider): void {
    controlKeySend(controlKeyOwnInstance($provider, CONTROL_KEY_MARK."\n"));

    expect(Http::recorded())->not->toBeEmpty();
    $headers = array_merge(...array_values(Http::recorded()[0][0]->headers()));

    expect(array_values(array_filter($headers, fn (string $value): bool => str_contains($value, CONTROL_KEY_MARK))))
        ->toBe([in_array($provider, ['anthropic', 'azure', 'elevenlabs', 'gemini'], true) ? CONTROL_KEY_MARK : 'Bearer '.CONTROL_KEY_MARK]);
})->with(controlKeyProviders());

it('opens the stream of an Azure provider the app constructs with a key without the whitespace around it', function (string $key, string $sent): void {
    controlKeyAzureStream(controlKeyOwnInstance('azure', $key));

    expect(ControlKeyHttpsStream::$headers)->toBe([implode("\r\n", ['Content-Type: application/json', "api-key: {$sent}", 'Accept: text/event-stream'])]);
})->with('keys that are accepted');

it('opens no stream of an Azure provider the app constructs with a key that has a line break inside', function (): void {
    $error = controlKeyAzureStream(controlKeyOwnInstance('azure', CONTROL_KEY_MARK."\r\nX-Added: 1"));

    expect(ControlKeyHttpsStream::$headers)->toBe([]);
    controlKeyRefused($error, 'api_key');
});

it('sends a key of nothing but whitespace as one that names nothing', function (string $provider, bool $own, string $key): void {
    config()->set("prism.providers.{$provider}.".($provider === 'vertex' ? 'access_token' : 'api_key'), $key);
    controlKeySend($own ? controlKeyOwnInstance($provider, $key) : $provider);

    $header = ['anthropic' => 'x-api-key', 'azure' => 'api-key', 'elevenlabs' => 'xi-api-key', 'gemini' => 'x-goog-api-key'][$provider] ?? 'Authorization';

    expect(Http::recorded())->not->toBeEmpty()
        ->and(Http::recorded()[0][0]->header($header))->toBe([$header === 'Authorization' ? 'Bearer' : '']);
})->with(controlKeyProviders())->with(['configured' => [false], 'constructed by the app' => [true]])->with(['a space' => [' '], 'a line break' => ["\n"]]);

it('sends the key of an app\'s own provider class unchanged', function (string $key): void {
    app('prism-manager')->extend('own', fn (): Provider => new ControlKeyAppProvider($key));
    controlKeySend('own');

    Http::assertSentCount(1);
    expect(Http::recorded()[0][0]->header('x-own-key'))->toBe([$key]);
})->with(['plain' => [CONTROL_KEY_MARK], 'with a tab inside' => [CONTROL_KEY_MARK."\tx"], 'with a letter outside Latin-1' => [CONTROL_KEY_MARK."\u{142}x"]]);

it('puts a key into a header only through the check, in every file of a provider', function (): void {
    $unchecked = [];
    $checked = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src/Providers', FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach (file((string) $file) ?: [] as $number => $line) {
            $checked += preg_match_all('/ProviderKey::clean\(\$this->(provider->)?(apiKey|accessToken)\b/', $line);
            $rest = preg_replace('/ProviderKey::clean\(\$this->(provider->)?(apiKey|accessToken)\b|when\(\(bool\) \$this->apiKey,/', '', $line);

            if (preg_match('/(=>|with\w*\(|\.) *\$this->(provider->)?(apiKey|accessToken)\b|when\(\$this->apiKey/', (string) $rest) === 1) {
                $unchecked[] = basename((string) $file).':'.($number + 1);
            }
        }
    }

    expect($unchecked)->toBe([])
        ->and($checked)->toBeGreaterThanOrEqual(count(controlKeyProviders()));
});
