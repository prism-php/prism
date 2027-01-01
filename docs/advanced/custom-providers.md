# Custom Providers

Want to add support for a new AI provider in Prism? This guide will walk you through creating and registering your own custom provider implementation.

## Building Your Provider

All providers must extend the `Prism\Prism\Providers\Provider` abstract class. This base class provides default implementations for all required methods, throwing exceptions for unsupported actions.

When creating your provider, you'll only need to override the methods for the features you want to support:
- `text()` - For text generation
- `structured()` - For structured output generation
- `embeddings()` - For creating embeddings
- `images()` - For image generation
- `stream()` - For streaming text responses

Here's what that looks like in practice:

```php
namespace App\Prism\Providers;

use Prism\Prism\Providers\Provider;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class MyCustomProvider extends Provider
{
    public function __construct(
        protected string $apiKey,
    ) {}

    public function text(TextRequest $request): TextResponse
    {
        // Your text generation logic here
        // Make API calls, process the response, and return a TextResponse
    }

    // Only override the methods you need!
}
```

## Registration Process

Once you've created your provider, you'll need to register it with Prism. Let's add it to a service provider:

```php
namespace App\Providers;

use App\Prism\Providers\MyCustomProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['prism-manager']->extend('my-custom-provider', function ($app, $config) {
            return new MyCustomProvider(
                apiKey: $config['api_key'] ?? '',
            );
        });
    }
}
```

Next, add your provider configuration to `config/prism.php`:

```php
return [
    'providers' => [
        // ... other providers ...
        'my-custom-provider' => [
            'api_key' => env('MY_CUSTOM_PROVIDER_API_KEY'),
        ],
    ],
];
```

That's it! You're ready to use your custom provider:

```php
use Prism\Prism\Facades\Prism;

$response = Prism::text()
    ->using('my-custom-provider', 'model-name')
    ->withPrompt('Hello, custom AI!')
    ->asText();
```

## Calling Tools Over Multiple Steps

When a model calls a tool, the provider has to run it, add the result to the conversation and send another request, until the model answers or the request reaches its `withMaxSteps()` limit. `GenerationLoop` does this for you. Your handler makes one request and maps one response, which Prism calls a step.

> [!WARNING]
> `GenerationLoop` and the classes around it are new, and tool approval will build on them. Until that ships, a minor release may change them in ways that break your handler.

Implement the handler interface for each feature you support:

| Feature | Interface | `step()` returns |
|---|---|---|
| Text | `TextStepHandler` | A `StepResult` |
| Structured output | `StructuredStepHandler` | A `StepResult`, with the decoded output in `structured` |
| Streaming | `StreamStepHandler` | A generator that yields stream events and returns a `StepResult` |

Here's a text handler for an API that returns `text` and `tool_calls`:

```php
namespace App\Prism\Providers;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Contracts\TextStepHandler;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Generation\Continuation;
use Prism\Prism\Generation\GenerationLoop;
use Prism\Prism\Generation\StepContext;
use Prism\Prism\Generation\StepResult;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;

class TextHandler implements TextStepHandler
{
    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): Response
    {
        return (new GenerationLoop)->text($this, $request);
    }

    public function step(Request $request, StepContext $context): StepResult
    {
        $data = $this->client
            ->post('chat', [
                'model' => $request->model(),
                'messages' => $this->mapMessages($request->messages()),
                'tools' => $this->mapTools($request->tools()),
            ])
            ->throw()
            ->json();

        $toolCalls = array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: $toolCall['id'],
            name: $toolCall['name'],
            arguments: $toolCall['arguments'],
        ), $data['tool_calls'] ?? []);

        $calledTools = $toolCalls !== [];

        return new StepResult(
            message: new AssistantMessage($data['text'], $toolCalls),
            finishReason: $calledTools ? FinishReason::ToolCalls : FinishReason::Stop,
            continuation: $calledTools ? Continuation::Continue : Continuation::Stop,
            text: $data['text'],
            toolCalls: $toolCalls,
            executableToolCalls: $toolCalls,
            usage: new Usage($data['usage']['input'], $data['usage']['output']),
            meta: new Meta($data['id'], $data['model']),
            raw: $data,
        );
    }

    // mapMessages() and mapTools() convert Prism's objects to your API's format
}
```

Call it from your provider's `text()` method:

```php
public function text(TextRequest $request): TextResponse
{
    $client = Http::baseUrl('https://api.example.com')->withToken($this->apiKey);

    return (new TextHandler($client))->handle($request);
}
```

### What the Loop Does

After each step, the loop runs the tools, then adds the assistant message and the tool results to the request. Don't do either in your handler, or they'll happen twice. On the next step, `$request->messages()` already includes them.

If you extend one of Prism's handlers, the loop throws a `PrismException` before the first request when your class overrides a method the loop has replaced, such as `callTools()`, `handleToolCalls()` or `addStep()`. The loop would never call it, so an override that blocks a tool would have no effect. Block or change a tool inside the tool itself.

You can override `handle()`, but it runs once per generation, before the first step. Put work that belongs to every step, such as a budget check, in `step()`.

Three parts of the `StepResult` control what happens next:

- `executableToolCalls` are the tool calls the loop runs. `toolCalls` are only recorded on the response. Leave a tool call out of `executableToolCalls` if the provider runs it, or if the response was cut off partway through its arguments.
- `continuation` decides whether there's another step. `Continue` takes one if the request has steps left. `ContinuePastLimit` can also take one step beyond the limit, for providers that need a separate request to produce the final answer; `$context->isPastLimit()` tells you when you're on it. `Stop`, the default, ends the generation. Return `Stop` when the model reports tool calls but your response has none to run and nothing new to send, or the loop repeats the same request until it runs out of steps.
- `finishReason` must be `FinishReason::ToolCalls` when the model called a tool. That's what stops a tool forced with `withToolChoice()` from being forced again on the next step.

### Streaming

In a stream handler, yield a `StreamStartEvent` when the response starts, then the events for its content, such as `TextDeltaEvent`. Yield a `ToolCallEvent` for each tool call too, because the loop doesn't. Return the `StepResult` when the response ends, with its `messageId` set to the one your events used. The loop puts that ID on the tool results.

The loop yields the step start and finish events, the tool results and the final `StreamEndEvent`. It passes on only the first `StreamStartEvent`, so your handler can yield one on every step.

## Custom Error Handling

Your provider inherits a default `handleRequestException` method that handles common HTTP status codes. You can override this method to handle provider-specific errors or add custom logic:

```php
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Exceptions\PrismException;

class MyCustomProvider extends Provider
{
    // ... other methods ...

    public function handleRequestException(string $model, RequestException $e): never
    {
        // Handle provider-specific error codes
        match ($e->response->getStatusCode()) {
            429 => throw PrismRateLimitedException::make(
                rateLimits: $this->processRateLimits($e->response),
                retryAfter: $e->response->header('retry-after') === ''
                    ? null
                    : (int) $e->response->header('retry-after'),
                previous: $e,
            ),
            default => parent::handleRequestException($model, $e),
        };
    }
}
```

The method must throw an exception (return type `never`). If you don't handle a specific status code, make sure to call the parent method to maintain the default error handling.

## Best Practices

- **Start small**: Begin by implementing just the methods you need. You don't have to support every feature right away.
- **Handle errors gracefully**: Leverage the inherited error handling or override `handleRequestException()` for provider-specific errors (see Custom Error Handling section above).
- **Test thoroughly**: Make sure to test your provider with various inputs and edge cases.
- **Document your models**: Let users know which models your provider supports and any special parameters they can use.

> [!TIP]
> Looking at existing provider implementations in Prism's source code can give you great insights into best practices and patterns to follow.
