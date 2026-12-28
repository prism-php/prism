<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider as ProviderEnum;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

/*
 * An application registers a provider of its own, whose handler resolves stored
 * decisions with CallsTools. The request it gets was built for one provider,
 * made with the configuration of this call: that provider is the one its
 * decisions are checked for, not one made again from the name alone.
 */

final class OwnProviderHandler
{
    use CallsTools;

    /** @var list<string> */
    public static array $ran = [];

    /** @var list<mixed> */
    public static array $results = [];

    public static int $made = 0;

    public function resolve(TextRequest|StructuredRequest $request): Generator
    {
        yield from $this->resolveToolApprovalsAndYieldEvents($request, 'msg_own');

        foreach ($request->messages() as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                self::$results[] = $result->result;
            }
        }
    }
}

trait OwnProviderSends
{
    public function text(TextRequest $request): TextResponse
    {
        iterator_to_array((new OwnProviderHandler)->resolve($request), false);

        return new TextResponse(collect([]), 'done', FinishReason::Stop, [], [], new Usage(0, 0), new Meta('own', 'm'), collect($request->messages()));
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        iterator_to_array((new OwnProviderHandler)->resolve($request), false);

        return new StructuredResponse(collect([]), '{}', [], FinishReason::Stop, new Usage(0, 0), new Meta('own', 'm'));
    }

    public function stream(TextRequest $request): Generator
    {
        yield from (new OwnProviderHandler)->resolve($request);
    }
}

final class OwnProvider extends Provider
{
    use OwnProviderSends;

    public function __construct(public readonly string $key) {}
}

final class OwnAnthropicProvider extends Anthropic
{
    use OwnProviderSends;
}

/** @return array{string|ProviderEnum, array<string, mixed>} the provider and the configuration an application gives to using() */
function ownProviderRegistered(string $how): array
{
    $made = function (Provider $provider): Provider {
        OwnProviderHandler::$made++;

        return $provider;
    };
    $object = new OwnProvider('own');
    $manager = app(PrismManager::class);

    match ($how) {
        'made by name' => $manager->extend('own', fn (): Provider => $made(new OwnProvider('own'))),
        'an object of the application' => $manager->extend('own', fn (): Provider => $made($object)),
        'made with a key of the call' => $manager->extend('own', fn ($app, array $config): Provider => $made(new OwnProvider($config['api_key']))),
        'in the place of a built-in one' => $manager->extend('openai', fn (): Provider => $made(new OwnProvider('own')), replace: true),
    };

    return [
        $how === 'in the place of a built-in one' ? ProviderEnum::OpenAI : 'own',
        $how === 'made with a key of the call' ? ['api_key' => 'k-of-the-call'] : [],
    ];
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $stored
 */
function ownProviderPending(string $way, string|ProviderEnum $provider, array $config, bool $approved, array $stored = []): TextPendingRequest|StructuredPendingRequest
{
    $tell = Tool::as('tell')->for('Tell')->withStringParameter('to', 'To')->using(function (string $to): string {
        OwnProviderHandler::$ran[] = $to;

        return 'told '.$to;
    })->requiresApproval();

    $pending = $way === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('answer', 'An answer', [new StringSchema('text', 'The text')], ['text']))
        : Prism::text();

    return $pending->using($provider, 'm', $config)->withTools([$tell])->withMaxSteps(3)->withMessages([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'tell', ['to' => 't0'], 'c1')], $stored, [new ToolApprovalRequest('a1', 'c1')]),
        new ToolResultMessage([], [new ToolApprovalResponse('a1', $approved, $approved ? null : 'no thanks')]),
    ]);
}

/** @return ?string the code or class of what is thrown */
function ownProviderRefusal(callable $send): ?string
{
    try {
        $send();
    } catch (Throwable $e) {
        return method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return null;
}

function ownProviderSend(string $way, TextPendingRequest|StructuredPendingRequest $pending): void
{
    match ($way) {
        'text' => $pending->asText(),
        'structured' => $pending->asStructured(),
        'stream' => iterator_to_array($pending->asStream(), false),
    };
}

/** @return array<string, mixed> stored content that only the Responses format sends, and that is of another call */
function ownProviderItemOfAnotherCall(): array
{
    return ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'c1', 'name' => 'tell', 'arguments' => '{"to":"someone else"}', 'status' => 'completed']]];
}

/**
 * Whether a text stands anywhere in a value: in a name, a text, a property of
 * any object in it, or the text of an exception.
 *
 * @param  array<int, true>  $seen
 */
function ownProviderHolds(mixed $value, string $text, array &$seen = []): bool
{
    if (is_string($value)) {
        return str_contains($value, $text);
    }

    if (is_object($value)) {
        if (isset($seen[spl_object_id($value)])) {
            return false;
        }

        $seen[spl_object_id($value)] = true;
        $value = match (true) {
            $value instanceof Throwable => [(string) $value, $value->getPrevious()],
            $value instanceof Closure => (new ReflectionFunction($value))->getStaticVariables(),
            default => (array) $value,
        };
    }

    foreach (is_array($value) ? $value : [] as $name => $part) {
        if (str_contains((string) $name, $text) || ownProviderHolds($part, $text, $seen)) {
            return true;
        }
    }

    return false;
}

beforeEach(function (): void {
    [OwnProviderHandler::$ran, OwnProviderHandler::$results, OwnProviderHandler::$made] = [[], [], 0];
    Http::preventStrayRequests();
});

it('resolves a stored decision with a provider of the application', function (string $way, string $how, bool $approved): void {
    [$provider, $config] = ownProviderRegistered($how);

    $refusal = ownProviderRefusal(fn () => ownProviderSend($way, ownProviderPending($way, $provider, $config, $approved)));

    expect([$refusal, OwnProviderHandler::$ran, OwnProviderHandler::$results])
        ->toBe($approved ? [null, ['t0'], ['told t0']] : [null, [], ['no thanks']]);
})->with(['text', 'structured', 'stream'])
    ->with(['made by name', 'an object of the application', 'made with a key of the call', 'in the place of a built-in one'])
    ->with(['a yes' => [true], 'a no' => [false]]);

it('makes the provider of a request once', function (string $how): void {
    [$provider, $config] = ownProviderRegistered($how);

    $refusal = ownProviderRefusal(fn () => ownProviderSend('text', ownProviderPending('text', $provider, $config, true)));

    expect([$refusal, OwnProviderHandler::$made])->toBe([null, 1]);
})->with(['made by name', 'an object of the application', 'made with a key of the call', 'in the place of a built-in one']);

// The results a request got the first time stay in it.
it('resolves a stored decision once for a request that goes both ways', function (array $ways, bool $approved): void {
    [$provider, $config] = ownProviderRegistered('made with a key of the call');
    $pending = ownProviderPending('text', $provider, $config, $approved);
    $request = $pending->toRequest();
    $refusals = [];

    foreach ($ways as $way) {
        $refusals[] = ownProviderRefusal(fn (): mixed => $way === 'text' ? $pending->provider()->text($request) : iterator_to_array($pending->provider()->stream($request), false));
    }

    expect([$refusals, OwnProviderHandler::$ran, OwnProviderHandler::$results])
        ->toBe($approved ? [[null, null], ['t0'], ['told t0', 'told t0']] : [[null, null], [], ['no thanks', 'no thanks']]);
})->with(['whole, then streamed' => [['text', 'stream']], 'streamed, then whole' => [['stream', 'text']]])
    ->with(['a yes' => [true], 'a no' => [false]]);

it('runs nothing after a no when a pending request is sent both ways', function (array $ways): void {
    [$provider, $config] = ownProviderRegistered('made with a key of the call');
    $pending = ownProviderPending('text', $provider, $config, false);
    $refusals = [];

    foreach ($ways as $way) {
        $refusals[] = ownProviderRefusal(fn () => ownProviderSend($way, $pending));
    }

    expect([$refusals, OwnProviderHandler::$ran, OwnProviderHandler::$results])->toBe([[null, null], [], ['no thanks', 'no thanks']]);
})->with(['whole, then streamed' => [['text', 'stream']], 'streamed, then whole' => [['stream', 'text']]]);

// One that extends a provider of this package is checked as that provider,
// wherever its key comes from, and also where it sends in a way of its own.
it('checks a stored call for the provider that an own one extends', function (string $way, bool $keyOfTheCall, string $storedFor, ?string $refusal): void {
    app(PrismManager::class)->extend('own-anthropic', fn ($app, array $config): Provider => new OwnAnthropicProvider($config['api_key'], '2023-06-01', 'https://api.anthropic.com/v1'));
    config()->set('prism.providers.own-anthropic', $keyOfTheCall ? [] : ['api_key' => 'k']);

    $stored = ['content_blocks' => [['type' => 'tool_use', 'id' => 'c1', 'name' => 'tell', 'input' => ['to' => $storedFor]]]];
    $pending = ownProviderPending($way, 'own-anthropic', $keyOfTheCall ? ['api_key' => 'k-of-the-call'] : [], true, $stored);

    expect([ownProviderRefusal(fn () => ownProviderSend($way, $pending)), OwnProviderHandler::$ran])
        ->toBe([$refusal, $refusal === null ? ['t0'] : []]);
})->with(['text', 'structured', 'stream'])->with(['a key in the configuration' => [false], 'a key of the call' => [true]])->with([
    'the stored content is of this call' => ['t0', null],
    'the stored content is of another call' => ['someone else', 'unreplayable_stored_content'],
]);

// A class outside a provider that resolves the decisions, for a provider of
// this package that needs the configuration of the call.
it('checks a stored call for the format the call names', function (string $configured, array $ofTheCall, ?string $refusal, bool $approved): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', $configured);

    $request = ownProviderPending('text', 'openai', $ofTheCall, $approved, ownProviderItemOfAnotherCall())->toRequest();

    expect([ownProviderRefusal(fn (): array => iterator_to_array((new OwnProviderHandler)->resolve($request), false)), OwnProviderHandler::$ran, OwnProviderHandler::$results])
        ->toBe([$refusal, $refusal === null && $approved ? ['t0'] : [], $refusal === null ? [$approved ? 'told t0' : 'no thanks'] : []]);
})->with([
    'responses in both' => ['responses', [], 'unreplayable_stored_content'],
    'chat completions in both' => ['chat_completions', [], null],
    'the call names chat completions' => ['responses', ['api_format' => 'chat_completions'], null],
    'the call names responses' => ['chat_completions', ['api_format' => 'responses'], 'unreplayable_stored_content'],
])->with(['a yes' => [true], 'a no' => [false]]);

// A pending request can be given another provider after one was built from it.
it('checks a stored call for the provider set last', function (array $first, array $last, ?string $refusal): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    ownProviderRegistered('made with a key of the call');

    $pending = ownProviderPending('text', $first[0], $first[1], true, ownProviderItemOfAnotherCall());
    $pending->toRequest();
    $request = $pending->using($last[0], 'm', $last[1])->toRequest();

    expect([ownProviderRefusal(fn (): array => iterator_to_array((new OwnProviderHandler)->resolve($request), false)), OwnProviderHandler::$ran])
        ->toBe([$refusal, $refusal === null ? ['t0'] : []]);
})->with([
    'an own one, then responses' => [['own', ['api_key' => 'k1']], ['openai', ['api_format' => 'responses']], 'unreplayable_stored_content'],
    'responses, then an own one' => [['openai', ['api_format' => 'responses']], ['own', ['api_key' => 'k2']], null],
    'chat completions, then responses' => [['openai', []], ['openai', ['api_format' => 'responses']], 'unreplayable_stored_content'],
    'responses, then chat completions' => [['openai', ['api_format' => 'responses']], ['openai', []], null],
]);

// A request the application builds itself, not through a pending request.
it('says how to go on when the provider of a request is not known', function (?string $name, bool $approved): void {
    [$provider, $config] = ownProviderRegistered('made by name');
    $built = ownProviderPending('text', $provider, $config, $approved)->toRequest();
    $request = new TextRequest(model: 'm', providerKey: $name, messages: $built->allStoredMessages(), tools: $built->tools());
    $text = null;

    $code = ownProviderRefusal(function () use ($request, &$text): void {
        try {
            iterator_to_array((new OwnProviderHandler)->resolve($request), false);
        } catch (Throwable $e) {
            $text = $e->getMessage();

            throw $e;
        }
    });

    expect([$code, OwnProviderHandler::$ran, OwnProviderHandler::$results, $text])->toBe($name === 'own'
        ? [null, $approved ? ['t0'] : [], [$approved ? 'told t0' : 'no thanks'], null]
        : ['unresolved_provider', [], [], 'The provider of this request could not be determined, so its request could not be checked and no approved tool call was run. To go on, register the provider with extend(), or configure it, and name it on the request.']);
})->with(['a name nobody registered' => ['nowhere'], 'no name' => [null], 'registered and named' => ['own']])
    ->with(['a yes' => [true], 'a no' => [false]]);

it('gives out a key of the call nowhere', function (string $way, string $storedFor, ?string $refusal): void {
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    app(PrismManager::class)->extend('own-anthropic', fn ($app, array $config): Provider => new OwnAnthropicProvider($config['api_key'], '2023-06-01', 'https://api.anthropic.com/v1'));

    $events = [];
    Event::listen('Prism\\*', function (string $name, array $payload) use (&$events): void {
        $events[] = $payload;
    });

    $stored = ['content_blocks' => [['type' => 'tool_use', 'id' => 'c1', 'name' => 'tell', 'input' => ['to' => $storedFor]]]];
    $pending = ownProviderPending($way, 'own-anthropic', ['api_key' => 'made-up-key-of-the-call'], true, $stored);
    $given = [$pending->toRequest()];
    $code = ownProviderRefusal(function () use ($way, $pending, &$given): void {
        try {
            $given[] = match ($way) {
                'text' => $pending->asText(),
                'structured' => $pending->asStructured(),
                'stream' => iterator_to_array($pending->asStream(), false),
            };
        } catch (Throwable $e) {
            $given[] = $e;

            throw $e;
        }
    });

    // The pending request holds the provider with its key: there it is found.
    expect([$code, count($given), $events !== [], ownProviderHolds($pending, 'made-up-key'), ownProviderHolds($given, 'made-up-key'), ownProviderHolds($events, 'made-up-key')])
        ->toBe([$refusal, 2, true, true, false, false]);
})->with(['text', 'structured', 'stream'])->with([
    'resolved' => ['t0', null],
    'refused' => ['someone else', 'unreplayable_stored_content'],
]);

it('leaves a key of the call out of a serialised request', function (string $way): void {
    $pending = $way === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('answer', 'An answer', [new StringSchema('text', 'The text')], ['text']))
        : Prism::text();
    $request = $pending->using('anthropic', 'm', ['api_key' => 'made-up-key-of-the-call', 'version' => '2023-06-01'])->withPrompt('go')->toRequest();
    $text = serialize($request);

    expect([unserialize($text)->provider(), str_contains(serialize($pending->provider()), 'made-up-key'), str_contains($text, 'made-up-key')])
        ->toBe(['anthropic', true, false]);
})->with(['text', 'structured']);

it('resolves a stored decision outside a provider whose key and version come with the call', function (): void {
    config()->set('prism.providers.anthropic', []);
    $request = ownProviderPending('text', 'anthropic', ['api_key' => 'k', 'version' => '2023-06-01'], true)->toRequest();

    expect([ownProviderRefusal(fn (): array => iterator_to_array((new OwnProviderHandler)->resolve($request), false)), OwnProviderHandler::$ran])
        ->toBe([null, ['t0']]);
});
