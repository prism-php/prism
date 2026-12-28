<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

/*
 * An application gets back the messages it stored, in the order it stored
 * them, with what Prism added. What a provider needs in another order is
 * arranged in the request only.
 */

const HANDED_REPLACED = 'Tool call was not run because a later step replaced it';
const HANDED_UNDECIDED = 'No approval response provided';

function handedReply(string $format): string
{
    $text = '{"a":"done"}';

    return (string) json_encode(match ($format) {
        'chat' => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        'responses' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]],
        default => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
    });
}

/** What an application's own messages() makes of the package's. */
function handedView(array $messages): array
{
    return match (HandedView::$is) {
        'leaves one out' => array_values(array_filter($messages, fn (object $message): bool => ! $message instanceof UserMessage || $message->text() !== 'HIDDEN')),
        'adds one' => [new UserMessage('ADDED'), ...$messages],
        default => $messages,
    };
}

class HandedView
{
    public static string $is = '';

    /** The same request as an object of `$class`. */
    public static function of(object $request, string $class): object
    {
        $own = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        foreach ((new ReflectionClass($request))->getProperties() as $property) {
            if (! $property->isStatic() && $property->isInitialized($request)) {
                $property->setValue($own, $property->getValue($request));
            }
        }

        return $own;
    }
}

class HandedTextRequest extends TextRequest
{
    public function messages(): array
    {
        return handedView(parent::messages());
    }
}

class HandedStructuredRequest extends StructuredRequest
{
    public function messages(): array
    {
        return handedView(parent::messages());
    }
}

class HandedText extends TextPendingRequest
{
    public function toRequest(): TextRequest
    {
        return HandedView::of(parent::toRequest(), HandedTextRequest::class);
    }
}

class HandedStructured extends StructuredPendingRequest
{
    public function toRequest(): StructuredRequest
    {
        return HandedView::of(parent::toRequest(), HandedStructuredRequest::class);
    }
}

/**
 * @param  list<object>  $messages
 * @param  ?string  $view  what the application's own request class does, null for the package's class
 * @return array{ran: list<string>, sent: int, stored: list<array{string, array<string, mixed>}>}
 */
function handedSend(string $format, bool $structured, array $messages, ?string $view = null): array
{
    HandedView::$is = (string) $view;
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
    $ran = [];
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(handedReply($format), 200, ['Content-Type' => 'application/json'])]);
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    })->requiresApproval();
    $pending = ($structured ? ($view === null ? Prism::structured() : new HandedStructured)->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : ($view === null ? Prism::text() : new HandedText))
        ->using(in_array($format, ['anthropic', 'gemini'], true) ? $format : 'openai', 'm')->withTools([$pay])->withMessages($messages);
    $stored = $structured ? $pending->asStructured()->steps->last()->messages : $pending->asText()->messages->all();

    return ['ran' => $ran, 'sent' => count(Http::recorded()), 'stored' => handedShape(array_values($stored))];
}

/**
 * @param  list<object>  $messages
 * @return list<array{string, array<string, mixed>}>
 */
function handedShape(array $messages): array
{
    return array_map(fn (object $message): array => [$message::class, json_decode((string) json_encode($message->toArray()), true)], $messages);
}

/** @param  array<string, mixed>|string|null  $arguments */
function handedCall(string $format, string $to, array|string|null $arguments = null): ToolCall
{
    return new ToolCall("id_{$to}", 'pay', $arguments ?? ['to' => $to], $format === 'responses' ? "call_{$to}" : null);
}

function handedStep(string $format, string ...$names): AssistantMessage
{
    return new AssistantMessage('', array_map(fn (string $to): ToolCall => handedCall($format, $to), $names), [], array_map(fn (string $to): ToolApprovalRequest => new ToolApprovalRequest("apr_{$to}", "id_{$to}"), $names));
}

function handedResult(string $format, string $to, ?string $text = null): ToolResult
{
    return new ToolResult("id_{$to}", 'pay', ['to' => $to], $text ?? "PAID_{$to}", $format === 'responses' ? "call_{$to}" : null);
}

function handedDecision(string $to, bool $approved = true, ?string $reason = null): ToolApprovalResponse
{
    return new ToolApprovalResponse("apr_{$to}", $approved, $reason);
}

// Structured output on the Chat Completions format runs no tools.
dataset('handed back', [
    'anthropic, text' => ['anthropic', false],
    'anthropic, structured' => ['anthropic', true],
    'responses, text' => ['responses', false],
    'responses, structured' => ['responses', true],
    'chat, text' => ['chat', false],
    'gemini, text' => ['gemini', false],
    'gemini, structured' => ['gemini', true],
]);

it('hands back a stored conversation as it was stored', function (string $format, bool $structured, Closure $chat): void {
    $messages = $chat($format);
    $sent = handedSend($format, $structured, $messages);

    expect([$sent['ran'], $sent['sent']])->toBe([[], 1])
        ->and(array_slice($sent['stored'], 0, count($messages)))->toBe(handedShape($messages));
})->with('handed back')->with([
    'a result after a question and its answer' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([], [handedDecision('Bob')]), new AssistantMessage('DONE'), new ToolResultMessage([handedResult($f, 'Bob')]), new UserMessage('NEXT')]],
    'a result after a later step, with a text of Prism beside it' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new ToolResultMessage([], [handedDecision('Bob')]), handedStep($f, 'Ann'), new ToolResultMessage([handedResult($f, 'Bob', HANDED_REPLACED), handedResult($f, 'Bob'), handedResult($f, 'Ann')]), new AssistantMessage('DONE'), new UserMessage('NEXT')]],
    'a text of Prism after a question' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([handedResult($f, 'Bob', HANDED_UNDECIDED)]), new UserMessage('NEXT')]],
    'a result without a decision' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([handedResult($f, 'Bob')]), new UserMessage('NEXT')]],
    'a result with a yes and a no' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([], [handedDecision('Bob'), handedDecision('Bob', false)]), new ToolResultMessage([handedResult($f, 'Bob')]), new UserMessage('NEXT')]],
    'two results after a question' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob', 'Ann'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([handedResult($f, 'Bob')]), new ToolResultMessage([handedResult($f, 'Ann')]), new UserMessage('NEXT')]],
    'an empty decision message' => [fn (string $f): array => [new UserMessage('GO'), handedStep($f, 'Bob'), new ToolResultMessage([], [handedDecision('Bob')]), new ToolResultMessage([handedResult($f, 'Bob')]), new UserMessage('NEXT')]],
]);

it('puts a result it adds after everything recorded for the step', function (string $format, bool $structured, array $decisions, array $ran, string $text): void {
    $before = [new UserMessage('GO'), handedStep($format, 'Bob'), new UserMessage('WAIT'), new AssistantMessage('OK')];
    $decided = $decisions === [] ? [] : [new ToolResultMessage([], $decisions)];
    $sent = handedSend($format, $structured, [...$before, ...$decided, new UserMessage('NOW')]);
    $expected = [...$before, new UserMessage('NOW'), new ToolResultMessage([handedResult($format, 'Bob', $text)], $decisions)];

    expect([$sent['ran'], $sent['sent']])->toBe([$ran, 1])
        ->and(array_slice($sent['stored'], 0, count($expected)))->toBe(handedShape($expected));
})->with('handed back')->with([
    'approved' => [[handedDecision('Bob')], ['Bob'], 'PAID_Bob'],
    'denied' => [[handedDecision('Bob', false, 'TOO_MUCH')], [], 'TOO_MUCH'],
    'not decided' => [[], [], HANDED_UNDECIDED],
]);

it('joins a result it adds to the results stored for the step', function (string $format, bool $structured): void {
    $sent = handedSend($format, $structured, [new UserMessage('GO'), handedStep($format, 'Bob', 'Ann'), new ToolResultMessage([handedResult($format, 'Ann')]), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([], [handedDecision('Bob')])]);
    $expected = [new UserMessage('GO'), handedStep($format, 'Bob', 'Ann'), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([handedResult($format, 'Ann'), handedResult($format, 'Bob')], [handedDecision('Bob')])];

    expect([$sent['ran'], $sent['sent']])->toBe([['Bob'], 1])
        ->and(array_slice($sent['stored'], 0, count($expected)))->toBe(handedShape($expected));
})->with('handed back');

it('adds the text for a replaced call to its own step', function (string $format, bool $structured, bool $withMessage): void {
    $own = $withMessage ? [new ToolResultMessage([handedResult($format, 'Ann')])] : [];
    $step = $withMessage ? handedStep($format, 'Bob', 'Ann') : handedStep($format, 'Bob');
    $after = [new UserMessage('WAIT'), handedStep($format, 'Cid'), new ToolResultMessage([handedResult($format, 'Cid')]), new UserMessage('NEXT')];
    $sent = handedSend($format, $structured, [new UserMessage('GO'), $step, ...$own, ...$after]);
    $results = [...($withMessage ? [handedResult($format, 'Ann')] : []), handedResult($format, 'Bob', HANDED_REPLACED)];
    $expected = [new UserMessage('GO'), $step, new ToolResultMessage($results), ...$after];

    expect([$sent['ran'], $sent['sent']])->toBe([[], 1])
        ->and(array_slice($sent['stored'], 0, count($expected)))->toBe(handedShape($expected));
})->with('handed back')->with(['with a result of the step' => [true], 'without one' => [false]]);

it('hands back an answered call whose arguments could not be parsed with none', function (string $format, bool $structured): void {
    $chat = fn (array|string $arguments): array => [new UserMessage('GO'), new AssistantMessage('', [handedCall($format, 'Bob', $arguments)]), new ToolResultMessage([handedResult($format, 'Bob', 'NOT_VALID')]), new UserMessage('NEXT')];
    $sent = handedSend($format, $structured, $chat('{"to": '));

    expect([$sent['ran'], $sent['sent']])->toBe([[], 1])
        ->and(array_slice($sent['stored'], 0, 4))->toBe(handedShape($chat([])));
})->with('handed back');

it('hands back a call stored without a call id without one', function (bool $structured): void {
    $messages = [new UserMessage('GO'), new AssistantMessage('', [new ToolCall('id_Bob', 'pay', ['to' => 'Bob'])]), new ToolResultMessage([new ToolResult('id_Bob', 'pay', ['to' => 'Bob'], 'PAID_Bob')]), new UserMessage('NEXT')];
    $sent = handedSend('responses', $structured, $messages);

    expect([$sent['ran'], $sent['sent']])->toBe([[], 1])
        ->and(array_slice($sent['stored'], 0, 4))->toBe(handedShape($messages));
})->with(['text' => [false], 'structured' => [true]]);

it('hands back a turn stored twice as often as it was stored', function (string $format, bool $structured): void {
    $turn = fn (string|array $arguments): AssistantMessage => new AssistantMessage('', [handedCall($format, 'Bob', $arguments)], match ($format) {
        'anthropic' => ['content_blocks' => [['input' => [], 'type' => 'tool_use', 'id' => 'id_Bob', 'name' => 'pay']], 'stop_reason' => 'tool_use'],
        'responses' => ['output_items' => [['id' => 'id_Bob', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_Bob', 'name' => 'pay', 'arguments' => ']']]],
        default => [],
    });
    $result = new ToolResultMessage([new ToolResult('id_Bob', 'pay', [], 'Tool call arguments for tool pay are not valid JSON', $format === 'responses' ? 'call_Bob' : null)]);
    $later = [new UserMessage('NEXT'), $turn([]), $result, new AssistantMessage('FINE'), new UserMessage('MORE')];
    $sent = handedSend($format, $structured, [new UserMessage('GO'), $turn(']'), $result, new AssistantMessage('FINE'), ...$later]);
    $expected = [new UserMessage('GO'), $turn([]), $result, new AssistantMessage('FINE'), ...$later];

    expect([$sent['ran'], $sent['sent']])->toBe([[], 1])
        ->and(array_slice($sent['stored'], 0, count($expected)))->toBe(handedShape($expected));
})->with([
    'anthropic, text' => ['anthropic', false],
    'anthropic, structured' => ['anthropic', true],
    'responses, text' => ['responses', false],
    'responses, structured' => ['responses', true],
    'chat, text' => ['chat', false],
]);

// The step's result stands after a question, so the request needs another order
// than the one that is stored; on a resume Prism adds the result.
it('hands back what a request class with its own messages() shows', function (string $format, bool $structured, string $view, bool $resumes): void {
    $end = $resumes ? new ToolResultMessage([], [handedDecision('Bob')]) : new ToolResultMessage([handedResult($format, 'Bob')]);
    $chat = [new UserMessage('GO'), handedStep($format, 'Bob'), new UserMessage('HIDDEN'), new AssistantMessage('OK'), $end];
    $sent = handedSend($format, $structured, $chat, $view);
    $whole = [...array_slice($chat, 0, 4), new ToolResultMessage([handedResult($format, 'Bob')], $resumes ? [handedDecision('Bob')] : [])];
    $expected = match ($view) {
        'leaves one out' => [$whole[0], $whole[1], $whole[3], $whole[4]],
        'adds one' => [new UserMessage('ADDED'), ...$whole],
        default => $whole,
    };

    expect([$sent['ran'], $sent['sent']])->toBe([$resumes ? ['Bob'] : [], 1])
        ->and(array_slice($sent['stored'], 0, count($expected)))->toBe(handedShape($expected));
})->with('handed back')->with(['leaves one out', 'adds one', 'changes nothing'])->with(['answered' => [false], 'resumed' => [true]]);

/** An application's own provider, which hands back what one method of the request gives. */
class HandedProvider extends Provider
{
    public function __construct(private readonly string $method) {}

    #[Override]
    public function text(TextRequest $request): TextResponse
    {
        return new TextResponse(collect(), 'done', FinishReason::Stop, [], [], new Usage(1, 1), new Meta('id', 'm'), collect($request->{$this->method}()));
    }
}

/** @return list<object> */
function handedByProvider(string $method, array $messages): array
{
    app(PrismManager::class)->extend('handed', fn (): HandedProvider => new HandedProvider($method));

    return Prism::text()->using('handed', 'm')->withMessages($messages)->asText()->messages->all();
}

function handedLate(): array
{
    return [new UserMessage('GO'), handedStep('chat', 'Bob'), new ToolResultMessage([], [handedDecision('Bob')]), new UserMessage('WAIT'), new AssistantMessage('OK'), new ToolResultMessage([handedResult('chat', 'Bob')]), new UserMessage('NEXT')];
}

it('gives a custom provider the conversation as it can be sent from messages()', function (): void {
    $given = handedByProvider('messages', handedLate());
    $texts = array_map(fn (object $message): string => match (true) {
        $message instanceof ToolResultMessage => implode(',', array_map(fn (ToolResult $result): string => $result->result, $message->toolResults)),
        $message instanceof AssistantMessage && $message->toolCalls !== [] => 'call',
        $message instanceof AssistantMessage => $message->content,
        default => $message->text(),
    }, $given);

    expect(array_values(array_filter($texts, fn (string $text): bool => $text !== '')))->toBe(['GO', 'call', 'PAID_Bob', 'WAIT', 'OK', 'NEXT']);
});

it('gives a custom provider the conversation as it is stored from storedMessages()', function (): void {
    expect(handedShape(handedByProvider('storedMessages', handedLate())))->toBe(handedShape(handedLate()));
});
