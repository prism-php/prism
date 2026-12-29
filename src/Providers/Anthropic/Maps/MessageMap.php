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
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Providers\Anthropic\Concerns\NormalizesCacheControl;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\Support\Payload;
use Prism\Prism\Support\Json;
use Prism\Prism\Support\MessageFields;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\Support\StoredCitations;
use Prism\Prism\Support\ToolCallIds;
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
    /** The keys that say what a stored block is, and which call it is. */
    protected const BLOCK_KEYS = ['type', 'id', 'tool_use_id'];

    /** A stored block's position, carried through replay; no stored key can be it. */
    protected const REPLAY_SOURCE = "\0replay_source";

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

        $answered = [];

        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                $answered = [...$answered, ...array_map(fn (ToolResult $result): string => $result->toolCallId, array_values($message->toolResults))];
            }
        }

        // A tool message that holds only decisions has nothing to send.
        $messages = array_values(array_filter($messages, fn (Message $message): bool => ! $message instanceof ToolResultMessage || $message->toolResults !== []));

        // Cache hints are placed before empty assistant turns are dropped: the
        // hint reads a message's position, and dropping first would shift it.
        $mappedMessages = self::withoutEmptyAssistantMessages(self::applyCacheHints($messages, array_map(
            fn (Message $message): array => self::mapMessage($message, $requestProviderOptions, $answered),
            $messages
        )));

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
     * Refuses a reply that map() would refuse once it is stored.
     *
     * @throws PrismStoredContentRefused
     */
    public static function refuseUnsendable(AssistantMessage $reply): void
    {
        $id = fn (ToolCall $toolCall): string => $toolCall->id;

        ReplayGuards::refuseUnsendable($reply->toolCalls, $id, fn (): array => self::mapAssistantMessage($reply, array_values(array_map($id, $reply->toolCalls))));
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
     * @param  list<string>  $answered  the ids of the calls the request's results answer
     * @return array<string, mixed>
     */
    protected static function mapMessage(Message $message, array $requestProviderOptions = [], array $answered = []): array
    {
        return match ($message::class) {
            UserMessage::class => self::mapUserMessage($message, $requestProviderOptions),
            AssistantMessage::class => self::mapAssistantMessage($message, $answered),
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
                    'tool_use_id' => ToolCallIds::sent($toolResult->toolCallId),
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

        $call = new ToolCall('', '', (string) $input);

        if ($call->hasMalformedArguments()) {
            return new \stdClass;
        }

        try {
            return Json::decode((string) $input, preservingContainerTypes: true);
        } catch (JsonException) {
            return $call->argumentsAsObject();
        }
    }

    /**
     * Replay precedence: `content_blocks` (the ordered response content) >
     * `thinking_blocks` > the legacy `thinking`/`thinking_signature` pair.
     *
     * @param  list<string>  $answered  the ids of the calls the request's results answer
     * @return array<string, mixed>
     */
    protected static function mapAssistantMessage(AssistantMessage $message, array $answered = []): array
    {
        $cacheControl = self::normalizeCacheControl($message);

        if (is_array($message->additionalContent['content_blocks'] ?? null)) {
            return self::mapAssistantContentBlocks(self::pairedContentBlocks($message, $message->additionalContent['content_blocks'], $answered), $cacheControl);
        }

        $content = self::mapAssistantThinking($message);

        $citations = StoredCitations::of($message);

        if ($citations !== []) {
            foreach ($citations as $part) {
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
                'id' => ToolCallIds::sent($toolCall->id),
                'name' => $toolCall->name,
                'input' => $toolCall->argumentsAsObject(),
            ], $message->toolCalls)
            : [];

        if (isset($message->additionalContent['provider_tool_calls'])) {
            foreach (self::storedList($message->additionalContent['provider_tool_calls']) as $toolCall) {
                // Server-executed tool use only. A client `tool_use` here would
                // be a call none of the turn's tool calls made. An entry with
                // no type is server tool use, as it always has been.
                $toolCall += ['type' => 'server_tool_use'];

                if (! in_array($toolCall['type'], ContentBlocks::SERVER_TOOL_USE_TYPES, true)) {
                    throw new PrismStoredContentRefused;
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
                if (! self::isServerToolResultType($toolResult['type'] ?? null)) {
                    throw new PrismStoredContentRefused;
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
     * The stored blocks are sent in place of the turn's calls, so each stored
     * tool_use must BE one of those calls: same id, same tool name and same
     * input, with no two blocks claiming one call, and it is sent with that
     * call's own input. A client tool_result never belongs in an assistant
     * turn, and every block names its type as the provider writes it.
     * Anything else would tell the provider something about the turn's tool
     * calls that is not what they were, and the request is refused.
     *
     * Checks the blocks as they will be replayed and returns the stored blocks
     * with each paired call's input in place, for mapAssistantContentBlocks().
     *
     * A call the blocks do not hold is added after them when a result answers
     * it, so that the result has its call. A call they hold and replay leaves
     * out, one the provider declined before a fallback, is never added: a
     * result of it answers nothing and is refused.
     *
     * @param  array<array-key, mixed>  $contentBlocks
     * @param  list<string>  $answered  the ids of the calls the request's results answer
     * @return array<int, array<string, mixed>>
     *
     * @throws PrismStoredContentRefused
     * @throws PrismUnresolvedToolResult
     */
    protected static function pairedContentBlocks(AssistantMessage $message, array $contentBlocks, array $answered = []): array
    {
        // One id, one call: a turn whose calls share an id cannot say which
        // of them a stored block is.
        $ids = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $message->toolCalls);

        if (count($ids) !== count(array_unique($ids))) {
            throw new PrismStoredContentRefused;
        }

        $contentBlocks = array_values($contentBlocks);

        foreach ($contentBlocks as $key => $block) {
            // A block says what it is, and which call it is, once: a second
            // spelling could be read in place of the first.
            if (! is_array($block) || ! is_string($block['type'] ?? null) || array_key_exists(self::REPLAY_SOURCE, $block)
                || MessageFields::respells($block, self::BLOCK_KEYS) || ! ContentBlocks::isReadable($block)) {
                throw new PrismStoredContentRefused;
            }

            if ($block['type'] === 'tool_use' && ! is_string($block['id'] ?? null)) {
                throw new PrismStoredContentRefused;
            }

            // A tool_use block is sent under its own id: an empty one pairs nothing.
            if ($block['type'] === 'tool_use') {
                ToolCallIds::sent($block['id']);
            }

            // An input a host decoded as an object is the map it writes.
            if (is_object($block['input'] ?? null)) {
                $contentBlocks[$key]['input'] = ReplayGuards::asArray($block['input']);
            }
        }

        // Each block carries its position through replay, so a paired call's
        // input is written back to the very block it was compared with.
        /** @var array<int, array<string, mixed>> $contentBlocks */
        $content = ContentBlocks::forReplay(array_map(
            fn (array $block, int $key): array => [...$block, self::REPLAY_SOURCE => $key],
            $contentBlocks,
            array_keys($contentBlocks),
        ));

        $unclaimed = array_map(
            fn (ToolCall $toolCall): array => [$toolCall, ReplayGuards::canonical(ReplayGuards::callArguments($toolCall))],
            $message->toolCalls,
        );

        foreach ($content as $block) {
            $type = $block['type'] ?? null;

            // Block types are lower-case words; a type written any other way
            // (padded, cased) would pass by every check that names one.
            if (! is_string($type) || preg_match('/\A[a-z][a-z0-9_]*\z/', $type) !== 1 || $type === 'tool_result') {
                throw new PrismStoredContentRefused;
            }

            if ($type !== 'tool_use') {
                continue;
            }

            // Read as a call reads its arguments, so both sides are in one form.
            $input = ReplayGuards::canonical(ReplayGuards::callArguments(
                new ToolCall('', '', ToolCall::storableArguments($block['input'] ?? null))
            ));
            $held = null;

            foreach ($unclaimed as $key => [$toolCall, $arguments]) {
                if (($block['id'] ?? null) === $toolCall->id
                    && ($block['name'] ?? null) === $toolCall->name
                    && $input === $arguments) {
                    $held = $key;

                    break;
                }
            }

            if ($held === null) {
                throw new PrismStoredContentRefused;
            }

            // What was compared is what is sent: the call's own arguments.
            // Held as a map, the form replay reads a stored input in.
            $contentBlocks[$block[self::REPLAY_SOURCE]]['input'] = ReplayGuards::asArray(ReplayGuards::callArguments($unclaimed[$held][0]));
            unset($unclaimed[$held]);
        }

        $stored = array_column(array_filter($contentBlocks, fn (array $block): bool => $block['type'] === 'tool_use'), 'id');

        foreach ($unclaimed as [$toolCall]) {
            if (! in_array($toolCall->id, $answered, true)) {
                continue;
            }

            if (in_array($toolCall->id, $stored, true)) {
                throw new PrismUnresolvedToolResult;
            }

            $contentBlocks[] = [
                'type' => 'tool_use',
                'id' => $toolCall->id,
                'name' => $toolCall->name,
                'input' => ReplayGuards::asArray(ReplayGuards::callArguments($toolCall)),
            ];
        }

        return $contentBlocks;
    }

    /**
     * @param  array<int, array<string, mixed>>  $contentBlocks
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<string, mixed>
     */
    protected static function mapAssistantContentBlocks(array $contentBlocks, ?array $cacheControl): array
    {
        $content = ContentBlocks::forReplay($contentBlocks);

        return [
            'role' => 'assistant',
            'content' => $cacheControl === null ? $content : ContentBlocks::withCacheControl($content, $cacheControl),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws PrismStoredContentRefused for anything but a list of objects
     */
    protected static function storedList(mixed $stored): array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            throw new PrismStoredContentRefused;
        }

        foreach ($stored as $item) {
            if (! is_array($item)) {
                throw new PrismStoredContentRefused;
            }
        }

        /** @var list<array<string, mixed>> $stored */
        return $stored;
    }

    protected static function isServerToolResultType(mixed $type): bool
    {
        // Written as the provider writes it: a lower-case server tool's name
        // before `_tool_result`. A client `tool_result` has no such name.
        return is_string($type) && preg_match('/\A[a-z][a-z0-9_]*_tool_result\z/', $type) === 1;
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

            foreach ($blocks as $block) {
                if (! is_array($block) || ! in_array($block['type'] ?? null, ContentBlocks::THINKING_TYPES, true)
                    || MessageFields::respells($block, self::BLOCK_KEYS) || ! ContentBlocks::isReadable($block)) {
                    throw new PrismStoredContentRefused;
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
