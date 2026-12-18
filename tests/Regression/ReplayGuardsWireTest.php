<?php

declare(strict_types=1);

use Prism\Prism\Exceptions\PrismException;
use Tests\Fixtures\ReplayWire\ReplayCases;
use Tests\Fixtures\ReplayWire\ReplayWire;
use Tests\Fixtures\ReplayWire\WireOracle;

/*
 * Replayed tool calls, tool results and stored provider content, judged at the
 * wire, on every provider with a chat endpoint and through every entry point.
 *
 * Each case goes in through Prism::text(), Prism::structured() or asStream()
 * over faked HTTP and is judged on what reached the HTTP client: either a
 * PrismException carrying the expected code with NOTHING sent, or a body the
 * wire oracle finds nothing wrong with. The oracle reads only that body and
 * what the caller passed; it shares no code with the checks it judges.
 *
 * The codes are the ones prism-ts 0.13.0 and prism-py carry:
 * invalid_tool_call_id, duplicate_tool_call_id, unresolved_tool_result,
 * malformed_tool_call_arguments, reserved_message_attribute,
 * unreplayable_stored_content, unknown_message_type.
 */

/** The refusal's stable code, read only from what the exception exposes. */
function replayRefusalCode(?Throwable $error): ?string
{
    return $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null;
}

/**
 * Runs every case on one target and entry point.
 *
 * @return list<string> every way the outcome differs from what is expected
 */
function replayWireRun(array $target, string $entry): array
{
    ReplayWire::configure();
    $family = ReplayWire::oracleFamily($target[3]);
    $problems = [];
    $offsets = [];

    foreach (ReplayCases::all() as [$row, $label, $families, $system, $messages, $expected]) {
        if ($families !== null && ! in_array($family, $families, true)) {
            continue;
        }

        $want = $expected[$family] ?? $expected['*'];
        $result = ReplayWire::send($target, $entry, $system, $messages);
        $error = $result['error'];
        $where = "{$target[0]}/{$entry} [{$label}]";

        if ($want !== 'sent') {
            $code = replayRefusalCode($error);
            if ($code !== $want || $result['sent'] !== []) {
                $problems[] = sprintf('%s: expected %s with nothing sent, got %s, %d request(s)', $where, $want,
                    $error instanceof Throwable ? $error::class.'('.($code ?? '-').'): '.mb_strimwidth($error->getMessage(), 0, 120) : 'no refusal', count($result['sent']));
            }

            continue;
        }

        if ($result['sent'] === []) {
            $problems[] = sprintf('%s: expected it sent, refused with %s', $where, $error instanceof Throwable ? $error::class.': '.mb_strimwidth($error->getMessage(), 0, 160) : 'nothing');

            continue;
        }

        $fails = (new WireOracle($family, ReplayWire::declare($system, $messages, $offsets)))->judge($result['sent'][0]);

        if ($label === '0.clean') {
            // The entry point's own additions (a structured-mode instruction) are counted once, here.
            foreach ($fails as $fail) {
                if (preg_match('/^(.*) on wire=(\d+), caller passed=(\d+)$/', $fail['detail'], $m)) {
                    $offsets[$m[1]] = (int) $m[2] - (int) $m[3];
                }
            }
            $fails = array_values(array_filter($fails, fn (array $f): bool => $f['check'] !== 'O9 role-count'));
        }

        foreach ($fails as $fail) {
            $problems[] = "{$where}: {$fail['check']} {$fail['detail']}";
        }
    }

    return $problems;
}

dataset('replay wire targets', function (): iterable {
    foreach (ReplayWire::targets() as $target) {
        foreach ($target[4] as $entry) {
            yield "{$target[0]}/{$entry}" => [$target, $entry];
        }
    }
});

it('refuses, or sends safely, every hostile replay', function (array $target, string $entry): void {
    expect(replayWireRun($target, $entry))->toBe([]);
})->with('replay wire targets');

it('names no id, argument or content in a refusal', function (): void {
    ReplayWire::configure();
    $secret = 'secret_'.ReplayCases::SURR;
    $result = ReplayWire::send(ReplayWire::targets()[0], 'text', [], [
        ReplayCases::U(), ReplayCases::A([ReplayCases::tc($secret, 'secret_tool', '{"secret_arg":1}')]), ReplayCases::R(ReplayCases::tr($secret, 'AUTO', 'secret_content', 'secret_tool')),
    ]);

    expect($result['error'])->toBeInstanceOf(PrismException::class)
        ->and(replayRefusalCode($result['error']))->toBe('invalid_tool_call_id')
        ->and($result['error']->getMessage())->not->toContain('secret')
        ->and($result['sent'])->toBe([]);
});

it('still sends an id holding an astral character', function (string $label): void {
    ReplayWire::configure();
    $target = collect(ReplayWire::targets())->firstWhere(0, $label);
    $id = "call_\u{1F600}";
    $result = ReplayWire::send($target, 'text', [], [ReplayCases::U(), ReplayCases::A([ReplayCases::tc($id)]), ReplayCases::R(ReplayCases::tr($id))]);

    expect($result['sent'])->toHaveCount(1)
        ->and(json_decode($result['sent'][0], true))->not->toBeNull()
        ->and(json_encode(json_decode($result['sent'][0], true), JSON_UNESCAPED_UNICODE))->toContain($id);
})->with(['anthropic', 'openai-responses', 'openai-chat', 'mistral']);
