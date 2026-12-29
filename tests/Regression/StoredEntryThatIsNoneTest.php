<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// An application can read a conversation back and put null or a plain array
// into a list of a typed message. Each row sends the conversation without that
// entry first and with it afterwards, and compares what arrives.

/** What stands in the list: nothing, null, or the entry as a plain array. */
function entryIn(string $list, ?string $kind): array
{
    return match ($kind) {
        null => [],
        'null' => [null],
        'a plain array' => [match ($list) {
            'decision' => ['approval_id' => 'apr_1', 'approved' => false, 'reason' => null],
            'question' => ['approval_id' => 'apr_9', 'tool_call_id' => 'call_9'],
            'call' => ['id' => 'call_9', 'name' => 'find', 'arguments' => []],
            'message' => ['type' => 'user', 'content' => 'hello'],
        }],
    };
}

/** One whole reply that ends the conversation, or for a stream its events. */
function entryReply(string $format, string $way): array|string
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $item = ['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
    $run = ['id' => 'resp_9', 'model' => 'm', 'status' => 'completed', 'usage' => $usage, 'output' => [$item]];

    if ($way === 'stream') {
        return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [
            ['type' => 'response.output_text.delta', 'delta' => $text],
            ['type' => 'response.completed', 'response' => $run],
        ]));
    }

    return match ($format) {
        'anthropic' => ['id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]],
        'responses', 'perplexity' => $run,
        'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        'replicate' => ['id' => 'p_9', 'status' => 'succeeded', 'output' => $text],
        default => ['id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1], 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $text]]]],
    };
}

/** What the tool gave for a call: another text for each call of a conversation. */
function entryText(ToolCall $call): string
{
    return "{$call->name} said ".substr($call->id, -1);
}

/** How often the body holds the text of each call, in the order of the calls. */
function entryTexts(array $messages, ?string $body): array
{
    $texts = [];

    foreach ($messages as $message) {
        foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
            if ($call instanceof ToolCall) {
                $texts[] = substr_count((string) $body, entryText($call));
            }
        }
    }

    return $texts;
}

/** Every decision these messages hold, in their order. */
function entryDecisions(array $messages): array
{
    $decisions = [];

    foreach ($messages as $message) {
        $decisions = [...$decisions, ...array_values($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [])];
    }

    return $decisions;
}

/** The conversation, with an entry of this kind at this place or without one. */
function entryConversation(string $format, string $place, ?string $kind): array
{
    $call = fn (int $n, string $tool): ToolCall => $format === 'responses'
        ? new ToolCall("fc_{$n}", $tool, ['q' => (string) $n], "call_{$n}")
        : new ToolCall("call_{$n}", $tool, ['q' => (string) $n]);
    $result = fn (ToolCall $of): ToolResult => new ToolResult($of->id, $of->name, $of->arguments(), entryText($of), $of->resultId);
    [$one, $two, $pay, $payToo] = [$call(1, 'find'), $call(2, 'find'), $call(1, 'pay'), $call(2, 'pay')];
    $asks = new ToolApprovalRequest('apr_1', $pay->id);
    $yes = new ToolApprovalResponse('apr_1', true);
    [$decision, $question] = [entryIn('decision', $kind), entryIn('question', $kind)];
    $next = new UserMessage('and now');
    $approved = [new AssistantMessage('', [$pay], [], [$asks]), new ToolResultMessage([], [$yes])];

    return [new UserMessage('go'), ...match ($place) {
        'a decision beside a result' => [new AssistantMessage('', [$one]), new ToolResultMessage([$result($one)], $decision), $next],
        'a decision beside a result after a yes' => [new AssistantMessage('', [$pay], [], [$asks]), new ToolResultMessage([$result($pay)], [$yes, ...$decision]), $next],
        'a decision in an earlier step' => [new AssistantMessage('', [$one]), new ToolResultMessage([$result($one)], $decision), new AssistantMessage('', [$two]), new ToolResultMessage([$result($two)]), $next],
        'a question of an answered call' => [new AssistantMessage('', [$one], [], $question), new ToolResultMessage([$result($one)]), $next],
        'a question in an earlier step' => [new AssistantMessage('', [$one], [], $question), new ToolResultMessage([$result($one)]), new AssistantMessage('', [$two]), new ToolResultMessage([$result($two)]), $next],
        'a question in a message without calls' => [new AssistantMessage('', [$one]), new ToolResultMessage([$result($one)]), new AssistantMessage('one moment', [], [], $question), $next],
        // The result stands after a later turn, so it is looked at with its question.
        'a question of a call with a late result' => [new AssistantMessage('', [$one], [], $question), $next, new AssistantMessage('one moment'), new ToolResultMessage([$result($one)]), $next],
        // The two ids of the result name two calls, so it is looked at which call waits.
        'a question beside a result of two calls' => [new AssistantMessage('', [$one, $two], [], $question), new ToolResultMessage([new ToolResult($one->id, 'find', $one->arguments(), entryText($one), $two->id)]), $next],
        'a call' => [new AssistantMessage('one moment', entryIn('call', $kind)), $next],
        'a message' => [new AssistantMessage('one moment'), ...entryIn('message', $kind), $next],
        'a decision after the yes' => [new AssistantMessage('', [$pay], [], [$asks]), new ToolResultMessage([], [$yes, ...$decision])],
        'a decision before the yes' => [new AssistantMessage('', [$pay], [], [$asks]), new ToolResultMessage([], [...$decision, $yes])],
        'a decision after two approvals' => [new AssistantMessage('', [$pay, $payToo], [], [$asks, new ToolApprovalRequest('apr_2', $payToo->id)]), new ToolResultMessage([], [$yes, new ToolApprovalResponse('apr_2', true), ...$decision])],
        'a decision in the step before the approved one' => [new AssistantMessage('', [$two]), new ToolResultMessage([$result($two)], $decision), ...$approved],
        'a question beside the one with a yes' => [new AssistantMessage('', [$pay], [], [$asks, ...$question]), new ToolResultMessage([], [$yes])],
        'a question in the step before the approved one' => [new AssistantMessage('', [$two], [], $question), new ToolResultMessage([$result($two)]), ...$approved],
        'a call before the approved one' => [new AssistantMessage('one moment', entryIn('call', $kind)), $next, ...$approved],
        'a message before the approved call' => [new AssistantMessage('one moment'), ...entryIn('message', $kind), $next, ...$approved],
    }];
}

/**
 * Sends the conversation without the entry, then with it.
 *
 * @return array{array<string, mixed>, array<string, mixed>}
 */
function entryPlay(string $format, string $way, string $place, string $kind): array
{
    foreach (['openai', 'anthropic', 'gemini', 'xai', 'perplexity', 'replicate'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');

    $bodies = new ArrayObject;
    $ran = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $format, $way) {
        $bodies[] = $request->body();

        return Http::response(entryReply($format, $way), 200, $way === 'stream' ? ['Content-Type' => 'text/event-stream'] : []);
    });
    $pay = Tool::as('pay')->for('p')->withStringParameter('q', 'q')->requiresApproval()->using(function (string $q) use ($ran): string {
        $ran[] = $q;

        return "pay said {$q}";
    });
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q')->using(fn (string $q): string => 'found');
    $seen = [];
    $first = null;

    foreach ([null, $kind] as $entry) {
        $messages = entryConversation($format, $place, $entry);
        [$runs, $sent, $thrown, $kept, $decisions] = [count($ran), count($bodies), null, null, null];
        $request = $way === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
            : Prism::text();
        $request = $request->using(['responses' => 'openai', 'chat' => 'openai'][$format] ?? $format, $format === 'perplexity' ? 'sonar' : 'm')->withMessages($messages);

        if (! in_array($format, ['perplexity', 'replicate'], true)) {
            $request->withTools([$pay, $find])->withMaxSteps(3);
        }

        try {
            if ($way === 'stream') {
                iterator_to_array($request->asStream(), false);
            } elseif ($way === 'structured') {
                $request->asStructured();
            } else {
                $returned = $request->asText()->messages->all();
                $kept = array_slice($returned, 0, count($messages)) == $messages;
                $decisions = entryDecisions($returned) == entryDecisions($messages);
            }
        } catch (Throwable $exception) {
            $thrown = class_basename($exception);
        }

        $body = count($bodies) > $sent ? $bodies[count($bodies) - 1] : null;
        $first ??= $body;
        $seen[] = [
            'ran' => count($ran) - $runs,
            'sent' => count($bodies) - $sent,
            'thrown' => $thrown,
            'same' => $body !== null && $body === $first,
            'texts' => entryTexts($messages, $body),
            'unclear' => substr_count((string) $body, 'Not approved: the stored answer was not a clear yes.'),
            'kept' => $kept,
            'decisions' => $decisions,
        ];
    }

    return $seen;
}

/** @param  list<int>  $texts  how often the model reads the text of each call */
function entryExpectSameRequest(array $seen, int $runs, array $texts, ?bool $kept, ?bool $decisions): void
{
    $wanted = ['ran' => $runs, 'sent' => 1, 'thrown' => null, 'same' => true, 'texts' => $texts, 'unclear' => 0, 'kept' => $kept, 'decisions' => $decisions];

    expect($seen[0])->toBe($wanted, 'without the entry: '.json_encode($seen[0]))
        ->and($seen[1])->toBe($wanted, (string) json_encode($seen[1]));
}

$kinds = ['null', 'a plain array'];
$formats = ['anthropic', 'responses', 'chat', 'gemini', 'xai'];

it('sends a conversation in which a stored decision or question is none', function (string $format, string $place, string $kind): void {
    $calls = in_array($place, ['a decision in an earlier step', 'a question in an earlier step', 'a question beside a result of two calls'], true) ? 2 : 1;

    entryExpectSameRequest(entryPlay($format, 'text', $place, $kind), 0, array_fill(0, $calls, 1), true, true);
})->with(function () use ($kinds, $formats): iterable {
    foreach ($kinds as $kind) {
        foreach ($formats as $format) {
            foreach (['a decision beside a result', 'a decision beside a result after a yes', 'a decision in an earlier step', 'a question of an answered call', 'a question in an earlier step', 'a question in a message without calls'] as $place) {
                yield "{$format}, {$place}, {$kind}" => [$format, $place, $kind];
            }
        }

        yield "replicate, a decision beside a result, {$kind}" => ['replicate', 'a decision beside a result', $kind];
    }
});

// Perplexity runs its own tools and has no field for a call or a result of
// ours. Such a conversation is refused, with the entry and without it.
it('sends perplexity no conversation with tool calls or results, whatever else it holds', function (string $way, string $place, string $kind): void {
    foreach (entryPlay('perplexity', $way, $place, $kind) as $seen) {
        expect([$seen['ran'], $seen['sent'], $seen['thrown']])->toBe([0, 0, 'PrismUnknownMessageType'], (string) json_encode($seen));
    }
})->with(['text', 'structured', 'stream'])->with(['a decision beside a result', 'a question of a call with a late result', 'a question beside a result of two calls'])->with($kinds);

// These two providers send no tool calls, and Perplexity passes over what is
// no message.
it('sends a conversation in which a stored call or message is none', function (string $format, string $way, string $place, string $kind): void {
    entryExpectSameRequest(entryPlay($format, $way, $place, $kind), 0, [], $way === 'text' ? true : null, $way === 'text' ? true : null);
})->with(function () use ($kinds): iterable {
    foreach ($kinds as $kind) {
        foreach (['text', 'structured', 'stream'] as $way) {
            foreach (['a call', 'a message'] as $place) {
                yield "perplexity, {$way}, {$place}, {$kind}" => ['perplexity', $way, $place, $kind];
            }
        }

        yield "replicate, text, a call, {$kind}" => ['replicate', 'text', 'a call', $kind];
    }
});

// Such an entry can hold a denial. The application gets it back as it stored it.
it('runs no approved tool when an answer of its step cannot be read and goes on', function (string $format, string $place, string $kind): void {
    [$without, $with] = entryPlay($format, 'text', $place, $kind);

    expect([$without['ran'], $without['sent'], $without['texts'], $without['unclear'], $without['decisions']])->toBe([1, 1, [1], 0, true], (string) json_encode($without))
        ->and([$with['ran'], $with['sent'], $with['thrown'], $with['texts'], $with['unclear'], $with['decisions']])->toBe([0, 1, null, [0], 1, true], (string) json_encode($with));
})->with($formats)->with(['a decision after the yes', 'a decision before the yes'])->with($kinds);

it('runs neither of two approved tools when an answer of their step cannot be read', function (string $format, string $kind): void {
    [$without, $with] = entryPlay($format, 'text', 'a decision after two approvals', $kind);

    expect([$without['ran'], $without['sent'], $without['texts'], $without['unclear'], $without['decisions']])->toBe([2, 1, [1, 1], 0, true], (string) json_encode($without))
        ->and([$with['ran'], $with['sent'], $with['thrown'], $with['texts'], $with['unclear'], $with['decisions']])->toBe([0, 1, null, [0, 0], 2, true], (string) json_encode($with));
})->with($formats)->with($kinds);

it('runs an approved tool once when an answer of an earlier step cannot be read', function (string $format, string $kind): void {
    $seen = array_map(fn (array $one): array => [...$one, 'kept' => null], entryPlay($format, 'text', 'a decision in the step before the approved one', $kind));

    entryExpectSameRequest($seen, 1, [1, 1], null, true);
})->with($formats)->with($kinds);

// Such an entry can hold a second question about the call, or the approval id
// of its question. Nothing runs on the yes, and no request goes out.
it('runs no approved tool when a question cannot be read', function (string $format, string $place, string $kind): void {
    [$without, $with] = entryPlay($format, 'text', $place, $kind);

    expect([$without['ran'], $without['sent']])->toBe([1, 1], (string) json_encode($without))
        ->and([$with['ran'], $with['sent']])->toBe([0, 0], (string) json_encode($with));
})->with($formats)->with(['a question beside the one with a yes', 'a question in the step before the approved one'])->with($kinds);

// These formats cannot send such an entry. It is found before the tool runs.
it('runs no approved tool when a call or message before it cannot be read', function (string $format, string $place, string $kind): void {
    [$without, $with] = entryPlay($format, 'text', $place, $kind);

    expect([$without['ran'], $without['sent']])->toBe([1, 1], (string) json_encode($without))
        ->and([$with['ran'], $with['sent'], $with['thrown'] !== null])->toBe([0, 0, true], (string) json_encode($with));
})->with($formats)->with(['a call before the approved one', 'a message before the approved call'])->with($kinds);
