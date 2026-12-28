<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A stored conversation can hold the result of a call after a later assistant
 * or user message. A call's only result is read beside the call, unless a
 * stored denial of the call says otherwise. Which call a result belongs to is
 * told by its id: the last step before it that uses the id, or, where its
 * call_id is that of an earlier call, the step of that call. Where the id names
 * several calls, or a call has none and names pair, the result must have the
 * call's name and arguments too. Copies of a result are one. The texts Prism
 * writes for a call it did not run give way to a result of that call. Any
 * other result stays where it is. This decides what is sent, never what runs.
 *
 * @internal
 */
class LateResults
{
    private const DENIED = 'User denied tool execution';

    /** What Prism writes for a call it cannot tell the outcome of. */
    private const MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

    /** What Prism writes for a call it did not run, whatever was decided. */
    private const NOT_RUN = [
        'Tool call was not run because a later step replaced it',
        'No approval response provided',
        'Tool call was not run because another call in this step has the same id',
        UnclearQuestion::TEXT,
        UnclearQuestion::NAMES_NO_CALL,
        ToolApprovalResponse::UNCLEAR,
    ];

    /** Every text that tells no output of a call: each gives way to an output that names the call by both its ids. */
    public const TEXTS = [...self::NOT_RUN, self::MAY_HAVE_RUN, ResultsOfCalls::MAY_HAVE_RUN];

    /** Those that give way to another result of the call, the weakest first, all before what mayHaveRun() gives. */
    private const GIVES_WAY = [
        'Tool call was not run because a later step replaced it',
        'No approval response provided',
    ];

    /**
     * @param  Message[]  $messages
     * @param  bool  $sends  whether the request goes out now. Before a resume a result that can mean several calls holds each of them, so it is not moved to one.
     * @return Message[]
     */
    public static function besideTheirCalls(array $messages, bool $namesPair = false, bool $callIdsPair = false, bool $sends = true): array
    {
        $messages = array_values($messages);
        $calls = $sharing = $results = $decisions = $denials = $turnsBefore = $moved = $out = [];
        $owners = new ResultsOfCalls($messages);
        $turns = 0;

        foreach ($messages as $at => $message) {
            $turnsBefore[$at] = $turns;

            if ($message instanceof AssistantMessage || $message instanceof UserMessage) {
                $turns++;
            }

            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    $calls[self::key($call->id, $call->name, $namesPair)][] = [$at, $message, $call];
                    $sharing[(string) $call->resultId] = ($sharing[(string) $call->resultId] ?? 0) + 1;
                }
            }

            if ($message instanceof ToolResultMessage) {
                $keys = array_keys($message->toolResults);

                foreach (array_values($message->toolResults) as $place => $result) {
                    if (! $sends && $owners->isOfSeveral($at, $keys[$place])) {
                        continue;
                    }

                    if (($earlier = $owners->earlierStep($at, $keys[$place])) !== null) {
                        $out[$at][$place] = true;

                        if ($earlier !== false) {
                            $moved[$earlier][] = $result;
                        }

                        continue;
                    }

                    $results[self::key($result->toolCallId, $result->toolName, $namesPair)][] = [$at, $place, $result];
                }

                foreach ($message->toolApprovalResponses as $decision) {
                    $decisions[$decision->approvalId] ??= [count($decisions), $decision];

                    $reason = (string) $decision->reasonForModel();

                    if (! $decision->approved && $reason !== '') {
                        $denials[EmptyApprovalId::is($decision->approvalId) ? '' : $decision->approvalId][$reason] = true;
                    }
                }
            }
        }

        // The only result of the only call it names, with no turn in between, stays where it is.
        $results = array_filter($results, fn (array $given, int|string $key): bool => count($given) > 1
            || count($calls[$key] ?? []) !== 1
            || $turnsBefore[$given[0][0]] - $turnsBefore[$calls[$key][0][0]] > 1, ARRAY_FILTER_USE_BOTH);

        foreach (self::uses($results, $calls) as [$given, $named, $fits]) {
            [$step, $turn] = $named[0];

            foreach ($fits ? self::byArguments($given, $named) : [[$given, $named]] as [$own, $same]) {
                $mayHaveRun = self::mayHaveRun($turn, $same[0][2], $denials);
                $kept = count($same) === 1 ? self::onlyResult($own, $same[0][2], $mayHaveRun) : $own;

                // Where calls share the call_id they are paired by, a result that
                // says it is of another call than its item id names is of neither.
                if ($callIdsPair && $kept !== [] && $sharing[(string) $same[0][2]->resultId] > 1 && self::saysAnotherCall($kept[0][2], $same[0][2])) {
                    continue;
                }
                if ($kept === []) {
                    continue;
                }
                if (count($kept) > count($same)) {
                    continue;
                }
                if (self::anyContradicted($kept, $step, $turn, $same, $decisions)) {
                    continue;
                }
                if (! self::tellsTheOutcome($kept[0][2], $own, $turn, $same[0][2], $decisions, $mayHaveRun)) {
                    continue;
                }

                $places = [];

                foreach ($kept as [$at, $place, $result]) {
                    $places["{$at}/{$place}"] = true;

                    // The step itself is one turn; a further one stands in between.
                    if ($turnsBefore[$at] - $turnsBefore[$step] > 1) {
                        $moved[$step][] = $result;
                        $out[$at][$place] = true;
                    }
                }

                foreach ($own as [$at, $place, $other]) {
                    if ($at > $step && count($same) === 1 && ! isset($places["{$at}/{$place}"]) && (self::givesWay($other, [...self::GIVES_WAY, ...$mayHaveRun], $same[0][2]) || self::isCopy($other, $kept[0][2]))) {
                        $out[$at][$place] = true;
                    }
                }
            }
        }

        if ($out === []) {
            return $messages;
        }

        $left = [];

        foreach ($messages as $at => $message) {
            if ($message instanceof ToolResultMessage) {
                $left[$at] = array_values(array_diff_key(array_values($message->toolResults), $out[$at] ?? []));
            }
        }

        return self::placed($messages, $moved, $left);
    }

    /**
     * What names a call: its id, or without one its tool where names pair. An
     * id of invisible characters is an id, and names only itself.
     */
    protected static function key(string $id, string $name, bool $namesPair): string
    {
        if (ToolCallIds::isEmpty($id) && ! $namesPair) {
            return '';
        }

        return $id === '' ? "name {$name}" : "id {$id}";
    }

    /**
     * The calls of a step that an id names, or for a call without an id its
     * tool, each with the results that can be theirs: those before the next
     * step that uses it. Where it names more than one call, or no id is there,
     * a result must also fit a call by its arguments.
     *
     * @param  array<array-key, list<array{int, int, ToolResult}>>  $results  by what they name
     * @param  array<array-key, list<array{int, AssistantMessage, ToolCall}>>  $calls  by what names them
     * @return list<array{list<array{int, int, ToolResult}>, non-empty-list<array{int, AssistantMessage, ToolCall}>, bool}>
     */
    protected static function uses(array $results, array $calls): array
    {
        $uses = [];

        foreach ($results as $key => $given) {
            $steps = [];

            foreach ($calls[$key] ?? [] as $call) {
                $steps[$call[0]][] = $call;
            }

            // A call that nothing names has no results of its own.
            $places = $key === '' ? [] : array_keys($steps);
            $fits = count($calls[$key] ?? []) > 1 || ToolCallIds::isEmpty($given[0][2]->toolCallId);
            // A result before the first call belongs to none of them.
            if ($places === []) {
                continue;
            }
            if ($fits && $given[0][0] < $places[0]) {
                continue;
            }

            $next = 0;

            foreach ($places as $use => $step) {
                $own = [];

                while (isset($given[$next]) && $given[$next][0] < ($places[$use + 1] ?? PHP_INT_MAX)) {
                    $own[] = $given[$next++];
                }

                $uses[] = [$own, $steps[$step], $fits];
            }
        }

        return $uses;
    }

    /**
     * The results and the calls of one step that have the same name and
     * arguments, together. None when a result fits no call.
     *
     * @param  list<array{int, int, ToolResult}>  $given
     * @param  list<array{int, AssistantMessage, ToolCall}>  $named
     * @return list<array{list<array{int, int, ToolResult}>, non-empty-list<array{int, AssistantMessage, ToolCall}>}>
     */
    protected static function byArguments(array $given, array $named): array
    {
        $calls = $results = $groups = [];

        foreach ($named as $call) {
            foreach ($calls as $at => $same) {
                if ($same[0][2]->name === $call[2]->name && StoredArguments::same($same[0][2]->argumentsForResult(), $call[2]->argumentsForResult())) {
                    $calls[$at][] = $call;

                    continue 2;
                }
            }

            $calls[] = [$call];
        }

        foreach ($given as $one) {
            foreach ($calls as $at => $same) {
                if ($one[2]->toolName === $same[0][2]->name && StoredArguments::same($one[2]->args, $same[0][2]->argumentsForResult())) {
                    $results[$at][] = $one;

                    continue 2;
                }
            }

            return [];
        }

        foreach ($calls as $at => $same) {
            $groups[] = [$results[$at] ?? [], $same];
        }

        return $groups;
    }

    /**
     * The one result a call has, and its place; none when it has several.
     * Prism's own text for it gives way to any other, and copies are one.
     *
     * @param  list<array{int, int, ToolResult}>  $given
     * @param  list<string>  $mayHaveRun
     * @return list<array{int, int, ToolResult}>
     */
    protected static function onlyResult(array $given, ToolCall $call, array $mayHaveRun): array
    {
        foreach ([...array_map(fn (string $text): array => [$text], self::GIVES_WAY), $mayHaveRun] as $texts) {
            $others = array_values(array_filter($given, fn (array $one): bool => ! self::givesWay($one[2], $texts, $call)));
            $given = $others === [] ? array_slice($given, 0, 1) : $others;
        }

        foreach ($given as $one) {
            if (! self::isCopy($one[2], $given[0][2])) {
                return [];
            }
        }

        return array_slice($given, 0, 1);
    }

    /** Whether a result holds another tool or other arguments than this call; one without arguments says nothing of them. */
    protected static function saysAnotherCall(ToolResult $result, ToolCall $call): bool
    {
        return $result->toolName !== $call->name || ($result->args !== [] && ! StoredArguments::same($result->args, $call->argumentsForResult()));
    }

    /** Whether two results are the same in everything they hold. */
    protected static function isCopy(ToolResult $one, ToolResult $other): bool
    {
        return $one->toolCallId === $other->toolCallId
            && $one->toolCallResultId === $other->toolCallResultId
            && $one->toolName === $other->toolName
            && $one->result === $other->result
            && StoredArguments::same($one->args, $other->args)
            && StoredEntries::artifacts($one) == StoredEntries::artifacts($other);
    }

    /**
     * Whether one of these results stands before its call, names another
     * call_id, or says something else than the first stored decision does.
     *
     * @param  list<array{int, int, ToolResult}>  $kept
     * @param  non-empty-list<array{int, AssistantMessage, ToolCall}>  $same
     * @param  array<array-key, array{int, ToolApprovalResponse}>  $decisions
     */
    protected static function anyContradicted(array $kept, int $step, AssistantMessage $turn, array $same, array $decisions): bool
    {
        foreach ($kept as [$at, , $result]) {
            if ($at < $step || $result->toolCallResultId !== $same[0][2]->resultId || self::contradicted($result, $turn, $same[0][2], $decisions)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the first stored decision about the call says something else
     * than the result does.
     *
     * @param  array<array-key, array{int, ToolApprovalResponse}>  $decisions  the first one for each approval id, numbered as stored
     */
    protected static function contradicted(ToolResult $result, AssistantMessage $turn, ToolCall $call, array $decisions): bool
    {
        // That a call may have run speaks for no decision and against none.
        if (in_array($result->result, [...self::NOT_RUN, ResultsOfCalls::MAY_HAVE_RUN], true)) {
            return false;
        }

        $first = self::firstDecision($turn, $call, $decisions);

        return $first instanceof ToolApprovalResponse && ! $first->approved && $result->result !== ($first->reasonForModel() ?? self::DENIED);
    }

    /**
     * Whether a result can stand for the text that a call may have run, where
     * that is stored as well: one the tool gave, under the call's name, and
     * for a call nobody denied. Any other leaves the text where it is.
     *
     * @param  list<array{int, int, ToolResult}>  $own
     * @param  array<array-key, array{int, ToolApprovalResponse}>  $decisions
     * @param  list<string>  $mayHaveRun
     */
    protected static function tellsTheOutcome(ToolResult $result, array $own, AssistantMessage $turn, ToolCall $call, array $decisions, array $mayHaveRun): bool
    {
        $unknown = array_filter($own, fn (array $one): bool => in_array($one[2]->result, $mayHaveRun, true));

        return $unknown === [] || in_array($result->result, $mayHaveRun, true) || (
            $result->toolName === $call->name
            && ! in_array($result->result, [...self::NOT_RUN, self::DENIED], true)
            && self::firstDecision($turn, $call, $decisions)?->approved !== false
        );
    }

    /** @param  array<array-key, array{int, ToolApprovalResponse}>  $decisions  the first one for each approval id, numbered as stored */
    protected static function firstDecision(AssistantMessage $turn, ToolCall $call, array $decisions): ?ToolApprovalResponse
    {
        $first = null;

        foreach (StoredEntries::of($turn->toolApprovalRequests, ToolApprovalRequest::class) as $request) {
            $decision = $request->toolCallId === $call->id ? $decisions[$request->approvalId] ?? null : null;

            if ($decision !== null && ($first === null || $decision[0] < $first[0])) {
                $first = $decision;
            }
        }

        return $first[1] ?? null;
    }

    /**
     * Whether this is one of these texts of Prism's own, for this call.
     *
     * @param  list<string>  $texts
     */
    protected static function givesWay(ToolResult $result, array $texts, ToolCall $call): bool
    {
        return in_array($result->result, $texts, true) && $result->toolName === $call->name && $result->toolCallResultId === $call->resultId;
    }

    /**
     * What Prism writes for this call where it cannot tell the outcome: the
     * text alone, or with the reason of a denial that is stored for the call,
     * and the one for a call that a result of several calls can mean.
     * Any other result that begins like it is not Prism's own.
     *
     * @param  array<array-key, array<array-key, true>>  $denials  by approval id the reasons given, under '' those that name no question
     * @return non-empty-list<string>
     */
    protected static function mayHaveRun(AssistantMessage $turn, ToolCall $call, array $denials): array
    {
        $given = [];

        foreach (StoredEntries::of($turn->toolApprovalRequests, ToolApprovalRequest::class) as $request) {
            if ($request->toolCallId === $call->id) {
                $given += ($denials[$request->approvalId] ?? []) + ($denials[''] ?? []);
            }
        }

        $reasons = array_keys($given);
        $texts = count($reasons) > 1 ? [...$reasons, implode('; ', $reasons)] : $reasons;

        return [self::MAY_HAVE_RUN, ResultsOfCalls::MAY_HAVE_RUN, ...array_map(
            fn (int|string $reason): string => str_starts_with((string) $reason, self::MAY_HAVE_RUN) ? (string) $reason : self::MAY_HAVE_RUN.'. '.$reason,
            $texts,
        )];
    }

    /**
     * @param  list<Message>  $messages
     * @param  array<int, list<ToolResult>>  $moved  by the place of their step
     * @param  array<int, list<ToolResult>>  $left  by the place of their message
     * @return list<Message>
     */
    protected static function placed(array $messages, array $moved, array $left): array
    {
        $placed = [];
        $step = null;
        $results = $responses = [];

        foreach ([...$messages, null] as $at => $message) {
            // The tool messages directly after such a step become one.
            if ($step !== null && $message instanceof ToolResultMessage) {
                $results = [...$results, ...$left[$at]];
                $responses = [...$responses, ...$message->toolApprovalResponses];

                continue;
            }

            if ($step !== null) {
                $turn = $messages[$step];
                $order = $turn instanceof AssistantMessage ? array_flip(array_map(fn (ToolCall $call): string => $call->id, array_values($turn->toolCalls))) : [];
                usort($results, fn (ToolResult $a, ToolResult $b): int => ($order[$a->toolCallId] ?? count($order)) <=> ($order[$b->toolCallId] ?? count($order)));
                $placed[] = new ToolResultMessage($results, $responses);
                $step = null;
            }

            if (isset($moved[$at])) {
                $step = $at;
                $results = $moved[$at];
                $responses = [];
            }

            if ($message instanceof ToolResultMessage && count($left[$at]) !== count($message->toolResults)) {
                if ($left[$at] === [] && $message->toolApprovalResponses === []) {
                    continue;
                }

                $message = (new ToolResultMessage($left[$at], $message->toolApprovalResponses))->withProviderOptions($message->providerOptions());
            }

            if ($message !== null) {
                $placed[] = $message;
            }
        }

        return $placed;
    }
}
