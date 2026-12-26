<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Events\Telemetry\StepCompleted;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Anthropic\Handlers\Text as AnthropicText;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Telemetry\StreamContent;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Telemetry shows a conversation as it is stored, also one in which a stored
// decision is null or a plain array.

class TelemetryOwnRequest extends TextRequest
{
    public function messages(): array
    {
        return [...parent::messages()];
    }
}

function telemetryCall(string $format, int $n, string $tool): ToolCall
{
    return $format === 'responses' ? new ToolCall("fc_{$n}", $tool, ['q' => 'a'], "call_{$n}") : new ToolCall("call_{$n}", $tool, ['q' => 'a']);
}

/** An answered call with these decisions in its step, then a question. @return list<object> */
function telemetryConversation(string $format, array $decisions): array
{
    $call = telemetryCall($format, 1, 'pay');

    return [
        new UserMessage('go'), new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([new ToolResult($call->id, 'pay', $call->arguments(), 'paid', $call->resultId)], $decisions), new UserMessage('and now'),
    ];
}

function telemetryReply(string $format, bool $stream): array|string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $text = '{"a":"done"}';
    $run = ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]]];
    $message = ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => $usage];

    if (! $stream) {
        return $format === 'responses' ? $run : $message;
    }

    $events = $format === 'responses' ? [
        ['type' => 'response.output_text.delta', 'delta' => $text],
        ['type' => 'response.completed', 'response' => $run],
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

/**
 * Sends the conversation with content capture.
 *
 * @return array{sent: int, thrown: ?string, listener: ?array, content: ?array} what a listener read, and what the content of the stream holds
 */
function telemetrySend(string $format, string $way, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    $listener = $content = $thrown = null;
    $sent = new ArrayObject;
    Http::fake(function ($request) use ($sent, $format, $way) {
        $sent[] = $request->body();

        return Http::response(telemetryReply($format, $way === 'stream'), 200, $way === 'stream' ? ['Content-Type' => 'text/event-stream'] : []);
    });
    Event::listen(GenerationStarted::class, function (GenerationStarted $event) use (&$listener): void {
        $listener = $event->request->messages();
    });
    Event::listen(StepCompleted::class, function (StepCompleted $event) use (&$content): void {
        $content = $event->step instanceof StreamContent ? $event->step->messages : $content;
    });
    $request = $way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a'])) : Prism::text();
    $request->using($format === 'responses' ? 'openai' : $format, 'm')->withMessages($messages);

    try {
        match ($way) {
            'text' => $request->asText(),
            'structured' => $request->asStructured(),
            'stream' => iterator_to_array($request->asStream(), false),
        };
    } catch (Throwable $exception) {
        $thrown = class_basename($exception);
    }

    return ['sent' => count($sent), 'thrown' => $thrown, 'listener' => $listener, 'content' => $content];
}

dataset('telemetry ways', ['text', 'structured', 'stream']);
dataset('telemetry entries', ['null' => [null], 'a plain array' => [['approval_id' => 'apr_1', 'approved' => false, 'reason' => 'NO']]]);

it('shows telemetry a stored decision that is none as it is stored', function (string $format, string $way, ?array $entry): void {
    $seen = telemetrySend($format, $way, telemetryConversation($format, [new ToolApprovalResponse('apr_1', true), $entry]));
    $read = isset($seen['listener'][2]) ? $seen['listener'][2]->toolApprovalResponses : [];

    expect([$seen['sent'], $seen['thrown'], count($read), $read[1] ?? null])->toBe([1, null, 2, $entry])
        ->and($read[0]->approved)->toBeTrue();

    if ($way === 'stream') {
        expect($seen['content'][2]['tool_approval_responses'])->toBe([['approval_id' => 'apr_1', 'approved' => true, 'reason' => null], $entry]);
    }
})->with(['anthropic', 'responses'])->with('telemetry ways')->with('telemetry entries');

it('shows telemetry the very messages of a conversation whose entries are whole', function (string $format, string $way): void {
    $messages = telemetryConversation($format, [new ToolApprovalResponse('apr_1', true, 'OK')]);
    $seen = telemetrySend($format, $way, $messages);

    expect([$seen['sent'], $seen['thrown'], $seen['listener'] === $messages])->toBe([1, null, true]);

    if ($way === 'stream') {
        expect($seen['content'])->toEqual(array_map(fn (object $message): array => $message->toArray(), $messages))
            ->and($seen['content'][2]['tool_approval_responses'])->toBe([['approval_id' => 'apr_1', 'approved' => true, 'reason' => 'OK']]);
    }
})->with(['anthropic', 'responses'])->with('telemetry ways');

it('runs no approved tool on such a decision when a request class has its own messages()', function (bool $damaged, ?array $entry): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    $ran = new ArrayObject;
    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies) {
        $bodies[] = $request->body();

        return Http::response(telemetryReply('anthropic', false));
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('q', 'q')->requiresApproval()->using(function (string $q) use ($ran): string {
        $ran[] = $q;

        return 'paid';
    });
    $call = telemetryCall('anthropic', 1, 'pay');
    $built = Prism::text()->using('anthropic', 'm')->withTools([$pay])->withMaxSteps(2)->withMessages([
        new UserMessage('go'), new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true), ...($damaged ? [$entry] : [])]),
    ])->toRequest();
    $request = (new ReflectionClass(TelemetryOwnRequest::class))->newInstanceWithoutConstructor();

    foreach ((new ReflectionClass($built))->getProperties() as $property) {
        if (! $property->isStatic() && $property->isInitialized($built)) {
            $property->setValue($request, $property->getValue($built));
        }
    }

    (new AnthropicText(Http::baseUrl('https://offline.invalid/v1'), $request))->handle();

    expect([count($ran), count($bodies), substr_count((string) $bodies[0], 'Not approved: the stored answer was not a clear yes.')])->toBe($damaged ? [0, 1, 1] : [1, 1, 0]);
})->with(['whole' => [false, null], 'null' => [true, null], 'a plain array' => [true, ['approval_id' => 'apr_1', 'approved' => true, 'reason' => null]]]);
