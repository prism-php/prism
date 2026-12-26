<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A streamed OpenAI Responses reply that waits for an answer, stored without
 * the provider's own items. A no with a reason ends that call: it does not
 * run, the model reads the reason, and a call it makes afterwards is a new
 * question with an answer of its own.
 *
 * Every row reads the input the tool received and the bodies of the requests.
 */

/** @return list<Message> the conversation up to the question */
function storedQuestion(): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', '{"to":"Bob"}', 'call_a', null, [])], [], [
            ToolApprovalRequest::fromArray(['approval_id' => 'apr_1', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]),
        ]),
    ];
}

/** @return array<string, mixed> */
function storedQuestionReply(array $item): array
{
    return [
        'id' => 'resp_2', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => [$item],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

/** @param list<array<string, mixed>> $events */
function storedQuestionStream(array $events): string
{
    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event, JSON_UNESCAPED_SLASHES)."\n\n", $events));
}

/** A reply of text, or of one call of the tool. */
function storedQuestionBody(string $path, ?string $arguments = null): string
{
    $text = $path === 'structured' ? '{"answer":"done"}' : 'done';
    $item = $arguments === null
        ? ['type' => 'message', 'id' => 'msg_2', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]
        : ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_b', 'status' => 'completed', 'name' => 'pay', 'arguments' => $arguments];
    $reply = storedQuestionReply($item);

    if ($path !== 'stream') {
        return json_encode($reply, JSON_THROW_ON_ERROR);
    }

    return storedQuestionStream([
        ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
        ...($arguments === null ? [
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_2', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
        ] : [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_2', 'delta' => $arguments],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_2', 'arguments' => $arguments],
        ]),
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ['type' => 'response.completed', 'response' => $reply],
    ]);
}

/**
 * Sends the messages, the provider answering with the given bodies in turn.
 *
 * @param  list<Message>  $messages
 * @param  list<string>  $ran  what the tool received, added to
 * @return list<mixed> the events of a stream
 */
function storedQuestionSend(string $path, array $messages, array &$ran): array
{
    $pay = Tool::as('pay')->for('Pay')->withStringParameter('to', 'To')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $pending = $path === 'structured'
        ? Prism::structured()->using('openai', 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using('openai', 'm');
    $pending->withTools([$pay])->withMaxSteps(3)->withMessages($messages);

    if ($path === 'stream') {
        return iterator_to_array($pending->asStream(), false);
    }

    $path === 'structured' ? $pending->asStructured() : $pending->asText();

    return [];
}

/** @param list<string> $replies */
function storedQuestionFake(array $replies): void
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');

    $sequence = Http::fakeSequence('*');

    foreach ($replies as $reply) {
        $sequence->push($reply, 200, ['Content-Type' => str_starts_with($reply, 'event:') ? 'text/event-stream' : 'application/json']);
    }
}

/** @return list<string> the calls and results of one request, as the provider reads them */
function storedQuestionSent(int $request): array
{
    $body = json_decode((string) Http::recorded()[$request][0]->body(), true, 512, JSON_THROW_ON_ERROR);
    $items = array_filter($body['input'], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true));

    return array_values(array_map(
        fn (array $item): string => $item['type'] === 'function_call' ? "{$item['call_id']}: {$item['name']}({$item['arguments']})" : "{$item['call_id']} -> {$item['output']}",
        $items,
    ));
}

it('does not run a stored streamed call that is denied, and sends the reason', function (string $path): void {
    storedQuestionFake([storedQuestionBody($path)]);
    $ran = [];

    storedQuestionSend($path, [...storedQuestion(), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', false, 'Please ask again.')])], $ran);

    expect($ran)->toBe([])
        ->and(Http::recorded())->toHaveCount(1)
        ->and(storedQuestionSent(0))->toBe(['call_a: pay({"to":"Bob"})', 'call_a -> Please ask again.']);
})->with(['text', 'structured', 'stream']);

it('runs a stored streamed call once when it is approved', function (string $path): void {
    storedQuestionFake([storedQuestionBody($path)]);
    $ran = [];

    storedQuestionSend($path, [...storedQuestion(), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])], $ran);

    expect($ran)->toBe(['Bob'])
        ->and(Http::recorded())->toHaveCount(1)
        ->and(storedQuestionSent(0))->toBe(['call_a: pay({"to":"Bob"})', 'call_a -> paid Bob']);
})->with(['text', 'structured', 'stream']);

it('lists a stored waiting question with the arguments that would run', function (): void {
    // The conversation as an app reads it back from its own store.
    $record = json_decode(json_encode(storedQuestion()[1]->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    $stored = new AssistantMessage(
        $record['content'],
        array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments'], $call['result_id'], $call['reasoning_id'], $call['reasoning_summary']), $record['tool_calls']),
        $record['additional_content'],
        array_map(ToolApprovalRequest::fromArray(...), $record['tool_approval_requests']),
    );
    $listed = [];

    foreach ($stored->toolApprovalRequests as $question) {
        foreach ($stored->toolCalls as $call) {
            if ($call->id === $question->toolCallId) {
                $listed[$question->approvalId] = [$call->name, $call->arguments()];
            }
        }
    }

    expect($listed)->toBe(['apr_1' => ['pay', ['to' => 'Bob']]]);

    storedQuestionFake([storedQuestionBody('text')]);
    $ran = [];
    storedQuestionSend('text', [new UserMessage('go'), $stored, new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])], $ran);

    expect($ran)->toBe([$listed['apr_1'][1]['to']]);
});

it('gives the tool the arguments the question shows, also when their text names a key twice', function (): void {
    storedQuestionFake([storedQuestionBody('stream', '{"to":"Ann","to":"Bob"}'), storedQuestionBody('stream')]);
    $ran = [];

    $events = storedQuestionSend('stream', [new UserMessage('go')], $ran);
    $questions = array_values(array_filter($events, fn (mixed $event): bool => $event instanceof ToolApprovalRequestEvent));

    expect($ran)->toBe([])
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->toolCall->arguments)->toBe('{"to":"Ann","to":"Bob"}')
        ->and($questions[0]->toolCall->arguments())->toBe(['to' => 'Bob']);

    storedQuestionSend('stream', [
        new UserMessage('go'),
        ...StreamedMessages::fromEvents($events)->all(),
        new ToolResultMessage([], [new ToolApprovalResponse($questions[0]->approvalId, true)]),
    ], $ran);

    expect($ran)->toBe(['Bob']);
});

it('asks anew for a call the model makes after a denied one, and runs only that call', function (): void {
    storedQuestionFake([storedQuestionBody('stream', '{"to":"Cat"}'), storedQuestionBody('stream')]);
    $ran = [];
    $messages = [...storedQuestion(), new ToolResultMessage([], [new ToolApprovalResponse('apr_1', false, 'Please ask again.')])];

    $events = storedQuestionSend('stream', $messages, $ran);
    $questions = array_values(array_filter($events, fn (mixed $event): bool => $event instanceof ToolApprovalRequestEvent));

    expect($ran)->toBe([])
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->toolCall->arguments())->toBe(['to' => 'Cat']);

    storedQuestionSend('stream', [
        ...$messages,
        ...StreamedMessages::fromEvents($events)->all(),
        new ToolResultMessage([], [new ToolApprovalResponse($questions[0]->approvalId, true)]),
    ], $ran);

    expect($ran)->toBe(['Cat'])
        ->and(Http::recorded())->toHaveCount(2)
        ->and(storedQuestionSent(1))->toBe([
            'call_a: pay({"to":"Bob"})', 'call_a -> Please ask again.',
            'call_b: pay({"to":"Cat"})', 'call_b -> paid Cat',
        ]);
});
