<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Exception;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Exceptions\PrismReservedMessageAttribute;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Providers\OpenAI\Support\ResponsesEvent;
use Prism\Prism\Support\CallsWithoutCallId;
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
    /** @var array<int, mixed> */
    protected array $mappedMessages = [];

    /** @var array<int, list<?string>> per mapped function_call, the ids of the call it holds */
    protected array $callNames = [];

    /** @var array<int, true> the places where an assistant message begins, one that sends no item too */
    protected array $assistantBegins = [];

    /**
     * @param  array<int, Message>  $messages
     * @param  SystemMessage[]  $systemPrompts
     */
    public function __construct(
        protected array $messages,
        protected array $systemPrompts,
        protected bool $continuesStoredResponse = false,
        protected bool $everyResultPairs = true,
    ) {
        $this->messages = array_merge(
            $this->systemPrompts,
            CallsWithoutCallId::pairedByTheirOwnId($this->messages)
        );
    }

    /**
     * @return array<int, mixed>
     */
    public function __invoke(): array
    {
        array_map(
            $this->mapMessage(...),
            $this->messages
        );

        $this->refuseOutputsAnsweringNoCall($this->mappedMessages);

        return $this->mappedMessages;
    }

    /**
     * Refuses a reply that a request would refuse once it is stored, each of
     * its calls with a result.
     *
     * @throws PrismStoredContentRefused
     */
    public static function refuseUnsendable(AssistantMessage $reply): void
    {
        $callId = fn (ToolCall $toolCall): string => $toolCall->resultId ?? $toolCall->id;
        $results = new ToolResultMessage(array_values(array_map(
            fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall->id, $toolCall->name, [], '', $callId($toolCall)),
            $reply->toolCalls,
        )));

        ReplayGuards::refuseUnsendable($reply->toolCalls, $callId, fn (): array => (new self([$reply, $results], []))());
    }

    /**
     * A function_call or function_call_output with no call_id is invalid, and
     * two outputs for one function_call with no assistant message between them
     * cannot be told apart: both refused,
     * also when the request continues a stored response. A later function_call
     * can use the call_id again once the one before it has its output. Otherwise
     * an output answers the function_call sent before it under the same
     * call_id: that is the only key on the wire, so it alone is judged. One
     * whose call_id is that of no function_call sent before it answers
     * nothing and is refused, unless the request continues a stored response
     * (`previous_response_id`) and the output names no call of the request at
     * all: then it answers a call the provider holds. Without
     * $everyResultPairs only the ids are checked, and the provider decides.
     *
     * @param  array<int, mixed>  $items
     *
     * @throws PrismDuplicateToolCallId
     * @throws PrismInvalidToolCallId
     * @throws PrismUnresolvedToolResult
     */
    protected function refuseOutputsAnsweringNoCall(array $items): void
    {
        $usable = fn (mixed $name): bool => ! ToolCallIds::isEmpty($name);
        $namesOf = fn (int $index, array $item): array => array_values(array_filter(
            [$item['id'] ?? null, $item['call_id'] ?? null, ...($this->callNames[$index] ?? [])],
            $usable,
        ));
        $everyName = [];

        foreach ($items as $index => $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'function_call') {
                foreach ($namesOf($index, $item) as $name) {
                    $everyName[$name] = true;
                }
            }
        }

        $sent = [];
        $answered = $answeredHere = [];

        foreach ($items as $index => $item) {
            // As ReplayableMessages does it: two outputs compete only where no
            // assistant message stands between them.
            if (isset($this->assistantBegins[$index])) {
                $answeredHere = [];
            }

            $type = is_array($item) ? ($item['type'] ?? null) : null;

            if ($type !== 'function_call' && $type !== 'function_call_output') {
                continue;
            }

            $callId = $item['call_id'] ?? null;

            if (! $usable($callId)) {
                throw new PrismInvalidToolCallId;
            }

            if (! $this->everyResultPairs) {
                continue;
            }

            if ($type === 'function_call') {
                if (isset($sent[$callId]) && ! isset($answered[$callId])) {
                    throw new PrismDuplicateToolCallId;
                }

                unset($answered[$callId]);
                $sent[$callId] = [...$sent[$callId] ?? [], ...$namesOf($index, $item)];

                continue;
            }

            // Its call was cut away with the start of the conversation.
            if ($sent === []) {
                continue;
            }

            if (isset($answeredHere[$callId])) {
                throw new PrismDuplicateToolCallId;
            }

            $answered[$callId] = $answeredHere[$callId] = true;

            if (isset($sent[$callId])) {
                continue;
            }

            if (! $this->continuesStoredResponse || isset($everyName[$callId])) {
                throw new PrismUnresolvedToolResult;
            }
        }
    }

    protected function mapMessage(Message $message): void
    {
        match ($message::class) {
            UserMessage::class => $this->mapUserMessage($message),
            AssistantMessage::class => $this->mapAssistantMessage($message),
            ToolResultMessage::class => $this->mapToolResultMessage($message),
            SystemMessage::class => $this->mapSystemMessage($message),
            default => throw new Exception('Could not map message type '.$message::class),
        };
    }

    protected function mapSystemMessage(SystemMessage $message): void
    {
        $this->mappedMessages[] = [
            'role' => 'system',
            'content' => $message->content,
        ];
    }

    protected function mapToolResultMessage(ToolResultMessage $message): void
    {
        foreach ($message->toolResults as $toolResult) {
            $output = $toolResult->result;
            if (! is_string($output)) {
                $output = is_array($output) ? json_encode(
                    $output,
                    JSON_THROW_ON_ERROR,
                ) : strval($output);
            }

            $this->mappedMessages[] = [
                'type' => 'function_call_output',
                'call_id' => $toolResult->toolCallResultId,
                'output' => $output,
            ];
        }
    }

    protected function mapUserMessage(UserMessage $message): void
    {
        $mapped = [
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => $message->text()],
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents()),
            ],
        ];

        // The message's own attributes go with it, but never as a field the
        // mapping writes, one that says what the item is or one of a call, in
        // any casing. A key that hides one of these is refused.
        if (MessageFields::disguises($message->additionalAttributes, [...MessageFields::RESERVED, ...MessageFields::OF_A_CALL])) {
            throw new PrismReservedMessageAttribute;
        }

        $this->mappedMessages[] = [...$mapped, ...MessageFields::without($message->additionalAttributes, [...array_keys($mapped), ...MessageFields::OF_A_CALL])];
    }

    /**
     * @param  Image[]  $images
     * @return array<int, mixed>
     */
    protected static function mapImageParts(array $images): array
    {
        return array_map(fn (Image $image): array => (new ImageMapper($image))->toPayload(), $images);
    }

    /**
     * @param  Document[]  $documents
     * @return array<int,mixed>
     */
    protected static function mapDocumentParts(array $documents): array
    {
        return array_map(fn (Document $document): array => (new DocumentMapper($document))->toPayload(), $documents);
    }

    protected function mapAssistantMessage(AssistantMessage $message): void
    {
        $this->assistantBegins[count($this->mappedMessages)] = true;

        $outputItems = $message->additionalContent['output_items'] ?? null;

        if (is_array($outputItems) && $outputItems !== []) {
            $this->mapOutputItems($outputItems, $message->toolCalls);

            return;
        }

        if ($message->toolCalls !== []) {
            $grouped = collect($message->toolCalls)
                ->groupBy(fn (ToolCall $toolCall): string => $toolCall->reasoningId ?? '');

            foreach ($grouped as $reasoningId => $toolCalls) {
                $first = $toolCalls->first();

                if ($reasoningId !== '' && $first instanceof ToolCall) {
                    $this->mappedMessages[] = [
                        'type' => 'reasoning',
                        'id' => $first->reasoningId,
                        'summary' => $first->reasoningSummary ?? [],
                    ];
                }

                foreach ($toolCalls as $toolCall) {
                    $this->callNames[count($this->mappedMessages)] = [$toolCall->id, $toolCall->resultId];
                    $this->mappedMessages[] = [
                        // An item id is optional: only the provider's own is sent, not a
                        // call_id in its place or one made here for a streamed call.
                        ...($toolCall->id === $toolCall->resultId || str_starts_with($toolCall->id, 'openai_') ? [] : ['id' => $toolCall->id]),
                        'call_id' => $toolCall->resultId,
                        'type' => 'function_call',
                        'name' => $toolCall->name,
                        'arguments' => $toolCall->argumentsAsJson(),
                    ];
                }
            }
        }

        if ($message->content !== '') {
            $mappedMessage = [
                'role' => 'assistant',
                'content' => [
                    [
                        'type' => 'output_text',
                        'text' => $message->content,
                    ],
                ],
            ];

            $citations = StoredCitations::of($message);

            if ($citations !== []) {
                $mappedMessage['content'][0]['annotations'] = CitationsMapper::mapToOpenAI($citations[0])['annotations'];
            }

            $this->mappedMessages[] = $mappedMessage;
        }
    }

    /**
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls  the message's calls, whose arguments are already checked
     */
    protected function mapOutputItems(array $outputItems, array $toolCalls = []): void
    {
        $held = self::pairFunctionCalls($outputItems, $toolCalls);

        foreach ($outputItems as $key => $item) {
            if (OutputItems::isReplayable($item)) {
                /** @var array<string, mixed> $item */
                $item = OutputItems::normalize($item);

                // The provider's own message, so the assistant's: a request has to say it.
                if ($item['type'] === 'message') {
                    $item['role'] ??= 'assistant';
                }

                // The arguments go out as the call's own, the same replay every
                // other path sends (unusable arguments as none), never as the
                // stored text: what was compared is what is sent.
                if (isset($held[$key])) {
                    $item['arguments'] = $held[$key]->replayableArgumentsText();
                    $this->callNames[count($this->mappedMessages)] = [$held[$key]->id, $held[$key]->resultId];
                }

                $this->mappedMessages[] = $item;
            }
        }
    }

    /**
     * The stored items are sent in place of the turn's calls, so each stored
     * function_call must BE one of those calls: the call's call_id, tool name
     * and arguments (as they would be sent), with no two items claiming one
     * call. Results pair by call_id, so an item sharing only an item id holds
     * no call. (The item id itself is the provider's reference and may arrive
     * after the call was named, so it is not compared.) A stored message item
     * is the assistant's own, and says so (in a turn without a call it can
     * leave that out), and no stored item is a client tool result. Anything else would tell the
     * provider something about the turn that is not what it was, and the
     * request is refused.
     *
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls
     * @return array<array-key, ToolCall> per stored function_call (by its key), the call it holds
     *
     * @throws PrismStoredContentRefused
     */
    protected static function pairFunctionCalls(array $outputItems, array $toolCalls): array
    {
        // One call_id, one call: a turn whose calls share one cannot say which
        // of them a stored function_call is.
        $callIds = array_map(fn (ToolCall $toolCall): string => $toolCall->resultId ?? $toolCall->id, $toolCalls);

        if (count($callIds) !== count(array_unique($callIds))) {
            throw new PrismStoredContentRefused;
        }

        $unclaimed = array_map(
            fn (ToolCall $toolCall): array => [$toolCall, ReplayGuards::canonical(ReplayGuards::callArguments($toolCall))],
            $toolCalls,
        );
        $pairs = [];
        $holdsCall = $toolCalls !== [] || OutputItems::hasFunctionCall($outputItems);

        foreach ($outputItems as $itemKey => $item) {
            // A client tool result is never part of an assistant turn.
            if (is_array($item) && ($item['type'] ?? null) === 'function_call_output') {
                throw new PrismStoredContentRefused;
            }

            if (! OutputItems::isReplayable($item)) {
                continue;
            }

            /** @var array<string, mixed> $item */
            // An item says what it is, whose it is and which call it is once:
            // a second spelling could be read in place of the first.
            if (MessageFields::respells($item, [...MessageFields::RESERVED, 'call_id']) || ! ResponsesEvent::isItem($item)) {
                throw new PrismStoredContentRefused;
            }

            if ($item['type'] === 'message' && ($item['role'] ?? ($holdsCall ? null : 'assistant')) !== 'assistant') {
                throw new PrismStoredContentRefused;
            }

            if ($item['type'] !== 'function_call') {
                continue;
            }

            $arguments = ReplayGuards::canonical(ReplayGuards::callArguments(
                new ToolCall('', '', ToolCall::storableArguments($item['arguments'] ?? ''))
            ));
            $held = null;

            foreach ($unclaimed as $key => [$toolCall, $callArguments]) {
                if (($item['call_id'] ?? null) === ($toolCall->resultId ?? $toolCall->id)
                    && ($item['name'] ?? null) === $toolCall->name
                    && $arguments === $callArguments) {
                    $held = $key;

                    break;
                }
            }

            if ($held === null) {
                throw new PrismStoredContentRefused;
            }

            $pairs[$itemKey] = $unclaimed[$held][0];
            unset($unclaimed[$held]);
        }

        return $pairs;
    }
}
