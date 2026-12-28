<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;

// Every tool call an Ollama stream sends is a whole call. One with an empty
// name names no tool, so the reply is refused before any of its calls runs.

it('refuses an ollama stream when a later call has an empty name', function (string $later, ?int $index, bool $approval, array $expected): void {
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    $line = fn (array $message, bool $done = false): string => json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', ...$message], 'done' => $done, ...($done ? ['done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1] : [])])."\n";
    $call = fn (string $name, string $to, ?int $index): string => $line(['tool_calls' => [['function' => [...($index === null ? [] : ['index' => $index]), 'name' => $name, 'arguments' => ['to' => $to]]]]]);
    $sent = 0;
    $ran = [];
    Http::fake(function () use (&$sent, $line, $call, $later, $index) {
        return Http::response(++$sent === 1
            ? $call('mail', 'Ann', 0).$call($later, 'Bob', $index).$line([], true)
            : $line(['content' => 'done']).$line([], true), 200, ['Content-Type' => 'application/x-ndjson']);
    });
    $mail = Tool::as('mail')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'ok';
    });
    $asked = 0;
    $code = null;

    try {
        foreach (Prism::text()->using('ollama', 'm')->withTools([$approval ? $mail->requiresApproval() : $mail])->withMaxSteps(3)->withPrompt('go')->asStream() as $event) {
            $asked += $event instanceof ToolApprovalRequestEvent ? 1 : 0;
        }
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect([$code, $ran, $asked, $sent])->toBe($expected);
})->with([
    'an empty name, runs by itself' => ['', 1, false, ['invalid_tool_call_id', [], 0, 1]],
    'an empty name, needs approval' => ['', 1, true, ['invalid_tool_call_id', [], 0, 1]],
    'an empty name without an index' => ['', null, false, ['invalid_tool_call_id', [], 0, 1]],
    // The controls: the same reply with the name.
    'a name, runs by itself' => ['mail', 1, false, [null, ['Ann', 'Bob'], 0, 2]],
    'a name, needs approval' => ['mail', 1, true, [null, [], 2, 1]],
]);
