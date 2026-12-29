<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Events\Telemetry\GenerationCompleted;
use Prism\Prism\Events\Telemetry\StepCompleted;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\ValueObjects\Artifact;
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
 * The check run before a tool executes builds the provider's request and
 * nothing else: whatever the conversation holds (remote images and documents,
 * tool result artifacts), it fetches nothing, sends nothing and dispatches no
 * event, for every handler that resolves approvals.
 */

dataset('replay preflight handlers', function (): array {
    $handlers = [];

    foreach ([
        'anthropic' => ['Anthropic', ['Text', 'Structured', 'Stream']],
        'azure' => ['Azure', ['Text', 'Stream']],
        'deepseek' => ['DeepSeek', ['Text', 'Stream']],
        'gemini' => ['Gemini', ['Text', 'Structured', 'Stream']],
        'groq' => ['Groq', ['Text', 'Stream']],
        'mistral' => ['Mistral', ['Text', 'Structured', 'Stream']],
        'ollama' => ['Ollama', ['Text', 'Stream']],
        'openai' => ['OpenAI', ['Text', 'Structured', 'Stream', 'ChatCompletions\\Text', 'ChatCompletions\\Stream']],
        'openrouter' => ['OpenRouter', ['Text', 'Structured', 'Stream']],
        'qwen' => ['Qwen', ['Text', 'Stream']],
        'requesty' => ['Requesty', ['Text', 'Structured', 'Stream']],
        'vertex' => ['Vertex', ['Text', 'Structured', 'Stream']],
        'xai' => ['XAI', ['Text', 'Stream']],
        'z' => ['Z', ['Text', 'Stream']],
    ] as $provider => [$namespace, $classes]) {
        foreach ($classes as $class) {
            $handler = "Prism\\Prism\\Providers\\{$namespace}\\Handlers\\{$class}";
            $handlers["{$provider} {$class}"] = [$provider, $handler];
        }
    }

    return $handlers;
});

it('fetches, sends and dispatches nothing while it checks a request', function (string $provider, string $handler): void {
    expect(class_exists($handler))->toBeTrue();

    Http::fake();
    Http::preventStrayRequests();
    Event::fake();

    $messages = [
        new UserMessage('Look at these', [
            Image::fromUrl('https://media.example.test/picture.png'),
            Document::fromUrl('https://media.example.test/paper.pdf'),
        ]),
        new AssistantMessage('', [new ToolCall('call_1', 'lookup', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'x'], 'found', null, [
            new Artifact(base64_encode('png-bytes'), 'image/png'),
        ])]),
        new UserMessage('And now?'),
    ];

    $request = str_ends_with($handler, '\\Structured')
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))->withMessages($messages)->toRequest()
        : Prism::text()->using($provider, 'm')->withMessages($messages)->toRequest();

    $refusal = null;

    try {
        ReplayPreflight::check($handler, $request);
    } catch (PrismException $e) {
        $refusal = $e->getMessage();
    }

    // These take media only as bytes. A URL is never fetched for them, so the
    // check refuses the request and says what the app has to call.
    if (in_array($provider, ['gemini', 'vertex', 'ollama'], true)) {
        expect($refusal)->toContain("provider needs this media's bytes, and it was built from a URL.")
            ->toEndWith('call fetchUrlContent() on the media before sending it.');
    } else {
        expect($refusal)->toBeNull();
    }

    expect(Http::recorded())->toHaveCount(0);
    Event::assertNothingDispatched();
})->with('replay preflight handlers');

it('runs no approved tool when an attachment it needs as bytes was never fetched', function (string $provider): void {
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    Http::fake();
    Http::preventStrayRequests();
    $ran = 0;

    $tool = Tool::as('gate_x')->for('Gate')->withStringParameter('token', 'Token')->requiresApproval()
        ->using(function (string $token) use (&$ran): string {
            $ran++;

            return 'ran:'.$token;
        });

    $pending = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages([
        new UserMessage('Look at this', [Image::fromUrl('https://media.example.test/picture.png')]),
        new AssistantMessage('', [new ToolCall('call_1', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_1', 'call_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);

    $refusal = null;

    try {
        $pending->asText();
    } catch (PrismException $e) {
        $refusal = $e->getMessage();
    }

    expect($refusal)->toContain("provider needs this media's bytes, and it was built from a URL.")
        ->and($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(0);
})->with(['gemini', 'vertex', 'ollama']);

it('runs no tool, reports no event and records no telemetry on a resume its rehearsal refuses', function (string $path): void {
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    Http::fake();
    Http::preventStrayRequests();
    Event::fake();
    $ran = 0;

    $tool = Tool::as('gate_x')->for('Gate')->withStringParameter('token', 'Token')->requiresApproval()
        ->using(function (string $token) use (&$ran): string {
            $ran++;

            return 'ran:'.$token;
        });

    // Every message passes the conversation checks on its own. Only the resume
    // as it will be sent is refused: the approved call's result would carry an
    // id a stored server tool result already answers, and the earlier step's
    // open call would be closed with a denial. The rehearsal finds that first.
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_D', 'gate_x', ['token' => 'd'])], [], [new ToolApprovalRequest('apr_d', 'toolu_D', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new UserMessage('next'),
        new AssistantMessage('searched', [], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"q"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'toolu_G', 'content' => []]],
        ]),
        new UserMessage('again'),
        new AssistantMessage('', [new ToolCall('toolu_G', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_g', 'toolu_G', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_g', true)]),
    ];

    $pending = Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages);
    $events = [];
    $code = null;

    try {
        if ($path === 'stream') {
            foreach ($pending->asStream() as $event) {
                $events[] = $event::class;
            }
        } else {
            $pending->asText();
        }
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('duplicate_tool_call_id')
        ->and($ran)->toBe(0)
        ->and($events)->toBe([])
        ->and(Http::recorded())->toHaveCount(0);

    // Neither the approved call nor the denial of the earlier one is reported.
    Event::assertNotDispatched(ToolInvoked::class);
    Event::assertNotDispatched(StepCompleted::class);
    Event::assertNotDispatched(GenerationCompleted::class);
})->with(['text', 'stream']);
