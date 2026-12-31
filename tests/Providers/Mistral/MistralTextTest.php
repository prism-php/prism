<?php

declare(strict_types=1);

namespace Tests\Providers\Mistral;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.mistral.api_key', env('MISTRAL_API_KEY', 'sk-1234'));
});

describe('Text generation', function (): void {
    it('can generate text with a prompt', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-a-prompt');

        $response = Prism::text()
            ->using('mistral', 'mistral-small-2402')
            ->withPrompt('Who are you?')
            ->generate();

        expect($response->usage->promptTokens)->toBe(7);
        expect($response->usage->completionTokens)->toBe(12);
        expect($response->meta->id)->toBe('8f82539654874b73a8b8dd1330c80221');
        expect($response->meta->model)->toBe('mistral-small-2402');
        expect($response->text)->toBe(
            'I am a Large Language Model trained by Mistral AI.'
        );
    });

    it('can generate text with a system prompt', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-system-prompt');

        $response = Prism::text()
            ->using('mistral', 'mistral-small-2402')
            ->withSystemPrompt('MODEL ADOPTS ROLE of [PERSONA: Nyx the Cthulhu]!')
            ->withPrompt('Who are you?')
            ->generate();

        expect($response->usage->promptTokens)->toBe(32);
        expect($response->usage->completionTokens)->toBe(51);
        expect($response->meta->id)->toBe('1086e1021d5b481ba36e9c842f69827d');
        expect($response->meta->model)->toBe('mistral-small-2402');
        expect($response->text)->toBe(
            'I am Nyx, a being of cosmic terror and ancient deities, inspired by the Cthulhu mythos. I am a creature of the deep, shrouded in mystery and fear, existing beyond the realms of human understanding.'
        );
    });

    it('can generate text using multiple tools and multiple steps', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-multiple-tools');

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
            ->using('mistral', 'mistral-large-latest')
            ->withTools($tools)
            ->withMaxSteps(3)
            ->withPrompt('What time is the tigers game today in Detroit and should I wear a coat?')
            ->generate();

        // Assert tool calls in the first step
        $firstStep = $response->steps[0];
        expect($firstStep->toolCalls)->toHaveCount(2);
        expect($firstStep->toolCalls[0]->name)->toBe('search');
        expect($firstStep->toolCalls[0]->arguments())->toBe([
            'query' => 'Detroit Tigers game time today',
        ]);

        expect($firstStep->toolCalls[1]->name)->toBe('weather');
        expect($firstStep->toolCalls[1]->arguments())->toBe([
            'city' => 'Detroit',
        ]);

        // Verify the assistant message from step 1 is present in step 2's input messages
        $secondStep = $response->steps[1];
        expect($secondStep->messages)->toHaveCount(3);
        expect($secondStep->messages[0])->toBeInstanceOf(UserMessage::class);
        expect($secondStep->messages[1])->toBeInstanceOf(AssistantMessage::class);
        expect($secondStep->messages[1]->toolCalls)->toHaveCount(2);
        expect($secondStep->messages[1]->toolCalls[0]->name)->toBe('search');
        expect($secondStep->messages[1]->toolCalls[1]->name)->toBe('weather');
        expect($secondStep->messages[2])->toBeInstanceOf(ToolResultMessage::class);

        // Assert usage
        expect($response->usage->promptTokens)->toBe(469);
        expect($response->usage->completionTokens)->toBe(74);

        // Assert response
        expect($response->meta->id)->toBe('34274d5a669a432bace0db9c3b359ba7');
        expect($response->meta->model)->toBe('mistral-large-latest');

        // Assert final text content
        expect($response->text)->toBe(
            'The tigers game is at 3pm in Detroit. The weather will be 75° and sunny. You should not wear a coat'
        );
    });

    it('handles specific tool choice', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-required-tool-call');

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
            ->using(Provider::Mistral, 'mistral-large-latest')
            ->withPrompt('Do something')
            ->withTools($tools)
            ->withToolChoice('weather')
            ->generate();

        expect($response->toolCalls[0]->name)->toBe('weather');
    });

    it('can generate text with reasoning model', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-reasoning-model');

        $response = Prism::text()
            ->using('mistral', 'magistral-medium-latest')
            ->withPrompt('What is the capital of France?')
            ->generate();

        $expectedThinking = 'Okay, the user asked about the capital of France. I know that the capital of France is Paris. But just to be sure, I should confirm this with my knowledge.';

        expect($response->text)->toBe('The capital of France is Paris.');
        expect($response->finishReason)->toBe(FinishReason::Stop);

        // Verify thinking is extracted to additionalContent
        expect($response->additionalContent['thinking'])->toBe($expectedThinking);

        // Verify thinking is also on the step
        expect($response->steps->last())
            ->additionalContent->thinking->toBe($expectedThinking);
    });

    it('forwards reasoning_effort provider option', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-a-prompt');

        Prism::text()
            ->using(Provider::Mistral, 'mistral-small-latest')
            ->withPrompt('Who are you?')
            ->withProviderOptions([
                'reasoning_effort' => 'high',
            ])
            ->generate();

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return isset($payload['reasoning_effort'])
                && $payload['reasoning_effort'] === 'high';
        });
    });
});

describe('Image support', function (): void {
    it('can send images from path', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/image-detection');

        Prism::text()
            ->using(Provider::Mistral, 'pixtral-12b-2409')
            ->withMessages([
                new UserMessage(
                    'What is this image',
                    additionalContent: [
                        Image::fromLocalPath('tests/Fixtures/diamond.png'),
                    ],
                ),
            ])
            ->generate();

        Http::assertSent(function (Request $request): true {
            $message = $request->data()['messages'][0]['content'];

            expect($message[0])->toBe([
                'type' => 'text',
                'text' => 'What is this image',
            ]);

            expect($message[1]['image_url']['url'])->toStartWith('data:image/png;base64,');
            expect($message[1]['image_url']['url'])->toContain(
                base64_encode(file_get_contents('tests/Fixtures/diamond.png'))
            );

            return true;
        });
    });

    it('can send images from base64', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/text-image-from-base64');

        Prism::text()
            ->using(Provider::Mistral, 'pixtral-12b-2409')
            ->withMessages([
                new UserMessage(
                    'What is this image',
                    additionalContent: [
                        Image::fromBase64(
                            base64_encode(file_get_contents('tests/Fixtures/diamond.png')),
                            'image/png'
                        ),
                    ],
                ),
            ])
            ->generate();

        Http::assertSent(function (Request $request): true {
            $message = $request->data()['messages'][0]['content'];

            expect($message[0])->toBe([
                'type' => 'text',
                'text' => 'What is this image',
            ]);

            expect($message[1]['image_url']['url'])->toStartWith('data:image/png;base64,');
            expect($message[1]['image_url']['url'])->toContain(
                base64_encode(file_get_contents('tests/Fixtures/diamond.png'))
            );

            return true;
        });
    });

    it('can send images from url', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/text-image-from-url');

        $image = 'https://prismphp.com/storage/diamond.png';

        Prism::text()
            ->using(Provider::Mistral, 'pixtral-12b-2409')
            ->withMessages([
                new UserMessage(
                    'What is this image',
                    additionalContent: [
                        Image::fromUrl($image),
                    ],
                ),
            ])
            ->generate();

        Http::assertSent(function (Request $request) use ($image): true {
            $message = $request->data()['messages'][0]['content'];

            expect($message[0])->toBe([
                'type' => 'text',
                'text' => 'What is this image',
            ]);

            expect($message[1]['image_url']['url'])->toBe($image);

            return true;
        });
    });
});

describe('Document support', function (): void {
    it('can send document from url', function (): void {
        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/text-document-from-url');

        // TODO update this to a more long lasting document
        $document = 'https://prismphp.com/storage/prism-text-generation.pdf';

        Prism::text()
            ->using(Provider::Mistral, 'mistral-small-2402')
            ->withToolChoice(ToolChoice::Any)
            ->usingTopP(1)
            ->withMessages([
                new UserMessage(
                    'What is this document',
                    additionalContent: [
                        Document::fromUrl($document),
                    ],
                ),
            ])
            ->generate();

        Http::assertSent(function (Request $request) use ($document): true {
            $message = $request->data()['messages'][0]['content'];

            expect($message[0])->toBe([
                'type' => 'text',
                'text' => 'What is this document',
            ]);

            expect($message[1])->toBe([
                'type' => 'document_url',
                'document_url' => $document,
            ]);

            return true;
        });
    });
});

it('sets the rate limits on meta', function (): void {
    $this->freezeTime(function (Carbon $time): void {
        $time = $time->toImmutable();

        FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-a-prompt', [
            'ratelimitbysize-limit' => 500000,
            'ratelimitbysize-remaining' => 499900,
            'ratelimitbysize-reset' => 28,
        ]);

        $response = Prism::text()
            ->using(Provider::Mistral, 'test-model')
            ->withPrompt('Who are you?')
            ->generate();

        expect($response->meta->rateLimits[0])->toBeInstanceOf(ProviderRateLimit::class);
        expect($response->meta->rateLimits[0]->name)->toEqual('tokens');
        expect($response->meta->rateLimits[0]->limit)->toEqual(500000);
        expect($response->meta->rateLimits[0]->remaining)->toEqual(499900);
        expect($response->meta->rateLimits[0]->resetsAt->equalTo($time->addSeconds(28)))->toBeTrue();
    });
});

it('sets the rate limits Mistral sends now on meta', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-a-prompt', [
        'x-ratelimit-limit-tokens-minute' => 400000,
        'x-ratelimit-remaining-tokens-minute' => 399960,
        'x-ratelimit-tokens-query-cost' => 40,
        'x-ratelimit-limit-req-minute' => 15,
        'x-ratelimit-remaining-req-minute' => 14,
    ]);

    $response = Prism::text()
        ->using(Provider::Mistral, 'test-model')
        ->withPrompt('Who are you?')
        ->generate();

    expect($response->meta->rateLimits)->toHaveCount(2);
    expect($response->meta->rateLimits[0]->name)->toBe('tokens');
    expect($response->meta->rateLimits[0]->limit)->toBe(400000);
    expect($response->meta->rateLimits[0]->remaining)->toBe(399960);
    expect($response->meta->rateLimits[0]->resetsAt)->toBeNull();
    expect($response->meta->rateLimits[1]->name)->toBe('requests');
    expect($response->meta->rateLimits[1]->limit)->toBe(15);
    expect($response->meta->rateLimits[1]->remaining)->toBe(14);
    expect($response->meta->rateLimits[1]->resetsAt)->toBeNull();
});

it('sets no rate limits on meta when Mistral sends none', function (): void {
    FixtureResponse::fakeResponseSequence('v1/chat/completions', 'mistral/generate-text-with-a-prompt');

    $response = Prism::text()
        ->using(Provider::Mistral, 'test-model')
        ->withPrompt('Who are you?')
        ->generate();

    expect($response->meta->rateLimits)->toBe([]);
});

function mistralUsageCompletion(array $usage): array
{
    return [
        'id' => 'a73ebc236883454b97884a3269e016d2',
        'object' => 'chat.completion',
        'created' => 1792100307,
        'model' => 'mistral-small-latest',
        'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'tool_calls' => null, 'content' => '8573']]],
        'usage' => $usage,
    ];
}

describe('Usage', function (): void {
    it('takes cached input out of the prompt and keeps reasoning inside the completion', function (): void {
        Http::fake(['*' => Http::response(mistralUsageCompletion([
            'prompt_tokens' => 12777,
            'total_tokens' => 12871,
            'completion_tokens' => 94,
            'prompt_tokens_details' => ['cached_tokens' => 12752],
            'completion_tokens_details' => ['reasoning_tokens' => 87],
        ]))])->preventStrayRequests();

        $response = Prism::text()
            ->using(Provider::Mistral, 'mistral-small-latest')
            ->withPrompt('What is the code of Fact 17?')
            ->asText();

        expect($response->usage->toArray())->toBe([
            'prompt_tokens' => 25,
            'completion_tokens' => 94,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => 12752,
            'thought_tokens' => 87,
        ]);
    });

    it('keeps reported zeros and ignores the legacy num_cached_tokens field', function (): void {
        Http::fake(['*' => Http::response(mistralUsageCompletion([
            'prompt_tokens' => 10,
            'total_tokens' => 15,
            'completion_tokens' => 5,
            'num_cached_tokens' => 64,
            'prompt_tokens_details' => ['cached_tokens' => 0],
            'completion_tokens_details' => ['reasoning_tokens' => 0],
        ]))])->preventStrayRequests();

        $response = Prism::text()
            ->using(Provider::Mistral, 'mistral-small-latest')
            ->withPrompt('Hi')
            ->asText();

        expect($response->usage->toArray())->toBe([
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => 0,
            'thought_tokens' => 0,
        ]);
    });
});

describe('Tool loop', function (): void {
    it('keeps calling tools when max steps is zero', function (): void {
        $toolCall = mistralWeatherToolCallCompletion('tool_calls');

        Http::fake(['*' => Http::sequence()
            ->push($toolCall)
            ->push($toolCall)
            ->push(mistralUsageCompletion(['prompt_tokens' => 10, 'completion_tokens' => 5])),
        ])->preventStrayRequests();

        $response = Prism::text()
            ->using(Provider::Mistral, 'mistral-small-latest')
            ->withTools([
                Tool::as('weather')
                    ->for('Look up the weather')
                    ->withStringParameter('city', 'The city')
                    ->using(fn (string $city): string => "Sunny in {$city}"),
            ])
            ->withMaxSteps(0)
            ->withPrompt('What is the weather in Detroit?')
            ->asText();

        expect($response->steps)->toHaveCount(3)
            ->and($response->text)->toBe('8573');
    });

    it('does not run the tool calls of a response cut off by the token limit', function (): void {
        Http::fake(['*' => Http::response(mistralWeatherToolCallCompletion('length'))])->preventStrayRequests();

        $toolRan = false;

        $response = Prism::text()
            ->using(Provider::Mistral, 'mistral-small-latest')
            ->withTools([
                Tool::as('weather')
                    ->for('Look up the weather')
                    ->withStringParameter('city', 'The city')
                    ->using(function (string $city) use (&$toolRan): string {
                        $toolRan = true;

                        return "Sunny in {$city}";
                    }),
            ])
            ->withMaxSteps(3)
            ->withPrompt('What is the weather in Detroit?')
            ->asText();

        expect($toolRan)->toBeFalse()
            ->and($response->finishReason)->toBe(FinishReason::Length)
            ->and($response->toolResults)->toBe([]);

        Http::assertSentCount(1);
    });
});

/**
 * @return array<string, mixed>
 */
function mistralWeatherToolCallCompletion(string $finishReason): array
{
    return [
        'id' => 'cmpl-tool-call',
        'object' => 'chat.completion',
        'model' => 'mistral-small-latest',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
        ]]]],
        'usage' => ['prompt_tokens' => 10, 'total_tokens' => 15, 'completion_tokens' => 5],
    ];
}

it('sends one request when the answer reports tool calls but has none', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'answer-1',
        'model' => 'mistral-small-latest',
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2],
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'Sunny.'], 'finish_reason' => 'tool_calls']],
    ])])->preventStrayRequests();

    $response = Prism::text()
        ->using(Provider::Mistral, 'mistral-small-latest')
        ->withMaxSteps(3)
        ->withPrompt('What is the weather?')
        ->asText();

    Http::assertSentCount(1);
    expect($response->text)->toBe('Sunny.');
});
