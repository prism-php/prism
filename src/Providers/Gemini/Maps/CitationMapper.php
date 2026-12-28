<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Gemini\Maps;

use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\MessagePartWithCitations;

class CitationMapper
{
    /**
     * @param  array<string,mixed>  $candidate
     * @return MessagePartWithCitations[]
     * */
    public static function mapFromGemini(array $candidate): array
    {
        $messageParts = [];

        $answer = self::answerText($candidate);
        $position = 0;

        $groundingSupports = data_get($candidate, 'groundingMetadata.groundingSupports', []);

        $groundingChunks = data_get($candidate, 'groundingMetadata.groundingChunks', []);

        foreach ($groundingSupports as $groundingSupport) {
            // Offsets are in bytes, and endIndex is exclusive
            $startIndex = data_get($groundingSupport, 'segment.startIndex') ?? 0;
            $endIndex = data_get($groundingSupport, 'segment.endIndex') ?? strlen($answer);

            if ($startIndex > $position) {
                $messageParts[] = new MessagePartWithCitations(
                    outputText: substr($answer, $position, $startIndex - $position),
                    citations: [],
                );
            }

            $messageParts[] = new MessagePartWithCitations(
                outputText: substr($answer, $startIndex, $endIndex - $startIndex),
                citations: self::mapGroundingChunkIndicesToCitations(
                    data_get($groundingSupport, 'groundingChunkIndices', []),
                    $groundingChunks
                )
            );

            $position = max($position, $endIndex);
        }

        if ($messageParts !== [] && $position < strlen($answer)) {
            $messageParts[] = new MessagePartWithCitations(
                outputText: substr($answer, $position),
                citations: [],
            );
        }

        return $messageParts;
    }

    /**
     * Segments point into the answer as one string: its text parts joined,
     * without the thoughts. Gemini leaves out `partIndex`.
     *
     * @link https://github.com/googleapis/python-genai/issues/961
     *
     * @param  array<string,mixed>  $candidate
     */
    protected static function answerText(array $candidate): string
    {
        $text = '';

        foreach (data_get($candidate, 'content.parts', []) as $part) {
            if (! ($part['thought'] ?? false)) {
                $text .= $part['text'] ?? '';
            }
        }

        return $text;
    }

    /**
     * @param  array<int>  $groundingChunkIndices
     * @param  array<int, array<string, mixed>>  $groundingChunks
     * @return Citation[]
     */
    protected static function mapGroundingChunkIndicesToCitations(array $groundingChunkIndices, array $groundingChunks): array
    {
        return array_map(
            function (int $value) use ($groundingChunks): Citation {
                $chunk = $groundingChunks[$value] ?? [];

                if (isset($chunk['web']) && is_array($chunk['web'])) {
                    $web = $chunk['web'];

                    return new Citation(
                        sourceType: CitationSourceType::Url,
                        source: is_string($web['uri'] ?? null) ? $web['uri'] : '',
                        sourceTitle: is_string($web['title'] ?? null) ? $web['title'] : null,
                    );
                }

                if (isset($chunk['retrievedContext']) && is_array($chunk['retrievedContext'])) {
                    $context = $chunk['retrievedContext'];

                    return new Citation(
                        sourceType: CitationSourceType::Url,
                        source: is_string($context['fileSearchStore'] ?? null) ? $context['fileSearchStore'] : '',
                        sourceTitle: is_string($context['title'] ?? null) ? $context['title'] : null,
                    );
                }

                return new Citation(
                    sourceType: CitationSourceType::Url,
                    source: '',
                    sourceTitle: null,
                );
            },
            $groundingChunkIndices
        );
    }
}
