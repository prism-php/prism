<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// On a format that pairs a result by tool name, Prism gives each call of a
// step an id of its own when the provider gives none, an empty one, one of
// only invisible characters, or one another call already has. An id it gives
// is never one a call of the response already holds: it mints again until it
// is not. The check reads the ids the calls are reported under.

afterEach(function (): void {
    ToolCallIds::createIdsUsing(null);
});

/** @return list<string> the ids of the calls the step reports */
function namePairedMintRun(string $provider, string $path, string $given, ?string $empty, array $history = []): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    $gemini = $provider !== 'ollama';
    $call = fn (string $id, string $q): array => $gemini
        ? ['functionCall' => [...($id === CHAT_NAME_PAIRED_NO_ID ? [] : ['id' => $id]), 'name' => 'lookup', 'args' => ['q' => $q]]]
        : [...($id === CHAT_NAME_PAIRED_NO_ID ? [] : ['id' => $id]), 'function' => ['name' => 'lookup', 'arguments' => ['q' => $q]]];

    if ($gemini) {
        $usage = ['promptTokenCount' => 1, 'candidatesTokenCount' => 1];
        $first = ['candidates' => [['content' => ['role' => 'model', 'parts' => $empty === null ? [$call($given, 'a')] : [$call($given, 'a'), $call($empty, 'b')]], 'finishReason' => 'STOP']], 'usageMetadata' => $usage];
        $final = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => $usage];
        $body = fn (array $data): string => $path === 'stream' ? 'data: '.json_encode($data)."\n\n" : json_encode($data);
    } else {
        $done = ['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1];
        $first = $done + ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $empty === null ? [$call($given, 'a')] : [$call($given, 'a'), $call($empty, 'b')]]];
        $final = $done + ['message' => ['role' => 'assistant', 'content' => 'done']];
        $body = fn (array $data): string => json_encode($data)."\n";
    }

    $responses = [$body($first), $body($final)];
    Http::fake(function (Request $request) use (&$responses) {
        return Http::response(array_shift($responses) ?? '', 200, ['Content-Type' => 'application/json']);
    });
    $tool = Tool::as('lookup')->for('look')->withStringParameter('q', 'q')->using(fn (string $q): string => "found {$q}");
    $pending = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3);
    $pending = $history === [] ? $pending->withPrompt('go') : $pending->withMessages($history);

    if ($path === 'stream') {
        $ids = [];
        foreach ($pending->asStream() as $event) {
            if ($event instanceof ToolCallEvent) {
                $ids[] = $event->toolCall->id;
            }
        }

        return $ids;
    }

    return array_map(fn (ToolCall $c): string => $c->id, $pending->asText()->steps[0]->toolCalls);
}

const CHAT_NAME_PAIRED_NO_ID = "\0absent";

it('mints again when the id it would give is one a call of the response already holds', function (string $provider, string $path, string $empty): void {
    $prefix = match (true) {
        $provider === 'ollama' => 'ol_',
        $provider === 'vertex' && $path === 'stream' => 'vx_',
        default => 'gm_',
    };
    $held = $prefix.'held';
    // The first mint would repeat the provider's id; the next would not.
    $mints = [$held, $prefix.'fresh'];
    ToolCallIds::createIdsUsing(function () use (&$mints): string {
        return array_shift($mints) ?? 'unexpected';
    });

    expect(namePairedMintRun($provider, $path, $held, $empty === '__same__' ? $held : $empty))->toBe([$held, $prefix.'fresh']);
})->with([
    'gemini/text' => ['gemini', 'text'],
    'gemini/stream' => ['gemini', 'stream'],
    'vertex/text' => ['vertex', 'text'],
    'vertex/stream' => ['vertex', 'stream'],
    'ollama/text' => ['ollama', 'text'],
    'ollama/stream' => ['ollama', 'stream'],
])->with([
    'no id' => [CHAT_NAME_PAIRED_NO_ID],
    'an empty id' => [''],
    'an id of invisible characters only' => ["\u{200B}"],
    'the same id' => ['__same__'],
]);

it('mints an id for a call whose provider id is one the history already holds, for a call or a result', function (string $provider, string $path, string $where): void {
    $prefix = match (true) {
        $provider === 'ollama' => 'ol_',
        $provider === 'vertex' && $path === 'stream' => 'vx_',
        default => 'gm_',
    };
    $mints = [$prefix.'fresh'];
    ToolCallIds::createIdsUsing(function () use (&$mints): string {
        return array_shift($mints) ?? 'unexpected';
    });
    $history = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('gm_call', 'lookup', ['q' => 'z'])]),
        new ToolResultMessage([new ToolResult('gm_result', 'lookup', ['q' => 'z'], 'found z')]),
    ];

    expect(namePairedMintRun($provider, $path, $where === 'a call' ? 'gm_call' : 'gm_result', null, $history))->toBe([$prefix.'fresh']);
})->with([
    'gemini/text' => ['gemini', 'text'],
    'gemini/stream' => ['gemini', 'stream'],
    'vertex/text' => ['vertex', 'text'],
    'vertex/stream' => ['vertex', 'stream'],
    'ollama/text' => ['ollama', 'text'],
    'ollama/stream' => ['ollama', 'stream'],
])->with([
    'a call' => ['a call'],
    'a result' => ['a result'],
]);
