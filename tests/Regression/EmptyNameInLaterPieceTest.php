<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

// A server can send the tool's name with the first piece of a streamed call and
// an empty name with the next. The call keeps its name: the tool runs, and the
// next request holds the call under that name with its whole arguments.
it('keeps the name of a streamed call when a later piece holds an empty one', function (): void {
    config()->set('prism.providers.openrouter.api_key', 'k');
    $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
    $bodies = $ran = [];
    $code = null;
    Http::fake(function ($request) use (&$bodies, $chunk) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(count($bodies) === 1
            ? $chunk(['tool_calls' => [['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'mail', 'arguments' => '{"to":']]]], null)
                .$chunk(['tool_calls' => [['index' => 0, 'function' => ['name' => '', 'arguments' => '"Ann"}']]]], null)
                .$chunk([], 'tool_calls')."data: [DONE]\n\n"
            : $chunk(['content' => 'done'], null).$chunk([], 'stop')."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']);
    });
    $mail = Tool::as('mail')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return 'ok';
    });

    try {
        iterator_to_array(Prism::text()->using('openrouter', 'm')->withTools([$mail])->withMaxSteps(3)->withPrompt('go')->asStream(), false);
    } catch (PrismException $e) {
        $code = $e->code();
    }

    $sent = array_merge(...array_map(fn (array $message): array => $message['tool_calls'] ?? [], $bodies[1]['messages'] ?? []));

    expect([$code, $ran, array_map(fn (array $call): array => [$call['function']['name'], json_decode((string) $call['function']['arguments'], true)], $sent)])
        ->toBe([null, ['Ann'], [['mail', ['to' => 'Ann']]]]);
});
