<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * An application can tell what a turn added by the objects it gave: every
 * message that is not one of them is new. A stored call without a call_id is
 * read as the object that was stored, and is sent under its own id.
 */
function keptPending(string $kind, array $messages): StructuredPending|TextPending
{
    $pending = $kind === 'text' ? Prism::text() : Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('v', 'v')], ['v']));

    return $pending->using('openai', 'gpt-4o')->withMessages($messages);
}

/** @return list<Message> */
function keptOthers(array $messages, array $given): array
{
    return array_values(array_filter($messages, fn (Message $message): bool => ! in_array($message, $given, true)));
}

it('reads a stored turn without a call_id as the objects that were stored', function (string $kind): void {
    $given = [
        new UserMessage('Pay Ann.'),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'])]),
        new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'PAID')]),
        new UserMessage('Thanks.'),
    ];
    $request = keptPending($kind, $given)->toRequest();

    expect($request->messages())->toBe($given)
        ->and($request->messages())->toBe($given)
        ->and($request->storedMessages())->toBe($given);
})->with(['text', 'structured']);

it('adds one message with the result when an approved call of such a turn runs', function (string $kind): void {
    $ran = new ArrayObject;
    $tool = Tool::as('pay')->for('Pays.')->withStringParameter('to', 'to')->requiresApproval()
        ->using(function (string $to) use ($ran): string {
            $ran->append($to);

            return 'PAID '.$to;
        });
    $given = [
        new UserMessage('Pay Ann.'),
        new AssistantMessage('', [new ToolCall('c0', 'look', ['at' => 'Ann'])]),
        new ToolResultMessage([new ToolResult('c0', 'look', ['at' => 'Ann'], 'SEEN')]),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'])], [], [new ToolApprovalRequest('a1', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('a1', true)]),
    ];
    $request = keptPending($kind, $given)->withTools([$tool])->toRequest();
    $resolver = new class
    {
        use CallsTools;

        public function resolve(object $request): void
        {
            iterator_to_array($this->resolveToolApprovalsAndYieldEvents($request, 'm'), false);
        }
    };
    $resolver->resolve($request);

    foreach ([$request->messages(), $request->messages(), $request->storedMessages()] as $messages) {
        $added = keptOthers($messages, $given);

        expect($added)->toHaveCount(1)
            ->and($added[0])->toBeInstanceOf(ToolResultMessage::class)
            ->and(array_map(fn (ToolResult $result): mixed => $result->result, $added[0]->toolResults))->toBe(['PAID Ann']);
    }

    expect($ran->getArrayCopy())->toBe(['Ann']);
})->with(['text', 'structured']);

it('sends such a turn and its result under the id of the call', function (string $kind): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'made-up');
    Http::fake(['*' => Http::response(['id' => 'r1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
        'output' => [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => '{"v":"Done."}', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]])]);
    $given = [
        new UserMessage('Pay Ann.'),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'])]),
        new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'Ann'], 'PAID')]),
    ];
    $pending = keptPending($kind, $given);
    $response = $pending instanceof TextPending ? $pending->asText() : $pending->asStructured();
    $input = Http::recorded()->first()[0]->data()['input'];
    $sent = array_values(array_filter($input, fn (array $item): bool => isset($item['call_id'])));

    expect(array_map(fn (array $item): array => [$item['type'], $item['call_id']], $sent))
        ->toBe([['function_call', 'c1'], ['function_call_output', 'c1']])
        ->and(array_slice($response->steps->first()->messages, 0, 3))->toBe($given);
})->with(['text', 'structured']);

it('refuses a new call under the id of a stored call that has no result yet', function (string $id, string $callId, string $code): void {
    $runs = new ArrayObject;
    $tool = Tool::as('look')->for('Looks.')->withStringParameter('at', 'at')->using(function (string $at) use ($runs): string {
        $runs->append($at);

        return 'SEEN';
    });
    $request = keptPending('text', [
        new UserMessage('Pay Ann.'),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Ann'])]),
    ])->withTools([$tool])->toRequest();
    $handler = new class
    {
        use CallsTools;

        /** @param  ToolCall[]  $calls */
        public function receive(object $request, array $calls): void
        {
            $pending = false;
            $approvals = [];
            $this->callToolsWithPending($request->tools(), $calls, $pending, $approvals, $request);
        }
    };
    $refusal = null;

    try {
        $handler->receive($request, [new ToolCall($id, 'look', ['at' => 'Bob'], $callId)]);
    } catch (PrismException $e) {
        $refusal = $e->code();
    }

    expect($refusal)->toBe($code === '' ? null : $code)
        ->and($runs->getArrayCopy())->toBe($code === '' ? ['Bob'] : []);
})->with([
    'its call_id' => ['fc_9', 'c1', 'duplicate_tool_call_id'],
    'its item id' => ['c1', 'call_9', 'duplicate_tool_call_id'],
    'a call_id like it' => ['fc_9', "c1\u{200B}", 'invalid_tool_call_id'],
    'another id' => ['fc_9', 'call_9', ''],
]);
