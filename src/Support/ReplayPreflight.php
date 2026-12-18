<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Maps\RequestPayloadMap as AnthropicPayload;
use Prism\Prism\Providers\Azure\Maps\MessageMap as AzureMessageMap;
use Prism\Prism\Providers\DeepSeek\Maps\MessageMap as DeepSeekMessageMap;
use Prism\Prism\Providers\Gemini\Maps\MessageMap as GeminiMessageMap;
use Prism\Prism\Providers\Groq\Maps\MessageMap as GroqMessageMap;
use Prism\Prism\Providers\Mistral\Maps\MessageMap as MistralMessageMap;
use Prism\Prism\Providers\Ollama\Maps\MessageMap as OllamaMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\RequestPayloadMap as OpenAIPayload;
use Prism\Prism\Providers\OpenRouter\Maps\MessageMap as OpenRouterMessageMap;
use Prism\Prism\Providers\Qwen\Maps\MessageMap as QwenMessageMap;
use Prism\Prism\Providers\Requesty\Maps\MessageMap as RequestyMessageMap;
use Prism\Prism\Providers\XAI\Maps\MessageMap as XAIMessageMap;
use Prism\Prism\Providers\Z\Maps\MessageMap as ZMessageMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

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
 * A handler outside this package builds nothing here.
 *
 * Nothing here sends, fetches, uploads, dispatches an event or records
 * telemetry: the builders are pure and the skeleton carries no media.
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
     * @param  class-string|string  $handler  the handler that will send the request
     *
     * @throws PrismException
     */
    public static function check(string $handler, TextRequest|StructuredRequest $request): void
    {
        if (preg_match('/\APrism\\\\Prism\\\\Providers\\\\(\w+)\\\\Handlers\\\\(ChatCompletions\\\\)?(\w+)\z/', $handler, $match) !== 1) {
            return;
        }

        [, $provider, $chatCompletions, $handlerName] = $match;

        $skeleton = clone $request;
        $skeleton->setMessages(ReplayGuards::skeleton($request->messages()));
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

        match ($provider) {
            'Anthropic' => AnthropicPayload::project($skeleton, $mode),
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
    }
}
