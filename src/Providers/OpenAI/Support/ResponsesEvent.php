<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Support;

use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Support\MessageFields;

/**
 * A streamed Responses event that carries an output item, the arguments of a
 * call or the finished response. One that does not hold them where they are
 * read fails the stream, because a call would be lost or arrive without the
 * arguments or the status the provider sent.
 *
 * @internal
 */
class ResponsesEvent
{
    protected const READ_EVENTS = [
        'error', 'response.created', 'response.completed', 'response.incomplete', 'response.failed',
        'response.output_item.added', 'response.output_item.done',
        'response.function_call_arguments.delta', 'response.function_call_arguments.done',
        'response.output_text.delta', 'response.output_text.done', 'response.reasoning_summary_text.delta',
        'response.refusal.delta', 'response.refusal.done',
    ];

    /**
     * @param  mixed  $event  as it was decoded
     * @return array<string, mixed>|null the event as it came; an empty one is none
     *
     * @throws PrismStreamDecodeException
     */
    public static function readable(mixed $event): ?array
    {
        if (in_array($event, [null, '', []], true)) {
            return null;
        }

        if (! is_array($event) || ! is_string($event['type'] ?? null) || MessageFields::misspells($event['type'], self::READ_EVENTS)) {
            throw PrismStreamDecodeException::unreadablePiece('OpenAI');
        }

        $readable = match ($event['type']) {
            'response.output_item.added', 'response.output_item.done' => self::holds($event, ['item', 'output_index']) && self::isItem($event['item'] ?? []),
            'response.function_call_arguments.delta' => self::holds($event, ['delta', 'item_id', 'output_index']),
            'response.function_call_arguments.done' => self::holds($event, ['arguments', 'item_id', 'output_index']),
            'response.completed', 'response.incomplete', 'response.failed' => ! MessageFields::hidesField($event, ['response']) && self::isResponse($event['response'] ?? []),
            default => true,
        };

        return $readable ? $event : throw PrismStreamDecodeException::unreadablePiece('OpenAI');
    }

    /**
     * A whole response that does not hold its items, or their fields, where
     * they are read is refused: a call of it could be lost or run unfinished.
     *
     * @param  array<string, mixed>|null  $response
     *
     * @throws PrismStoredContentRefused
     */
    public static function refuseUnreadableReply(?array $response): void
    {
        if (! self::isResponse($response ?? [])) {
            throw PrismStoredContentRefused::inReply();
        }
    }

    public static function isItem(mixed $item): bool
    {
        return is_array($item) && ! is_array($item['type'] ?? null) && ! MessageFields::misspells($item['type'] ?? null, ['message', 'reasoning', 'function_call']) && self::holds($item, ['type', 'id', ...match ($item['type'] ?? null) {
            'function_call' => ['call_id', 'name', 'arguments', 'status'],
            'message' => ['role'],
            default => [],
        }]);
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  list<string>  $fields
     */
    protected static function holds(array $object, array $fields): bool
    {
        return ! MessageFields::hasForeignKey($object) && ! MessageFields::hidesField($object, $fields);
    }

    protected static function isResponse(mixed $response): bool
    {
        if (! is_array($response) || MessageFields::hidesField($response, ['status', 'output'])) {
            return false;
        }

        $output = $response['output'] ?? [];

        if ($output === '') {
            return true;
        }

        if (! is_array($output) || ! array_is_list($output)) {
            return false;
        }

        foreach ($output as $item) {
            if (is_array($item) && ! self::isItem($item)) {
                return false;
            }
        }

        return true;
    }
}
