<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismReservedMessageAttribute;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

// The attributes an application adds to a user message in the Responses format
// never set a field of a tool call or its result. Such a name in plain letters
// is left out; one that is only disguised is refused, before an approved tool
// runs. Read from the request bodies and from the runs of the tool.

/**
 * Sends one user message with these attributes, with an approved call after it
 * when `$approved`.
 *
 * @param  array<array-key, mixed>  $attributes
 * @return array{bodies: list<array<string, mixed>>, ran: list<string>, code: ?string}
 */
function attributeNamesSend(array $attributes, bool $approved = false): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $ran = [];
    $code = null;
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response([
            'id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
            'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
    });
    $pay = Tool::as('pay')->for('Pay')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use (&$ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });

    try {
        Prism::text()->using('openai', 'm')->withTools([$pay])->withMaxSteps(2)->withMessages([
            new UserMessage('go', additionalAttributes: $attributes),
            ...($approved ? [
                new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'Ann'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
                new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
            ] : []),
        ])->asText();
    } catch (PrismReservedMessageAttribute $refused) {
        $code = $refused->code();
    }

    return ['bodies' => $bodies, 'ran' => $ran, 'code' => $code];
}

it('leaves out an attribute that names a field of a call or its result', function (string $name): void {
    $without = attributeNamesSend(['note' => 'kept']);
    expect($without['bodies'])->toHaveCount(1)
        ->and($without['bodies'][0]['input'][0]['note'])->toBe('kept');

    foreach ([$name, ucfirst($name), strtoupper($name)] as $spelling) {
        $with = attributeNamesSend(['note' => 'kept', $spelling => 'x']);

        expect($with['code'])->toBeNull($spelling)
            ->and($with['bodies'])->toBe($without['bodies'], $spelling);
    }
})->with(['call_id', 'tool_use_id', 'function', 'arguments', 'input', 'output']);

it('refuses a disguised name before an approved tool runs', function (string $key): void {
    $plain = attributeNamesSend(['note' => 'kept'], approved: true);
    expect([$plain['code'], $plain['ran'], count($plain['bodies'])])->toBe([null, ['Ann'], 1]);

    foreach ([false, true] as $approved) {
        expect(attributeNamesSend([$key => 'x'], $approved))->toBe(['bodies' => [], 'ran' => [], 'code' => 'reserved_message_attribute']);
    }
})->with([
    'a zero-width space inside' => ["call\u{200B}_id"],
    'a zero-width space and a space before' => ["\u{200B} output"],
    'a space after' => ['input '],
    'a long s' => ["argument\u{017F}"],
    'a control character on another key' => ["note\u{0007}"],
]);

it('sends a name that is none of a call, whatever letters it has', function (string $key): void {
    $sent = attributeNamesSend([$key => 'x']);

    expect($sent['code'])->toBeNull()
        ->and($sent['bodies'][0]['input'][0][$key])->toBe('x');
})->with(['name', 'größe', 'in put', 'inputs', 'call-id']);
