<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use JsonException;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderUnresolved;
use Prism\Prism\Exceptions\PrismUnwritableRequest;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Maps\RequestPayloadMap as AnthropicPayload;
use Prism\Prism\Providers\Azure\Maps\MessageMap as AzureMessageMap;
use Prism\Prism\Providers\DeepSeek\Maps\MessageMap as DeepSeekMessageMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap as GeminiMessageMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap as GroqMessageMap;
use Prism\Prism\Providers\Mistral\Maps\MessageMap as MistralMessageMap;
use Prism\Prism\Providers\Ollama\Maps\MessageMap as OllamaMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\RequestPayloadMap as OpenAIPayload;
use Prism\Prism\Providers\OpenAI\OpenAI;
use Prism\Prism\Providers\OpenRouter\Maps\MessageMap as OpenRouterMessageMap;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Qwen\Maps\MessageMap as QwenMessageMap;
use Prism\Prism\Providers\Requesty\Maps\MessageMap as RequestyMessageMap;
use Prism\Prism\Providers\XAI\Maps\MessageMap as XAIMessageMap;
use Prism\Prism\Providers\Z\Maps\MessageMap as ZMessageMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ProviderTool;
use Throwable;

/**
 * Builds the request a handler would send, from a copy of the conversation
 * that holds nothing a builder could fetch or spend (ReplayGuards::skeleton),
 * and throws whatever the build throws. Run before a tool executes, so that a
 * request that will be refused is refused while nothing has run.
 *
 * Anthropic and OpenAI (Responses and Chat Completions) build the WHOLE
 * payload: messages, system prompts, tools, structured strategies. Every other
 * provider that resolves approvals builds its messages and system prompts with
 * its own message map; the rest of its payload is built only as it is sent.
 *
 * Before an approved tool runs, what was built from the real texts is also
 * written as JSON, as the send will write it. What cannot be written is
 * refused here, wherever it stands in what was built.
 * For the providers of MESSAGES_ONLY, the texts they send beside messages and
 * system prompts are read and written on their own (besideMessages()).
 *
 * Decisions resolved outside a provider handler (a class of an application or
 * a package that uses CallsTools) are checked for the request's provider. A
 * registered custom provider owns its stored-content checks: nothing is built
 * for it here, and no map of this package refuses its request later. A request
 * whose provider cannot be determined is refused before any tool runs.
 *
 * Nothing here sends, fetches, uploads, dispatches an event or records
 * telemetry: the builders are pure, and the skeleton carries no bytes that
 * would be encoded.
 *
 * @internal
 */
class ReplayPreflight
{
    /**
     * The providers whose whole payload is built here.
     */
    public const WHOLE_PAYLOAD = ['Anthropic', 'OpenAI'];

    /**
     * The providers whose messages and system prompts are built here.
     */
    public const MESSAGES_ONLY = ['Azure', 'DeepSeek', 'Gemini', 'Groq', 'Mistral', 'Ollama', 'OpenRouter', 'Qwen', 'Requesty', 'Vertex', 'XAI', 'Z'];

    /**
     * The options of a request that each of these providers sends, null for
     * all of them. An option that is not named here is never read: it does
     * not go out, so it cannot keep the request from being written.
     */
    public const OPTIONS_SENT = [
        'Azure' => ['reasoning_effort', 'reasoning.effort', 'verbosity', 'text_verbosity', 'store'],
        'DeepSeek' => null,
        'Gemini' => ['thinkingConfig', 'thinkingBudget', 'thinkingLevel', 'includeThoughts', 'safetySettings', 'serviceTier', 'cachedContentName'],
        'Groq' => [],
        'Mistral' => ['reasoning_effort'],
        'Ollama' => null,
        'OpenRouter' => null,
        'Qwen' => [],
        'Requesty' => null,
        'Vertex' => ['thinkingConfig', 'thinkingBudget', 'thinkingLevel', 'includeThoughts', 'safetySettings', 'cachedContentName'],
        'XAI' => [],
        'Z' => [],
    ];

    /**
     * @param  class-string|string  $handler  the handler that will send the request
     * @param  bool  $approvedCallRuns  whether a tool runs in this send before the request goes out
     *
     * @throws PrismException
     */
    public static function check(string $handler, TextRequest|StructuredRequest $request, bool $approvedCallRuns = true): void
    {
        if (preg_match('/\APrism\\\\Prism\\\\Providers\\\\(\w+)\\\\Handlers\\\\(ChatCompletions\\\\)?(\w+)\z/', $handler, $match) !== 1) {
            $coreHandler = self::coreHandlerFor($request);

            if ($coreHandler !== null) {
                self::check($coreHandler, $request, $approvedCallRuns);
            }

            return;
        }

        [, $provider, $chatCompletions, $handlerName] = $match;

        $skeleton = clone $request;
        $skeleton->setMessages(ReplayGuards::skeleton($request->messages(), $approvedCallRuns));
        $messages = $skeleton->messages();
        $system = $skeleton->systemPrompts();
        $mode = match ($handlerName) {
            'Structured' => 'structured',
            'Stream' => 'stream',
            default => 'text',
        };

        if ($mode === 'structured' && ! $skeleton instanceof StructuredRequest) {
            $mode = 'text';
        }

        // These formats pair a result by the tool's name. Where no tool runs,
        // the request goes out as stored, with the results of one tool in a
        // step in the order of its calls where each has one.
        if ($approvedCallRuns && in_array($provider, ['Gemini', 'Vertex', 'Ollama'], true)) {
            ToolCallIds::refuseUnpairableByName($messages);
        }

        try {
            $built = match ($provider) {
                'Anthropic' => self::anthropic(AnthropicPayload::project($skeleton, $mode), $approvedCallRuns),
                'OpenAI' => OpenAIPayload::project($skeleton, $mode, $chatCompletions !== ''),
                'Azure' => (new AzureMessageMap($messages, $system))(),
                'DeepSeek' => (new DeepSeekMessageMap($messages, $system))(),
                'Gemini', 'Vertex' => (new GeminiMessageMap($messages, $system))(),
                'Groq' => (new GroqMessageMap($messages, $system))(),
                'Mistral' => (new MistralMessageMap($messages, $system))(),
                'Ollama' => (new OllamaMessageMap(array_merge($system, $messages)))->map(),
                'OpenRouter' => (new OpenRouterMessageMap($messages, $system))(),
                'Qwen' => (new QwenMessageMap($messages, $system))(),
                'Requesty' => (new RequestyMessageMap($messages, $system))(),
                'XAI' => (new XAIMessageMap($messages, $system))(),
                'Z' => (new ZMessageMap($messages, $system))(),
                default => null,
            };
        } catch (JsonException $exception) {
            throw $approvedCallRuns ? new PrismUnwritableRequest : $exception;
        }

        // Written without options, as the HTTP client does it. Where no tool
        // runs, the request goes out, or fails, as it always has.
        if ($approvedCallRuns && json_encode($built) === false) {
            throw new PrismUnwritableRequest;
        }

        // In a call of its own: put around the messages, an array would nest
        // them one level deeper than they are sent.
        if ($approvedCallRuns && in_array($provider, self::MESSAGES_ONLY, true) && json_encode(self::besideMessages($provider, $request)) === false) {
            throw new PrismUnwritableRequest;
        }
    }

    /**
     * The handler that sends a request for this provider. A provider class of
     * this package, or one extending it, sends with that provider's handlers;
     * any other provider is a custom one, and there is none.
     */
    public static function handlerOf(Provider $provider, TextRequest|StructuredRequest $request): ?string
    {
        $core = null;

        foreach ([...self::WHOLE_PAYLOAD, ...self::MESSAGES_ONLY] as $name) {
            $class = sprintf('Prism\\Prism\\Providers\\%s\\%s', $name, $name);

            if ($provider instanceof $class) {
                $core = $name;

                break;
            }
        }

        if ($core === null) {
            return null;
        }

        $chatCompletions = $provider instanceof OpenAI && $provider->apiFormat === 'chat_completions' ? 'ChatCompletions\\' : '';

        return sprintf('Prism\\Prism\\Providers\\%s\\Handlers\\%s%s', $core, $chatCompletions, $request instanceof StructuredRequest ? 'Structured' : 'Text');
    }

    /**
     * What a provider sends beside messages and system prompts, no deeper than
     * it is sent. Only what goes out as JSON is read: Gemini and Vertex name
     * the model in the address, Azure takes it from its settings, and Ollama
     * is sent no tool choice.
     *
     * @return array<array-key, mixed>
     */
    protected static function besideMessages(string $provider, TextRequest|StructuredRequest $request): array
    {
        $names = self::OPTIONS_SENT[$provider];
        $choice = $request->toolChoice();
        $schema = $request instanceof StructuredRequest ? $request->schema() : null;

        return [
            ...($names === null ? $request->providerOptions() : array_map($request->providerOptions(...), $names)),
            in_array($provider, ['Azure', 'Gemini', 'Vertex'], true) ? null : $request->model(),
            $request->temperature(),
            $request->topP(),
            array_map(fn (Tool $tool): array => [$tool->name(), $tool->description(), $tool->parametersAsArray(), $tool->requiredParameters()], $request->tools()),
            is_string($choice) && $provider !== 'Ollama' ? $choice : null,
            in_array($provider, ['Gemini', 'Vertex'], true) ? array_map(fn (ProviderTool $tool): array => [$tool->type => $tool->options], $request->providerTools()) : null,
            $schema?->toArray(),
            in_array($provider, ['Mistral', 'OpenRouter', 'Requesty'], true) ? $schema?->name() : null,
        ];
    }

    /**
     * A tool Anthropic runs itself has ids of its own. A stored block of one
     * under the id of a call this request answers makes the id name two things:
     * the request is refused before an approved tool runs. Where no tool runs,
     * the request goes out as stored.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws PrismDuplicateToolCallId
     */
    protected static function anthropic(array $payload, bool $approvedCallRuns): array
    {
        if (! $approvedCallRuns) {
            return $payload;
        }

        $calls = $others = [];

        foreach (is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                $type = $block['type'] ?? null;

                if ($type === 'tool_use') {
                    $calls[] = $block['id'] ?? null;
                } elseif ($type !== 'tool_result') {
                    $others[] = $block['id'] ?? null;
                    $others[] = $block['tool_use_id'] ?? null;
                }
            }
        }

        foreach ($calls as $id) {
            if (is_string($id) && in_array($id, $others, true)) {
                throw new PrismDuplicateToolCallId;
            }
        }

        return $payload;
    }

    /**
     * The core handler that would send a request, null for a custom provider,
     * which owns its stored-content checks. The pending request that built the
     * request holds the provider, made with the configuration of this call.
     * Any other request has only a name, which the bound manager resolves.
     *
     * @throws PrismProviderUnresolved when the provider cannot be determined
     */
    protected static function coreHandlerFor(TextRequest|StructuredRequest $request): ?string
    {
        $sentBy = $request->sentBy();

        // The request was marked with that provider's format as it was built.
        if ($sentBy !== null && $sentBy[0] === $request->provider()) {
            return $sentBy[1];
        }

        // The bound manager decides, for a request with no provider key too: a
        // test double bound in its place may resolve any name.
        try {
            $provider = resolve(PrismManager::class)->resolve($request->provider() ?? '');
        } catch (Throwable) {
            throw new PrismProviderUnresolved;
        }

        $handler = self::handlerOf($provider, $request);

        if ($handler !== null) {
            $provider->markRequestFormat($request);
        }

        return $handler;
    }
}
