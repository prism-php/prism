# GMI Cloud

[GMI Cloud](https://www.gmicloud.ai) serves open-weight and frontier models, like DeepSeek, Qwen, Kimi, GLM and MiniMax, behind an OpenAI-compatible inference API. You can create an API key in the [GMI Cloud console](https://console.gmicloud.ai).

## Configuration

```php
'gmi' => [
    'api_key' => env('GMI_API_KEY', ''),
    'url' => env('GMI_URL', 'https://api.gmi-serving.com/v1'),
],
```

## Usage

Pass the model ID exactly as GMI Cloud lists it, including the organization prefix:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
    ->withPrompt('Explain quantum computing to a 5-year-old.')
    ->asText();
```

Some models you can try: `deepseek-ai/DeepSeek-V4-Flash`, `deepseek-ai/DeepSeek-V4-Pro`, `Qwen/Qwen3.8-Flash`, `moonshotai/Kimi-K2.6`, `zai-org/GLM-5.2-FP8` and `MiniMaxAI/MiniMax-M3`. Check the [GMI Cloud model library](https://www.gmicloud.ai/model-library) for the full, current list.

## Provider-specific options

Everything you pass to `withProviderOptions()` is sent to GMI Cloud in the request body, for text, structured and streaming requests. That's handy for sampling settings Prism doesn't name, like `top_k` or `stop`. Prism's own settings, like `model`, `messages` and `stream`, always win over an option with the same name.

```php
$response = Prism::text()
    ->using(Provider::GMI, 'Qwen/Qwen3.8-Flash')
    ->withPrompt('Write a haiku about Laravel.')
    ->withProviderOptions([
        'top_k' => 40,
        'stop' => ['###'],
    ])
    ->asText();
```

## Reasoning

Reasoning models such as DeepSeek V4, GLM-5 and Kimi K2 return their thinking in `reasoning_content`. Prism exposes it on the step's `additionalContent`, streams it as thinking events, and sends it back with the assistant's tool calls on the next step of a tool loop.

```php
$response = Prism::text()
    ->using(Provider::GMI, 'zai-org/GLM-5.2-FP8')
    ->withPrompt('What is 4 * 8?')
    ->asText();

$response->steps[0]->additionalContent['reasoning_content'] ?? null;
```

## Streaming

GMI Cloud supports streaming responses, with all the standard streaming methods:

```php
return Prism::text()
    ->using(Provider::GMI, 'deepseek-ai/DeepSeek-V4-Flash')
    ->withPrompt(request('message'))
    ->asEventStreamResponse();
```

For complete streaming documentation, see [Streaming Output](/core-concepts/streaming-output).

## Structured Output

GMI Cloud uses JSON mode (`response_format: {"type": "json_object"}`) for structured output. Prism adds a system message with your schema so the model knows what shape to return.

## Token Usage

GMI Cloud reports usage in the OpenAI format, so Prism takes any cached input out of `prompt_tokens` to keep the input buckets apart (see [Token Usage](/core-concepts/text-generation#token-usage)):

| Usage field | What it holds |
|-------------|---------------|
| `promptTokens` | `prompt_tokens` minus `prompt_tokens_details.cached_tokens` |
| `cacheReadInputTokens` | `prompt_tokens_details.cached_tokens`, `null` when it isn't reported |
| `cacheWriteInputTokens` | Always `null` |
| `completionTokens` | `completion_tokens`, reasoning included |
| `thoughtTokens` | `completion_tokens_details.reasoning_tokens`, `null` when it isn't reported |

## Limitations
### Embeddings

Does not support embeddings.

### Tool Choice

Supports `ToolChoice::Auto` and forcing a specific tool by name.

### Images

Image input works with vision-capable models (for example `Qwen/Qwen3.8-Flash` or `MiniMaxAI/MiniMax-M3`), sent as `image_url` content parts.

### Documents

Does not support documents.
