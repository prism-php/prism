<?php

declare(strict_types=1);

namespace Prism\Prism\Structured;

use Closure;
use Prism\Prism\Concerns\CarriesStepAdmission;
use Prism\Prism\Concerns\ChecksSelf;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Concerns\HasReasoning;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\StructuredMode;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Support\CallsWithoutCallId;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Support\StoredEntries;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\UnchangedMessages;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use ReflectionMethod;

class Request implements PrismRequest
{
    use CarriesStepAdmission;
    use ChecksSelf, HasProviderOptions, HasReasoning;

    protected string $toolResultPairing = ToolCallIds::BY_ID;

    protected bool $continuesStoredResponse = false;

    protected bool $userTurnClosesStep = false;

    protected bool $callIdsPerResponse = false;

    /** Whether a conversation whose results do not all pair is refused, not sent as it is stored. */
    protected bool $everyResultPairs = false;

    /** Whether a call of the newest step has no decision yet. */
    protected bool $callWaits = false;

    /** The message addMessage() added last. */
    protected ?Message $added = null;

    /**
     * The conversation as it is stored, where the order the request needs
     * differs from it. Null while `$messages` is that conversation.
     *
     * @var Message[]|null
     */
    protected ?array $stored = null;

    /** Shared with every copy of the request. Null only where a class of the application does not call this constructor. */
    protected ?UnchangedMessages $unchanged = null;

    protected bool $readForResponse = false;

    protected bool $readAsStored = false;

    /**
     * @param  SystemMessage[]  $systemPrompts
     * @param  array<int, Message>  $messages
     * @param  array<int, Tool>  $tools
     * @param  array<string, mixed>  $clientOptions
     * @param  array{0: array<int, int>|int, 1?: Closure|int, 2?: ?callable, 3?: bool}  $clientRetry
     * @param  array<string, mixed>  $providerOptions
     * @param  array<int, ProviderTool>  $providerTools
     */
    public function __construct(
        protected array $systemPrompts,
        protected string $model,
        protected string $providerKey,
        protected ?string $prompt,
        protected array $messages,
        protected ?int $maxTokens,
        protected int|float|null $temperature,
        protected int|float|null $topP,
        protected ?int $topK,
        protected array $clientOptions,
        protected array $clientRetry,
        protected Schema $schema,
        protected StructuredMode $mode,
        protected array $tools,
        protected string|ToolChoice|null $toolChoice,
        protected int $maxSteps,
        array $providerOptions = [],
        protected array $providerTools = [],
        ?bool $reasoningEnabled = null,
    ) {
        $this->providerOptions = $providerOptions;
        $this->reasoningEnabled = $reasoningEnabled;
        $this->unchanged = new UnchangedMessages;
    }

    /**
     * @return SystemMessage[]
     */
    public function systemPrompts(): array
    {
        return $this->systemPrompts;
    }

    #[\Override]
    public function model(): string
    {
        return $this->model;
    }

    public function provider(): string
    {
        return $this->providerKey;
    }

    public function prompt(): ?string
    {
        return $this->prompt;
    }

    /**
     * @return array<int, Message>
     */
    public function messages(): array
    {
        if ($this->readForResponse) {
            return $this->allStoredMessages();
        }

        if ($this->readAsStored) {
            return StoredEntries::asStored($this->messagesBeforeResume());
        }

        try {
            return ($this->unchanged ??= new UnchangedMessages)->of(
                implode(' ', ['sent', $this->toolResultPairing, (int) $this->continuesStoredResponse, (int) $this->userTurnClosesStep, (int) $this->callIdsPerResponse]),
                $this->messages,
                fn (array $messages): array => ReplayableMessages::of($messages, $this->toolResultPairing, $this->continuesStoredResponse, $this->userTurnClosesStep, $this->callIdsPerResponse),
            );
        } catch (PrismDuplicateToolCallId|PrismUnresolvedToolResult $refusal) {
            $stored = ReplayableMessages::asStored($this->allStoredMessages(), $this->toolResultPairing);

            if ($this->everyResultPairs || ReplayableMessages::refusedAsStored($stored, $this->toolResultPairing, $this->callIdsPerResponse, $this->callWaits)) {
                throw $refusal;
            }

            return CallsWithoutCallId::asTheyWere($stored);
        }
    }

    /**
     * @internal From here on a conversation whose results do not all pair is
     * refused. Set where a tool runs before the request goes out: a provider
     * could refuse the conversation once the tool has run.
     */
    public function requireEveryResultToPair(): self
    {
        $this->everyResultPairs = true;

        return $this;
    }

    /** @internal */
    public function withWaitingCall(): self
    {
        $this->callWaits = true;

        return $this;
    }

    /** @internal */
    public function everyResultPairs(): bool
    {
        return $this->everyResultPairs;
    }

    /**
     * @internal The messages before a waiting step has its results. Read
     * messages() for the conversation as it can be sent.
     *
     * @return array<int, Message>
     */
    public function messagesBeforeResume(): array
    {
        return ($this->unchanged ??= new UnchangedMessages)->of(
            implode(' ', ['before', $this->toolResultPairing, (int) $this->callIdsPerResponse]),
            $this->messages,
            fn (array $messages): array => ReplayableMessages::beforeResume($messages, $this->toolResultPairing, $this->callIdsPerResponse),
        );
    }

    /**
     * The conversation as it is stored, with what Prism added: the messages a
     * response hands back. Read messages() for the conversation as it can be
     * sent. A request class with its own messages() decides here too.
     *
     * @return array<int, Message>
     */
    public function storedMessages(): array
    {
        if ((new ReflectionMethod($this, 'messages'))->class === self::class) {
            return $this->allStoredMessages();
        }

        $sent = $this->messages;
        $this->messages = $this->stored ?? $sent;
        $this->readForResponse = true;

        try {
            return $this->messages();
        } finally {
            $this->messages = $sent;
            $this->readForResponse = false;
        }
    }

    /**
     * @internal The whole stored conversation, whatever a request class shows
     * of it: what a resume adds its results to.
     *
     * @return array<int, Message>
     */
    public function allStoredMessages(): array
    {
        return ReplayableMessages::withoutMalformedArguments($this->stored ?? $this->messages);
    }

    /**
     * @internal Results Prism added, once where the request needs them and
     * once where the stored conversation keeps them.
     *
     * @param  Message[]  $messages
     * @param  Message[]  $stored
     */
    public function setMessagesAndStored(array $messages, array $stored): self
    {
        $this->messages = CallsWithoutCallId::asTheyWere($messages);
        $this->stored = $stored;

        return $this;
    }

    /** @internal */
    public function replaceLastMessage(Message $message): self
    {
        $this->messages = [...array_slice($this->messages, 0, -1), $message];
        $this->stored = $this->stored === null ? null : [...array_slice($this->stored, 0, -1), $message];

        return $this;
    }

    /**
     * @internal While `$read` runs, messages() gives the conversation as it is
     * stored, also when it cannot be sent as it stands.
     *
     * @param  callable(): void  $read
     */
    public function whileReadAsStored(callable $read): void
    {
        $this->readAsStored = true;

        try {
            $read();
        } finally {
            $this->readAsStored = false;
        }
    }

    /**
     * The key the provider sending this request pairs a tool result with its
     * call by: ToolCallIds::BY_NAME (the tool name), ToolCallIds::BY_ID (the
     * tool call id) or ToolCallIds::BY_CALL_ID (the OpenAI Responses
     * call_id).
     */
    public function toolResultPairing(): string
    {
        return $this->toolResultPairing;
    }

    /**
     * Whether the provider numbers the calls of each response afresh, so that
     * a call id names a call of its own step only.
     */
    public function callIdsPerResponse(): bool
    {
        return $this->callIdsPerResponse;
    }

    /**
     * @internal Set by the provider that sends the request: the key its wire
     * format pairs a tool result by (one of ToolCallIds::BY_*), and whether it
     * continues a stored response, which only the Responses format can.
     * A provider that numbers the calls of each response afresh, so that a
     * later step's call can reuse an earlier step's id, says so with
     * $callIdsPerResponse: such an id pairs only within its own step.
     */
    public function pairsToolResultsBy(string $pairing, bool $continuesStoredResponse = false, bool $userTurnClosesStep = false, bool $callIdsPerResponse = false): static
    {
        $this->callIdsPerResponse = $pairing === ToolCallIds::BY_ID && $callIdsPerResponse;
        $this->userTurnClosesStep = $pairing === ToolCallIds::BY_ID && $userTurnClosesStep;
        $this->toolResultPairing = $pairing;
        $this->continuesStoredResponse = $pairing === ToolCallIds::BY_CALL_ID && $continuesStoredResponse;

        return $this;
    }

    public function maxTokens(): ?int
    {
        return $this->maxTokens;
    }

    public function temperature(): int|float|null
    {
        return $this->temperature;
    }

    public function topP(): int|float|null
    {
        return $this->topP;
    }

    public function topK(): ?int
    {
        return $this->topK;
    }

    /**
     * @return array<string, mixed>
     */
    public function clientOptions(): array
    {
        return $this->clientOptions;
    }

    /**
     * @return array{0: array<int, int>|int, 1?: Closure|int, 2?: ?callable, 3?: bool}
     */
    public function clientRetry(): array
    {
        return $this->clientRetry;
    }

    public function schema(): Schema
    {
        return $this->schema;
    }

    public function mode(): StructuredMode
    {
        return $this->mode;
    }

    public function addMessage(Message $message): self
    {
        $this->added = $message;
        $this->messages = array_merge($this->messages, [$message]);
        $this->stored = $this->stored === null ? null : array_merge($this->stored, [$message]);

        return $this;
    }

    /**
     * @internal Whether the last message was added while the request ran, as a
     * handler does that stores a step before its calls run.
     */
    public function endsWithAddedMessage(): bool
    {
        return $this->added instanceof Message && end($this->messages) === $this->added;
    }

    /**
     * @param  Message[]  $messages
     */
    public function setMessages(array $messages): self
    {
        $this->messages = $messages;
        $this->stored = null;

        return $this;
    }

    /**
     * @return array<int, Tool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    public function toolChoice(): string|ToolChoice|null
    {
        return $this->toolChoice;
    }

    public function maxSteps(): int
    {
        return $this->maxSteps;
    }

    /**
     * @return array<int, ProviderTool>
     */
    public function providerTools(): array
    {
        return $this->providerTools;
    }

    public function resetToolChoice(): self
    {
        if (is_string($this->toolChoice) || $this->toolChoice === ToolChoice::Any) {
            $this->toolChoice = ToolChoice::Auto;
        }

        return $this;
    }
}
