<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Maps;

use Exception;
use Illuminate\Support\Arr;
use JsonException;
use Prism\Prism\Concerns\FiltersEmptyValues;
use Prism\Prism\Contracts\DeclaresCacheStability;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Concerns\NormalizesCacheControl;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\Support\Payload;
use Prism\Prism\Support\Json;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

class MessageMap
{
    use FiltersEmptyValues;
    use NormalizesCacheControl;

    /**
     * @param  array<int, Message>  $messages
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<int, mixed>
     */
    public static function map(array $messages, array $requestProviderOptions = []): array
    {
        if (array_filter($messages, fn (Message $message): bool => $message instanceof SystemMessage) !== []) {
            throw new PrismException('Anthropic does not support SystemMessages in the messages array. Use withSystemPrompt or withSystemPrompts instead.');
        }

        // Cache hints are placed before empty assistant turns are dropped: the
        // hint reads a message's position, and dropping first would shift it.
        $mappedMessages = self::withoutEmptyAssistantMessages(self::applyCacheHints($messages, array_map(
            fn (Message $message): array => self::mapMessage($message, $requestProviderOptions),
            $messages
        )));

        self::refuseUnpairedBlocks($mappedMessages);

        if (isset($requestProviderOptions['tool_result_cache_type'])) {
            $lastToolResultIndex = null;

            for ($i = count($mappedMessages) - 1; $i >= 0; $i--) {
                if ($mappedMessages[$i]['role'] === 'user' &&
                    isset($mappedMessages[$i]['content'][0]['type']) &&
                    $mappedMessages[$i]['content'][0]['type'] === 'tool_result') {
                    $lastToolResultIndex = $i;
                    break;
                }
            }

            if ($lastToolResultIndex !== null) {
                $lastContent = &$mappedMessages[$lastToolResultIndex]['content'];
                $lastContent[count($lastContent) - 1]['cache_control'] = [
                    'type' => $requestProviderOptions['tool_result_cache_type'],
                ];
            }
        }

        return $mappedMessages;
    }

    /**
     * @param  SystemMessage[]  $messages
     * @return array<int, mixed>
     */
    public static function mapSystemMessages(array $messages): array
    {
        return array_map(
            self::mapSystemMessage(...),
            $messages
        );
    }

    /**
     * An assistant turn with nothing to replay (a refusal before any output)
     * reads to the model as a reply it skipped, so it is left out.
     *
     * @param  array<int, array<string, mixed>>  $mappedMessages
     * @return array<int, array<string, mixed>>
     */
    protected static function withoutEmptyAssistantMessages(array $mappedMessages): array
    {
        return array_values(array_filter(
            $mappedMessages,
            fn (array $message): bool => $message['role'] !== 'assistant' || $message['content'] !== []
        ));
    }

    /**
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<string, mixed>
     */
    protected static function mapMessage(Message $message, array $requestProviderOptions = []): array
    {
        return match ($message::class) {
            UserMessage::class => self::mapUserMessage($message, $requestProviderOptions),
            AssistantMessage::class => self::mapAssistantMessage($message),
            ToolResultMessage::class => self::mapToolResultMessage($message),
            default => throw new Exception('Could not map message type '.$message::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapSystemMessage(SystemMessage $systemMessage): array
    {
        return self::withoutEmptyValues([
            'type' => 'text',
            'text' => $systemMessage->content,
            'cache_control' => self::normalizeCacheControl($systemMessage),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapToolResultMessage(ToolResultMessage $message): array
    {
        $toolResults = $message->toolResults;
        $totalResults = count($toolResults);

        return [
            'role' => 'user',
            'content' => array_map(function (ToolResult $toolResult, int $index) use ($message, $totalResults): array {
                // Only add cache_control to the last tool result
                $isLastResult = $index === $totalResults - 1;

                // Payload::compact, not withoutEmptyValues: a tool result
                // may be the integer 0, which is real output.
                return Payload::compact([
                    'type' => 'tool_result',
                    'tool_use_id' => $toolResult->toolCallId,
                    'content' => $toolResult->result,
                    'cache_control' => $isLastResult ? self::normalizeCacheControl($message) : null,
                ]);
            }, $toolResults, array_keys($toolResults)),
        ];
    }

    /**
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<string, mixed>
     */
    protected static function mapUserMessage(UserMessage $message, array $requestProviderOptions = []): array
    {
        $cacheControl = self::normalizeCacheControl($message);

        return [
            'role' => 'user',
            'content' => self::cacheFinalContentBlock([
                self::withoutEmptyValues([
                    'type' => 'text',
                    'text' => $message->text(),
                ]),
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents(), requestProviderOptions: $requestProviderOptions),
            ], $cacheControl),
        ];
    }

    /**
     * A provider tool's input for replay. The API requires an object, so input
     * that is not one is sent empty rather than failing the whole request.
     */
    protected static function providerToolInput(mixed $input): mixed
    {
        if ($input === null || $input === '') {
            return new \stdClass;
        }

        // Input stored decoded: an object stays one; anything else is not.
        if (is_array($input)) {
            return $input === [] || ! array_is_list($input) ? (object) $input : new \stdClass;
        }

        if (! is_string($input)) {
            return new \stdClass;
        }

        $call = new ToolCall('', '', $input);

        if ($call->hasMalformedArguments()) {
            return new \stdClass;
        }

        try {
            return Json::decode($input, preservingContainerTypes: true);
        } catch (JsonException) {
            return $call->argumentsAsObject();
        }
    }

    /**
     * Replay precedence: `content_blocks` (the ordered response content) >
     * `thinking_blocks` > the legacy `thinking`/`thinking_signature` pair.
     *
     * @return array<string, mixed>
     */
    protected static function mapAssistantMessage(AssistantMessage $message): array
    {
        $cacheControl = self::normalizeCacheControl($message);

        if (is_array($message->additionalContent['content_blocks'] ?? null)) {
            return self::mapAssistantContentBlocks($message, $message->additionalContent['content_blocks'], $cacheControl);
        }

        $content = self::mapAssistantThinking($message);

        if (isset($message->additionalContent['citations'])) {
            foreach ($message->additionalContent['citations'] as $part) {
                $content[] = self::withoutEmptyValues(CitationsMapper::mapToAnthropic($part));
            }
        } elseif ($message->content !== '') {
            $content[] = self::withoutEmptyValues([
                'type' => 'text',
                'text' => $message->content,
            ]);
        }

        $toolCalls = $message->toolCalls
            ? array_map(fn (ToolCall $toolCall): array => [
                'type' => 'tool_use',
                'id' => $toolCall->id,
                'name' => $toolCall->name,
                'input' => $toolCall->argumentsAsObject(),
            ], $message->toolCalls)
            : [];

        if (isset($message->additionalContent['provider_tool_calls'])) {
            foreach (self::storedList($message->additionalContent['provider_tool_calls']) as $toolCall) {
                // Server-executed tool use only. A client `tool_use` here would
                // be a call no tool result was checked against.
                $toolCall += ['type' => 'server_tool_use'];
                ReplayGuards::refuseAmbiguousStoredContent([$toolCall]);

                if (! in_array($toolCall['type'], ContentBlocks::SERVER_TOOL_USE_TYPES, true)) {
                    throw PrismException::unreplayableStoredContent();
                }

                $content[] = Payload::compact([
                    'type' => $toolCall['type'],
                    'id' => $toolCall['id'] ?? null,
                    'name' => $toolCall['name'] ?? null,
                    'input' => self::providerToolInput($toolCall['input'] ?? null),
                ]);
            }
        }

        if (isset($message->additionalContent['provider_tool_results'])) {
            foreach (self::storedList($message->additionalContent['provider_tool_results']) as $toolResult) {
                // A server tool's result only, never a client `tool_result`.
                ReplayGuards::refuseAmbiguousStoredContent([$toolResult]);

                if (! self::isServerToolResultType($toolResult['type'])) {
                    throw PrismException::unreplayableStoredContent();
                }

                $content[] = Payload::compact([
                    'type' => $toolResult['type'],
                    'tool_use_id' => $toolResult['tool_use_id'] ?? null,
                    'content' => $toolResult['content'] ?? null,
                ]);
            }
        }

        return [
            'role' => 'assistant',
            'content' => self::cacheFinalContentBlock(array_merge($content, $toolCalls), $cacheControl),
        ];
    }

    /**
     * Turn a portable stability declaration into Anthropic's breakpoint.
     *
     * THE RULE IS A DEFINITION, NOT A HEURISTIC. A breakpoint says "everything
     * before this is the same next turn", so it belongs after the last STABLE
     * message that precedes the first VOLATILE one. Deriving it means a caller
     * says what they know -- which parts change -- without counting markers or
     * learning that Anthropic allows four.
     *
     * Exactly one breakpoint is derived, and only when the caller placed none
     * themselves. Someone who has written `cacheType` is working in Anthropic's
     * idiom already; adding to their marks would spend one of the four they are
     * budgeting. A volatile-first conversation gets nothing, because nothing
     * stable precedes it -- there is no prefix to cache.
     *
     * @param  array<int, Message>  $messages
     * @param  array<int, array<string, mixed>>  $mapped
     * @return array<int, array<string, mixed>>
     */
    protected static function applyCacheHints(array $messages, array $mapped): array
    {
        // A caller who has already placed a breakpoint is working in
        // Anthropic's idiom and budgeting against its limit of four. Read from
        // the MAPPED payload rather than from the messages, so any route to a
        // mark -- a message's `cacheType`, a tool result's, a request option --
        // counts as the caller having taken charge.
        if (str_contains(json_encode($mapped) ?: '', 'cache_control')) {
            return $mapped;
        }

        $messages = array_values($messages);
        $mapped = array_values($mapped);
        $breakpoint = null;

        foreach ($messages as $index => $message) {
            if (! $message instanceof DeclaresCacheStability) {
                continue;
            }

            $stability = $message->cacheStability();

            if ($stability === CacheStability::Volatile) {
                break;
            }

            if ($stability === CacheStability::Stable && ($mapped[$index]['content'] ?? []) !== []) {
                $breakpoint = $index;
            }
        }

        if ($breakpoint === null || ! isset($mapped[$breakpoint]['content'])) {
            return $mapped;
        }

        $hinted = $messages[$breakpoint];
        $ttl = $hinted instanceof DeclaresCacheStability ? $hinted->cacheTtl() : null;

        $mapped[$breakpoint]['content'] = self::cacheFinalContentBlock(
            $mapped[$breakpoint]['content'],
            Arr::whereNotNull(['type' => 'ephemeral', 'ttl' => $ttl]),
        );

        return $mapped;
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<int, array<string, mixed>>
     */
    protected static function cacheFinalContentBlock(array $content, ?array $cacheControl): array
    {
        // One breakpoint per message, on its final block that can carry one
        // (thinking blocks cannot), never on every part.
        return $cacheControl === null ? $content : ContentBlocks::withCacheControl($content, $cacheControl);
    }

    /**
     * The stored blocks of a turn, then every call of the turn they do not
     * hold, so a tool result never goes out without its tool_use.
     *
     * A stored tool_use holds a call only when it IS that call: same id, same
     * name, same input. One that holds none of the turn's calls is a call no
     * result was checked against, and is refused; one that only shares a
     * call's id is a duplicate.
     *
     * @param  array<array-key, mixed>  $contentBlocks
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<string, mixed>
     */
    protected static function mapAssistantContentBlocks(AssistantMessage $message, array $contentBlocks, ?array $cacheControl): array
    {
        ReplayGuards::refuseAmbiguousStoredContent($contentBlocks);

        /** @var array<int, array<string, mixed>> $contentBlocks */
        $content = ContentBlocks::forReplay($contentBlocks);

        foreach ($content as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                throw PrismException::unreplayableStoredContent();
            }
        }

        $unclaimed = [];

        foreach ($content as $index => $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                if (! ReplayGuards::isWellFormedId($block['id'] ?? null)) {
                    throw PrismException::invalidToolCallId();
                }

                $unclaimed[$index] = ReplayGuards::canonical($block['input'] ?? null);
            }
        }

        foreach ($message->toolCalls as $toolCall) {
            $input = $toolCall->argumentsAsObject();
            $canonical = ReplayGuards::canonical($input);
            $held = null;

            foreach ($unclaimed as $index => $storedInput) {
                if ($content[$index]['id'] === $toolCall->id
                    && ($content[$index]['name'] ?? null) === $toolCall->name
                    && $storedInput === $canonical) {
                    $held = $index;

                    break;
                }
            }

            if ($held !== null) {
                unset($unclaimed[$held]);

                continue;
            }

            $content[] = [
                'type' => 'tool_use',
                'id' => $toolCall->id,
                'name' => $toolCall->name,
                'input' => $input,
            ];
        }

        self::refuseDuplicateIds([['content' => $content]]);

        if ($unclaimed !== []) {
            throw PrismException::unreplayableStoredContent();
        }

        return [
            'role' => 'assistant',
            'content' => $cacheControl === null ? $content : ContentBlocks::withCacheControl($content, $cacheControl),
        ];
    }

    /**
     * The request as Anthropic pairs it: no two tool-use blocks (client,
     * server or MCP) share an id, no two results name one, every id is a
     * non-empty well-formed string, and every client tool_result after an
     * assistant turn answers exactly one tool_use of the last assistant turn
     * before it.
     *
     * @param  array<int, array<string, mixed>>  $mappedMessages
     *
     * @throws PrismException `invalid_tool_call_id`, `duplicate_tool_call_id`, `unresolved_tool_result`
     */
    protected static function refuseUnpairedBlocks(array $mappedMessages): void
    {
        self::refuseDuplicateIds($mappedMessages);
        $lastAssistant = null;

        foreach ($mappedMessages as $message) {
            if (($message['role'] ?? null) === 'assistant') {
                $lastAssistant = $message;

                continue;
            }

            foreach (self::blocksOf($message) as $block) {
                // Results before any assistant turn continue a conversation
                // held elsewhere; the conversation checks refuse any that name
                // a call of this request. Anthropic reads consecutive user
                // turns as one, so a result answers the last assistant turn.
                if (($block['type'] ?? null) !== 'tool_result') {
                    continue;
                }
                if ($lastAssistant === null) {
                    continue;
                }
                $holders = 0;

                foreach (self::blocksOf($lastAssistant) as $candidate) {
                    if (($candidate['type'] ?? null) === 'tool_use' && ($candidate['id'] ?? null) === $block['tool_use_id']) {
                        $holders++;
                    }
                }

                if ($holders !== 1) {
                    throw PrismException::unresolvedToolResult();
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $mappedMessages
     *
     * @throws PrismException `invalid_tool_call_id`, `duplicate_tool_call_id`
     */
    protected static function refuseDuplicateIds(array $mappedMessages): void
    {
        $useIds = [];
        $resultIds = [];

        foreach ($mappedMessages as $message) {
            foreach (self::blocksOf($message) as $block) {
                $type = $block['type'] ?? null;

                if (in_array($type, ['tool_use', ...ContentBlocks::SERVER_TOOL_USE_TYPES], true)) {
                    $id = $block['id'] ?? null;

                    if (! ReplayGuards::isWellFormedId($id)) {
                        throw PrismException::invalidToolCallId();
                    }

                    if (isset($useIds[$id])) {
                        throw PrismException::duplicateToolCallId();
                    }

                    $useIds[$id] = true;
                } elseif (is_string($type) && ($type === 'tool_result' || str_ends_with($type, '_tool_result'))) {
                    $id = $block['tool_use_id'] ?? null;

                    if (! ReplayGuards::isWellFormedId($id)) {
                        throw PrismException::invalidToolCallId();
                    }

                    if (isset($resultIds[$id])) {
                        throw PrismException::duplicateToolCallId();
                    }

                    $resultIds[$id] = true;
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return list<array<string, mixed>>
     */
    protected static function blocksOf(array $message): array
    {
        $content = $message['content'] ?? null;

        return is_array($content) ? array_values(array_filter($content, is_array(...))) : [];
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws PrismException `unreplayable_stored_content` for anything but a list
     */
    protected static function storedList(mixed $stored): array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            throw PrismException::unreplayableStoredContent();
        }

        foreach ($stored as $item) {
            if (! is_array($item)) {
                throw PrismException::unreplayableStoredContent();
            }
        }

        /** @var list<array<string, mixed>> $stored */
        return $stored;
    }

    protected static function isServerToolResultType(mixed $type): bool
    {
        return is_string($type) && $type !== 'tool_result' && str_ends_with($type, '_tool_result');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function mapAssistantThinking(AssistantMessage $message): array
    {
        if (is_array($message->additionalContent['thinking_blocks'] ?? null)) {
            // Replayed as stored, so only what may be there: thinking and
            // redacted thinking. Anything else would reach the provider unchecked.
            $blocks = array_values($message->additionalContent['thinking_blocks']);
            ReplayGuards::refuseAmbiguousStoredContent($blocks);

            foreach ($blocks as $block) {
                if (! in_array($block['type'] ?? null, ContentBlocks::THINKING_TYPES, true)) {
                    throw PrismException::unreplayableStoredContent();
                }
            }

            return $blocks;
        }

        if (isset($message->additionalContent['thinking']) && isset($message->additionalContent['thinking_signature'])) {
            return [[
                'type' => 'thinking',
                'thinking' => $message->additionalContent['thinking'],
                'signature' => $message->additionalContent['thinking_signature'],
            ]];
        }

        return [];
    }

    /**
     * @param  Image[]  $parts
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<int, mixed>
     */
    protected static function mapImageParts(array $parts, ?array $cacheControl = null): array
    {
        return array_map(
            fn (Image $image): array => (new ImageMapper($image, $cacheControl))->toPayload(),
            $parts
        );
    }

    /**
     * @param  Document[]  $parts
     * @param  array<string, mixed>|null  $cacheControl
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<int, mixed>
     */
    protected static function mapDocumentParts(array $parts, ?array $cacheControl = null, array $requestProviderOptions = []): array
    {
        return array_map(
            fn (Document $document): array => (new DocumentMapper($document, $cacheControl, $requestProviderOptions))->toPayload(),
            $parts
        );
    }
}
