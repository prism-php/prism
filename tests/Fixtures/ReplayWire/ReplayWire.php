<?php

declare(strict_types=1);

namespace Tests\Fixtures\ReplayWire;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Throwable;

/**
 * Sends a conversation through the public API (`Prism::text()`,
 * `Prism::structured()`, `asStream()`) to a faked provider and records every
 * request body that reached the HTTP client. Nothing leaves the process: the
 * suite's TestCase prevents stray requests, and every request here is answered
 * by the recording fake.
 */
final class ReplayWire
{
    /** @var list<string> */
    private static array $sent = [];

    private static string $family = 'chat';

    /**
     * [label, provider key, model, wire family, entries, config].
     *
     * Every provider with a chat endpoint. The four with the most replay logic
     * run every entry point; the rest run text, which shares their mapping.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<string>, 5: array<string, mixed>}>
     */
    public static function targets(): array
    {
        $all = ['text', 'structured', 'stream'];

        return [
            ['anthropic', 'anthropic', 'claude-sonnet-5-5', 'anthropic', $all, []],
            ['openai-responses', 'openai', 'gpt-5', 'responses', $all, ['prism.providers.openai.api_format' => 'responses']],
            ['openai-chat', 'openai', 'gpt-5', 'chat', $all, ['prism.providers.openai.api_format' => 'chat_completions']],
            ['mistral', 'mistral', 'mistral-large-latest', 'chat', $all, []],
            ['groq', 'groq', 'm', 'chat', ['text'], []],
            ['xai', 'xai', 'm', 'chat', ['text'], []],
            ['deepseek', 'deepseek', 'm', 'chat', ['text'], []],
            ['openrouter', 'openrouter', 'm', 'chat', ['text'], []],
            ['requesty', 'requesty', 'm', 'chat', ['text'], []],
            ['z', 'z', 'm', 'chat', ['text'], []],
            ['azure', 'azure', 'm', 'chat', ['text'], []],
            ['qwen', 'qwen', 'm', 'qwen', ['text'], []],
            ['gemini', 'gemini', 'm', 'gemini', ['text'], []],
            ['vertex', 'vertex', 'm', 'gemini', ['text'], []],
            ['ollama', 'ollama', 'm', 'ollama', ['text'], []],
            ['perplexity', 'perplexity', 'sonar', 'perplexity', ['text'], []],
        ];
    }

    /** The family the oracle reads a target's body as. */
    public static function oracleFamily(string $family): string
    {
        return $family === 'qwen' ? 'chat' : $family;
    }

    public static function configure(): void
    {
        $c = config();
        foreach (['openai', 'anthropic', 'mistral', 'groq', 'xai', 'gemini', 'deepseek', 'openrouter', 'qwen', 'azure', 'requesty', 'perplexity', 'z', 'ollama'] as $p) {
            $c->set("prism.providers.$p.api_key", 'k');
        }
        $c->set('prism.providers.openai.url', 'https://api.openai.com/v1');
        $c->set('prism.providers.anthropic.url', 'https://api.anthropic.com/v1');
        $c->set('prism.providers.azure.url', 'https://wire.openai.azure.com/openai/deployments/d');
        $c->set('prism.providers.azure.deployment_name', 'd');
        $c->set('prism.providers.vertex.project_id', 'p');
        $c->set('prism.providers.vertex.access_token', 'k');
        $c->set('prism.providers.ollama.url', 'https://ollama.example.test');

        Http::fake(function (HttpRequest $request) {
            self::$sent[] = $request->body();

            return Http::response(self::fakeBody(), 200, ['Content-Type' => 'application/json']);
        });
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: list<string>, 5: array<string, mixed>}  $target
     * @param  array<int, mixed>  $system
     * @param  array<int, mixed>  $messages
     * @return array{sent: list<string>, error: ?Throwable}
     */
    public static function send(array $target, string $entry, array $system, array $messages): array
    {
        [, $key, $model, $family, , $config] = $target;

        foreach ($config as $k => $v) {
            config()->set($k, $v);
        }

        self::$family = $family === 'perplexity' ? 'chat' : $family;
        self::$sent = [];
        $error = null;

        try {
            if ($entry === 'structured') {
                $schema = new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']);
                Prism::structured()->using($key, $model)->withSchema($schema)->withSystemPrompts($system)->withMessages($messages)->asStructured();
            } elseif ($entry === 'stream') {
                $n = 0;
                foreach (Prism::text()->using($key, $model)->withSystemPrompts($system)->withMessages($messages)->asStream() as $event) {
                    if (++$n > 200) {
                        break;
                    }
                }
            } else {
                Prism::text()->using($key, $model)->withSystemPrompts($system)->withMessages($messages)->asText();
            }
        } catch (Throwable $e) {
            $error = $e;
        }

        return ['sent' => self::$sent, 'error' => $error];
    }

    /**
     * What the caller passed, counted from the caller's own objects.
     *
     * @param  array<int, mixed>  $system
     * @param  array<int, mixed>  $messages
     * @param  array<string, int>  $offsets
     * @return array{nSys: int, nUser: int, nResultMsgs: int, nResults: int, calls: list<array{id: mixed, name: string, args: array<mixed>}>, offsets: array<string, int>}
     */
    public static function declare(array $system, array $messages, array $offsets = []): array
    {
        $d = ['nSys' => count($system), 'nUser' => 0, 'nResultMsgs' => 0, 'nResults' => 0, 'calls' => [], 'offsets' => $offsets];

        foreach ($messages as $m) {
            if ($m instanceof UserMessage) {
                $d['nUser']++;
            } elseif ($m instanceof ToolResultMessage) {
                $d['nResultMsgs']++;
                $d['nResults'] += count($m->toolResults);
            } elseif ($m instanceof AssistantMessage) {
                foreach ($m->toolCalls as $tc) {
                    $raw = $tc->arguments;
                    $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
                    $wellFormed = is_array($decoded) && ($decoded === [] || ! array_is_list($decoded));
                    $d['calls'][] = ['id' => $tc->id, 'name' => $tc->name, 'args' => $wellFormed ? $decoded : []];
                }
            }
        }

        return $d;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fakeBody(): array
    {
        return match (self::$family) {
            'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => '{"a":"ok"}']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'responses' => ['id' => 'r', 'model' => 'gpt-5', 'status' => 'completed', 'output' => [['type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"a":"ok"}']]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'gemini' => ['candidates' => [['content' => ['parts' => [['text' => '{"a":"ok"}']], 'role' => 'model'], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1], 'modelVersion' => 'm'],
            'ollama' => ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '{"a":"ok"}'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1],
            'qwen' => ['output' => ['choices' => [['message' => ['role' => 'assistant', 'content' => '{"a":"ok"}'], 'finish_reason' => 'stop']]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r'],
            default => ['id' => 'chatcmpl-1', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '{"a":"ok"}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        };
    }
}
