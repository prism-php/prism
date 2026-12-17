# Gemini

## Configuration

```php
'gemini' => [
    'api_key' => env('GEMINI_API_KEY', ''),
    'url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/models'),
],
```

## Search grounding

The `searchGrounding` request option is a shortcut on streaming requests when no provider tools are supplied. For text and structured requests, use `withProviderTools([new ProviderTool('google_search')])` explicitly. Availability and combinations with custom tools depend on the selected model.

Google Gemini offers built-in search grounding capabilities that allow your AI to search the web for real-time information. This is a provider tool that uses Google's search infrastructure. For more information about the difference between custom tools and provider tools, see [Tools & Function Calling](/core-concepts/tools-function-calling#provider-tools).

You may enable Google search grounding on text requests using withProviderTools:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\ValueObjects\ProviderTool;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withPrompt('What is the stock price of Google right now?')
    // Enable search grounding
    ->withProviderTools([
            new ProviderTool('google_search')
        ])
    ->asText();
```

If you use search groundings, Google require you meet certain [display requirements](https://ai.google.dev/gemini-api/docs/grounding/search-suggestions).

The data you need to meet these display requirements, and to build e.g. footnote functionality will be saved to the response's `additionalContent` property.

```php
// The Google supplied and styled widget to click through to results.
$response->additionalContent['searchEntryPoint'];

// The search queries made by the model
$response->additionalContent['searchQueries'];

// The citations data is available as an array of MessagePartWithCitations
$response->additionalContent['citations'];
```

`citations` is an array of `MessagePartWithCitations`, which you can use to build up footnotes as follows:

```php
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Citation;

$text = '';
$footnotes = [];

$footnoteId = 1;

/** @var MessagePartWithCitations $part */
foreach ($response->additionalContent['citations'] as $part) {
    $text .= htmlspecialchars($part->outputText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    
    /** @var Citation $citation */
    foreach ($part->citations as $citation) {
        $footnotes[] = [
            'id' => $footnoteId,
            'title' => $citation->sourceTitle,
            'uri' => $citation->source,
        ];

        $text .= '<sup><a href="#footnote-'.$footnoteId.'">'.$footnoteId.'</a></sup>';

        $footnoteId++;
    }
}

// Pass $text and $footnotes to your frontend.
```

## Structured Output

Gemini supports structured output, allowing you to define schemas that constrain the model's responses to match your exact data structure requirements.

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

$schema = new ObjectSchema(
    name: 'movie_review',
    description: 'A structured movie review',
    properties: [
        new StringSchema('title', 'The movie title'),
        new StringSchema('rating', 'Rating out of 5 stars'),
        new StringSchema('summary', 'Brief review summary'),
    ],
    requiredFields: ['title', 'rating', 'summary']
);

$response = Prism::structured()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withSchema($schema)
    ->withPrompt('Review the movie Inception')
    ->asStructured();

// Access structured data
dump($response->structured);
```

### Flexible Types with anyOf

For fields that can match multiple types or structures, use `AnyOfSchema`. This is useful for polymorphic data or when a field might contain different shapes:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\AnyOfSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Schema\NumberSchema;

// Simple example: value can be string or number
$schema = new ObjectSchema(
    'response',
    'API response with flexible value',
    [
        new AnyOfSchema(
            schemas: [
                new StringSchema('text', 'Text value'),
                new NumberSchema('number', 'Numeric value'),
            ],
            name: 'value',
            description: 'Can be either text or number'
        ),
    ],
    ['value']
);

$response = Prism::structured()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withSchema($schema)
    ->withPrompt('Extract the value from: "The answer is 42"')
    ->asStructured();

// $response->structured['value'] could be "42" (string) or 42 (number)
```

For complex polymorphic structures, `anyOf` can distinguish between entirely different object types:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\AnyOfSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Schema\NumberSchema;

$articleSchema = new ObjectSchema(
    'article',
    'A blog article',
    [
        new StringSchema('title', 'Article title'),
        new StringSchema('content', 'Full article text'),
        new StringSchema('author', 'Author name'),
    ],
    ['title', 'content']
);

$imageSchema = new ObjectSchema(
    'image',
    'An image post',
    [
        new StringSchema('url', 'Image URL'),
        new StringSchema('caption', 'Image caption'),
        new NumberSchema('width', 'Width in pixels'),
        new NumberSchema('height', 'Height in pixels'),
    ],
    ['url']
);

$schema = new ObjectSchema(
    'social_post',
    'Social media post',
    [
        new AnyOfSchema(
            schemas: [$articleSchema, $imageSchema],
            name: 'content',
            description: 'Post content - either article or image'
        ),
    ],
    ['content']
);

$response = Prism::structured()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withSchema($schema)
    ->withPrompt('Analyze this post and extract its content')
    ->asStructured();

// Result will be either {title, content, author} OR {url, caption, width, height}
```

> [!NOTE]
> The `anyOf` feature requires Gemini 2.5 or later models.

### Numeric Constraints

Constrain numeric values to specific ranges and precision using JSON Schema numeric constraints:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\NumberSchema;

$schema = new ObjectSchema(
    'product_rating',
    'Product rating information',
    [
        new NumberSchema(
            name: 'rating',
            description: 'User rating (1-5 stars, half-star increments)',
            minimum: 1.0,
            maximum: 5.0,
            multipleOf: 0.5
        ),
        new NumberSchema(
            name: 'price',
            description: 'Product price in USD',
            minimum: 0.01,
            exclusiveMaximum: 10000.0
        ),
        new NumberSchema(
            name: 'quantity',
            description: 'Stock quantity',
            minimum: 0
        ),
    ],
    ['rating', 'price', 'quantity']
);

$response = Prism::structured()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withSchema($schema)
    ->withPrompt('Extract rating, price, and quantity from this product review')
    ->asStructured();
```

**Available Numeric Constraints:**
- `minimum` - Minimum value (inclusive)
- `maximum` - Maximum value (inclusive)
- `exclusiveMinimum` - Minimum value (exclusive)
- `exclusiveMaximum` - Maximum value (exclusive)
- `multipleOf` - Value must be a multiple of this number

### Nullable Fields

Make any field optional by marking it as nullable. The field must be present in the response, but can be `null`:

```php
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

$schema = new ObjectSchema(
    'user',
    'User profile',
    [
        new StringSchema('name', 'User name'),
        new StringSchema('email', 'Email address', nullable: true),  // Optional
    ],
    ['name', 'email']  // Both required, but email can be null
);
```

Nullable works with `anyOf` to create truly optional polymorphic fields:

```php
use Prism\Prism\Schema\AnyOfSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Schema\NumberSchema;

$schema = new ObjectSchema(
    'user_input',
    'User input that may be missing',
    [
        new AnyOfSchema(
            schemas: [
                new StringSchema('text', 'Text input'),
                new NumberSchema('number', 'Numeric input'),
            ],
            name: 'user_value',
            description: 'User provided value, or null if not provided',
            nullable: true  // Adds null as a valid type
        ),
    ],
    ['user_value']
);

// Result can be string, number, or null
```

### Combining Tools with Structured Output

Gemini natively supports combining custom tools with structured output. The AI can call tools to gather data, then return a structured response:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Facades\Tool;

$schema = new ObjectSchema(
    name: 'weather_analysis',
    description: 'Analysis of weather conditions',
    properties: [
        new StringSchema('summary', 'Summary of the weather'),
        new StringSchema('recommendation', 'Recommendation based on weather'),
    ],
    requiredFields: ['summary', 'recommendation']
);

$weatherTool = Tool::as('get_weather')
    ->for('Get current weather for a location')
    ->withStringParameter('location', 'The city and state')
    ->using(fn (string $location): string => "Weather in {$location}: 72°F, sunny");

$response = Prism::structured()
    ->using('gemini', 'gemini-2.5-flash')
    ->withSchema($schema)
    ->withTools([$weatherTool])
    ->withMaxSteps(3)
    ->withPrompt('What is the weather in San Francisco and should I wear a coat?')
    ->asStructured();

// Access structured output
dump($response->structured);

// Access tool execution details
foreach ($response->toolCalls as $toolCall) {
    echo "Called: {$toolCall->name}\n";
}
```

> [!IMPORTANT]
> When combining tools with structured output, set `maxSteps` to at least 2.

For complete documentation on combining tools with structured output, see [Structured Output - Combining with Tools](/core-concepts/structured-output#combining-structured-output-with-tools).

## Caching

For text, structured and streaming requests, `cachedContentName` references an existing cached-content resource. You can also mark a stable message prefix with `withCacheHint()` and opt in through `cacheStablePrefix => true`, or an integer TTL in seconds. Opting in can create a billable cache resource. The default TTL is one hour unless the hint specifies one; integer TTLs have a minimum of 60 seconds. An explicit `cachedContentName` takes precedence. Without both a stable prefix and a remaining prompt, Prism does not create a resource. A derived resource is reused only for the same credential, endpoint, model, TTL and prefix. Every header and client option counts as part of the credential, except these, so any other per-call header or option creates its own resource:

- Options: `timeout`, `connect_timeout`, `read_timeout`, `http_errors`, `debug`, `decode_content`, `delay`, `expect`, `on_headers`, `on_stats`, `progress`, `sink`, `stream`, `synchronous` and Prism's internal `prism_default_timeout`.
- Headers: `Accept`, `Accept-Encoding`, `Content-Type`, `User-Agent`, `traceparent`, `tracestate`, `baggage`, `b3`, `X-B3-TraceId`, `X-B3-SpanId`, `X-B3-ParentSpanId`, `X-B3-Sampled`, `X-B3-Flags`, `sentry-trace`, `uber-trace-id`, `X-Cloud-Trace-Context`, `x-datadog-trace-id`, `x-datadog-parent-id`, `x-datadog-sampling-priority`, `x-datadog-origin`, `x-datadog-tags`, `X-Amzn-Trace-Id`, `Request-Id`, `X-Request-Id` and `X-Correlation-ID`.

Prism derives no resource when it cannot see the whole credential:

- The client carries an option it cannot compare, such as a cookie jar, a custom handler or a callback.
- Global HTTP middleware is registered. Some monitoring and tracing packages register it, so with one installed no resource is created.
- The `Http` facade resolves to a factory other than Laravel's own `Illuminate\Http\Client\Factory` (for example a subclass bound in the container).
- Code such as a provider subclass changed the client after Prism built it: added, removed or replaced middleware, a `beforeSending` callback or a response hook (`afterResponse()`, `throw()` or `throwIf()`), set a Guzzle client or handler, or set URL template parameters.
- A header carries more than one value, or is set under two spellings of its name.
- The client is not one Prism built, or not a plain `PendingRequest`.
- The client sends to a base URL other than the provider's own, for example a subclass routing through a gateway or a private endpoint.
- A handler is constructed without the provider's base URL, or a class of your own uses the caching trait without implementing `cacheBaseUrl()`.
- The client sets the `auth` client option, with any value. The transport applies it outside the headers Prism compares, so a resource created with it could never be confirmed and reused. Pass the credential as a header instead.
- The request has a `withClientRetry()` callback (its third argument). The callback is handed the live client and can change its credential before a retry, so Prism neither references a stored resource for that request nor stores a new one. `withClientRetry()` without a callback keeps caching.

Pass a credential as provider config, a header or another client option instead.

A resource is stored for reuse only if the create request that actually went out carried the same credential and endpoint as the client had when Prism began creating the resource, and the client still has them afterwards. Prism compares what was sent, not only what the client holds, so a listener or `beforeSending` callback that swaps the credential for one send and puts it back is caught. A per-request header, query parameter or transport credential (a client certificate, a proxy or a cookie) that the client was not built with also means nothing is stored. A query is compared exactly as it is sent, so a query string the transport re-encodes (a space or a non-ASCII character) is never stored either. When a create is not sent as the client holds it, its resource is not used for that request, and Prism derives no resource for the same credential, endpoint and prefix until the TTL passes, so identical requests do not each create one.

Every attempt that carries a derived resource, retries included, is checked as it goes out. If the client's credential or endpoint changed after the resource was resolved, for example in a provider subclass's retry delay or response hook, the attempt is refused with `Prism\Prism\Exceptions\PrismCachedContentRefusedException` and is not sent.

Prism supports Gemini prompt caching, though due to Gemini requiring you first upload the cached content, it works a little differently to other providers.

To store content in the cache, use the Gemini provider cache method as follows:

```php

use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Gemini\Gemini;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/** @var Gemini */
$provider = Prism::provider(Provider::Gemini);

$object = $provider->cache(
    model: 'gemini-2.5-flash',
    messages: [
        new UserMessage('', [
            Document::fromLocalPath('tests/Fixtures/long-document.pdf'),
        ]),
    ],
    systemPrompts: [
        new SystemMessage('You are a legal analyst.'),
    ],
    ttl: 60
);
```

Then reference that object's name in your request using withProviderOptions:

```php
$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withProviderOptions(['cachedContentName' => $object->name])
    ->withPrompt('In no more than 100 words, what is the document about?')
    ->asText();
```

Cached tokens show up in `$response->usage->cacheReadInputTokens` and are left out of `promptTokens`. That goes for Gemini's implicit cache hits too, even when you never created a cache yourself.

## Token Usage

Gemini counts cached input inside `promptTokenCount` and reports thinking and tool-use tokens next to it. Prism moves each count into its own bucket so they don't overlap (see [Token Usage](/core-concepts/text-generation#token-usage)). Text, structured, streamed and image responses all report usage like this:

| Usage field | What it holds |
|-------------|---------------|
| `promptTokens` | `promptTokenCount` minus `cachedContentTokenCount`, plus `toolUsePromptTokenCount` |
| `cacheReadInputTokens` | `cachedContentTokenCount`, `null` when Gemini leaves it out |
| `cacheWriteInputTokens` | Always `null`, Gemini doesn't report cache writes |
| `completionTokens` | `candidatesTokenCount` plus `thoughtsTokenCount` |
| `thoughtTokens` | `thoughtsTokenCount`, already part of `completionTokens` |

A few things worth knowing:

- `toolUsePromptTokenCount` is what Gemini reports for tool results it feeds back to the model, like file search or URL context. Prism counts it as input because that's what it is, but it isn't necessarily billed: Google doesn't charge for the context Search grounding retrieves, for example. Check [Gemini's pricing](https://ai.google.dev/gemini-api/docs/pricing) for each tool.
- In a stream, every chunk's `usageMetadata` is the running total for that response, so Prism keeps the latest one and ignores chunks without it. The `StreamEndEvent` adds up every step of a tool loop, and each `StepFinishEvent` carries its own step's usage.
- Imagen responses don't report token usage, so their counts stay at `0`.

## Embeddings

You can customize your Gemini embeddings request with additional parameters using `->withProviderOptions()`.

### Gemini Embedding 2

Gemini's `gemini-embedding-2` model supports text, images, audio, video, and PDF documents in a unified embedding space. Use Prism's content entry API to control whether you want a single aggregated embedding or multiple embeddings in one request.

### Single Modality Inputs

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Video;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-2')
    ->fromImage(Image::fromLocalPath('/path/to/product.png'))
    ->fromAudio(Audio::fromLocalPath('/path/to/example.mp3'))
    ->fromVideo(Video::fromLocalPath('/path/to/example.mp4'))
    ->fromDocument(Document::fromLocalPath('/path/to/report.pdf'))
    ->asEmbeddings();
```

### Aggregated Multimodal Embeddings

Use `fromContent()` to combine multiple parts into a single embedding:

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Media\Image;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-2')
    ->fromContent([
        'An image of a dog',
        Image::fromLocalPath('/path/to/dog.png'),
    ])
    ->asEmbeddings();
```

### Batch Embeddings

Use `fromContents()` to generate multiple embeddings in a single request:

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Media\Image;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-2')
    ->fromContents([
        ['The dog is cute'],
        [Image::fromLocalPath('/path/to/dog.png')],
    ])
    ->asEmbeddings();
```

### Title

You can add a title to your embedding request. Only applicable when TaskType is `RETRIEVAL_DOCUMENT`

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-001')
    ->fromInput('The food was delicious and the waiter...')
    ->withProviderOptions(['title' => 'Restaurant Review'])
    ->asEmbeddings();
```

### Task Type

Gemini allows you to specify the task type for your embeddings to optimize them for specific use cases:

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-001')
    ->fromInput('The food was delicious and the waiter...')
    ->withProviderOptions(['taskType' => 'RETRIEVAL_QUERY'])
    ->asEmbeddings();
```

[Available task types](https://ai.google.dev/api/embeddings#tasktype)

### Output Dimensionality

You can control the dimensionality of your embeddings:

```php
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;

Prism::embeddings()
    ->using(Provider::Gemini, 'gemini-embedding-001')
    ->fromInput('The food was delicious and the waiter...')
    ->withProviderOptions(['outputDimensionality' => 768])
    ->asEmbeddings();
```

### Thinking Mode

For text, structured and streaming requests:

| Provider option | Mapping |
|---|---|
| `thinkingConfig` | Complete thinking configuration |
| `thinkingBudget` | Replaces `thinkingConfig` with a budget-based configuration |
| `thinkingLevel` | Replaces either earlier form with a level-based configuration |
| `includeThoughts` | Included with budget/level for non-streaming requests; streaming shorthand always enables thoughts |
| `safetySettings` | Top-level safety settings |
| `serviceTier` | Top-level `service_tier` |

Use one thinking form supported by the chosen model. With no explicit thinking configuration, `withReasoning(false)` sends a zero thinking budget. Use `thinkingConfig` directly when you need explicit stream thought-display controls.

Gemini 2.5 series models use an internal "thinking process" during response generation. Thinking is on by default as these models have the ability to automatically decide when and how much to think based on the prompt. If you would like to customize how many tokens the model may use for thinking, or disable thinking altogether, utilize the `withProviderOptions()` method, and pass through an array with a key value pair with `thinkingBudget` and an integer representing the budget of tokens. Set this value to `0` to disable thinking.

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withPrompt('Explain the concept of Occam\'s Razor and provide a simple, everyday example.')
    // Set thinking budget
    ->withProviderOptions(['thinkingBudget' => 300])
    ->asText();
```

Thinking tokens show up in `$response->usage->thoughtTokens`, and they're already counted in `completionTokens`.

> [!NOTE]
> Do not specify a `thinkingBudget` on 2.0 or prior series Gemini models as your request will fail.

## Streaming

Gemini supports streaming responses in real-time. All the standard streaming methods work with Gemini models:

```php
return Prism::text()
    ->using('gemini', 'gemini-2.5-flash')
    ->withPrompt(request('message'))
    ->asEventStreamResponse();
```

### Streaming with Thinking

Models with thinking capabilities stream their reasoning process separately:

```php
use Prism\Prism\Enums\StreamEventType;

foreach ($stream as $event) {
    if ($event->type() === StreamEventType::ThinkingDelta) {
        echo '[Thinking] '.$event->delta;
    } elseif ($event->type() === StreamEventType::TextDelta) {
        echo $event->delta;
    }
}
```

For complete streaming documentation, see [Streaming Output](/core-concepts/streaming-output).

## Media Support

Gemini has robust support for processing multimedia content.

### Media Resolution

Gemini 3 models support the `mediaResolution` provider option to control the quality vs token usage tradeoff for images, videos, documents, and audio. Higher resolutions improve fine detail recognition but increase token consumption.

| Resolution | Image Tokens | Video Tokens (per frame) | PDF Tokens |
|------------|--------------|--------------------------|------------|
| `MEDIA_RESOLUTION_LOW` | 280 | 70 | 280 + text |
| `MEDIA_RESOLUTION_MEDIUM` | 560 | 70 | 560 + text |
| `MEDIA_RESOLUTION_HIGH` | 1120 | 280 | 1120 + text |

```php
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-3-flash-preview')
    ->withMessages([
        new UserMessage(
            'Read the fine print in this document.',
            additionalContent: [
                Image::fromLocalPath('/path/to/document.png')
                    ->withProviderOptions(['mediaResolution' => 'MEDIA_RESOLUTION_HIGH']),
            ],
        ),
    ])
    ->asText();
```

### Video Analysis

Gemini can process and analyze video content including standard video files and YouTube videos. Prism implements this through the `Video` value object which maps to Gemini's video processing capabilities.

```php
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Media\Video;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withMessages([
        new UserMessage(
            'What is happening in this video?',
            additionalContent: [
                // Gemini takes YouTube and File API URLs by reference; any other URL is fetched explicitly.
                Video::fromUrl('https://example.com/sample-video.mp4')->fetchUrlContent(),
            ],
        ),
    ])
    ->asText();
```

### YouTube Integration

Gemini has special support for YouTube videos. You can easily `analyze/summarize` YouTube content by providing the URL:

```php
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Media\Video;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withMessages([
        new UserMessage(
            'Summarize this YouTube video:',
            additionalContent: [
                Video::fromUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ'),
            ],
        ),
    ])
    ->asText();
```

### Audio Processing

Gemini can analyze audio files for various tasks like transcription, content analysis, and audio scene understanding. The implementation in Prism uses the `Audio` value object which is specifically designed for Gemini's audio processing capabilities.

```php
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\Enums\Provider;

$response = Prism::text()
    ->using(Provider::Gemini, 'gemini-2.5-flash')
    ->withMessages([
        new UserMessage(
            'Transcribe this audio file:',
            additionalContent: [
                Audio::fromLocalPath('/path/to/audio.mp3'),
            ],
        ),
    ])
    ->asText();
```

## Text-to-Speech

```php
use Prism\Prism\Facades\Prism;

$response = Prism::audio()
    ->using('gemini', 'gemini-3.8-flash-tts')
    ->withVoice('Kore')
    ->withInput('Welcome to the application.')
    ->withProviderOptions(['responseModalities' => ['AUDIO']])
    ->asAudio();

$bytes = $response->audio->rawContent();
```

Use a [Gemini TTS model](https://ai.google.dev/gemini-api/docs/generate-content/speech-generation) and its supported voice names. The returned bytes use the provider's audio format: Gemini 3.8 unary responses default to WAV, while older preview models can return headerless PCM that needs a container before playback.

For a model that accepts speaker labels in plain text, keep `withVoice('')` to initialize the request and set `multiSpeaker` to an array of `['speaker' => 'Joe', 'voiceName' => 'Kore']` entries matching those labels. A valid multi-speaker configuration takes precedence over the single voice. Gemini 3.8 multi-speaker requests require per-turn `speech_metadata`, which this mapper does not expose; use a compatible earlier model or the provider API directly for that workflow. The mapper reads `responseModalities` and `multiSpeaker`; arbitrary request options are not forwarded by this TTS handler. Failed requests or missing audio data throw a generic `\Exception`.

## Image Generation

Prism supports Gemini image generation through Imagen and Gemini models. See Gemini [image generation docs](https://ai.google.dev/gemini-api/docs/image-generation) for full usage.

### Supported Models

| Model                                       | Description                                        |
| ------------------------------------------- | -------------------------------------------------- |
| `gemini-2.5-flash-image`                    | Gemini image generation and editing.               |
| `imagen-4.0-generate-001`                   | Latest Imagen model. Good for HD image generation. |
| `imagen-4.0-ultra-generate-001`             | Highest quality images, only one image per request |
| `imagen-4.0-fast-generate-001`              | Fastest Imagen 4 model                             |
| `imagen-3.0-generate-002`                   | Imagen 3                                           |

### Basic Usage

```php
$response = Prism::image()
    ->using(Provider::Gemini, 'gemini-2.5-flash-image')
    ->withPrompt('Generate an image of ducklings wearing rubber boots')
    ->generate();

file_put_contents('image.png', base64_decode($response->firstImage()->base64));

// gemini models return usage and metadata
echo $response->usage->promptTokens;
echo $response->meta->id;
```

### Image Editing with Gemini

```php
use Prism\Prism\ValueObjects\Media\Image;

$originalImage = Image::fromLocalPath('image/boots.png');

$response = Prism::image()
    ->using(Provider::Gemini, 'gemini-2.5-flash-image')
    ->withPrompt('Actually, could we make those boots red?', [$originalImage])
    ->generate();

file_put_contents('new-boots.png', base64_decode($response->firstImage()->base64));
```

### Image options for Imagen models

```php
$response = Prism::image()
    ->using(Provider::Gemini, 'imagen-4.0-generate-001')
    ->withPrompt('Generate an image of a magnificent building falling into the ocean')
    ->withProviderOptions([
        'n' => 3,                               // number of images to generate
        'size' => '2K',                         // 1K (default), 2K
        'aspect_ratio' => '16:9',               // 1:1 (default), 3:4, 4:3, 9:16, 16:9
        'person_generation' => 'dont_allow',    // dont_allow, allow_adult, allow_all
    ])
    ->generate();
```

Note:

- Imagen 4 Ultra can only generate 1 image at a time.
- An empty response is sent if the prompt is in violation of the person_generation policy, causing Prism to throw an Exception.

### Response Format

All generated images are returned as base64 encoded strings.
