<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * Property: across generated resumes (provider, path, one to three gated
 * calls each approved or denied, an earlier answered step or none, stored
 * provider content or none, and at most one defect the request builder
 * refuses), a refused resume and its identical retry run no tool and send
 * nothing, and a resume that can be sent runs exactly its approved calls,
 * once per send. The oracle counts real tool invocations and requests only:
 * an error after a request went out is not a refusal before the run.
 *
 * Env: PRISM_PROPERTY_EXAMPLES (examples, default small),
 * PRISM_PROPERTY_BASE_SEED (base seed, default fixed), PRISM_PROPERTY_SEED
 * (replay exactly one seed). A failure prints the seed and the case.
 */

function rbrpInt(string $name, int $default): int
{
    $value = getenv($name);

    return $value !== false && preg_match('/\A\d{1,9}\z/', $value) === 1 ? (int) $value : $default;
}

/** @return list<int> */
function rbrpSeeds(): array
{
    if (getenv('PRISM_PROPERTY_SEED') !== false) {
        return [rbrpInt('PRISM_PROPERTY_SEED', 0)];
    }

    $base = rbrpInt('PRISM_PROPERTY_BASE_SEED', 640);

    return array_map(fn (int $i): int => ($base + $i * 7919) & 0x7FFFFFFF, range(0, max(1, rbrpInt('PRISM_PROPERTY_EXAMPLES', 24)) - 1));
}

/**
 * @return array{provider: string, path: string, calls: list<array{name: string, token: string, approved: bool}>, earlier: bool, stored: bool, defect: string}
 */
function rbrpCase(int $seed): array
{
    mt_srand($seed);
    $provider = ['anthropic', 'openai', 'gemini', 'mistral', 'groq'][mt_rand(0, 4)];
    $defects = match ($provider) {
        'anthropic' => ['none', 'stored call differs', 'system message among the messages'],
        'openai' => ['none', 'stored call differs'],
        'gemini' => ['none', 'two system prompts'],
        default => ['none'],
    };
    $defect = $defects[mt_rand(0, count($defects) - 1)];
    $paths = $defect === 'none'
        ? ($provider === 'groq' ? ['text'] : ['text', 'structured'])
        : ['text', 'structured', 'stream'];
    $calls = [];

    foreach (range(1, mt_rand(1, 3)) as $i) {
        $calls[] = ['name' => mt_rand(0, 1) === 0 ? 'gate_a' : 'gate_b', 'token' => 't'.mt_rand(0, 9), 'approved' => mt_rand(0, 2) > 0];
    }

    return [
        'provider' => $provider,
        'path' => $paths[mt_rand(0, count($paths) - 1)],
        'calls' => $calls,
        'earlier' => mt_rand(0, 1) === 1,
        'stored' => in_array($provider, ['anthropic', 'openai'], true) && ($defect === 'stored call differs' || mt_rand(0, 1) === 1),
        'defect' => $defect,
    ];
}

function rbrpToolCall(string $provider, string $name, string $token, string $n): ToolCall
{
    return $provider === 'openai'
        ? new ToolCall("fc_{$n}", $name, ['token' => $token], "call_{$n}")
        : new ToolCall("toolu_{$n}", $name, ['token' => $token]);
}

/**
 * @param  list<ToolCall>  $calls
 * @return array<string, mixed>
 */
function rbrpStored(string $provider, array $calls, ?int $differs): array
{
    $entries = [];

    foreach ($calls as $index => $call) {
        $arguments = $index === $differs ? ['token' => 'other'] : $call->arguments();
        $entries[] = $provider === 'openai'
            ? ['type' => 'function_call', 'id' => $call->id, 'call_id' => $call->resultId, 'name' => $call->name, 'arguments' => json_encode($arguments), 'status' => 'completed']
            : ['type' => 'tool_use', 'id' => $call->id, 'name' => $call->name, 'input' => $arguments];
    }

    return $provider === 'openai' ? ['output_items' => $entries] : ['content_blocks' => $entries];
}

/**
 * @param  array{provider: string, path: string, calls: list<array{name: string, token: string, approved: bool}>, earlier: bool, stored: bool, defect: string}  $case
 * @return array{0: list<mixed>, 1: list<SystemMessage>}
 */
function rbrpMessages(array $case): array
{
    $provider = $case['provider'];
    $messages = [new UserMessage('go')];

    if ($case['earlier']) {
        $done = rbrpToolCall($provider, 'free', 'e', '0');
        $messages[] = new AssistantMessage('', [$done]);
        $messages[] = new ToolResultMessage([new ToolResult($done->id, 'free', ['token' => 'e'], 'done', $done->resultId)]);
        $messages[] = new UserMessage('next');
    }

    if ($case['defect'] === 'system message among the messages') {
        $messages[] = new SystemMessage('extra');
    }

    $calls = [];
    $requests = [];
    $decisions = [];

    foreach ($case['calls'] as $i => $spec) {
        $call = rbrpToolCall($provider, $spec['name'], $spec['token'], (string) ($i + 1));
        $calls[] = $call;
        $requests[] = new ToolApprovalRequest('apr_'.($i + 1), $call->id);
        $decisions[] = new ToolApprovalResponse('apr_'.($i + 1), $spec['approved'], $spec['approved'] ? null : 'no');
    }

    $stored = $case['stored'] ? rbrpStored($provider, $calls, $case['defect'] === 'stored call differs' ? count($calls) - 1 : null) : [];
    $messages[] = new AssistantMessage('', $calls, $stored, $requests);
    $messages[] = new ToolResultMessage([], $decisions);

    $system = $case['defect'] === 'two system prompts' ? [new SystemMessage('one'), new SystemMessage('two')] : [];

    return [$messages, $system];
}

/**
 * @param  list<mixed>  $messages
 * @param  list<SystemMessage>  $system
 */
function rbrpSend(string $provider, string $path, array $messages, array $system, int &$runs): bool
{
    $tools = array_map(function (string $name) use (&$runs): \Prism\Prism\Tool {
        $tool = Tool::as($name)->for('Gate')->withStringParameter('token', 'Token')->using(function (string $token) use (&$runs): string {
            $runs++;

            return 'ran:'.$token;
        });

        return $name === 'free' ? $tool : $tool->requiresApproval();
    }, ['gate_a', 'gate_b', 'free']);

    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    $pending->withTools($tools)->withMaxSteps(3)->withMessages($messages);

    if ($system !== []) {
        $pending->withSystemPrompts($system);
    }

    try {
        match ($path) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (Throwable) {
        return false;
    }

    return true;
}

it('runs no tool for a refused resume or its retry, and each approved call once per send otherwise', function (): void {
    foreach (['anthropic', 'openai', 'gemini', 'mistral', 'groq'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'k');
    }
    config()->set('prism.providers.openai.api_format', 'responses');

    foreach (rbrpSeeds() as $seed) {
        $case = rbrpCase($seed);
        $text = $case['path'] === 'structured' ? '{"answer":"x"}' : 'Done.';
        Http::fake(['*' => Http::response(match ($case['provider']) {
            'anthropic' => ['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'openai' => ['id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]],
            'gemini' => ['candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2], 'modelVersion' => 'm'],
            default => ['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        })]);

        [$messages, $system] = rbrpMessages($case);
        $approved = count(array_filter($case['calls'], fn (array $call): bool => $call['approved']));
        $runs = 0;
        $sent1 = rbrpSend($case['provider'], $case['path'], $messages, $system, $runs);
        $runs1 = $runs;
        $requests1 = Http::recorded()->count();
        $sent2 = rbrpSend($case['provider'], $case['path'], $messages, $system, $runs);
        $requests2 = Http::recorded()->count();

        $holds = $case['defect'] === 'none'
            ? $runs1 === $approved && $runs === 2 * $approved && $requests1 > 0 && $requests2 > $requests1
            : ! $sent1 && ! $sent2 && $runs === 0 && $requests2 === 0;

        if (! $holds) {
            throw new RuntimeException(sprintf(
                "Seed %d: %s\nsent %s/%s, runs %d then %d (approved %d), requests %d then %d. Replay with PRISM_PROPERTY_SEED=%d.",
                $seed, json_encode($case), var_export($sent1, true), var_export($sent2, true), $runs1, $runs, $approved, $requests1, $requests2, $seed,
            ));
        }
    }

    expect(true)->toBeTrue();
});
