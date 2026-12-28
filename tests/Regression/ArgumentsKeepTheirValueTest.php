<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A handler gets the value that the call holds, or a form of its declared type
 * that says the same. Where the type cannot say it, the tool does not run and
 * the model reads a validation error.
 */

enum KeptLevel: int
{
    case One = 1;
    case Two = 2;
}

enum KeptMode: string
{
    case Fast = 'fast';
}

/** The tool `use`, whose handler declares its parameter `a` as this type and shows what it got. */
function keptTool(string $type, Closure $seen): Tool
{
    $handler = match ($type) {
        'int' => fn (int $a = 7): string => $seen($a),
        '?int' => fn (?int $a): string => $seen($a),
        'float' => fn (float $a): string => $seen($a),
        'string' => fn (string $a): string => $seen($a),
        'bool' => fn (bool $a): string => $seen($a),
        '?bool' => fn (?bool $a): string => $seen($a),
        'int|string' => fn (int|string $a): string => $seen($a),
        'int|float' => fn (int|float $a): string => $seen($a),
        'int|bool' => fn (int|bool $a): string => $seen($a),
        'enum of int' => fn (KeptLevel $a): string => $seen($a),
        'enum of string' => fn (KeptMode $a): string => $seen($a),
        'mixed' => fn (mixed $a): string => $seen($a),
        'none' => fn ($a): string => $seen($a),
        'variadic int' => fn (int ...$rest): string => $seen($rest['a']),
        'invokable class' => null,
    };
    $tool = $handler instanceof Closure ? (new Tool)->using($handler) : new class($seen) extends Tool
    {
        public function __construct(protected Closure $seen)
        {
            parent::__construct();
        }

        public function __invoke(int $a): string
        {
            return ($this->seen)($a);
        }
    };

    return $tool->as('use')->for('t')->withParameter(new StringSchema('a', 'a'), false);
}

/**
 * One call with these arguments, as the reply holds them.
 *
 * @return array{got: list<mixed>, answer: string} what the handler got, and the text the model reads
 */
function keptSend(string $way, string $type, string $arguments): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $bodies = $got = [];
    $call = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'use', 'arguments' => $arguments];
    $text = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"ok":"yes"}', 'annotations' => []]]];
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, $way, $call, $text) {
        $bodies[] = $request->data();
        $item = $way !== 'resumed' && count($bodies) === 1 ? $call : $text;
        $reply = ['id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', 'status' => 'completed', 'output' => [$item], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        if ($way !== 'streamed') {
            return Http::response($reply);
        }

        $events = [
            ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
            ...($item === $call ? [
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => $call['arguments']],
                ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => $call['arguments']],
                ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
            ] : []),
            ['type' => 'response.completed', 'response' => $reply],
        ];

        return Http::response(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = keptTool($type, function (mixed $value) use (&$got): string {
        $got[] = $value;

        return 'RAN';
    });
    $schema = new ObjectSchema('o', 'o', [new StringSchema('ok', 'ok')], ['ok']);

    match ($way) {
        'text' => Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(2)->withPrompt('GO')->asText(),
        'structured' => Prism::structured()->using('openai', 'gpt-5')->withSchema($schema)->withTools([$tool])->withMaxSteps(2)->withPrompt('GO')->asStructured(),
        'streamed' => iterator_count(Prism::text()->using('openai', 'gpt-5')->withTools([$tool])->withMaxSteps(2)->withPrompt('GO')->asStream()),
        'resumed' => Prism::text()->using('openai', 'gpt-5')->withTools([$tool->requiresApproval()])->withMaxSteps(2)->withMessages([
            new UserMessage('GO'),
            new AssistantMessage('', [new ToolCall('fc_1', 'use', $arguments, 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
            new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        ])->asText(),
    };
    $answers = array_values(array_filter(end($bodies)['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

    return ['got' => $got, 'answer' => $answers[0]['output'] ?? ''];
}

dataset('kept ways', ['text', 'structured', 'streamed', 'resumed']);

it('gives a handler the value of the call', function (string $type, string $value, mixed $gets, string $way): void {
    expect(keptSend($way, $type, '{"a":'.$value.'}'))->toBe(['got' => [$gets], 'answer' => 'RAN']);
})->with([
    'int, 12' => ['int', '12', 12],
    'int, 12.0' => ['int', '12.0', 12],
    'int, text 12' => ['int', '"12"', 12],
    'int, text 12.0' => ['int', '"12.0"', 12],
    'int, text 1e3' => ['int', '"1e3"', 1000],
    'int, text 1.5e3' => ['int', '"1.5e3"', 1500],
    'int, text -7' => ['int', '"-7"', -7],
    'int, text 007' => ['int', '"007"', 7],
    'int, a space before' => ['int', '" 12"', 12],
    'int, a space after' => ['int', '"12 "', 12],
    'int, text 0' => ['int', '"0"', 0],
    'int, the largest' => ['int', '"9223372036854775807"', PHP_INT_MAX],
    'int, the smallest' => ['int', '"-9223372036854775808"', PHP_INT_MIN],
    'int, a large one with a point' => ['int', '"9007199254740993.0"', 9007199254740993],
    '?int, null' => ['?int', 'null', null],
    '?int, text 12' => ['?int', '"12"', 12],
    'float, 0.1' => ['float', '0.1', 0.1],
    'float, text 0.1' => ['float', '"0.1"', 0.1],
    'float, 12' => ['float', '12', 12.0],
    'float, text 12' => ['float', '"12"', 12.0],
    'float, 2^53' => ['float', '9007199254740992', 9007199254740992.0],
    'float, text 2^54' => ['float', '"18014398509481984"', 18014398509481984.0],
    'float, text 6.02e23' => ['float', '"6.02e23"', 6.02e23],
    'float, text 1.7e308' => ['float', '"1.7e308"', 1.7e308],
    'float, text 1e-300' => ['float', '"1e-300"', 1e-300],
    'float, text 0e5' => ['float', '"0e5"', 0.0],
    'string, text 12.9' => ['string', '"12.9"', '12.9'],
    'string, 12' => ['string', '12', '12'],
    'string, 1.9' => ['string', '1.9', '1.9'],
    'string, a number with many digits' => ['string', '1234567890.123456', '1234567890.123456'],
    'bool, true' => ['bool', 'true', true],
    'bool, false' => ['bool', 'false', false],
    'bool, 1' => ['bool', '1', true],
    'bool, 0' => ['bool', '0', false],
    'bool, text 1' => ['bool', '"1"', true],
    'bool, text 0' => ['bool', '"0"', false],
    'bool, text true' => ['bool', '"true"', true],
    'bool, text False' => ['bool', '"False"', false],
    'bool, yes' => ['bool', '"yes"', true],
    'bool, no' => ['bool', '"no"', false],
    'bool, on' => ['bool', '"on"', true],
    'bool, off' => ['bool', '"off"', false],
    'bool, empty text' => ['bool', '""', false],
    '?bool, no' => ['?bool', '"no"', false],
    'int|string, 1.9' => ['int|string', '1.9', '1.9'],
    'int|string, text 12' => ['int|string', '"12"', '12'],
    'int|string, 12' => ['int|string', '12', 12],
    'int|string, 12.0' => ['int|string', '12.0', 12],
    'int|float, text 1.5' => ['int|float', '"1.5"', 1.5],
    'int|float, text 12' => ['int|float', '"12"', 12],
    'int|float, a large one' => ['int|float', '9007199254740993', 9007199254740993],
    'int|bool, no' => ['int|bool', '"no"', false],
    'int|bool, 2' => ['int|bool', '2', 2],
    'enum of int, 2' => ['enum of int', '2', KeptLevel::Two],
    'enum of int, text 2' => ['enum of int', '"2"', KeptLevel::Two],
    'enum of int, 2.0' => ['enum of int', '2.0', KeptLevel::Two],
    'enum of string, fast' => ['enum of string', '"fast"', KeptMode::Fast],
    'mixed, text 12.9' => ['mixed', '"12.9"', '12.9'],
    'mixed, true' => ['mixed', 'true', true],
    'no type, text no' => ['none', '"no"', 'no'],
    'no type, 1.9' => ['none', '1.9', 1.9],
    'variadic int, text 12' => ['variadic int', '"12"', 12],
    'invokable class, text 12' => ['invokable class', '"12"', 12],
])->with('kept ways');

it('does not run a tool whose handler cannot hold the value', function (string $type, string $value, string $way): void {
    $sent = keptSend($way, $type, '{"a":'.$value.'}');

    expect($sent['got'])->toBe([])
        ->and($sent['answer'])->toStartWith('Parameter validation error: Type mismatch.');
})->with([
    'int, 1.9' => ['int', '1.9'],
    'int, text 12.9' => ['int', '"12.9"'],
    'int, text 1.00000000000000000001' => ['int', '"1.00000000000000000001"'],
    'int, text beyond the largest' => ['int', '"99999999999999999999"'],
    'int, beyond the largest' => ['int', '99999999999999999999'],
    'int, text 0x1A' => ['int', '"0x1A"'],
    'int, text abc' => ['int', '"abc"'],
    'int, empty text' => ['int', '""'],
    'int, true' => ['int', 'true'],
    'int, false' => ['int', 'false'],
    '?int, 1.9' => ['?int', '1.9'],
    'float, a whole number it cannot hold' => ['float', '9007199254740993'],
    'float, a text with one' => ['float', '"9007199254740993"'],
    'float, a text with one and a point' => ['float', '"9007199254740993.0"'],
    'float, text 1e400' => ['float', '"1e400"'],
    'float, text -1e400' => ['float', '"-1e400"'],
    'float, text 1e-400' => ['float', '"1e-400"'],
    'int|float, text 1e400' => ['int|float', '"1e400"'],
    'float, text abc' => ['float', '"abc"'],
    'float, true' => ['float', 'true'],
    'float, false' => ['float', 'false'],
    'string, true' => ['string', 'true'],
    'string, false' => ['string', 'false'],
    'bool, 2' => ['bool', '2'],
    'bool, 0.5' => ['bool', '0.5'],
    'bool, text abc' => ['bool', '"abc"'],
    'bool, text 2' => ['bool', '"2"'],
    '?bool, 2' => ['?bool', '2'],
    'int|string, true' => ['int|string', 'true'],
    'int|float, text abc' => ['int|float', '"abc"'],
    'int|bool, 1.9' => ['int|bool', '1.9'],
    'enum of int, 1.9' => ['enum of int', '1.9'],
    'enum of int, text 1.9' => ['enum of int', '"1.9"'],
    'enum of int, true' => ['enum of int', 'true'],
    'enum of string, true' => ['enum of string', 'true'],
    'variadic int, 1.9' => ['variadic int', '1.9'],
    'invokable class, 1.9' => ['invokable class', '1.9'],
])->with('kept ways');

it('uses the default of a parameter that the call leaves out', function (string $way): void {
    expect(keptSend($way, 'int', '{}'))->toBe(['got' => [7], 'answer' => 'RAN']);
})->with('kept ways');
