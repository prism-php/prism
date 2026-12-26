<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

/**
 * An application can read a conversation back and put null or a plain array
 * into a list of a typed message. A check that only compares passes over such
 * an entry; the stored list keeps it.
 *
 * @internal
 */
class StoredEntries
{
    /** @var WeakMap<ToolApprovalResponse, list<mixed>>|null  by each answer made here the entry it stands for, or none beside the first */
    protected static ?WeakMap $standsFor = null;

    /**
     * The entries of a stored list that are of this class, by their place.
     *
     * @template T of object
     *
     * @param  array<mixed>  $entries
     * @param  class-string<T>  $class
     * @return array<T>
     */
    public static function of(array $entries, string $class): array
    {
        $found = [];

        foreach ($entries as $at => $entry) {
            if ($entry instanceof $class) {
                $found[$at] = $entry;
            }
        }

        return $found;
    }

    /**
     * The conversation without what is no message, and each turn without what
     * is no call. The very list it was given when nothing has to go.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function readable(array $messages): array
    {
        $readable = self::of($messages, Message::class);
        $whole = count($readable) === count($messages);

        foreach (self::of($readable, AssistantMessage::class) as $at => $turn) {
            $calls = self::of($turn->toolCalls, ToolCall::class);

            if (count($calls) === count($turn->toolCalls)) {
                continue;
            }

            $readable[$at] = $turn->withToolCalls($calls);
            $whole = false;
        }

        return $whole ? $messages : array_values($readable);
    }

    /**
     * The conversation with an answer in place of each stored decision that
     * cannot be read. It can be a denial, so it counts as one that names no
     * question: no waiting call of its step runs, and the model reads that
     * the stored answer was not a clear yes.
     *
     * A denial under an id that only looks like that of a question asked before
     * it counts for that question, and for each one it looks like. One under the
     * id of a call counts for the newest question about that call, and for that
     * about each other call of its step with this id as its second. An approval
     * has to name its question exactly. An answer that says neither yes nor no
     * and names neither of them counts like one that cannot be read.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function withEveryDecision(array $messages): array
    {
        return self::withDecisions($messages, self::standIns(...));
    }

    /**
     * The same messages with what is stored in place of each such answer.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function asStored(array $messages): array
    {
        return self::withDecisions($messages, fn (mixed $entry): array => $entry instanceof ToolApprovalResponse ? self::$standsFor[$entry] ?? [$entry] : [$entry]);
    }

    /**
     * The artifacts of a stored result. One that an earlier version
     * serialized does not have them.
     *
     * @return array<int, Artifact>
     */
    public static function artifacts(ToolResult $result): array
    {
        return get_object_vars($result)['artifacts'] ?? [];
    }

    /**
     * @param  array<array-key, array<array-key, string>>  $asked  the approval ids of the questions before this entry, by plain(), and those of the newest ones about the calls with an id by a space and that id
     * @return list<mixed>
     */
    protected static function standIns(mixed $entry, array $asked): array
    {
        $answers = [new ToolApprovalResponse('', null)];

        if ($entry instanceof ToolApprovalResponse) {
            $alike = $entry->approved || EmptyApprovalId::is($entry->approvalId) ? [] : ($asked[self::plain($entry->approvalId)] ?? []) + ($asked[' '.$entry->approvalId] ?? []) + ($asked[' ~ '.$entry->approvalId] ?? []) + ($asked[self::plain(self::rounded($entry->approvalId))] ?? []);
            $unclear = ! $entry->approved && ! EmptyApprovalId::is($entry->approvalId) && $entry->reasonForModel() === ToolApprovalResponse::UNCLEAR;

            if (isset($alike[$entry->approvalId]) || ($alike === [] && ! $unclear)) {
                return [$entry];
            }

            $answers = $alike === [] ? $answers : array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, false, $entry->reasonForModel()), array_values($alike));
        }

        /** @var WeakMap<ToolApprovalResponse, list<mixed>> $known */
        $known = self::$standsFor ?? new WeakMap;

        foreach ($answers as $place => $answer) {
            $known[$answer] = $place === 0 ? [$entry] : [];
        }

        self::$standsFor = $known;

        return $answers;
    }

    /** An approval id without characters nobody sees, in small letters. It is only ever compared. */
    protected static function plain(string $id): string
    {
        return strtolower(preg_replace('/['.ToolCallIdText::ENDS.']+/u', '', $id) ?? $id);
    }

    /**
     * An approval id as it reads once it was a float, where it is a number.
     * It is only ever compared with another id as that is stored, to hold a
     * call, never to find the question of an approval.
     */
    public static function rounded(string $id): string
    {
        return is_numeric($id) ? (string) (float) $id : $id;
    }

    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    protected static function withDecisions(array $messages, Closure $change): array
    {
        $asked = $about = [];

        foreach ($messages as $at => $message) {
            $calls = $message instanceof AssistantMessage ? self::of($message->toolCalls, ToolCall::class) : [];
            $here = [];

            foreach ($message instanceof AssistantMessage ? self::of($message->toolApprovalRequests, ToolApprovalRequest::class) : [] as $request) {
                $asked[self::plain($request->approvalId)][$request->approvalId] = $request->approvalId;
                $asked[' ~ '.self::rounded($request->approvalId)][$request->approvalId] = $request->approvalId;

                foreach ([$request->toolCallId, ...array_map(fn (ToolCall $call): ?string => $call->id === $request->toolCallId ? $call->resultId : null, $calls)] as $callId) {
                    // An id can be one call's own and another one's second. The
                    // questions of a new step replace those of the steps before.
                    $about[' '.$callId] = [$request->toolCallId => $request->approvalId] + ($calls === [] || isset($here[' '.$callId]) ? $about[' '.$callId] ?? [] : []);
                    $here[' '.$callId] = true;
                    $asked[' '.$callId] = array_combine($about[' '.$callId], $about[' '.$callId]);
                }
            }

            unset($asked['']);

            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            // A message class of the application's own is refused by the maps.
            if ($message::class !== ToolResultMessage::class) {
                continue;
            }

            $stored = array_values($message->toolApprovalResponses);
            $decisions = array_merge([], ...array_map(fn (mixed $entry): array => $change($entry, $asked), $stored));

            if ($decisions === $stored) {
                continue;
            }

            $copy = new ToolResultMessage($message->toolResults, $decisions);
            $copy->withProviderOptions($message->providerOptions());

            if ($message->cacheStability() instanceof CacheStability) {
                $copy->withCacheHint($message->cacheStability(), $message->cacheTtl());
            }

            $messages[$at] = $copy;
        }

        return $messages;
    }
}
