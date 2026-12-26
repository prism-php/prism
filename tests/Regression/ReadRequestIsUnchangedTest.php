<?php

declare(strict_types=1);

use Prism\Prism\Exceptions\PrismInvalidToolCallId;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\UnchangedMessages;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * An application may store a request, queue it or compare it. Reading its
 * messages leaves no trace in it, and a request that was stored is read as
 * one nobody has read before.
 */
function readRequest(string $kind, string $id = 'c1'): StructuredRequest|TextRequest
{
    $pending = $kind === 'text' ? Prism::text() : Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('v', 'v')], ['v']));

    return $pending->using('anthropic', 'm')->withMessages([
        new UserMessage('THE_QUESTION'),
        new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => 'Ann'])]),
        new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'Ann'], 'PAID')]),
    ])->toRequest();
}

/** The request says that its messages were read and are fine. They are not: the call has no id. */
function readRequestThatClaims(string $kind): StructuredRequest|TextRequest
{
    $request = readRequest($kind, '');
    $stored = new ReflectionProperty($request, 'messages');
    $claim = new UnchangedMessages;
    $claim->of('sent id 0 1 0', $stored->getValue($request), fn (array $messages): array => $messages);
    (new ReflectionProperty($request, 'unchanged'))->setValue($request, $claim);

    return $request;
}

dataset('read request kinds', ['text', 'structured']);

it('serialises, exports and compares a request the same before and after its messages are read', function (string $kind, string $method): void {
    $request = readRequest($kind);
    $same = clone $request;
    $before = [serialize($request), var_export($request, true), serialize(clone $request)];

    expect($request->{$method}())->toHaveCount(3)
        ->and($request->{$method}())->toHaveCount(3);
    $after = [serialize($request), var_export($request, true), serialize(clone $request)];

    expect($after)->toBe($before)
        ->and(substr_count($after[0], 'THE_QUESTION'))->toBe(substr_count(serialize(new UserMessage('THE_QUESTION')), 'THE_QUESTION'))
        ->and($request == $same)->toBeTrue();
})->with('read request kinds')->with(['messages', 'messagesBeforeResume', 'storedMessages']);

it('reads the messages of a request that was serialised, and of a copy whose messages were changed', function (string $kind): void {
    $request = readRequest($kind);
    $request->messages();
    $restored = unserialize(serialize($request));
    $copy = clone $request;
    $copy->setMessages([new UserMessage('ANOTHER_QUESTION')]);

    expect($restored->messages())->toEqual($request->messages())
        ->and($copy->messages())->toEqual([new UserMessage('ANOTHER_QUESTION')])
        ->and($request->messages())->toHaveCount(3);
})->with('read request kinds');

it('checks the messages of a stored request that claims they were checked', function (string $kind): void {
    $claims = readRequestThatClaims($kind);

    // Within one process the claim is believed: it is the one the package makes itself.
    expect($claims->messages())->toHaveCount(3);

    $restored = unserialize(serialize($claims));

    expect(fn (): array => $restored->messages())->toThrow(PrismInvalidToolCallId::class);
})->with('read request kinds');

it('checks the messages of a copy that got other ones', function (string $kind, bool $restored): void {
    $request = readRequest($kind);
    $request->messages();
    $copy = $restored ? unserialize(serialize($request)) : clone $request;
    $copy->setMessages([new UserMessage('GO'), new AssistantMessage('', [new ToolCall('', 'pay', ['to' => 'Ann'])]), new ToolResultMessage([new ToolResult('', 'pay', ['to' => 'Ann'], 'PAID')])]);

    expect(fn (): array => $copy->messages())->toThrow(PrismInvalidToolCallId::class)
        ->and($request->messages())->toHaveCount(3);
})->with('read request kinds')->with(['a copy' => [false], 'a stored copy' => [true]]);
