<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A conversation can hold more questions than calls. A call runs on an approval
 * only where its own question is the one question that could mean it, wherever
 * another one stands.
 *
 * @internal
 */
class UnclearQuestion
{
    /** What the model reads for such a call where no denial gives a reason. */
    public const TEXT = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';

    /** The same, where the other question names no call of the step. */
    public const NAMES_NO_CALL = 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.';

    /** What is stored for a call that was denied without a reason. */
    private const DENIED = 'User denied tool execution';

    /**
     * What the model reads for a call that has a question of its own and
     * another one that could mean it, or null when there is none. The other
     * one names the same id, or it names no call of the step and its id is
     * the call_id of the call, or empty, or is this one apart from characters
     * at the ends that can be cut
     * off. An id that several calls share is not told apart here. Each
     * different reason given with a denial of a question about the call is
     * read once, in the order of the questions.
     *
     * @param  array<array-key, ToolApprovalResponse>  $decisions
     * @param  list<array{ToolApprovalRequest, list<ToolApprovalResponse>, bool}>  $elsewhere  the other questions, from elsewhere()
     */
    public static function textFor(AssistantMessage $step, string $callId, array $decisions, array $elsewhere = []): ?string
    {
        $callIds = array_map(fn (ToolCall $call): string => $call->id, $step->toolCalls);
        $second = array_values(array_filter($step->toolCalls, fn (ToolCall $call): bool => $call->id === $callId))[0]->resultId ?? null;
        $questions = array_filter(StoredEntries::of($step->toolApprovalRequests, ToolApprovalRequest::class), fn (ToolApprovalRequest $request): bool => $request->toolCallId === $callId
            || (! in_array($request->toolCallId, $callIds, true) && ($request->toolCallId === $second || ToolCallIds::isEmpty($request->toolCallId) || self::alike($request->toolCallId, $callId))));

        if (count(array_keys($callIds, $callId, true)) !== 1
            || count($questions) + count($elsewhere) < 2
            || ! in_array($callId, array_map(fn (ToolApprovalRequest $request): string => $request->toolCallId, $questions), true)) {
            return null;
        }

        $reasons = [];

        foreach ([...array_map(fn (ToolApprovalRequest $question): array => [$question, $decisions, true], array_values($questions)), ...$elsewhere] as [$question, $answers, $isAbout]) {
            if (! $isAbout) {
                continue;
            }

            // A question that names no call is about none, and so is the reason given to it.
            if (ToolCallIds::isEmpty($question->toolCallId) && ! self::alike($question->toolCallId, $callId)) {
                continue;
            }

            foreach ($answers as $decision) {
                if (EmptyApprovalId::denies($decision, $question->approvalId) && ! in_array($decision->reasonForModel(), [null, ''], true)) {
                    $reasons[] = $decision->reasonForModel();
                }
            }
        }

        if ($reasons !== []) {
            return implode('; ', array_unique($reasons));
        }

        $isAskedTwice = count($questions) > 1 || in_array(true, array_column($elsewhere, 2), true);

        return $isAskedTwice ? self::TEXT : self::NAMES_NO_CALL;
    }

    /**
     * The questions about the calls of the newest step that stand outside that
     * step, by the id of the call, each with the answers to it.
     *
     * A question in a message without calls belongs to the nearest step before
     * it that holds the id, or, where no step does, to the first one after it.
     * One that belongs to the newest step counts whatever the answer is. A no to
     * an earlier question, stored after the later step, stops the same call in
     * that step (same call id, tool and arguments). It is passed over in
     * two cases:
     * 1. The question was answered after its own step and before the later
     *    step, and a result stored behind its own step, or stored later where
     *    it can only be of that call, so that Prism sends it beside it, fits
     *    that call and no other call of that step. Prism's own texts that tell
     *    no outcome are no such result.
     * 2. The stored result of the earlier call is this same no, already carried
     *    out: its reason, or the standard denial text, and not one of Prism's
     *    own texts that tell no outcome.
     * The step's own question, shown again in a later message, is no other one
     * as long as its id names one call in the whole conversation.
     * A later one about another call that uses the approval id of a call's own
     * question is: an answer under that id could be meant for either.
     *
     * One in the step or after it that names no call holds each call of the
     * step, whatever its answer is: it could be about any of them. One that
     * names a call of an earlier step does so while it has no answer. But one
     * behind the step with the approval id of a question in it holds only the
     * call of that question, and one that names no call holds none when an
     * earlier question had its approval id. Each question is given with its
     * answers and with whether it is about the call.
     *
     * @param  array<int, mixed>  $messages
     * @param  array<array-key, mixed>  $known  calls that a question can name although the messages leave them out
     * @return array<array-key, list<array{ToolApprovalRequest, list<ToolApprovalResponse>, bool}>>
     */
    public static function elsewhere(array $messages, array $known = []): array
    {
        $known = array_map(fn (ToolCall $call): string => $call->id, StoredEntries::of($known, ToolCall::class));
        $messages = array_values($messages);
        $newest = 0;
        $step = null;
        $answers = $answersAfter = $answeredAt = $callsOf = $resultsOf = $uses = [];

        foreach ($messages as $at => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                [$newest, $step, $answersAfter] = [$at, $message, []];
                $callsOf[$at] = StoredEntries::of($message->toolCalls, ToolCall::class);

                foreach ($message->toolCalls as $call) {
                    $uses[$call->id] = ($uses[$call->id] ?? 0) + 1;
                }
            }

            foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
                $answers[$response->approvalId][] = $response;
                $answersAfter[$response->approvalId][] = $response;
                $answeredAt[$response->approvalId][] = $at;
            }

            foreach ($message instanceof ToolResultMessage ? StoredEntries::of($message->toolResults, ToolResult::class) : [] as $result) {
                $resultsOf[$newest][] = $result;
            }
        }

        if (! $step instanceof AssistantMessage) {
            return [];
        }

        $calls = $alike = $byCallId = $own = $ownRounded = $found = $home = $earlier = $askedBefore = [];

        foreach ($step->toolCalls as $call) {
            $calls[$call->id] = $call;
            $alike[ToolCallIdText::bare($call->id) ?? ''][$call->id] = $call;

            if ($call->resultId !== null && ! ToolCallIds::isEmpty($call->resultId)) {
                $byCallId[$call->resultId][$call->id] = $call;
            }
        }

        unset($alike['']);

        foreach (StoredEntries::of($step->toolApprovalRequests, ToolApprovalRequest::class) as $question) {
            $own[$question->approvalId][$question->toolCallId] = true;
            $ownRounded[StoredEntries::rounded($question->approvalId)][$question->toolCallId] = true;
        }

        foreach ($messages as $at => $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                if (! isset($home[$result->toolCallId])) {
                    unset($found[$result->toolCallId]);
                }
            }

            if (! $message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->toolCalls as $call) {
                $home[$call->id] = $at;

                if ($at !== $newest) {
                    $earlier[$call->id] = $earlier[$call->resultId ?? $call->id] = true;
                }
            }

            foreach (StoredEntries::of($message->toolApprovalRequests, ToolApprovalRequest::class) as $question) {
                $id = $question->toolCallId;

                if ($at < $newest && ! EmptyApprovalId::is($question->approvalId)) {
                    $askedBefore[$question->approvalId] = true;
                }

                if ($at !== $newest && isset($own[$question->approvalId][$id]) && ($uses[$id] ?? 0) === 1) {
                    continue;
                }

                $named = match (true) {
                    isset($calls[$id]) => [$id => $calls[$id]],
                    ToolCallIds::isEmpty($id) => $at >= $newest ? $calls : [],
                    default => ($alike[ToolCallIdText::bare($id) ?? ''] ?? []) + (isset($home[$id]) && $at < $newest ? [] : $byCallId[$id] ?? []),
                };

                // textFor() reads the questions of the step that name a call.
                if ($at === $newest && $named !== []) {
                    continue;
                }

                $sharing = $at > $newest ? array_intersect_key($calls, ($own[$question->approvalId] ?? []) + ($own[StoredEntries::rounded($question->approvalId)] ?? []) + ($ownRounded[$question->approvalId] ?? [])) : [];
                $named += $sharing;
                $isOfEarlierCall = isset($earlier[$id]) && ! isset($calls[$id]) && ! ToolCallIds::isEmpty($id);
                $holdsAll = $at >= $newest && $sharing === [] && ! in_array($id, $known, true) && ($isOfEarlierCall
                    ? ($answers[$question->approvalId] ?? []) === []
                    : $named === [] && ! isset($askedBefore[$question->approvalId]));
                $named = $holdsAll ? $calls : $named;
                $after = $answersAfter[$question->approvalId] ?? [];
                $wasAnswered = array_filter($answeredAt[$question->approvalId] ?? [], fn (int $one): bool => $one > $at && $one < $newest) !== [];

                foreach ($named as $call) {
                    $place = $home[$call->id] ?? $newest;

                    if ($place === $newest) {
                        $found[$call->id][] = [$question, $answers[$question->approvalId] ?? [], ! $holdsAll];
                    } elseif (self::stops($after, $wasAnswered, $callsOf[$place] ?? [], $resultsOf[$place] ?? [], $call)) {
                        $found[$call->id][] = [$question, $after, true];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Whether one of these answers to an earlier question is a no that stops
     * the call. Each no is read on its own: where nobody answered before the
     * newest step, only the result that this very no gave finishes the earlier
     * call.
     *
     * @param  list<ToolApprovalResponse>  $after  the answers stored after the newest step
     * @param  bool  $wasAnswered  whether the question was answered before that step
     * @param  array<array-key, ToolCall>  $calls  all calls of the earlier step
     * @param  list<ToolResult>  $results  those behind it, with the late ones that Prism sends beside their calls
     */
    protected static function stops(array $after, bool $wasAnswered, array $calls, array $results, ToolCall $call): bool
    {
        foreach ($after as $no) {
            if ($no->approved) {
                continue;
            }

            $counting = array_filter($results, fn (ToolResult $result): bool => ! in_array($result->result, LateResults::TEXTS, true)
                && ($wasAnswered || $result->result === ($no->reasonForModel() ?? self::DENIED)));

            if (self::holdsOpen($calls, $counting, $call)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a step holds this same call without a result of its own. A
     * result is of a call when it fits no other call of the step: by the id
     * and, where it has one, the second id, and by the tool and the arguments.
     * One that fits several is of none.
     *
     * @param  array<array-key, ToolCall>  $calls  all calls of the step
     * @param  array<array-key, ToolResult>  $results
     */
    protected static function holdsOpen(array $calls, array $results, ToolCall $call): bool
    {
        $fits = fn (ToolCall $one, string $tool, array $arguments): bool => $one->name === $tool && StoredArguments::same($one->argumentsForResult(), $arguments);
        $finished = [];

        foreach ($results as $result) {
            [$id, $second] = [$result->toolCallId, $result->toolCallResultId];
            $hasOneId = $second === $id || ToolCallIds::isEmpty($second);
            $of = array_filter($calls, fn (ToolCall $one): bool => ($hasOneId ? in_array($id, [$one->id, $one->resultId], true) : [$one->id, $one->resultId] === [$id, $second])
                && $fits($one, $result->toolName, $result->args));
            $at = count($of) === 1 ? array_key_first($of) : null;

            if ($at !== null && $calls[$at]->id === $id) {
                $finished[$at] = true;
            }
        }

        foreach ($calls as $at => $one) {
            if ($one->id === $call->id && ! isset($finished[$at]) && $fits($one, $call->name, $call->argumentsForResult())) {
                return true;
            }
        }

        return false;
    }

    /** An id that is not UTF-8 has no bare text and is like no other. */
    protected static function alike(string $one, string $other): bool
    {
        $bare = ToolCallIdText::bare($one);

        return $bare !== null && $bare === ToolCallIdText::bare($other);
    }
}
