<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A stored conversation can hold one turn several times: a call whose
 * arguments could not be read, and later copies of it without arguments, each
 * with a result of its own. A request holds the turn once, where it first
 * stands, with one result. The first copy can be without arguments too; the
 * recorded text says what they were. Anything that differs from such a copy is
 * left as it is, and so is a conversation in which one of the conditions fails.
 *
 * @internal
 */
class CallCopies
{
    /** What was recorded for a call that did not run, for the tool's name. */
    private const NOT_RUN = [
        'Tool call arguments for tool %s are not valid JSON',
        'Tool call arguments for tool %s are not a JSON object',
    ];

    /** What was recorded for a call that may have run, for the tool's name. */
    private const MAY_HAVE_RUN = [
        'Tool call was interrupted, it may have run',
        'Tool call has no stored result, it may have run',
    ];

    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function sentOnce(array $messages): array
    {
        $messages = array_values($messages);

        // Only messages after the first copy are taken out, so its place holds.
        for ($first = 0; isset($messages[$first]); $first++) {
            $message = $messages[$first];
            $call = $message instanceof AssistantMessage ? self::onlyCall($message) : null;

            if (! $message instanceof AssistantMessage) {
                continue;
            }

            if (! $call instanceof ToolCall) {
                continue;
            }

            if ($call->hasMalformedArguments() || StoredArguments::unreadable($message, $call) instanceof ToolCall || self::hadUnreadableArguments($messages, $first, $call)) {
                $messages = self::withoutCopiesOf($messages, $first, $message, $call);
            }
        }

        return $messages;
    }

    /**
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    protected static function withoutCopiesOf(array $messages, int $first, AssistantMessage $turn, ToolCall $call): array
    {
        $own = self::onlyResult($messages, $first, $call);

        if ($own === null) {
            return $messages;
        }

        $text = $own[1]->result;
        $kept = $messages;
        $otherCalls = false;
        $steps = array_keys(array_filter($messages, fn (Message $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== []));

        foreach ($steps as $step) {
            if ($step <= $first) {
                continue;
            }

            $copy = $messages[$step];

            if (! $copy instanceof AssistantMessage) {
                continue;
            }

            $copied = self::isCopy($turn, $call, $copy);

            if (! $copied && ! self::sharesAnId($call, $copy)) {
                $otherCalls = true;

                continue;
            }

            // The provider's own block or item names the turn. Without one the
            // id is all there is, and after another call it may be a new call.
            $result = $copied && (! $otherCalls || self::holdsProviderCall($turn, $call)) ? self::onlyResult($messages, $step, $call) : null;

            if ($result === null) {
                return $messages;
            }

            if (! self::is(self::MAY_HAVE_RUN, $text, $call->name)) {
                $text = self::is(self::MAY_HAVE_RUN, $result[1]->result, $call->name) ? $result[1]->result : $text;
            }

            unset($kept[$step], $kept[$result[0]]);
        }

        if ($text !== $own[1]->result) {
            $kept[$own[0]] = new ToolResultMessage([new ToolResult($own[1]->toolCallId, $own[1]->toolName, $own[1]->args, $text, $own[1]->toolCallResultId)]);
        }

        return array_values($kept);
    }

    /**
     * Whether a call without arguments had some that could not be read: its
     * one result is a text that is recorded for no other call.
     *
     * @param  list<Message>  $messages
     */
    protected static function hadUnreadableArguments(array $messages, int $step, ToolCall $call): bool
    {
        return $call->arguments() === []
            && self::recordsUnreadableArguments((self::onlyResult($messages, $step, $call)[1] ?? null)?->result, $call->name);
    }

    /** Whether a result is a text that is recorded only for a call whose arguments could not be read. */
    protected static function recordsUnreadableArguments(mixed $result, string $tool): bool
    {
        return self::is(self::NOT_RUN, $result, $tool);
    }

    protected static function sharesAnId(ToolCall $call, AssistantMessage $message): bool
    {
        foreach ($message->toolCalls as $other) {
            if ($other->id === $call->id || ($call->resultId !== null && $other->resultId === $call->resultId)) {
                return true;
            }
        }

        return false;
    }

    /** The one call of a turn that holds nothing else to say. */
    protected static function onlyCall(AssistantMessage $message): ?ToolCall
    {
        return count($message->toolCalls) === 1 && $message->content === '' ? array_values($message->toolCalls)[0] : null;
    }

    protected static function isCopy(AssistantMessage $turn, ToolCall $call, AssistantMessage $message): bool
    {
        $copy = self::onlyCall($message);

        return $copy instanceof ToolCall
            && $copy->id === $call->id
            && $copy->resultId === $call->resultId
            && $copy->name === $call->name
            && ! $copy->hasMalformedArguments()
            && $copy->arguments() === []
            && $message->toolApprovalRequests === []
            && $message->additionalContent === $turn->additionalContent;
    }

    protected static function holdsProviderCall(AssistantMessage $turn, ToolCall $call): bool
    {
        foreach ([['content_blocks', 'id', $call->id], ['output_items', 'call_id', $call->resultId]] as [$list, $key, $id]) {
            $stored = $turn->additionalContent[$list] ?? null;

            if ($id !== null && is_array($stored) && in_array($id, array_column($stored, $key), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one result of a step and its place, when the step has no other
     * result and no decision, and the result is a recorded text.
     *
     * @param  list<Message>  $messages
     * @return array{int, ToolResult}|null
     */
    protected static function onlyResult(array $messages, int $step, ToolCall $call): ?array
    {
        $found = null;

        for ($index = $step + 1; isset($messages[$index]); $index++) {
            $message = $messages[$index];

            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                break;
            }

            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            $results = array_values($message->toolResults);

            if ($found !== null || count($results) !== 1 || $message->toolApprovalResponses !== []) {
                return null;
            }

            $found = [$index, $results[0]];
        }

        return $found !== null
            && $found[1]->toolCallId === $call->id
            && $found[1]->toolCallResultId === $call->resultId
            && $found[1]->toolName === $call->name
            && StoredEntries::artifacts($found[1]) === []
            && self::is([...self::NOT_RUN, ...self::MAY_HAVE_RUN], $found[1]->result, $call->name)
            ? $found
            : null;
    }

    /** @param  list<string>  $texts */
    protected static function is(array $texts, mixed $result, string $name): bool
    {
        return in_array($result, array_map(fn (string $text): string => str_replace('%s', $name, $text), $texts), true);
    }
}
