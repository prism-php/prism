<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * The conversation as a provider can be sent it.
 *
 * A tool call whose arguments could not be parsed cannot go back as written,
 * and a provider requires the call beside its result. Once a result answers
 * the call, the error is on record and the call is sent with no arguments. A
 * call nobody answered is left alone, so that mapping it still fails with
 * `malformed_tool_call_arguments`.
 *
 * A result answers a call of the assistant turn it directly follows (only
 * tool results between), as every id-keyed wire pairs them. Ids repeat across
 * turns (a server numbering each turn's calls from `call_0`), so a result in
 * one turn never answers a call of another that shares its id.
 */
class ReplayableMessages
{
    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function of(array $messages): array
    {
        foreach (ReplayGuards::answeredCallIds($messages) as $index => $answered) {
            $message = $messages[$index];
            if ($answered === []) {
                continue;
            }
            if (! $message instanceof AssistantMessage) {
                continue;
            }

            $toolCalls = array_map(
                fn (ToolCall $toolCall): ToolCall => isset($answered[$toolCall->id])
                    ? $toolCall->withoutMalformedArguments()
                    : $toolCall,
                $message->toolCalls,
            );

            if ($toolCalls !== $message->toolCalls) {
                $messages[$index] = $message->withToolCalls($toolCalls);
            }
        }

        return $messages;
    }
}
