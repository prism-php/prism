<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * Whether the ids of two tool calls differ only at the ends, by a space, an
 * invisible or a control character. An id is refused or used exactly as it is,
 * never changed, and an id with no such neighbour is always used.
 *
 * The characters are spelled as codepoints, so the set is the same in every
 * language and does not move with a library's own idea of a space.
 *
 * @internal
 */
class ToolCallIdText
{
    /**
     * The C0 and C1 controls and DEL, Unicode's White_Space and
     * Default_Ignorable_Code_Point, the blank braille pattern and the null
     * notehead.
     */
    public const ENDS = '\x{0000}-\x{0020}\x{007F}-\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}'
        .'\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}'
        .'\x{2800}\x{1D159}';

    /**
     * Refuses a conversation that holds two such calls while one of them has
     * no result yet. Once both have one, it is sent.
     * A result whose two ids name two calls is sent as it is stored; it stands
     * for neither of them only when an approved call is about to run. In the
     * OpenAI Responses format such a result is refused afterwards.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismInvalidToolCallId
     */
    public static function refuseAlikeIn(array $messages): void
    {
        $calls = [];
        $latest = [];
        $pairs = [];
        $done = [];
        $unclear = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $toolCall) {
                    $calls[] = $toolCall;
                    $latest[$toolCall->id] = count($calls) - 1;
                    $latest[$toolCall->resultId ?? $toolCall->id] = count($calls) - 1;
                    $pairs[$toolCall->id][$toolCall->resultId ?? $toolCall->id] = count($calls) - 1;
                }
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    // A result answers the latest call before it that has both its
                    // ids, or the one it knows. If they name two calls, it does
                    // not say which.
                    $id = $toolResult->toolCallId;
                    $resultId = $toolResult->toolCallResultId ?? $id;
                    $place = $pairs[$id][$resultId] ?? null;

                    if ($place === null && isset($latest[$id], $latest[$resultId]) && $latest[$id] !== $latest[$resultId]) {
                        $unclear[$latest[$id]] = true;
                        $unclear[$latest[$resultId]] = true;

                        continue;
                    }

                    $place ??= $latest[$id] ?? $latest[$resultId] ?? null;

                    if ($place !== null) {
                        $done[$place] = true;
                    }
                }
            }
        }

        if ($unclear !== [] && ! self::approvedCallWaits($messages)) {
            $done += $unclear;
        }

        self::refuseAlike($calls, fn (int $place): bool => ! isset($done[$place]));
    }

    /**
     * Refuses a reply that brings such a call, whether the other one is in the
     * reply or in the conversation. So no conversation comes to hold two.
     *
     * @param  array<array-key, ToolCall>  $toolCalls
     * @param  array<int, Message>  $messages
     *
     * @throws PrismInvalidToolCallId
     */
    public static function refuseAlikeOnArrival(array $toolCalls, array $messages): void
    {
        $calls = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $toolCall) {
                    $calls[] = $toolCall;
                }
            }
        }

        $held = count($calls);

        self::refuseAlike([...$calls, ...array_values($toolCalls)], fn (int $place): bool => $place >= $held);
    }

    /**
     * The id without such characters at its ends, or null when it is not UTF-8.
     * Two ids are alike when this is the same for both. It is only ever
     * compared, never sent.
     */
    public static function bare(string $id): ?string
    {
        // Nearly every id begins and ends with a visible ASCII character and
        // is its own bare text.
        return $id !== '' && self::isVisible($id[0]) && self::isVisible($id[-1])
            ? $id
            : preg_replace('/\A['.self::ENDS.']+|['.self::ENDS.']+\z/u', '', $id);
    }

    /**
     * Whether the newest step holds an approved call that has no result yet:
     * the one kind of stored call a send runs. One that was denied as well,
     * that another question could mean, or that a reply already followed does
     * not run.
     *
     * @param  array<int, Message>  $messages
     */
    protected static function approvedCallWaits(array $messages): bool
    {
        $messages = array_values($messages);
        $decisions = [];
        $answered = [];

        for ($at = count($messages) - 1; $at >= 0; $at--) {
            $message = $messages[$at];

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolApprovalResponses as $response) {
                    if (EmptyApprovalId::deniesAll($response)) {
                        return false;
                    }

                    $decisions[$response->approvalId] = ($decisions[$response->approvalId] ?? true) && $response->approved;
                }

                foreach ($message->toolResults as $toolResult) {
                    $answered[$toolResult->toolCallId] = true;
                }
            }

            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $elsewhere = UnclearQuestion::elsewhere($messages);

                foreach (StoredEntries::of($message->toolApprovalRequests, ToolApprovalRequest::class) as $request) {
                    foreach ($message->toolCalls as $toolCall) {
                        if ($toolCall->id === $request->toolCallId && ($decisions[$request->approvalId] ?? false) && ! isset($answered[$toolCall->id])
                            && UnclearQuestion::textFor($message, $toolCall->id, [], $elsewhere[$toolCall->id] ?? []) === null
                            && ! ReplyAfterApproval::follows($messages, $at, $request->approvalId)) {
                            return true;
                        }
                    }
                }

                return false;
            }
        }

        return false;
    }

    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  Closure(int): bool  $counts  whether the call at this place makes a pair one to refuse
     *
     * @throws PrismInvalidToolCallId
     */
    protected static function refuseAlike(array $toolCalls, Closure $counts): void
    {
        $held = [];

        foreach ($toolCalls as $place => $toolCall) {
            foreach ([$toolCall->id, $toolCall->resultId] as $kind => $id) {
                if ($id === null) {
                    continue;
                }

                if ($id === '') {
                    continue;
                }

                $bare = self::bare($id);

                // Null for an id that is not UTF-8: no request can carry it.
                if ($bare === null) {
                    continue;
                }

                if ($bare === '' && ToolCallIds::isEmpty($id)) {
                    continue;
                }

                $held[$kind][$bare][$id] = ($held[$kind][$bare][$id] ?? false) || $counts($place);
            }
        }

        foreach ($held as $byText) {
            foreach ($byText as $ids) {
                if (count($ids) > 1 && in_array(true, $ids, true)) {
                    throw PrismInvalidToolCallId::alike();
                }
            }
        }
    }

    protected static function isVisible(string $byte): bool
    {
        return ord($byte) > 0x20 && ord($byte) < 0x7F;
    }
}
