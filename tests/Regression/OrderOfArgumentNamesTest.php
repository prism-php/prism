<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Text\PendingRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A stored conversation holds one call in two steps, each with a question. The
 * order in which the names of an object are written says nothing, so the two
 * are the same call, and a no to either question stops it.
 */
final class OrderOfNamesCounter
{
    public static int $ran = 0;
}

/** @return array<string, mixed> */
function orderOfNamesReply(?string $arguments): array
{
    $message = $arguments === null
        ? ['role' => 'assistant', 'content' => 'OK']
        : ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_0', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]];

    return ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $arguments === null ? 'stop' : 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

/** @param  array<int, mixed>  $messages */
function orderOfNamesRequest(array $messages): PendingRequest
{
    $tool = Tool::as('pay')->for('Pay')->withObjectParameter('shares', 'Shares', [], [], true)->requiresApproval()->using(function (array $shares): string {
        OrderOfNamesCounter::$ran++;

        return 'PAID';
    });

    return Prism::text()->using('openai', 'm')->withTools([$tool])->withMaxSteps(2)->withMessages($messages);
}

beforeEach(function (): void {
    OrderOfNamesCounter::$ran = 0;
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::preventStrayRequests();
});

dataset('order of names', [
    'the same order' => ['{"shares":{"2":"a","10":"b","1a":"c"}}', 0],
    'another order' => ['{"shares":{"10":"b","1a":"c","2":"a"}}', 0],
    'another call that its own yes lets run' => ['{"shares":{"2":"a","10":"b","1a":"d"}}', 1],
]);

it('knows a stored call again whatever the order of the names in its arguments', function (string $earlier, int $runs): void {
    Http::fake(['*' => Http::response(orderOfNamesReply(null))]);

    $step = fn (string $arguments, string $question): AssistantMessage => new AssistantMessage('', [new ToolCall('c1', 'pay', $arguments)], [], [
        ToolApprovalRequest::fromArray(['approval_id' => $question, 'tool_call_id' => 'c1', 'arguments_format' => 1]),
    ]);

    orderOfNamesRequest([
        new UserMessage('GO'),
        $step($earlier, 'q1'),
        $step('{"shares":{"2":"a","10":"b","1a":"c"}}', 'q2'),
        new ToolResultMessage([], [new ToolApprovalResponse('q2', true)]),
        new ToolResultMessage([], [new ToolApprovalResponse('q1', false, 'Not today.')]),
    ])->asText();

    $body = (string) Http::recorded()[0][0]->body();

    expect([OrderOfNamesCounter::$ran, count(Http::recorded()), str_contains($body, 'Not today.')])->toBe([$runs, 1, $runs === 0]);
})->with('order of names');

// The same conversation as an application comes to it: one message sent twice,
// both replies kept as Prism gave them, one question answered after the other.
it('knows a call again that two replies ask for in another order of names', function (string $earlier, int $runs): void {
    Http::fake(['*' => Http::sequence([
        Http::response(orderOfNamesReply($earlier)),
        Http::response(orderOfNamesReply('{"shares":{"2":"a","10":"b","1a":"c"}}')),
        Http::response(orderOfNamesReply(null)),
    ])]);

    $first = orderOfNamesRequest([new UserMessage('GO')])->asText()->messages->all();
    $second = orderOfNamesRequest([new UserMessage('GO')])->asText()->messages->all();
    $question = fn (array $messages): string => end($messages)->toolApprovalRequests[0]->approvalId;

    expect([OrderOfNamesCounter::$ran, count($first), count($second), $question($first) === $question($second)])->toBe([0, 2, 2, false]);

    orderOfNamesRequest([
        ...$first,
        $second[1],
        new ToolResultMessage([], [new ToolApprovalResponse($question($second), true)]),
        new ToolResultMessage([], [new ToolApprovalResponse($question($first), false, 'Not today.')]),
    ])->asText();

    $body = (string) Http::recorded()[2][0]->body();

    expect([OrderOfNamesCounter::$ran, count(Http::recorded()), str_contains($body, 'Not today.')])->toBe([$runs, 3, $runs === 0]);
})->with('order of names');
