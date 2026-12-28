<?php

declare(strict_types=1);

use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * Prism::fake() and tool approvals behave as they always have: the fake
 * returns its queued responses and runs no approved tool through the public
 * API, and approvals a class of the application resolves on a faked request
 * run each approved call once. A stored record that differs changes neither.
 */

final class FakeApprovalsResolver
{
    use CallsTools;

    public function resolve(TextRequest $request): void
    {
        foreach ($this->resolveToolApprovalsAndYieldEvents($request, 'msg_fake') as $event) {
            // Events are not under test here.
        }
    }
}

/** @return list<mixed> */
function fauMessages(bool $differs): array
{
    $call = new ToolCall('toolu_1', 'gate', ['token' => 'a']);
    $stored = $differs ? ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'gate', 'input' => ['token' => 'other']]]] : [];

    return [
        new UserMessage('go'),
        new AssistantMessage('', [$call], $stored, [new ToolApprovalRequest('apr_1', 'toolu_1')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ];
}

function fauTool(int &$runs): \Prism\Prism\Tool
{
    return Tool::as('gate')->for('Gate')->withStringParameter('token', 'Token')->using(function (string $token) use (&$runs): string {
        $runs++;

        return 'ran';
    })->requiresApproval();
}

it('runs no approved tool through the public API of Prism::fake()', function (string $path, bool $differs): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    Prism::fake([$path === 'structured' ? StructuredResponseFake::make()->withText('{}')->withStructured([]) : TextResponseFake::make()->withText('ok')]);
    $runs = 0;
    $pending = $path === 'structured'
        ? Prism::structured()->using('anthropic', 'm')->withSchema(new ObjectSchema('a', 'a', [new StringSchema('x', 'x')], []))
        : Prism::text()->using('anthropic', 'm');
    $pending->withTools([fauTool($runs)])->withMaxSteps(3)->withMessages(fauMessages($differs));

    match ($path) {
        'stream' => iterator_to_array($pending->asStream(), false),
        'structured' => $pending->asStructured(),
        default => $pending->asText(),
    };

    expect($runs)->toBe(0);
})->with(['text', 'structured', 'stream'])->with(['as recorded' => [false], 'with a differing stored record' => [true]]);

it('runs each approved call once when the application resolves approvals on a faked request', function (bool $differs): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    Prism::fake([TextResponseFake::make()->withText('ok')]);
    $runs = 0;
    $request = Prism::text()->using('anthropic', 'm')->withTools([fauTool($runs)])->withMessages(fauMessages($differs))->toRequest();

    (new FakeApprovalsResolver)->resolve($request);

    expect($runs)->toBe(1);
})->with(['as recorded' => [false], 'with a differing stored record' => [true]]);
