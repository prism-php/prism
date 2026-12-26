<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;

/**
 * The citations an assistant message carries: a list of message parts with
 * citations. None stored, or an empty list, is no citations. Anything else is
 * refused before the request carrying it is sent.
 */
class StoredCitations
{
    /**
     * @return list<MessagePartWithCitations>
     *
     * @throws PrismStoredContentRefused
     */
    public static function of(AssistantMessage $message): array
    {
        $citations = $message->additionalContent['citations'] ?? null;

        if ($citations === null || $citations === []) {
            return [];
        }

        if (! is_array($citations) || ! array_is_list($citations)) {
            throw new PrismStoredContentRefused;
        }

        foreach ($citations as $part) {
            if (! $part instanceof MessagePartWithCitations) {
                throw new PrismStoredContentRefused;
            }
        }

        return $citations;
    }
}
