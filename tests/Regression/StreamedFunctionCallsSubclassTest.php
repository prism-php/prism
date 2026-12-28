<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismUnresolvedToolResult;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\OpenAI\Handlers\Stream;
use Prism\Prism\Providers\OpenAI\Support\StreamedFunctionCalls;
use Prism\Prism\Providers\OpenAI\ValueObjects\OpenAIStreamState;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\ValueObjects\ToolCall;

/** An application's own calls of a step: those of the stream and one more. */
class CallsWithOneMore extends StreamedFunctionCalls
{
    #[Override]
    public function toolCalls(): array
    {
        $calls = parent::toolCalls();

        return $calls === [] ? [] : [...$calls, new ToolCall('fc_more', 'pay', ['to' => 'Eve'], 'call_more')];
    }
}

it('runs nothing and asks nobody when a subclass adds a call that the reply does not hold', function (bool $asks): void {
    $item = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'look', 'arguments' => '{"at":"Bob"}', 'status' => 'completed'];
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress']],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$item], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ];
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream'])]);

    $looked = $paid = 0;
    $look = Tool::as('look')->for('t')->withStringParameter('at', 'a')->using(function (string $at) use (&$looked): string {
        $looked++;

        return 'SEEN';
    });
    $pay = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$paid): string {
        $paid++;

        return 'PAID';
    });

    $handler = new class(Http::baseUrl('https://api.openai.com/v1')) extends Stream
    {
        public function __construct(PendingRequest $client)
        {
            parent::__construct($client);

            $this->state = new class extends OpenAIStreamState
            {
                #[Override]
                public function functionCalls(): StreamedFunctionCalls
                {
                    return $this->functionCalls ??= new CallsWithOneMore;
                }
            };
        }
    };
    $request = Prism::text()->using('openai', 'm')->withPrompt('GO')->withTools([$look, $asks ? $pay->requiresApproval() : $pay])->withMaxSteps(1)->toRequest();
    $code = null;
    $asked = [];

    try {
        foreach ($handler->handle($request) as $event) {
            $asked = [...$asked, ...($event instanceof ToolApprovalRequestEvent ? [$event->toolCall->name] : [])];
        }
    } catch (PrismUnresolvedToolResult $refusal) {
        $code = $refusal->code();
    }

    expect([$looked, $paid])->toBe([0, 0])
        ->and($asked)->toBe([])
        ->and($code)->toBe('unresolved_tool_result');
})->with([
    'the added call needs approval' => [true],
    'it needs none' => [false],
]);
