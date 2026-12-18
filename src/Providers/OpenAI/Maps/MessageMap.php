<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Exception;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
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
    /** @var array<int, mixed> */
    protected array $mappedMessages = [];

    /**
     * The function_calls of the latest assistant turn: the call each holds
     * (by id), and the call_id it is sent under.
     *
     * @var list<array{holds: string, callId: string}>
     */
    protected array $turn = [];

    protected bool $sawAssistant = false;

    /**
     * @param  array<int, Message>  $messages
     * @param  SystemMessage[]  $systemPrompts
     */
    public function __construct(
        protected array $messages,
        protected array $systemPrompts
    ) {
        $this->messages = array_merge(
            $this->systemPrompts,
            $this->messages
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

        self::refuseDuplicateCallIds($this->mappedMessages);

        return $this->mappedMessages;
    }

    protected function mapMessage(Message $message): void
    {
        if (! $message instanceof ToolResultMessage && ! $message instanceof AssistantMessage) {
            $this->turn = [];
        }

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
                'call_id' => $this->resultCallId($toolResult),
                'output' => $output,
            ];
        }
    }

    /**
     * The call_id a result is sent under: that of the one function_call of
     * the turn it answers holding its call, never another call's. A result
     * opening the request, before any assistant turn, answers a call the
     * server holds (`previous_response_id`) and goes under its own result id.
     *
     * @throws PrismException `unresolved_tool_result`
     */
    protected function resultCallId(ToolResult $toolResult): string
    {
        if (! $this->sawAssistant) {
            return $toolResult->toolCallResultId ?? $toolResult->toolCallId;
        }

        $held = array_values(array_filter(
            $this->turn,
            fn (array $entry): bool => $entry['holds'] === $toolResult->toolCallId,
        ));

        if (count($held) !== 1
            || ($toolResult->toolCallResultId !== null && $toolResult->toolCallResultId !== $held[0]['callId'])) {
            throw PrismException::unresolvedToolResult();
        }

        return $held[0]['callId'];
    }

    protected function mapUserMessage(UserMessage $message): void
    {
        // Attributes go beside role and content and never over them; the ones
        // that would set either are refused before anything is mapped.
        $this->mappedMessages[] = [
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => $message->text()],
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents()),
            ],
        ] + $message->additionalAttributes;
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
        $this->turn = [];
        $this->sawAssistant = true;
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
                    $this->appendFunctionCall($toolCall);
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

            if (isset($message->additionalContent['citations'])) {
                $mappedMessage['content'][0]['annotations'] = CitationsMapper::mapToOpenAI($message->additionalContent['citations'][0])['annotations'];
            }

            $this->mappedMessages[] = $mappedMessage;
        }
    }

    /**
     * A function_call for a call Prism sends itself. A call with no result id
     * (a stream or Chat Completions call) goes under its own id as the call_id
     * and carries no item id: its id is not a Responses item id.
     */
    protected function appendFunctionCall(ToolCall $toolCall): void
    {
        $callId = $toolCall->resultId ?? $toolCall->id;

        $this->mappedMessages[] = [
            ...$toolCall->resultId !== null ? ['id' => $toolCall->id] : [],
            'call_id' => $callId,
            'type' => 'function_call',
            'name' => $toolCall->name,
            'arguments' => $toolCall->argumentsAsJson(),
        ];

        $this->turn[] = ['holds' => $toolCall->id, 'callId' => $callId];
    }

    /**
     * Stored output items, as stored, then every call of the turn they do not
     * hold, so every output that follows has its function_call.
     *
     * A stored function_call holds a call only when it IS that call: the call
     * id it is sent under (the call's result id, or its id when it has none),
     * the same name and the same arguments. One that holds none of the turn's
     * calls is a call no result was checked against and is refused; one that
     * only shares a call's call_id is a duplicate.
     *
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls  the message's calls, whose arguments are already checked
     *
     * @throws PrismException `unreplayable_stored_content`, `invalid_tool_call_id`, `duplicate_tool_call_id`
     */
    protected function mapOutputItems(array $outputItems, array $toolCalls = []): void
    {
        ReplayGuards::refuseAmbiguousStoredContent($outputItems);

        $replayed = [];
        $unclaimed = [];

        foreach ($outputItems as $item) {
            if (! OutputItems::isReplayable($item)) {
                continue;
            }

            /** @var array<string, mixed> $item */
            $item = OutputItems::normalize($item);

            if ($item['type'] === 'function_call') {
                // Sent and answered under its call_id: one that is not
                // well-formed text can be neither sent nor paired.
                if (! ReplayGuards::isWellFormedId($item['call_id'] ?? null)) {
                    throw PrismException::invalidToolCallId();
                }

                if (array_key_exists('id', $item) && ! ReplayGuards::isWellFormedId($item['id'])) {
                    if (is_string($item['id']) && $item['id'] !== '') {
                        throw PrismException::invalidToolCallId();
                    }

                    // Not a non-empty string: no item id at all.
                    unset($item['id']);
                }

                $stored = new ToolCall('', is_string($item['name'] ?? null) ? $item['name'] : '', ToolCall::storableArguments($item['arguments'] ?? ''));
                $item['arguments'] = $stored->replayableArgumentsText();
                $unclaimed[count($replayed)] = ReplayGuards::canonical(json_decode($item['arguments'], true));
            }

            $replayed[] = $item;
        }

        $appended = [];

        foreach ($toolCalls as $toolCall) {
            $canonical = ReplayGuards::canonical($toolCall->argumentsAsObject());
            $callId = $toolCall->resultId ?? $toolCall->id;
            $held = null;

            foreach ($unclaimed as $index => $storedArguments) {
                if ($replayed[$index]['call_id'] === $callId
                    && ($replayed[$index]['name'] ?? null) === $toolCall->name
                    && $storedArguments === $canonical) {
                    $held = $index;

                    break;
                }
            }

            if ($held === null) {
                $appended[] = $toolCall;

                continue;
            }

            unset($unclaimed[$held]);
            $this->turn[] = ['holds' => $toolCall->id, 'callId' => $callId];
        }

        array_push($this->mappedMessages, ...$replayed);

        foreach ($appended as $toolCall) {
            $this->appendFunctionCall($toolCall);
        }

        self::refuseDuplicateCallIds($this->mappedMessages);

        if ($unclaimed !== []) {
            throw PrismException::unreplayableStoredContent();
        }
    }

    /**
     * No two function_calls, and no two outputs, share a call_id, and no two
     * function_calls share an item id: a result could not be told apart.
     *
     * @param  array<int, mixed>  $items
     *
     * @throws PrismException `duplicate_tool_call_id`
     */
    protected static function refuseDuplicateCallIds(array $items): void
    {
        foreach ([['function_call', 'call_id'], ['function_call_output', 'call_id'], ['function_call', 'id']] as [$type, $key]) {
            $seen = [];

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (($item['type'] ?? null) !== $type) {
                    continue;
                }
                if (! is_string($item[$key] ?? null)) {
                    continue;
                }
                if ($item[$key] === '') {
                    continue;
                }
                if (isset($seen[$item[$key]])) {
                    throw PrismException::duplicateToolCallId();
                }

                $seen[$item[$key]] = true;
            }
        }
    }
}
