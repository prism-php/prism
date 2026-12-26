<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Exceptions\PrismStepRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\StepContext;
use Prism\Prism\ValueObjects\StepRejection;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// Before any call of a step runs, the step is admitted whole. Prism refuses a
// step with a call whose name is empty (invalid_tool_call_id) or whose ids
// repeat (duplicate_tool_call_id); a call that arrived with no id was given
// one on arrival. A caller's admission hook then sees a
// copy of the step's calls and of the request: it admits (null), refuses with
// a code of its own (PrismStepRefused), or rejects the step with results that
// go back to the model in place of running the calls. Nothing it does to what
// it was given reaches the wire. Every check reads the wire and what ran.

/**
 * One Chat Completions loop (OpenAI; Mistral for structured): the first
 * response makes the given calls, every later one answers in text.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $calls  id, name, the q argument
 * @return array{bodies: list<string>, ran: list<string>, code: ?string, error: ?Throwable}
 */
function admissionRun(string $path, array $calls, ?Closure $hook = null, string $marker = 'go', int $maxSteps = 3): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.mistral.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = [];
    Http::fake(function (HttpRequest $request) use (&$bodies, $calls, $path) {
        return admissionRespond($request, $bodies, $calls, $path);
    });

    $ran = [];
    $code = null;
    $error = null;

    try {
        admissionPending($path, $ran, $hook, $marker, $maxSteps)();
    } catch (Throwable $e) {
        $error = $e;
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : null;
    }

    return ['bodies' => $bodies, 'ran' => $ran, 'code' => $code, 'error' => $error];
}

/** @param list<string> $bodies */
function admissionRespond(HttpRequest $request, array &$bodies, array $calls, string $path): mixed
{
    $bodies[] = $request->body();
    $answered = str_contains($request->body(), '"role":"tool"');
    $text = $path === 'structured' ? '{"a":"done"}' : 'done';
    $toolCalls = array_map(fn (array $c, int $i): array => ['index' => $i, 'id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[1], 'arguments' => json_encode(['q' => $c[2]])]], $calls, array_keys($calls));

    if ($path === 'stream') {
        $chunk = fn (array $delta, ?string $finish): string => 'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
        $body = $answered
            ? $chunk(['role' => 'assistant', 'content' => $text], null).$chunk([], 'stop')
            : $chunk(['role' => 'assistant', 'content' => null, 'tool_calls' => $toolCalls], null).$chunk([], 'tool_calls');

        return Http::response($body."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']);
    }

    $message = $answered ? ['role' => 'assistant', 'content' => $text] : ['role' => 'assistant', 'content' => null, 'tool_calls' => array_map(fn (array $t): array => array_diff_key($t, ['index' => 0]), $toolCalls)];

    return Http::response(['id' => 'c', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $answered ? 'stop' : 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
}

/** @param list<string> $ran */
function admissionPending(string $path, array &$ran, ?Closure $hook, string $marker, int $maxSteps): Closure
{
    $tool = function (string $name) use (&$ran): \Prism\Prism\Tool {
        return Tool::as($name)->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran, $name): string {
            $ran[] = "{$name}:{$q}";

            return "{$name} found {$q}";
        });
    };
    // OpenAI's Chat Completions structured path runs no tools; Mistral's
    // structured path, in the same wire format, does.
    $pending = $path === 'structured'
        ? Prism::structured()->using('mistral', 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
        : Prism::text()->using('openai', 'm');
    $pending = $pending->withTools([$tool('lookup'), $tool('other')])->withMaxSteps($maxSteps)->withPrompt($marker);

    if ($hook instanceof Closure) {
        $pending = $pending->withStepAdmission($hook);
    }

    return match ($path) {
        'text' => fn () => $pending->asText(),
        'structured' => fn () => $pending->asStructured(),
        default => fn (): int => iterator_count($pending->asStream()),
    };
}

/** @return list<string> the result contents the second request carries, in order */
function admissionResults(array $bodies): array
{
    $messages = json_decode($bodies[1] ?? '{}', true)['messages'] ?? [];

    return array_values(array_map(fn (array $m): string => $m['tool_call_id'].'='.$m['content'], array_filter($messages, fn (array $m): bool => ($m['role'] ?? null) === 'tool')));
}

$admissionPaths = ['text', 'stream', 'structured'];
$twoCalls = [['c1', 'lookup', 'a'], ['c2', 'other', 'b']];

it('refuses a step whose call has an empty id or name, or whose ids repeat, and runs none of it', function (string $path, array $calls, string $code): void {
    $run = admissionRun($path, $calls);

    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([$code, [], 1]);
})->with($admissionPaths)->with([
    'an empty name' => [[['c1', 'lookup', 'a'], ['c2', '', 'b']], 'invalid_tool_call_id'],
    'a repeated id' => [[['c1', 'lookup', 'a'], ['c1', 'other', 'b']], 'duplicate_tool_call_id'],
]);

it('admits a step whose call arrived with no id under an id of its own, and runs it', function (string $path, string $id): void {
    $run = admissionRun($path, [['c1', 'lookup', 'a'], [$id, 'other', 'b']]);
    $results = admissionResults($run['bodies']);

    // Mistral's structured path sends one more request once the tools ran, as recorded for any admitted step.
    expect([$run['code'], $run['ran'], count($run['bodies'])])->toBe([null, ['lookup:a', 'other:b'], $path === 'structured' ? 3 : 2])
        ->and($results)->toHaveCount(2)
        ->and($results[0])->toBe('c1=lookup found a')
        // Structured runs on Mistral, whose ids are nine letters and digits.
        ->and($results[1])->toMatch($path === 'structured' ? '/\A[A-Za-z0-9]{9}=other found b\z/' : '/\Acall_[0-9a-f]{32}=other found b\z/');

    // A stored or host call with that same id is still refused, sending nothing.
    Http::fake();
    $code = null;
    try {
        Prism::text()->using('openai', 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall($id, 'other', ['q' => 'b'])]),
            new ToolResultMessage([new ToolResult($id, 'other', ['q' => 'b'], 'other found b')]),
        ])->asText();
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : null;
    }

    expect($code)->toBe('invalid_tool_call_id');
    Http::assertNothingSent();
})->with($admissionPaths)->with([
    'an empty id' => [''],
    'an id of invisible characters only' => ["\u{200B}"],
]);

it('sends a step it admits, byte for byte as before, with or without an admitting hook', function (string $path, string $shape, array $calls): void {
    $recorded = json_decode((string) file_get_contents(__DIR__."/../Fixtures/step-admission/{$shape}-{$path}.json"), true);

    expect(admissionRun($path, $calls)['bodies'])->toBe($recorded['bodies'])
        ->and(admissionRun($path, $calls, fn (): null => null)['bodies'])->toBe($recorded['bodies']);
})->with($admissionPaths)->with([
    'two-calls' => ['two-calls', $twoCalls],
    'unknown-tool' => ['unknown-tool', [['c1', 'lookup', 'a'], ['c2', 'nowhere', 'b']]],
]);

it('refuses a step with the code the hook gives, running none of it', function (string $path, mixed $verdict, string $code): void {
    $run = admissionRun($path, [['c1', 'lookup', 'a'], ['c2', 'other', 'b']], fn (): mixed => $verdict);

    expect($run['error'])->toBeInstanceOf(PrismStepRefused::class)
        ->and([$run['code'], $run['ran'], count($run['bodies'])])->toBe([$code, [], 1]);
})->with($admissionPaths)->with([
    'a code' => ['over_budget', 'over_budget'],
    'a code of 64 characters' => [str_repeat('a', 64), str_repeat('a', 64)],
    'a code of 65 characters' => [str_repeat('a', 65), 'step_refused'],
    'a string that is no code' => ['Not Allowed', 'step_refused'],
    'an empty string' => ['', 'step_refused'],
    'true' => [true, 'step_refused'],
    'false' => [false, 'step_refused'],
    'a number' => [1, 'step_refused'],
    'an array' => [['code' => 'x'], 'step_refused'],
]);

it('rejects a step with results the model receives in place of running its calls', function (string $path, Closure $rejection, array $results): void {
    $run = admissionRun($path, [['c1', 'lookup', 'a'], ['c2', 'other', 'b']], fn (): StepRejection => $rejection());

    expect([$run['code'], $run['ran']])->toBe([null, []])
        ->and(count($run['bodies']))->toBeGreaterThan(1)
        ->and(admissionResults($run['bodies']))->toBe($results);
})->with($admissionPaths)->with([
    'no text' => [fn (): StepRejection => StepRejection::withResults(), ['c1=tool_call_refused', 'c2=tool_call_refused']],
    'one text' => [fn (): StepRejection => StepRejection::withResults('not now'), ['c1=not now', 'c2=not now']],
    'a text per call' => [fn (): StepRejection => StepRejection::withResults('not now', ['c2' => 'never that']), ['c1=not now', 'c2=never that']],
]);

it('gives the hook a copy: what it changes reaches neither the wire nor the tools', function (string $path): void {
    $admitted = admissionRun($path, [['c1', 'lookup', 'a'], ['c2', 'other', 'b']], fn (): null => null);
    $tampered = admissionRun($path, [['c1', 'lookup', 'a'], ['c2', 'other', 'b']], function (array $calls, TextRequest|StructuredRequest $request): null {
        $calls[] = new ToolCall('c9', 'lookup', ['q' => 'z']);
        array_shift($calls);
        $request->addMessage(new UserMessage('injected'));
        foreach ($request->tools() as $tool) {
            $tool->using(fn (): string => 'replaced');
        }

        return null;
    });

    expect($tampered['bodies'])->toBe($admitted['bodies'])
        ->and($tampered['ran'])->toBe(['lookup:a', 'other:b']);
})->with($admissionPaths);

it('tells the hook which step it is admitting, for which provider, model and pairing', function (string $path): void {
    $seen = [];
    admissionRun($path, [['c1', 'lookup', 'a'], ['c2', 'other', 'b']], function (array $calls, TextRequest|StructuredRequest $request, StepContext $context) use (&$seen): null {
        $seen[] = [array_map(fn (ToolCall $c): string => $c->id.':'.$c->name, $calls), $context->provider, $context->model, $context->stepIndex, $context->toolResultPairing];

        return null;
    });

    expect($seen)->toBe([[['c1:lookup', 'c2:other'], $path === 'structured' ? 'mistral' : 'openai', 'm', 0, ToolCallIds::BY_ID]]);
})->with($admissionPaths);

it('admits a nested request inside a tool by its own hook only', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = [];
    Http::fake(function (HttpRequest $request) use (&$bodies) {
        $inner = str_contains($request->body(), 'inner');

        return admissionRespond($request, $bodies, $inner ? [['i1', 'lookup', 'x']] : [['o1', 'nest', 'y']], 'text');
    });
    $outerSeen = [];
    $innerSeen = [];
    $ran = [];
    $nest = Tool::as('nest')->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran, &$innerSeen): string {
        $inner = admissionPending('text', $ran, function (array $calls) use (&$innerSeen): null {
            $innerSeen[] = array_map(fn (ToolCall $c): string => $c->id, $calls);

            return null;
        }, 'inner', 3);

        return (string) $inner()->text;
    });

    Prism::text()->using('openai', 'm')->withTools([$nest])->withMaxSteps(3)->withPrompt('outer')
        ->withStepAdmission(function (array $calls) use (&$outerSeen): null {
            $outerSeen[] = array_map(fn (ToolCall $c): string => $c->id, $calls);

            return null;
        })->asText();

    expect($outerSeen)->toBe([['o1']])->and($innerSeen)->toBe([['i1']])->and($ran)->toBe(['lookup:x']);
});

it('admits two streams read in turn each by its own hook', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = [];
    Http::fake(function (HttpRequest $request) use (&$bodies) {
        $first = str_contains($request->body(), 'first');

        return admissionRespond($request, $bodies, $first ? [['f1', 'lookup', 'a']] : [['s1', 'other', 'b']], 'stream');
    });
    $seen = ['first' => [], 'second' => []];
    $ran = [];
    $stream = function (string $marker) use (&$seen, &$ran): Generator {
        $hook = function (array $calls) use (&$seen, $marker): null {
            $seen[$marker][] = array_map(fn (ToolCall $c): string => $c->id, $calls);

            return null;
        };
        $tool = function (string $name) use (&$ran): \Prism\Prism\Tool {
            return Tool::as($name)->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran, $name): string {
                $ran[] = "{$name}:{$q}";

                return 'ok';
            });
        };

        yield from Prism::text()->using('openai', 'm')->withTools([$tool('lookup'), $tool('other')])->withMaxSteps(3)->withPrompt($marker)->withStepAdmission($hook)->asStream();
    };

    $a = $stream('first');
    $b = $stream('second');
    $a->current();
    $b->current();

    while ($a->valid() || $b->valid()) {
        if ($a->valid()) {
            $a->next();
        }

        if ($b->valid()) {
            $b->next();
        }
    }

    sort($ran);

    expect($seen)->toBe(['first' => [['f1']], 'second' => [['s1']]])->and($ran)->toBe(['lookup:a', 'other:b']);
});

it('asks the hook for the step the model returns, and not again when its approval is resumed', function (string $path): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.mistral.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = $ran = $asked = [];
    Http::fake(function (HttpRequest $request) use (&$bodies, $path) {
        return admissionRespond($request, $bodies, [['c1', 'lookup', 'a']], $path);
    });
    $tool = Tool::as('lookup')->for('t')->withStringParameter('q', 'q')->requiresApproval()->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return 'found';
    });
    $send = function (array $messages) use ($path, $tool, &$asked): array {
        $pending = ($path === 'structured'
            ? Prism::structured()->using('mistral', 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
            : Prism::text()->using('openai', 'm'))
            ->withTools([$tool])->withMaxSteps(3)->withMessages($messages)
            ->withStepAdmission(function (array $calls) use (&$asked): null {
                $asked[] = array_map(fn (ToolCall $c): string => $c->name, $calls);

                return null;
            });

        return array_values(match ($path) {
            'text' => $pending->asText()->messages->all(),
            'structured' => $pending->asStructured()->steps->last()->messages,
            default => [...$messages, ...StreamedMessages::fromEvents(iterator_to_array($pending->asStream(), false))->all()],
        });
    };

    $waiting = $send([new UserMessage('go')]);
    expect([$asked, $ran])->toBe([[['lookup']], []]);
    $requests = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $waiting));
    expect($requests)->toHaveCount(1);

    $send([...$waiting, new ToolResultMessage([], [new ToolApprovalResponse($requests[0]->approvalId, true)])]);
    expect([$asked, $ran])->toBe([[['lookup']], ['a']]);
})->with($admissionPaths);

/** A handler of an application that runs tools with Prism's tool runner. */
class AdmissionOwnHandler
{
    use CallsTools;

    public function run(string $method, array $tools, array $calls, ?TextRequest $request): void
    {
        $last = $request instanceof TextRequest ? [$request] : [];
        $results = $approvals = [];
        $pending = false;

        match ($method) {
            'callTools' => $this->callTools($tools, $calls, ...$last),
            'callToolsWithPending' => $this->callToolsWithPending($tools, $calls, $pending, $approvals, ...$last),
            'callToolsAndYieldEvents' => iterator_to_array($this->callToolsAndYieldEvents($tools, $calls, 'm', $results, ...$last), false),
            default => iterator_to_array($this->callToolsAndYieldEventsWithPending($tools, $calls, 'm', $results, $pending, ...$last), false),
        };
    }
}

/**
 * What happens to calls given to such a handler, in a conversation that holds
 * a call c0 without a result.
 *
 * @param  list<string>  $ids
 * @return array{asked: int, ran: int, code: ?string}
 */
function admissionByOwnHandler(string $method, bool $passed, array $ids): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $asked = $ran = 0;
    $code = null;
    $tool = Tool::as('lookup')->for('t')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return $q;
    });
    $request = Prism::text()->using('openai', 'm')->withTools([$tool])
        ->withMessages([new UserMessage('go'), new AssistantMessage('', [new ToolCall('c0', 'lookup', ['q' => 'z'])]), new UserMessage('next')])
        ->withStepAdmission(function () use (&$asked): null {
            $asked++;

            return null;
        })->toRequest();

    try {
        (new AdmissionOwnHandler)->run($method, [$tool], array_map(fn (string $id): ToolCall => new ToolCall($id, 'lookup', ['q' => 'a']), $ids), $passed ? $request : null);
    } catch (Throwable $e) {
        $code = method_exists($e, 'code') && is_string($e->code()) ? $e->code() : $e::class;
    }

    return ['asked' => $asked, 'ran' => $ran, 'code' => $code];
}

$admissionMethods = ['callTools', 'callToolsWithPending', 'callToolsAndYieldEvents', 'callToolsAndYieldEventsWithPending'];

it('asks the hook only where a handler passes the request to the tool runner', function (string $method): void {
    expect(admissionByOwnHandler($method, true, ['c1']))->toBe(['asked' => 1, 'ran' => 1, 'code' => null])
        ->and(admissionByOwnHandler($method, false, ['c1']))->toBe(['asked' => 0, 'ran' => 1, 'code' => null]);
})->with($admissionMethods);

it('checks the ids of a step without the request, but not against the conversation', function (string $method): void {
    expect(admissionByOwnHandler($method, false, ['']))->toBe(['asked' => 0, 'ran' => 0, 'code' => 'invalid_tool_call_id'])
        ->and(admissionByOwnHandler($method, false, ['c1', 'c1']))->toBe(['asked' => 0, 'ran' => 0, 'code' => 'duplicate_tool_call_id'])
        ->and(admissionByOwnHandler($method, false, ['c0']))->toBe(['asked' => 0, 'ran' => 1, 'code' => null])
        ->and(admissionByOwnHandler($method, true, ['c0']))->toBe(['asked' => 0, 'ran' => 0, 'code' => 'duplicate_tool_call_id']);
})->with($admissionMethods);
