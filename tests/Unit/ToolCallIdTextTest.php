<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\ToolCallIdText;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/** Whether an id is alike to one that has this character at an end besides. Written out here, not read from the package. */
function idTextExpected(int $character, string $place): bool
{
    $in = static fn (array $ranges): bool => array_filter($ranges, static fn (array $range): bool => $character >= $range[0] && $character <= $range[1]) !== [];

    return $place !== 'middle' && $in([[0x0, 0x20], [0x7F, 0xA0], [0xAD, 0xAD], [0x34F, 0x34F], [0x61C, 0x61C], [0x115F, 0x1160], [0x1680, 0x1680], [0x17B4, 0x17B5], [0x180B, 0x180F],
        [0x2000, 0x200F], [0x2028, 0x202F], [0x205F, 0x206F], [0x2800, 0x2800], [0x3000, 0x3000], [0x3164, 0x3164], [0xFE00, 0xFE0F], [0xFEFF, 0xFEFF],
        [0xFFA0, 0xFFA0], [0xFFF0, 0xFFF8], [0x1BCA0, 0x1BCA3], [0x1D159, 0x1D159], [0x1D173, 0x1D17A], [0xE0000, 0xE0FFF]]);
}

function idTextAlike(string ...$ids): bool
{
    try {
        ToolCallIdText::refuseAlikeOnArrival(array_map(static fn (string $id): ToolCall => new ToolCall($id, 'look', []), $ids), []);
    } catch (PrismInvalidToolCallId) {
        return true;
    }

    return false;
}

it('judges every character at every place', function (string $place): void {
    $other = [];

    for ($character = 0; $character <= 0x10FFFF; $character++) {
        if ($character >= 0xD800 && $character <= 0xDFFF) {
            continue;
        }

        $text = mb_chr($character, 'UTF-8');
        $id = ['start' => $text.'call_1', 'middle' => 'call'.$text.'_1', 'end' => 'call_1'.$text][$place];

        if (idTextAlike('call_1', $id) !== idTextExpected($character, $place)) {
            $other[] = sprintf('U+%04X', $character);
        }
    }

    expect($other)->toBe([]);
})->with(['start', 'middle', 'end']);

it('cuts off at the ends whatever Laravel trims', function (): void {
    preg_match_all('/x\{([0-9A-F]+)\}/', Str::INVISIBLE_CHARACTERS, $listed);
    $characters = [...array_map(hexdec(...), $listed[1]), ...array_map(ord(...), str_split(" \n\r\t\v\0"))];
    $passed = array_filter($characters, static fn (int $character): bool => ! idTextAlike('call_1', mb_chr($character, 'UTF-8').'call_1') || ! idTextAlike('call_1', 'call_1'.mb_chr($character, 'UTF-8')));

    expect(count($listed[1]))->toBeGreaterThan(50)
        ->and(array_map(static fn (int $character): string => sprintf('U+%04X', $character), array_values($passed)))->toBe([]);
});

it('takes an id of invisible characters only for no id, and one id for itself', function (): void {
    foreach (ToolCallIds::INVISIBLE as $character) {
        expect(idTextAlike('', mb_chr($character, 'UTF-8'), mb_chr($character, 'UTF-8').mb_chr($character, 'UTF-8')))->toBeFalse();
    }

    expect(idTextAlike('call_1 ', 'call_1 '))->toBeFalse();
});

it('judges a stored pair by whether one of the two waits for its result', function (array $turns, bool $refused): void {
    $messages = array_map(static fn (array $turn): object => $turn[0] === 'call' ? new AssistantMessage('', [new ToolCall($turn[1], 'look', [], $turn[2] ?? null)]) : new ToolResultMessage([new ToolResult($turn[1], 'look', [], 'found', $turn[2] ?? null)]), $turns);
    $thrown = false;

    try {
        ToolCallIdText::refuseAlikeIn($messages);
    } catch (PrismInvalidToolCallId) {
        $thrown = true;
    }

    expect($thrown)->toBe($refused);
})->with([
    'both done' => [[['call', 'c1'], ['result', 'c1'], ['call', 'c1 '], ['result', 'c1 ']], false],
    'the second waits' => [[['call', 'c1'], ['result', 'c1'], ['call', 'c1 ']], true],
    'the first waits' => [[['call', 'c1'], ['call', 'c1 '], ['result', 'c1 ']], true],
    'both done, and the first id used again and waiting' => [[['call', 'c1'], ['result', 'c1'], ['call', 'c1 '], ['result', 'c1 '], ['call', 'c1']], true],
    'both done, and the first id used again and done' => [[['call', 'c1'], ['result', 'c1'], ['call', 'c1 '], ['result', 'c1 '], ['call', 'c1'], ['result', 'c1']], false],
    'one waits, no other is alike' => [[['call', 'c1'], ['result', 'c1'], ['call', 'c2 ']], false],
    'one id, waiting' => [[['call', 'c1 ']], false],
    'one result whose two ids name two calls' => [[['call', 'fc_1', 'c1'], ['call', 'fc_2', 'c1 '], ['result', 'fc_1', 'c1 ']], false],
    'the same, beside a third call that waits' => [[['call', 'fc_1', 'c1'], ['call', 'fc_2', 'c1 '], ['result', 'fc_1', 'c1 '], ['call', 'fc_3', "c1\t"]], true],
    'the same, and then each call has its own' => [[['call', 'fc_1', 'c1'], ['call', 'fc_2', 'c1 '], ['result', 'fc_1', 'c1 '], ['result', 'fc_1', 'c1'], ['result', 'fc_2', 'c1 ']], false],
    'a result with both ids of an earlier call, one of them used again' => [[['call', 'fc_1', 'c1'], ['call', 'fc_2', 'c1 '], ['result', 'fc_2', 'c1 '], ['call', 'fc_3', 'c1'], ['result', 'fc_1', 'c1'], ['result', 'fc_3', 'c1']], false],
    'results with one id no call has' => [[['call', 'c1'], ['call', 'c1 '], ['result', 'c1', 'other'], ['result', 'other', 'c1 ']], false],
]);
