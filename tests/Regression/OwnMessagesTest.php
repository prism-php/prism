<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Providers\Anthropic\Handlers\Stream as AnthropicStream;
use Prism\Prism\Providers\Anthropic\Handlers\Structured as AnthropicStructured;
use Prism\Prism\Providers\Anthropic\Handlers\Text as AnthropicText;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAIStream;
use Prism\Prism\Providers\OpenAI\OpenAI;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * An application can give a request class of its own its own messages(). An
 * approved call runs only if the stored conversation allows it and messages()
 * shows the call, its question and its approval. What was stored stays stored.
 */

class OwnMessagesTextRequest extends TextRequest
{
    public Closure $view;

    public function messages(): array
    {
        return ($this->view)(parent::messages());
    }
}

class OwnMessagesStructuredRequest extends StructuredRequest
{
    public Closure $view;

    public function messages(): array
    {
        return ($this->view)(parent::messages());
    }
}

const OWN_NO_ANSWER = 'No approval response provided';
const OWN_SAME_ID = 'Tool call was not run because another call in this step has the same id';

function ownCall(string $kind, string $id, string $to): ToolCall
{
    return $kind === 'responses' ? new ToolCall("fc_{$id}", 'pay', ['to' => $to], $id) : new ToolCall($id, 'pay', ['to' => $to]);
}

/** A turn with these calls, by id, and these questions: approval id => call id. */
function ownTurn(string $kind, array $calls, array $questions): AssistantMessage
{
    $id = fn (string $id): string => $kind === 'responses' ? "fc_{$id}" : $id;

    return new AssistantMessage('', array_map(fn (array $call): ToolCall => ownCall($kind, ...$call), $calls), [], array_map(
        fn (string $approval, string $call): ToolApprovalRequest => new ToolApprovalRequest($approval, $id($call), ToolApprovalRequest::ARGUMENTS_AS_SENT), array_keys($questions), array_values($questions),
    ));
}

function ownAnswer(bool $approved, string $approval = 'apr_1'): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse($approval, $approved)]);
}

function ownResult(string $kind, string $id, string $to): ToolResultMessage
{
    $call = ownCall($kind, $id, $to);

    return new ToolResultMessage([new ToolResult($call->id, 'pay', ['to' => $to], "PAID_{$to}", $call->resultId)]);
}

/** @return list<object> the messages with every one of a class changed, or left out where the change gives null */
function ownChanged(array $messages, string $class, Closure $change): array
{
    return array_values(array_filter(array_map(fn (object $message): ?object => $message instanceof $class ? $change($message) : $message, $messages)));
}

function ownReply(string $kind): array|string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $text = $kind === 'structured' ? '{"a":"b"}' : 'DONE';
    $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => $usage];

    if (in_array($kind, ['text', 'structured'], true)) {
        return $message;
    }

    $events = $kind === 'responses' ? [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress']],
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => $usage]],
    ] : [
        ['type' => 'message_start', 'message' => [...$message, 'content' => [], 'stop_reason' => null]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];

    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

/** @return array{code: ?string, ran: list<string>, requests: int, results: list<string>, first: string} */
function ownSend(string $kind, array $messages, Closure $view): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    $requests = 0;
    $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$requests, $kind) {
        $requests++;
        $reply = ownReply($kind);

        return Http::response($reply, 200, ['Content-Type' => is_array($reply) ? 'application/json' : 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    });
    $pending = $kind === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text();
    $built = $pending->using($kind === 'responses' ? 'openai' : 'anthropic', 'claude-sonnet-5-5')->withTools([$tool])->withMaxSteps(2)->withMessages($messages)->toRequest();
    $request = (new ReflectionClass($kind === 'structured' ? OwnMessagesStructuredRequest::class : OwnMessagesTextRequest::class))->newInstanceWithoutConstructor();

    foreach ((new ReflectionClass($built))->getProperties() as $property) {
        if (! $property->isStatic() && $property->isInitialized($built)) {
            $property->setValue($request, $property->getValue($built));
        }
    }

    $request->view = $view;
    $request->pairsToolResultsBy(ToolCallIds::pairingFor($kind === 'responses' ? OpenAI::class : Anthropic::class));
    $client = Http::baseUrl('https://offline.invalid/v1');

    try {
        match ($kind) {
            'text' => (new AnthropicText($client, $request))->handle(),
            'structured' => (new AnthropicStructured($client, $request))->handle(),
            'stream' => iterator_to_array((new AnthropicStream($client))->handle($request), false),
            'responses' => iterator_to_array((new OpenAIStream($client))->handle($request), false),
        };
    } catch (PrismException $e) {
        $code = method_exists($e, 'code') ? $e->code() : $e::class;
    }

    // The whole stored conversation, whatever messages() shows of it.
    $stored = $request->allStoredMessages();
    $results = array_merge([], ...array_map(fn (object $message): array => $message instanceof ToolResultMessage ? array_map(fn (ToolResult $result): string => (string) $result->result, $message->toolResults) : [], array_values($stored)));

    return ['code' => $code, 'ran' => $ran, 'requests' => $requests, 'results' => $results, 'first' => $stored[0]->content];
}

dataset('own kinds', ['text', 'stream', 'structured', 'responses']);

/** One question about a payment to Bob, and what is stored after it. @return list<object> */
function ownAsked(string $kind, object ...$after): array
{
    return [new UserMessage('OLD'), new AssistantMessage('FINE'), new UserMessage('GO'), ownTurn($kind, [['c1', 'Bob']], ['apr_1' => 'c1']), ...$after];
}

it('runs an approved call that messages() shows with its question and its approval', function (string $kind, Closure $messages, Closure $view): void {
    expect(ownSend($kind, $messages($kind), fn (array $all): array => $view($all, $kind)))
        ->toBe(['code' => null, 'ran' => ['Bob'], 'requests' => 1, 'results' => ['PAID_Bob'], 'first' => 'OLD']);
})->with('own kinds')->with([
    'everything' => [fn (string $kind): array => ownAsked($kind, ownAnswer(true)), fn (array $all): array => $all],
    'without the start of the conversation' => [fn (string $kind): array => ownAsked($kind, ownAnswer(true)), fn (array $all): array => array_slice($all, 2)],
    'an approval of its own' => [fn (string $kind): array => ownAsked($kind), fn (array $all): array => [...$all, ownAnswer(true)]],
    'a question and an approval of its own' => [
        fn (string $kind): array => [new UserMessage('OLD'), new AssistantMessage('FINE'), new UserMessage('GO'), ownTurn($kind, [['c1', 'Bob']], [])],
        fn (array $all, string $kind): array => [...ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : ownTurn($kind, [['c1', 'Bob']], ['apr_1' => 'c1'])), ownAnswer(true)],
    ],
]);

it('runs a shown call beside the question of a call that messages() leaves out', function (string $kind): void {
    $messages = [new UserMessage('OLD'), ownTurn($kind, [['c1', 'Bob'], ['c2', 'Eve']], ['apr_1' => 'c1', 'apr_2' => 'c2']), ownAnswer(true), ownAnswer(true, 'apr_2')];
    $run = ownSend($kind, $messages, fn (array $all): array => ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : new AssistantMessage($turn->content, array_slice($turn->toolCalls, 0, 1), [], $turn->toolApprovalRequests)));

    expect($run['ran'])->toBe(['Bob'])
        ->and([$run['code'], $run['requests'], $run['results']])->toBe([null, 1, ['PAID_Bob']]);
})->with('own kinds');

it('does not run a call that messages() leaves out, or shows without its approval', function (string $kind, Closure $messages, Closure $view, array $results): void {
    expect(ownSend($kind, $messages($kind), fn (array $all): array => $view($all, $kind)))
        ->toBe(['code' => null, 'ran' => [], 'requests' => 1, 'results' => $results, 'first' => 'OLD']);
})->with('own kinds')->with([
    'without the approval' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all): array => ownChanged($all, ToolResultMessage::class, fn (ToolResultMessage $message): ToolResultMessage => new ToolResultMessage($message->toolResults, [])),
        [OWN_NO_ANSWER],
    ],
    'without the question' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all): array => ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => new AssistantMessage($turn->content, $turn->toolCalls)),
        [OWN_NO_ANSWER],
    ],
    'the question under another approval id' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all, string $kind): array => ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : ownTurn($kind, [['c1', 'Bob']], ['apr_2' => 'c1'])),
        [OWN_NO_ANSWER],
    ],
    'the question and its approval under another approval id' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all, string $kind): array => [...ownChanged(ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : ownTurn($kind, [['c1', 'Bob']], ['apr_2' => 'c1'])), ToolResultMessage::class, fn (ToolResultMessage $message): ToolResultMessage => new ToolResultMessage($message->toolResults, [])), ownAnswer(true, 'apr_2')],
        [OWN_NO_ANSWER],
    ],
    'without the call' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all): array => ownChanged(ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : new AssistantMessage('HIDDEN')), ToolResultMessage::class, fn (): null => null),
        [],
    ],
    'the call with other arguments' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all, string $kind): array => ownChanged($all, AssistantMessage::class, fn (AssistantMessage $turn): AssistantMessage => $turn->toolCalls === [] ? $turn : ownTurn($kind, [['c1', 'Eve']], ['apr_1' => 'c1'])),
        [OWN_NO_ANSWER],
    ],
    'a denial of its own beside the stored approval' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true)),
        fn (array $all): array => [...$all, ownAnswer(false)],
        ['Tool call has no stored result, it may have run'],
    ],
    'an approval of its own beside a stored denial' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(false)),
        fn (array $all): array => [...ownChanged($all, ToolResultMessage::class, fn (ToolResultMessage $message): ToolResultMessage => new ToolResultMessage($message->toolResults, [])), ownAnswer(true)],
        ['User denied tool execution'],
    ],
    'everything, with a stored denial' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(false)),
        fn (array $all): array => $all,
        ['User denied tool execution'],
    ],
    'an approval of its own beside a stored result' => [
        fn (string $kind): array => ownAsked($kind, ownResult($kind, 'c1', 'Bob')),
        fn (array $all): array => [...$all, ownAnswer(true)],
        ['PAID_Bob'],
    ],
    'only an older step, whose call is approved' => [
        fn (string $kind): array => [...ownAsked($kind, ownAnswer(true)), new UserMessage('WAIT'), ownTurn($kind, [['c2', 'Ann']], ['apr_2' => 'c2']), ownResult($kind, 'c2', 'Ann')],
        fn (array $all): array => array_slice($all, 0, (int) array_search('WAIT', array_map(fn (object $message): string => $message instanceof UserMessage ? $message->text() : '', $all), true)),
        ['Tool call has no stored result, it may have run', 'PAID_Ann'],
    ],
]);

it('finds in the stored conversation what messages() leaves out: nothing runs', function (string $kind, Closure $messages, Closure $view, array $results): void {
    $run = ownSend($kind, $messages($kind), fn (array $all): array => $view($all, $kind));

    // Some of these are refused on some formats, then nothing is added.
    expect([$run['ran'], $run['first']])->toBe([[], 'OLD'])
        ->and($run['results'])->toBeIn($run['code'] === null ? [$results] : [$results, array_values(array_filter($results, fn (string $text): bool => str_starts_with($text, 'PAID_')))]);
})->with('own kinds')->with([
    'a second call with the id' => [
        fn (string $kind): array => [new UserMessage('OLD'), ownTurn($kind, [['c1', 'Bob'], ['c1', 'Eve']], ['apr_1' => 'c1']), ownAnswer(true)],
        fn (array $all, string $kind): array => ownChanged($all, AssistantMessage::class, fn (): AssistantMessage => ownTurn($kind, [['c1', 'Bob']], ['apr_1' => 'c1'])),
        [OWN_SAME_ID],
    ],
    'an earlier step with the approval id' => [
        fn (string $kind): array => [new UserMessage('OLD'), ownTurn($kind, [['c0', 'Al']], ['apr_1' => 'c0']), ownResult($kind, 'c0', 'Al'), new UserMessage('GO'), ownTurn($kind, [['c1', 'Bob']], ['apr_1' => 'c1']), ownAnswer(true)],
        fn (array $all): array => array_slice($all, 3),
        ['PAID_Al', OWN_SAME_ID],
    ],
    'the result of the call' => [
        fn (string $kind): array => ownAsked($kind, ownAnswer(true), ownResult($kind, 'c1', 'Bob')),
        fn (array $all): array => ownChanged($all, ToolResultMessage::class, fn (ToolResultMessage $message): ToolResultMessage => new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])),
        ['PAID_Bob'],
    ],
    'the question of another call under the approval id' => [
        fn (string $kind): array => [new UserMessage('OLD'), ownTurn($kind, [['c1', 'Bob'], ['c2', 'Eve']], ['apr_1' => 'c1']), ownAnswer(true)],
        fn (array $all, string $kind): array => ownChanged($all, AssistantMessage::class, fn (): AssistantMessage => ownTurn($kind, [['c1', 'Bob'], ['c2', 'Eve']], ['apr_1' => 'c2'])),
        [OWN_SAME_ID, OWN_SAME_ID],
    ],
]);

it('does not run the call when messages() shows a reply after an approval of its own', function (string $kind): void {
    $run = ownSend($kind, ownAsked($kind), fn (array $all): array => [...$all, ownAnswer(true), new AssistantMessage('FINE'), new UserMessage('NEXT')]);

    expect([$run['code'], $run['ran'], $run['requests'], $run['results']])->toBe([null, [], 1, ['Tool call has no stored result, it may have run']]);
})->with('own kinds');
