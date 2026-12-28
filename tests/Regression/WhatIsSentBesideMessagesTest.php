<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

// Before an approved tool runs, what a provider sends beside messages and
// system prompts has to be writable as JSON too. What it does not send does
// not keep the tool from running.

const BESIDE_PROVIDERS = ['azure', 'deepseek', 'gemini', 'groq', 'mistral', 'ollama', 'openrouter', 'qwen', 'requesty', 'vertex', 'xai', 'z'];
const BESIDE_STRUCTURED = ['gemini', 'mistral', 'openrouter', 'requesty', 'vertex'];
const BESIDE_OPTIONS = [
    'reasoning_effort', 'reasoning.effort', 'verbosity', 'text_verbosity', 'store', 'thinkingConfig', 'thinkingBudget', 'thinkingLevel',
    'includeThoughts', 'safetySettings', 'serviceTier', 'cachedContentName', 'thinking', 'keep_alive', 'other',
];

/** A provider of an application, which sends in a format of its own. */
class BesideOwnProvider extends Provider
{
    use CallsTools;

    public static int $sent = 0;

    public function text(TextRequest $request): TextResponse
    {
        $this->resolveToolApprovals($request);
        self::$sent++;

        return new TextResponse(collect([]), 'done', FinishReason::Stop, [], [], new Usage(0, 0), new Meta('own', 'm'), collect($request->messages()));
    }
}

/** One reply that ends the conversation. */
function besideReply(string $provider, bool $stream): string
{
    $text = '{"a":"done"}';

    if ($provider === 'ollama') {
        return json_encode(['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => $text], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if ($provider === 'gemini' || $provider === 'vertex') {
        $body = json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);

        return $stream ? "data: {$body}\n\n" : $body;
    }

    $qwen = $provider === 'qwen';
    $said = ['role' => 'assistant', 'content' => $text];
    $wrap = fn (string $key, array $message, ?string $finish): string => (string) json_encode($qwen
        ? ['output' => ['choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, $key => $message, 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

    return $stream
        ? 'data: '.$wrap('delta', $said, null)."\n\ndata: ".$wrap('delta', ['content' => ''], 'stop')."\n\n".($qwen ? '' : "data: [DONE]\n\n")
        : $wrap('message', $said, 'stop');
}

/** Collects the body of every request that goes out. @return ArrayObject<int, string> */
function besideServer(string $provider, bool $stream): ArrayObject
{
    foreach (BESIDE_PROVIDERS as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');

    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $provider, $stream) {
        $bodies[] = $request->body();

        return Http::response(besideReply($provider, $stream), 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });

    return $bodies;
}

/** @param  list<string>  $names  @return array<string, mixed> options of these names, each with this value */
function besideOptions(array $names, mixed $value): array
{
    $options = [];

    foreach ($names as $name) {
        data_set($options, $name, $value);

        // Sent only beside a budget or a level.
        if ($name === 'includeThoughts') {
            $options += ['thinkingBudget' => 1];
        }
    }

    return $options;
}

/**
 * Sends one conversation with an approved call once for each of `$values`,
 * which stand at `$places`.
 *
 * @param  list<string>  $places
 * @return array{ran: int, sent: int, codes: list<?string>, first: string}
 */
function besidePlay(string $provider, string $way, array $places, array $values, bool $approved = true): array
{
    $bodies = besideServer($provider, $way === 'streamed');
    $ran = new ArrayObject;
    $codes = [];

    foreach ($values as $value) {
        $at = fn (string $place, mixed $usual): mixed => in_array($place, $places, true) ? $value : $usual;
        $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran): string {
            $ran[] = $to;

            return "paid {$to}";
        });
        $other = Tool::as($at('the name of a tool', 'find'))->for($at('the description of a tool', 'f'))
            ->withStringParameter($at('the name of a parameter', 'q'), 'q')->using(fn (): string => 'found');
        $request = $way === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema($at('the name of the schema', 'a'), $at('the description of the schema', 'A'), [new StringSchema($at('the name of a field', 'a'), 'A')], ['a']))
            : Prism::text();
        $request = $request->using($provider, $at('the model', 'm'))->withTools([$pay, $other])->withMaxSteps(3)->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'call_1')]),
            new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $approved, $approved ? null : 'no')]),
        ]);

        if (in_array('the tool choice', $places, true)) {
            $request->withToolChoice($value);
        }

        if (in_array('the temperature', $places, true)) {
            $request->usingTemperature($value);
        }

        if (in_array('top_p', $places, true)) {
            $request->usingTopP($value);
        }

        $type = $at('the type of a provider tool', 'google_search');
        $inside = $at('an option of a provider tool', null);

        if ($type !== 'google_search' || $inside !== null) {
            $request->withProviderTools([new ProviderTool($type, null, $inside === null ? [] : ['x' => $inside])]);
        }

        $options = besideOptions(array_values(array_map(fn (string $place): string => substr($place, 7), array_filter($places, fn (string $place): bool => str_starts_with($place, 'option ')))), $value);

        if (in_array('the name in an option', $places, true)) {
            $options['other'] = [$value => 1];
        }

        try {
            match ($way) {
                'whole' => $request->withProviderOptions($options)->asText(),
                'streamed' => iterator_to_array($request->withProviderOptions($options)->asStream(), false),
                'structured' => $request->withProviderOptions($options)->asStructured(),
            };
            $codes[] = null;
        } catch (Throwable $exception) {
            $codes[] = method_exists($exception, 'code') ? $exception->code() : class_basename($exception);
        }
    }

    return ['ran' => count($ran), 'sent' => count($bodies), 'codes' => $codes, 'first' => $bodies[0] ?? ''];
}

/** @param  list<?string>  $codes */
function besideIs(array $seen, int $ran, int $sent, array $codes): void
{
    expect([$seen['ran'], $seen['sent'], $seen['codes']])->toBe([$ran, $sent, $codes], "ran {$seen['ran']}, sent {$seen['sent']}, ".json_encode($seen['codes']));

    if ($ran === 1) {
        expect($seen['first'])->toContain('paid Bob');
    }
}

/** Each value a provider sends, by the way it is sent. @return iterable<string, array{string, string, string}> */
function besidePlaces(): iterable
{
    $all = ['deepseek', 'ollama', 'openrouter', 'requesty'];

    foreach (BESIDE_PROVIDERS as $provider) {
        $places = [
            ...(in_array($provider, ['azure', 'gemini', 'vertex'], true) ? [] : ['the model']),
            'the name of a tool', 'the description of a tool', 'the name of a parameter',
            // Qwen takes no name of a tool there.
            ...(in_array($provider, ['ollama', 'qwen'], true) ? [] : ['the tool choice']),
            'the temperature', 'top_p',
            ...(in_array($provider, $all, true) ? ['option other', 'the name in an option'] : []),
            ...match ($provider) {
                'azure' => ['option reasoning_effort', 'option reasoning.effort', 'option verbosity', 'option text_verbosity', 'option store'],
                'mistral' => ['option reasoning_effort'],
                'gemini', 'vertex' => [
                    'option thinkingConfig', 'option thinkingBudget', 'option thinkingLevel', 'option includeThoughts', 'option safetySettings', 'option cachedContentName',
                    ...($provider === 'gemini' ? ['option serviceTier'] : []), 'the type of a provider tool', 'an option of a provider tool',
                ],
                default => [],
            },
        ];

        foreach ($places as $place) {
            yield "{$provider}, whole, {$place}" => [$provider, 'whole', $place];
        }
    }

    foreach (BESIDE_STRUCTURED as $provider) {
        foreach (['the description of the schema', 'the name of a field', ...(in_array($provider, ['gemini', 'vertex'], true) ? [] : ['the name of the schema'])] as $place) {
            yield "{$provider}, structured, {$place}" => [$provider, 'structured', $place];
        }
    }
}

/** @return iterable<string, array{string, string}> */
function besideWays(): iterable
{
    foreach (BESIDE_PROVIDERS as $provider) {
        foreach (['whole', 'streamed', ...(in_array($provider, BESIDE_STRUCTURED, true) ? ['structured'] : [])] as $way) {
            yield "{$provider}, {$way}" => [$provider, $way];
        }
    }
}

it('runs no approved tool when a value that is sent beside the messages cannot be written', function (string $provider, string $way, string $place): void {
    $value = match ($place) {
        'the temperature' => INF,
        'top_p' => NAN,
        default => "caf\xE9",
    };

    besideIs(besidePlay($provider, $way, [$place], [$value]), 0, 0, ['unwritable_request']);
})->with(besidePlaces(...));

// Mistral sends a structured request with tools first and with the schema then.
it('runs an approved tool once when the request was refused, corrected and sent again', function (string $provider, string $way): void {
    $place = $way === 'structured' ? 'the description of the schema' : 'the description of a tool';

    besideIs(besidePlay($provider, $way, [$place], ["caf\xE9", 'café']), 1, $provider === 'mistral' && $way === 'structured' ? 2 : 1, ['unwritable_request', null]);
})->with(besideWays(...));

it('runs an approved tool once when every value beside the messages can be written', function (string $provider): void {
    $places = ['the model', 'the name of a tool', 'the description of a tool', 'the name of a parameter', ...array_map(fn (string $name): string => "option {$name}", BESIDE_OPTIONS)];

    besideIs(besidePlay($provider, 'whole', $places, ['café']), 1, 1, [null]);
})->with(BESIDE_PROVIDERS);

it('runs an approved tool once beside an option that is not sent and cannot be written', function (string $provider, array $sent): void {
    $places = array_map(fn (string $name): string => "option {$name}", array_values(array_diff(BESIDE_OPTIONS, $sent)));

    besideIs(besidePlay($provider, 'whole', $places, ["caf\xE9"]), 1, 1, [null]);
})->with([
    'azure' => ['azure', ['reasoning_effort', 'reasoning.effort', 'verbosity', 'text_verbosity', 'store']],
    'gemini' => ['gemini', ['thinkingConfig', 'thinkingBudget', 'thinkingLevel', 'includeThoughts', 'safetySettings', 'serviceTier', 'cachedContentName']],
    'vertex' => ['vertex', ['thinkingConfig', 'thinkingBudget', 'thinkingLevel', 'includeThoughts', 'safetySettings', 'cachedContentName']],
    'groq' => ['groq', []], 'mistral' => ['mistral', ['reasoning_effort']], 'qwen' => ['qwen', []], 'xai' => ['xai', []], 'z' => ['z', []],
]);

// Read from the bodies: a handler that sends one option more, or one less,
// fails here until the list follows it.
it('names exactly the options that a provider sends', function (string $provider, string $way): void {
    $bodies = besideServer($provider, $way === 'streamed');
    $found = [];

    foreach (BESIDE_OPTIONS as $name) {
        $request = ($way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a'])) : Prism::text())
            ->using($provider, 'm')->withMessages([new UserMessage('go')])->withProviderOptions(besideOptions([$name], 'MARKED'));
        $before = count($bodies);

        match ($way) {
            'whole' => $request->asText(),
            'streamed' => iterator_to_array($request->asStream(), false),
            'structured' => $request->asStructured(),
        };

        expect(count($bodies))->toBe($before + 1, $name);

        if (str_contains((string) $bodies[$before], 'MARKED')) {
            $found[] = $name;
        }
    }

    $classes = array_combine(array_map(strtolower(...), ReplayPreflight::MESSAGES_ONLY), ReplayPreflight::MESSAGES_ONLY);
    $named = ReplayPreflight::OPTIONS_SENT[$classes[$provider]] ?? BESIDE_OPTIONS;

    // The streams of these two set this one themselves.
    if ($way === 'streamed' && in_array($provider, ['gemini', 'vertex'], true)) {
        $named = array_diff($named, ['includeThoughts']);
    }

    expect($found)->toEqualCanonicalizing(array_values($named), (string) json_encode($found))
        ->and(array_keys(ReplayPreflight::OPTIONS_SENT))->toBe(ReplayPreflight::MESSAGES_ONLY);
})->with(besideWays(...));

it('fails as it always has where no approved tool runs', function (string $provider): void {
    besideIs(besidePlay($provider, 'whole', ['the description of a tool'], ["caf\xE9"], approved: false), 0, 0, ['InvalidArgumentException']);
})->with(['deepseek', 'gemini', 'groq', 'ollama']);

it('leaves the request of a custom provider to that provider', function (string $place): void {
    app(PrismManager::class)->extend('own', fn (): Provider => new BesideOwnProvider);
    BesideOwnProvider::$sent = 0;
    $seen = besidePlay('own', 'whole', [$place], ["caf\xE9"]);

    expect([$seen['ran'], BesideOwnProvider::$sent, $seen['codes']])->toBe([1, 1, [null]], (string) json_encode($seen['codes']));
})->with(['the model', 'the description of a tool', 'option other']);
