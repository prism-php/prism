<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

/**
 * One send reads its conversation several times. Where a build gave back the
 * very messages it was given, in their order, it need not be done again for
 * the same messages. A result with any other message in it is built each time,
 * and so is a conversation that holds a class of the application's own, which
 * can answer differently the next time.
 *
 * A request holds one of these. What it knows is kept beside the object, not
 * in it: a request is serialised and compared the same before and after it
 * was read.
 *
 * @internal
 */
class UnchangedMessages
{
    protected const KEPT = 4;

    /** @var WeakMap<self, list<array{string, array<array-key, Message>}>>|null */
    protected static ?WeakMap $known = null;

    /**
     * @param  string  $how  names everything besides the messages that decides the result
     * @param  array<array-key, Message>  $messages
     * @param  Closure(array<array-key, Message>): array<array-key, Message>  $build
     * @return array<array-key, Message>
     */
    public function of(string $how, array $messages, Closure $build): array
    {
        /** @var WeakMap<self, list<array{string, array<array-key, Message>}>> $all */
        $all = self::$known ?? new WeakMap;
        self::$known = $all;
        $known = $all[$this] ?? [];

        foreach ($known as [$name, $same]) {
            if ($name === $how && $same === $messages) {
                return $messages;
            }
        }

        $result = $build($messages);

        if ($result === $messages && self::holdOnlyOurClasses($messages)) {
            $all[$this] = [...array_slice($known, 1 - self::KEPT), [$how, $messages]];
        }

        return $result;
    }

    /** @param  array<array-key, Message>  $messages */
    protected static function holdOnlyOurClasses(array $messages): bool
    {
        foreach ($messages as $message) {
            if (! in_array(get_debug_type($message), [UserMessage::class, AssistantMessage::class, ToolResultMessage::class, SystemMessage::class], true)) {
                return false;
            }

            $parts = match (true) {
                $message instanceof AssistantMessage => $message->toolCalls,
                $message instanceof ToolResultMessage => $message->toolResults,
                default => [],
            };

            foreach ($parts as $part) {
                if (! in_array(get_debug_type($part), [ToolCall::class, ToolResult::class], true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
