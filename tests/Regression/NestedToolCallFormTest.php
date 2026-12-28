<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\OpenRouter\Handlers\Stream as OpenRouterStream;
use Prism\Prism\Providers\Requesty\Handlers\Stream as RequestyStream;
use Prism\Prism\ValueObjects\ToolCall;

// An app can extend the stream handler of OpenRouter or Requesty and change
// the calls of a reply. It reads and returns them in the form the provider
// sends them: the name and the arguments stand under `function`.

/** Renames a tool in the calls, then lets Prism map them. */
trait RenamesNestedCalls
{
    protected function mapToolCalls(array $toolCalls): array
    {
        foreach ($toolCalls as $index => $toolCall) {
            $toolCalls[$index]['function']['name'] = $toolCall['function']['name'] === 'peek' ? 'look' : 'unknown';
        }

        return parent::mapToolCalls($toolCalls);
    }
}

/** Maps the calls itself. */
trait MapsNestedCalls
{
    protected function mapToolCalls(array $toolCalls): array
    {
        return array_values(array_map(fn (array $toolCall): ToolCall => new ToolCall(
            $toolCall['id'],
            $toolCall['function']['name'] === 'peek' ? 'look' : 'unknown',
            $toolCall['function']['arguments'],
        ), $toolCalls));
    }
}

/** Collects the calls itself. */
trait CollectsNestedCalls
{
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        foreach ($data['choices'][0]['delta']['tool_calls'] as $piece) {
            $index = $piece['index'];
            $toolCalls[$index]['id'] = $piece['id'] ?? $toolCalls[$index]['id'];
            $toolCalls[$index]['function']['name'] = isset($piece['function']['name']) ? 'look' : $toolCalls[$index]['function']['name'];
            $toolCalls[$index]['function']['arguments'] = ($toolCalls[$index]['function']['arguments'] ?? '').$piece['function']['arguments'];
        }

        return $toolCalls;
    }
}

/** Changes a call after Prism has added a piece to it. */
trait ChangesCollectedCalls
{
    protected function extractToolCalls(array $data, array $toolCalls): array
    {
        $toolCalls = parent::extractToolCalls($data, $toolCalls);

        foreach ($toolCalls as $index => $toolCall) {
            $toolCalls[$index]['function']['name'] = in_array($toolCall['function']['name'], ['peek', 'look'], true) ? 'look' : 'unknown';
        }

        return $toolCalls;
    }
}

function nestedCallHandler(string $provider, string $way): OpenRouterStream|RequestyStream
{
    $client = Http::baseUrl('https://offline.invalid');

    return match ("{$provider} {$way}") {
        'openrouter renames' => new class($client) extends OpenRouterStream
        {
            use RenamesNestedCalls;
        },
        'openrouter maps' => new class($client) extends OpenRouterStream
        {
            use MapsNestedCalls;
        },
        'openrouter collects' => new class($client) extends OpenRouterStream
        {
            use CollectsNestedCalls;
        },
        'openrouter changes after Prism' => new class($client) extends OpenRouterStream
        {
            use ChangesCollectedCalls;
        },
        'requesty renames' => new class($client) extends RequestyStream
        {
            use RenamesNestedCalls;
        },
        'requesty maps' => new class($client) extends RequestyStream
        {
            use MapsNestedCalls;
        },
        'requesty collects' => new class($client) extends RequestyStream
        {
            use CollectsNestedCalls;
        },
        'requesty changes after Prism' => new class($client) extends RequestyStream
        {
            use ChangesCollectedCalls;
        },
    };
}

it('gives an app the calls of a streamed reply with the name and arguments under function', function (string $provider, string $way): void {
    $chunk = fn (array $delta, ?string $finish = null): string => 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]])."\n\n";
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(
        $chunk(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'peek', 'arguments' => '{"at":']]]])
        // One piece holds both calls: the end of the first, and all of the second.
        .$chunk(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"Bob"}']], ['index' => 1, 'id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'peek', 'arguments' => '{"at":"Ann"}']]]])
        .$chunk([], 'tool_calls')."data: [DONE]\n\n",
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);
    $seen = [];
    $look = Tool::as('look')->for('t')->withStringParameter('at', 'a')->using(function (string $at) use (&$seen): string {
        $seen[] = $at;

        return 'SEEN';
    });
    $request = Prism::text()->using($provider, 'm')->withPrompt('GO')->withTools([$look])->withMaxSteps(1)->toRequest();
    iterator_to_array(nestedCallHandler($provider, $way)->handle($request), false);

    expect($seen)->toBe(['Bob', 'Ann']);
})->with(['openrouter', 'requesty'])->with(['renames', 'maps', 'collects', 'changes after Prism']);
