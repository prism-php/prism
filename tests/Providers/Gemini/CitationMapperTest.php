<?php

declare(strict_types=1);

namespace Tests\Providers\Gemini;

use Prism\Prism\Providers\Gemini\Maps\CitationMapper;
use Prism\Prism\ValueObjects\MessagePartWithCitations;

/**
 * @param  array<int, array<string, mixed>>  $parts
 * @param  array<int, string>  $citedTexts
 * @return array<string, mixed>
 */
function groundedCandidate(array $parts, string $answer, array $citedTexts): array
{
    return [
        'content' => ['parts' => $parts],
        'groundingMetadata' => [
            'groundingChunks' => array_map(
                fn (int $index): array => ['web' => ['uri' => "https://example.com/{$index}", 'title' => "Source {$index}"]],
                array_keys($citedTexts)
            ),
            // Gemini counts bytes, and endIndex is exclusive
            'groundingSupports' => array_map(
                fn (string $citedText, int $index): array => [
                    'segment' => [
                        'startIndex' => strpos($answer, $citedText),
                        'endIndex' => strpos($answer, $citedText) + strlen($citedText),
                        'text' => $citedText,
                    ],
                    'groundingChunkIndices' => [$index],
                ],
                $citedTexts,
                array_keys($citedTexts)
            ),
        ],
    ];
}

/**
 * @param  MessagePartWithCitations[]  $messageParts
 * @return array<int, array{string, array<int, string>}>
 */
function textsWithSources(array $messageParts): array
{
    return array_map(
        fn (MessagePartWithCitations $part): array => [$part->outputText, array_column($part->citations, 'source')],
        $messageParts
    );
}

it('ends a cited part where its grounding segment ends', function (): void {
    $answer = "Paris has 2.1 million residents.\nIt is the capital of France. Ask me for more.";

    $messageParts = CitationMapper::mapFromGemini(groundedCandidate([['text' => $answer]], $answer, [
        'Paris has 2.1 million residents.',
        'It is the capital of France.',
    ]));

    expect(textsWithSources($messageParts))->toBe([
        ['Paris has 2.1 million residents.', ['https://example.com/0']],
        ["\n", []],
        ['It is the capital of France.', ['https://example.com/1']],
        [' Ask me for more.', []],
    ]);
});

it('does not split multibyte characters between parts', function (): void {
    $answer = '東京の人口は約1400万人です。日本の首都です。';

    $messageParts = CitationMapper::mapFromGemini(groundedCandidate([['text' => $answer]], $answer, [
        '東京の人口は約1400万人です。',
        '日本の首都です。',
    ]));

    expect(textsWithSources($messageParts))->toBe([
        ['東京の人口は約1400万人です。', ['https://example.com/0']],
        ['日本の首都です。', ['https://example.com/1']],
    ]);
    expect(json_encode($messageParts))->not->toBeFalse();
});

it('reads the segments from the answer text when the response has thoughts and several text parts', function (): void {
    $messageParts = CitationMapper::mapFromGemini(groundedCandidate(
        [
            ['text' => 'The user wants the population of Paris, let me search for it.', 'thought' => true],
            ['text' => 'Here is what I found. '],
            ['text' => 'Paris has 2.1 million residents.'],
        ],
        'Here is what I found. Paris has 2.1 million residents.',
        ['Paris has 2.1 million residents.'],
    ));

    expect(textsWithSources($messageParts))->toBe([
        ['Here is what I found. ', []],
        ['Paris has 2.1 million residents.', ['https://example.com/0']],
    ]);
});
