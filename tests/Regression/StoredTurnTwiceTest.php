<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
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

// A stored conversation can hold one turn with a tool call twice. It is still
// sent, and no call in it runs again.

/**
 * @param  list<object>  $messages
 * @return array{code: ?string, ran: list<string>, bodies: list<string>}
 */
function turnTwiceSend(string $provider, bool $structured, bool $stream, array $messages): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.vertex', ['project_id' => 'p', 'region' => 'us-central1', 'access_token' => 'k']);
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    // The request is what is read: the provider ends the turn with an error.
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response(['error' => ['message' => 'END_OF_ROW']], 400);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "PAID_{$to}";
    });
    $pending = $structured ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text();
    $pending = $pending->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages($messages);

    try {
        match (true) {
            $structured => $pending->asStructured(),
            $stream => iterator_to_array($pending->asStream(), false),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $code = $bodies === [] ? $e->code() : null;
    }

    return ['code' => $code, 'ran' => $ran, 'bodies' => $bodies];
}

function turnTwiceAsks(string $id, string $to, bool $asks = true): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => $to])], [], $asks ? [new ToolApprovalRequest("apr_{$id}", $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)] : []);
}

function turnTwicePaid(string $id, string $to): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, 'pay', ['to' => $to], "PAID_{$to}")]);
}

function turnTwiceYes(string $id): ToolResultMessage
{
    return new ToolResultMessage([], [new ToolApprovalResponse("apr_{$id}", true)]);
}

it('sends a chat that holds one turn twice with another step between', function (bool $stream): void {
    $run = turnTwiceSend('openai', false, $stream, [
        new UserMessage('GO'), turnTwiceAsks('c1', 'Bob', false), turnTwicePaid('c1', 'Bob'),
        turnTwiceAsks('c2', 'Ann', false), turnTwicePaid('c2', 'Ann'),
        turnTwiceAsks('c1', 'Bob', false), turnTwicePaid('c1', 'Bob'), new UserMessage('LAST'),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and([str_contains($run['bodies'][0], 'PAID_Bob'), substr_count($run['bodies'][0], 'PAID_Ann'), substr_count($run['bodies'][0], 'LAST')])->toBe([true, 1, 1]);
})->with(['whole' => [false], 'streamed' => [true]]);

it('sends a conversation that holds one turn twice, the first time without its result', function (string $provider, bool $stream, bool $approved): void {
    $run = turnTwiceSend($provider, false, $stream, [
        new UserMessage('GO'), turnTwiceAsks('c1', 'Bob'), ...($approved ? [turnTwiceYes('c1')] : []),
        turnTwiceAsks('c1', 'Bob'), turnTwicePaid('c1', 'Bob'), new UserMessage('LAST'),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1])
        ->and(substr_count($run['bodies'][0], 'PAID_Bob'))->toBe(1);
})->with(['anthropic', 'openai', 'gemini'])->with(['whole' => [false], 'streamed' => [true]])->with(['approved' => [true], 'waiting' => [false]]);

it('sends a structured conversation that holds the waiting turn twice', function (string $provider, bool $approved): void {
    $run = turnTwiceSend($provider, true, false, [
        new UserMessage('GO'), turnTwiceAsks('c1', 'Bob'), turnTwiceAsks('c1', 'Bob'), new ToolResultMessage([], [new ToolApprovalResponse('apr_c1', $approved)]),
    ]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, [], 1]);
})->with(['gemini', 'vertex'])->with(['approved' => [true], 'denied' => [false]]);

it('runs the approved call of a turn that is stored once', function (string $provider, bool $structured, bool $stream): void {
    // The control for the rows above: the same tool does run.
    $run = turnTwiceSend($provider, $structured, $stream, [new UserMessage('GO'), turnTwiceAsks('c1', 'Bob'), turnTwiceYes('c1')]);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, ['Bob'], 1]);
})->with([
    'openai' => ['openai', false, false], 'openai, streamed' => ['openai', false, true], 'anthropic' => ['anthropic', false, false], 'anthropic, streamed' => ['anthropic', false, true],
    'gemini' => ['gemini', false, false], 'gemini, streamed' => ['gemini', false, true], 'gemini, structured' => ['gemini', true, false], 'vertex, structured' => ['vertex', true, false],
]);
