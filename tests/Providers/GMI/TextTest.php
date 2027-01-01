<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.gmi.api_key', env('GMI_API_KEY', 'gmi-test-key'));
});

it('can generate text with a prompt', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-a-prompt');

    $response = Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withPrompt('Who are you?')
        ->asText();

    Http::assertSent(function (Request $request): true {
        expect($request->url())->toBe('https://api.gmi-serving.com/v1/chat/completions');
        expect($request->hasHeader('Authorization'))->toBeTrue();
        expect($request->data()['model'])->toBe('deepseek-ai/DeepSeek-V4-Flash');
        expect($request->data())->not->toHaveKeys(['tools', 'stream']);

        return true;
    });

    expect($response)->toBeInstanceOf(TextResponse::class);

    expect($response->usage->promptTokens)->toBe(9);
    expect($response->usage->completionTokens)->toBe(22);
    expect($response->usage->cacheReadInputTokens)->toBeNull();
    expect($response->usage->thoughtTokens)->toBeNull();

    expect($response->meta->id)->toBe('chatcmpl-6f1c2a9e4b7d4e0f9a3b5c8d7e6f5a4b');
    expect($response->meta->model)->toBe('deepseek-ai/DeepSeek-V4-Flash');

    expect($response->text)->toBe("Hello! I'm DeepSeek V4 Flash, served on GMI Cloud. How can I help you today?");
    expect($response->finishReason)->toBe(FinishReason::Stop);
});

it('sends the api key as a bearer token to the configured url', function (): void {
    config()->set('prism.providers.gmi.api_key', 'gmi-test-key');
    config()->set('prism.providers.gmi.url', 'https://gmi.example.test/v1');

    Http::fake([
        'gmi.example.test/v1/chat/completions' => Http::response(
            file_get_contents(__DIR__.'/../../Fixtures/gmi/generate-text-with-a-prompt-1.json')
        ),
    ])->preventStrayRequests();

    Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withPrompt('Who are you?')
        ->asText();

    Http::assertSent(function (Request $request): true {
        expect($request->url())->toBe('https://gmi.example.test/v1/chat/completions');
        expect($request->header('Authorization'))->toBe(['Bearer gmi-test-key']);

        return true;
    });
});

it('can generate text with a system prompt', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-a-prompt');

    Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withSystemPrompt('You are a helpful assistant.')
        ->withPrompt('Who are you?')
        ->withMaxTokens(256)
        ->asText();

    Http::assertSent(function (Request $request): true {
        expect($request->data()['messages'])->toBe([
            ['role' => 'system', 'content' => 'You are a helpful assistant.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Who are you?']]],
        ]);
        expect($request->data()['max_tokens'])->toBe(256);

        return true;
    });
});

it('maps reasoning content and usage details', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-reasoning');

    $response = Prism::text()
        ->using(Provider::GMI, 'zai-org/GLM-5.2-FP8')
        ->withPrompt('What is 4 * 8?')
        ->asText();

    expect($response->text)->toBe('4 * 8 = 32.');
    expect($response->steps[0]->additionalContent)->toBe([
        'reasoning_content' => 'The user asks for 4 * 8. Four times eight is thirty-two, so the answer is 32.',
    ]);

    // prompt_tokens (120) includes the cached_tokens (96)
    expect($response->usage->promptTokens)->toBe(24);
    expect($response->usage->cacheReadInputTokens)->toBe(96);
    expect($response->usage->completionTokens)->toBe(48);
    expect($response->usage->thoughtTokens)->toBe(31);
});

it('can generate text using multiple tools and multiple steps', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-multiple-tools');

    $tools = [
        Tool::as('weather')
            ->for('useful when you need to search for current weather conditions')
            ->withStringParameter('city', 'The city that you want the weather for')
            ->using(fn (string $city): string => 'The weather will be 75° and sunny'),
        Tool::as('search')
            ->for('useful for searching curret events or data')
            ->withStringParameter('query', 'The detailed search query')
            ->using(fn (string $query): string => 'The tigers game is at 3pm in detroit'),
    ];

    $response = Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withTools($tools)
        ->withMaxSteps(4)
        ->withPrompt('What time is the tigers game today and should I wear a coat?')
        ->asText();

    $firstStep = $response->steps[0];
    expect($firstStep->toolCalls)->toHaveCount(2);
    expect($firstStep->toolCalls[0]->name)->toBe('search');
    expect($firstStep->toolCalls[0]->arguments())->toBe(['query' => 'Detroit Tigers game time today']);
    expect($firstStep->toolCalls[1]->name)->toBe('weather');
    expect($firstStep->toolCalls[1]->arguments())->toBe(['city' => 'Detroit']);
    expect($firstStep->toolResults)->toHaveCount(2);

    expect($response->steps)->toHaveCount(2);

    $secondStep = $response->steps[1];
    expect($secondStep->messages)->toHaveCount(3);
    expect($secondStep->messages[0])->toBeInstanceOf(UserMessage::class);
    expect($secondStep->messages[1])->toBeInstanceOf(AssistantMessage::class);
    expect($secondStep->messages[1]->toolCalls)->toHaveCount(2);
    expect($secondStep->messages[2])->toBeInstanceOf(ToolResultMessage::class);

    expect($response->usage->promptTokens)->toBe(549);
    expect($response->usage->completionTokens)->toBe(77);

    expect($response->text)->toBe("The Tigers game is at 3pm in Detroit today. It will be 75° and sunny, so you won't need a coat.");
    expect($response->finishReason)->toBe(FinishReason::Stop);

    Http::assertSentCount(2);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0]);

    expect($requests[0]->data()['tools'])->toHaveCount(2);
    expect($requests[0]->data()['tools'][0]['function']['name'])->toBe('weather');

    $assistantMessage = $requests[1]->data()['messages'][1];
    expect($assistantMessage['role'])->toBe('assistant');
    expect($assistantMessage['reasoning_content'])->toBe('I need the game time and the weather in Detroit.');
    expect($assistantMessage['tool_calls'][0]['id'])->toBe('chatcmpl-tool-8c1d2e3f4a5b6c7d');
    expect($requests[1]->data()['messages'][2])->toBe([
        'role' => 'tool',
        'tool_call_id' => 'chatcmpl-tool-8c1d2e3f4a5b6c7d',
        'content' => 'The tigers game is at 3pm in detroit',
    ]);
});

it('forwards provider options into the request body', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-a-prompt');

    Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withProviderOptions(['top_k' => 40, 'stop' => ['###']])
        ->withPrompt('Who are you?')
        ->asText();

    Http::assertSent(function (Request $request): true {
        expect($request->data()['top_k'])->toBe(40);
        expect($request->data()['stop'])->toBe(['###']);

        return true;
    });
});

it('does not let a provider option override model or messages', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'gmi/generate-text-with-a-prompt');

    Prism::text()
        ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
        ->withProviderOptions(['model' => 'other-model', 'messages' => []])
        ->withPrompt('Who are you?')
        ->asText();

    Http::assertSent(function (Request $request): true {
        expect($request->data()['model'])->toBe('deepseek-ai/DeepSeek-V4-Flash');
        expect($request->data()['messages'])->not->toBe([]);

        return true;
    });
});
