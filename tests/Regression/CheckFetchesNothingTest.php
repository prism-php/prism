<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The check before an approved tool runs builds the request and nothing else.
 * An image or document that is only an address is not fetched for it.
 */

const CHECK_IMAGE = 'https://media.example.test/picture.png';
const CHECK_PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

/** An image of the application that counts how often its own bytes are handed out. */
class CheckCountedImage extends Image
{
    public static int $read = 0;

    #[Override]
    public function rawContent(): ?string
    {
        return $this->counted(parent::rawContent(), base64_decode(CHECK_PIXEL));
    }

    #[Override]
    public function base64(): ?string
    {
        return $this->counted(parent::base64(), CHECK_PIXEL);
    }

    private function counted(?string $given, string $bytes): ?string
    {
        self::$read += $given === $bytes ? 1 : 0;

        return $given;
    }
}

/** An address answers with a small image, the provider with one text. */
function checkFakes(): void
{
    Http::swap(new Factory);
    Http::fake([
        'https://media.example.test/*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='), 200, ['Content-Type' => 'image/png']),
        '*' => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'DONE']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]),
    ]);
}

function checkFetched(): int
{
    return Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://media.example.test/'))->count();
}

/** Every handler that resolves approvals. @return iterable<string, array{string, string}> */
function checkHandlers(): iterable
{
    foreach ([
        'Anthropic' => ['Text', 'Structured', 'Stream'],
        'Azure' => ['Text', 'Stream'],
        'DeepSeek' => ['Text', 'Stream'],
        'Gemini' => ['Text', 'Structured', 'Stream'],
        'Groq' => ['Text', 'Stream'],
        'Mistral' => ['Text', 'Structured', 'Stream'],
        'Ollama' => ['Text', 'Stream'],
        'OpenAI' => ['Text', 'Structured', 'Stream', 'ChatCompletions\Text', 'ChatCompletions\Stream'],
        'OpenRouter' => ['Text', 'Structured', 'Stream'],
        'Qwen' => ['Text', 'Stream'],
        'Requesty' => ['Text', 'Structured', 'Stream'],
        'Vertex' => ['Text', 'Structured', 'Stream'],
        'XAI' => ['Text', 'Stream'],
        'Z' => ['Text', 'Stream'],
    ] as $provider => $handlers) {
        foreach ($handlers as $handler) {
            yield "{$provider} {$handler}" => [strtolower($provider), "{$provider}\\Handlers\\{$handler}"];
        }
    }
}

it('fetches no image or document and reports no event while it checks a request', function (string $provider, string $handler): void {
    checkFakes();
    Event::fake();
    $handler = "Prism\\Prism\\Providers\\{$handler}";
    $messages = [
        new UserMessage('Look at these', [Image::fromUrl(CHECK_IMAGE), Document::fromUrl('https://media.example.test/paper.pdf')]),
        new AssistantMessage('', [new ToolCall('call_1', 'look', ['q' => 'x'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'look', ['q' => 'x'], 'found', 'call_1')]),
        new UserMessage('And now?'),
    ];
    $pending = str_ends_with($handler, 'Structured')
        ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
        : Prism::text();
    $request = $pending->using($provider, 'm')->withMessages($messages)->toRequest();

    expect(class_exists($handler))->toBeTrue();

    $thrown = null;

    try {
        ReplayPreflight::check($handler, $request);
    } catch (Throwable $e) {
        $thrown = $e::class;
    }

    // These take no image by its address, and the check says so.
    $refused = in_array($provider, ['gemini', 'vertex', 'ollama'], true) ? PrismException::class : null;

    expect(['requests' => Http::recorded()->count(), 'thrown' => $thrown])->toBe(['requests' => 0, 'thrown' => $refused]);
    Event::assertNothingDispatched();
})->with(checkHandlers(...));

it('neither fetches an address nor hands out the bytes of an image while it checks a request', function (string $provider, string $handler): void {
    checkFakes();
    CheckCountedImage::$read = 0;
    $handler = "Prism\\Prism\\Providers\\{$handler}";
    $pending = str_ends_with($handler, 'Structured')
        ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
        : Prism::text();
    // The address has no type, so reading its type would need its bytes.
    $request = $pending->using($provider, 'm')->withMessages([
        new UserMessage('ONE', [CheckCountedImage::fromRawContent(base64_decode(CHECK_PIXEL), 'image/png')]),
        new UserMessage('TWO', [Image::fromUrl(CHECK_IMAGE)]),
    ])->toRequest();

    try {
        ReplayPreflight::check($handler, $request);
    } catch (PrismException) {
        // Which kinds a provider refuses is another test's subject.
    }

    expect(['fetched' => Http::recorded()->count(), 'read' => CheckCountedImage::$read])->toBe(['fetched' => 0, 'read' => 0]);
})->with(checkHandlers(...));

it('sees the bytes that a request which is sent takes from the same image', function (string $provider, string $format): void {
    checkFakes();
    CheckCountedImage::$read = 0;
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', $format);
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.azure.url', 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');

    try {
        Prism::text()->using($provider, 'm')->withMessages([new UserMessage('ONE', [CheckCountedImage::fromRawContent(base64_decode(CHECK_PIXEL), 'image/png')])])->asText();
    } catch (Throwable) {
        // The made-up reply has one provider's form; what is read here is the request.
    }

    expect(CheckCountedImage::$read)->toBeGreaterThan(0)
        ->and(Http::recorded()->count())->toBe(1)
        ->and(str_replace('\/', '/', (string) Http::recorded()->first()[0]->body()))->toContain(CHECK_PIXEL);
})->with([
    'anthropic' => ['anthropic', 'responses'],
    'azure' => ['azure', 'responses'],
    'deepseek' => ['deepseek', 'responses'],
    'gemini' => ['gemini', 'responses'],
    'groq' => ['groq', 'responses'],
    'mistral' => ['mistral', 'responses'],
    'ollama' => ['ollama', 'responses'],
    'openai, Responses' => ['openai', 'responses'],
    'openai, Chat Completions' => ['openai', 'chat_completions'],
    'openrouter' => ['openrouter', 'responses'],
    'qwen' => ['qwen', 'responses'],
    'requesty' => ['requesty', 'responses'],
    'vertex' => ['vertex', 'responses'],
    'xai' => ['xai', 'responses'],
]);

it('sees a fetch of the address', function (): void {
    checkFakes();
    Image::fromUrl(CHECK_IMAGE)->fetchUrlContent();

    expect(checkFetched())->toBe(1);
});

it('runs no approved tool and fetches nothing when the conversation is refused', function (): void {
    checkFakes();
    config()->set('prism.providers.anthropic.api_key', 'k');
    $runs = 0;
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$runs): string {
        $runs++;

        return 'PAID';
    });
    $pending = Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([
        new UserMessage('GO', [Image::fromUrl(CHECK_IMAGE)]),
        new AssistantMessage('', [new ToolCall('c0', 'other', [])]),
        // The second result answers no call: refused before an approved call runs.
        new ToolResultMessage([new ToolResult('c0', 'other', [], 'FOUND'), new ToolResult('c9', 'other', [], 'LOST')]),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);

    $refusal = null;

    try {
        $pending->asText();
    } catch (PrismException $e) {
        $refusal = [$e::class, method_exists($e, 'code') ? $e->code() : null];
    }

    expect([$refusal, $runs, checkFetched(), Http::recorded()->count()])->toBe([[PrismUnresolvedToolResult::class, 'unresolved_tool_result'], 0, 0, 0]);
});
