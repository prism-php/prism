<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * An application reads a decision back from its own storage. A yes is true, 1
 * or "1". Everything else is a no: the tool does not run, and the result that
 * is stored and sent says why.
 */
const CLEAR_YES_UNCLEAR = 'Not approved: the stored answer was not a clear yes.';

/**
 * A decision as code with declare(strict_types=1) makes it, or as code without
 * it does: a call from inside PHP follows the rules of the second.
 */
function clearYesDecision(bool $strict, mixed $value, ?string $reason = null): ToolApprovalResponse
{
    return $strict ? new ToolApprovalResponse('apr_1', $value, $reason) : (new ReflectionClass(ToolApprovalResponse::class))->newInstance('apr_1', $value, $reason);
}

/** @return array{ran: list<string>, requests: int, result: string} */
function clearYesSend(bool $stream, ToolApprovalResponse $decision): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    $ran = $results = [];
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$results, $stream) {
        $results[] = $request->data()['messages'][2]['content'][0]['content'] ?? '';
        $whole = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return Http::response($stream ? implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [
            ['type' => 'message_start', 'message' => [...$whole, 'content' => [], 'stop_reason' => null]], ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'OK']], ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop'],
        ])) : $whole, 200, ['Content-Type' => $stream ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID {$to}";
    });
    $pending = Prism::text()->using('anthropic', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([
        new UserMessage('GO'),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [$decision]),
    ]);
    $stream ? iterator_count($pending->asStream()) : $pending->asText();

    return ['ran' => $ran, 'requests' => count($results), 'result' => $results[0] ?? ''];
}

dataset('clear yes ways', ['whole' => [false], 'streamed' => [true]]);
dataset('clear yes callers', ['strict types' => [true], 'no strict types' => [false]]);

it('runs the tool once for a yes', function (mixed $value, bool $strict, bool $stream): void {
    $decision = clearYesDecision($strict, $value);

    expect($decision->approved)->toBeTrue()
        ->and(clearYesSend($stream, $decision))->toBe(['ran' => ['Bob'], 'requests' => 1, 'result' => 'PAID Bob']);
})->with(['true' => [true], '1' => [1], 'text 1' => ['1']])->with('clear yes callers')->with('clear yes ways');

it('runs nothing for an answer that is not a clear yes and says so', function (Closure $value, bool $strict, bool $stream): void {
    $decision = clearYesDecision($strict, $value(), 'Looks good');

    // The application still reads the reason it gave; the model reads why nothing ran.
    expect([$decision->approved, $decision->reason])->toBe([false, 'Looks good'])
        ->and(clearYesSend($stream, $decision))->toBe(['ran' => [], 'requests' => 1, 'result' => CLEAR_YES_UNCLEAR]);
})->with([
    'text true' => [fn (): string => 'true'], 'text yes' => [fn (): string => 'yes'], 'text TRUE' => [fn (): string => 'TRUE'], 'text false' => [fn (): string => 'false'], 'text no' => [fn (): string => 'no'],
    '1 with a space' => [fn (): string => ' 1'], 'a number like 1.0' => [fn (): float => 1.0], 'text 1.0' => [fn (): string => '1.0'], '2' => [fn (): int => 2], '-1' => [fn (): int => -1], 'empty text' => [fn (): string => ''],
    'nothing' => [fn (): null => null], 'a list' => [fn (): array => [true]], 'an empty list' => [fn (): array => []], 'an object' => [fn (): stdClass => (object) ['approved' => true]],
    'an object that writes 1' => [fn (): Stringable => new class implements Stringable
    {
        public function __toString(): string
        {
            return '1';
        }
    }],
])->with('clear yes callers')->with('clear yes ways');

it('keeps the reason of a person who said no', function (mixed $value, ?string $reason, bool $strict, bool $stream): void {
    expect(clearYesSend($stream, clearYesDecision($strict, $value, $reason)))->toBe(['ran' => [], 'requests' => 1, 'result' => $reason ?? 'User denied tool execution']);
})->with(['false' => [false], '0' => [0], 'text 0' => ['0']])->with(['a reason' => ['Too much'], 'no reason' => [null]])->with('clear yes callers')->with('clear yes ways');
