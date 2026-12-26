<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A class outside the provider handlers that resolves approvals with
 * CallsTools gets the same guarantee as a handler: a resume the request's
 * provider would refuse runs no tool, nor does its retry. A request whose
 * provider cannot be determined is refused with a code before any tool runs.
 * A registered custom provider owns its stored-content checks: its approved
 * calls run, once per resolution. The oracle counts real tool invocations.
 */

final class RbrHostResolver
{
    use CallsTools;

    public function resolve(TextRequest $request): void
    {
        foreach ($this->resolveToolApprovalsAndYieldEvents($request, 'msg_host') as $event) {
            // Events are not under test here.
        }
    }
}

final class RbrCustomProvider extends Provider {}

/**
 * @param  array<string, int>  $runs
 */
function rbrhRequest(string $provider, bool $refused, int &$runs): TextRequest
{
    $call = $provider === 'openai' ? new ToolCall('fc_1', 'gate_a', ['token' => 'a'], 'call_1') : new ToolCall('toolu_1', 'gate_a', ['token' => 'a']);
    $stored = match (true) {
        ! $refused => [],
        $provider === 'openai' => ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'gate_a', 'arguments' => '{"token":"other"}', 'status' => 'completed']]],
        default => ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'gate_a', 'input' => ['token' => 'other']]]],
    };
    $tool = Tool::as('gate_a')->for('Gate')->withStringParameter('token', 'Token')->using(function (string $token) use (&$runs): string {
        $runs++;

        return 'ran:'.$token;
    })->requiresApproval();

    return Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withMessages([
        new UserMessage('go'),
        new AssistantMessage('', [$call], $stored, [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ])->toRequest();
}

function rbrhWithProviderKey(TextRequest $request, ?string $key): TextRequest
{
    $copy = clone $request;
    (new ReflectionProperty(TextRequest::class, 'providerKey'))->setValue($copy, $key);

    return $copy;
}

function rbrhResolve(TextRequest $request): ?string
{
    try {
        (new RbrHostResolver)->resolve(clone $request);
    } catch (Throwable $e) {
        return method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return null;
}

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
});

it('runs no tool for a resume its core provider would refuse, resolved outside a handler, nor on its retry', function (string $provider): void {
    $runs = 0;
    $request = rbrhRequest($provider, true, $runs);

    $first = rbrhResolve($request);
    $afterFirst = $runs;
    $retry = rbrhResolve($request);

    expect($first)->toBe('unreplayable_stored_content')
        ->and($afterFirst)->toBe(0)
        ->and($retry)->toBe($first)
        ->and($runs)->toBe(0);
})->with(['anthropic', 'openai']);

it('runs an approved call of a resume its core provider accepts, resolved outside a handler, once per resolution', function (string $provider): void {
    $runs = 0;
    $request = rbrhRequest($provider, false, $runs);

    expect(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(1)
        ->and(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(2);
})->with(['anthropic', 'openai']);

it('refuses with a code, before any tool runs, a resume whose provider cannot be determined', function (?string $key): void {
    $runs = 0;
    $request = rbrhWithProviderKey(rbrhRequest('anthropic', false, $runs), $key);

    expect(rbrhResolve($request))->toBe('unresolved_provider')
        ->and(rbrhResolve($request))->toBe('unresolved_provider')
        ->and($runs)->toBe(0);
})->with(['no provider' => [null], 'an empty provider' => [''], 'an unknown provider' => ['not-registered-anywhere']]);

it('runs the approved calls of a registered custom provider, which owns its stored-content checks, once per resolution', function (): void {
    app(PrismManager::class)->extend('rbr-custom', fn (): Provider => new RbrCustomProvider);
    $runs = 0;
    $request = rbrhWithProviderKey(rbrhRequest('anthropic', true, $runs), 'rbr-custom');

    expect(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(1)
        ->and(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(2);
});

final class RbrAnthropicSubclass extends Anthropic {}

it('runs no tool for a resume refused by the core provider a custom provider extends, nor on its retry', function (): void {
    app(PrismManager::class)->extend('rbr-anthropic-sub', fn (): Provider => new RbrAnthropicSubclass('k', '2023-06-01', 'https://api.anthropic.com/v1'));
    $runs = 0;
    $request = rbrhWithProviderKey(rbrhRequest('anthropic', true, $runs), 'rbr-anthropic-sub');

    expect(rbrhResolve($request))->toBe('unreplayable_stored_content')
        ->and(rbrhResolve($request))->toBe('unreplayable_stored_content')
        ->and($runs)->toBe(0);
});

it('runs the approved call of a request with no provider key under Prism::fake(), once per resolution', function (?string $key): void {
    Prism::fake([]);
    $runs = 0;
    $request = rbrhWithProviderKey(rbrhRequest('anthropic', true, $runs), $key);

    expect(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(1)
        ->and(rbrhResolve($request))->toBeNull()
        ->and($runs)->toBe(2);
})->with(['no provider' => [null], 'an empty provider' => ['']]);

it('checks a request with no provider key as the core provider the bound manager resolves it to', function (): void {
    app()->instance(PrismManager::class, new class(app()) extends PrismManager
    {
        public function resolve(\Prism\Prism\Enums\Provider|string $name, array $providerConfig = []): RbrAnthropicSubclass
        {
            return new RbrAnthropicSubclass('k', '2023-06-01', 'https://api.anthropic.com/v1');
        }
    });
    $runs = 0;
    $request = rbrhWithProviderKey(rbrhRequest('anthropic', true, $runs), null);

    expect(rbrhResolve($request))->toBe('unreplayable_stored_content')
        ->and(rbrhResolve($request))->toBe('unreplayable_stored_content')
        ->and($runs)->toBe(0);
});
