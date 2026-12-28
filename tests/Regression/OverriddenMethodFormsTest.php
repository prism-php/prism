<?php

declare(strict_types=1);

use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Handlers\Stream as AnthropicStream;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap;
use Prism\Prism\Providers\Gemini\Handlers\Structured as GeminiStructured;
use Prism\Prism\Providers\Gemini\Maps\ToolCallMap;
use Prism\Prism\Providers\Mistral\Handlers\Text as MistralText;
use Prism\Prism\Providers\Ollama\Handlers\Stream as OllamaStream;
use Prism\Prism\Providers\Ollama\Handlers\Text as OllamaText;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAIStream;
use Prism\Prism\Support\ReplayableMessages;
use Symfony\Component\Process\Process;

/*
 * A class of an application that overrides a method of Prism has to declare it
 * with its present parameters and return type. PHP refuses any other form when
 * it loads the class. Each class is loaded in a process of its own, because
 * such an error cannot be caught.
 */

/** Loads one class and says how that ended. Runs no method of it. */
function overriddenLoad(string $class, string $method): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'prism-class-');
    file_put_contents($file, '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'.<<<PHP

        use Illuminate\Http\Client\Response as ClientResponse;
        use Prism\Prism\Enums\FinishReason;
        use Prism\Prism\Exceptions\{PrismException, PrismMalformedToolCallArguments};
        use Prism\Prism\Streaming\Events\StreamEndEvent;
        use Prism\Prism\Structured\{Request as StructuredRequest, Response as StructuredResponse};
        use Prism\Prism\Text\Request as TextRequest;
        use Prism\Prism\ValueObjects\Messages\AssistantMessage;

        {$class}
            {$method} { throw new LogicException('not called'); }
        }
        echo 'LOADED';
        PHP);

    try {
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', $file]);
        $process->setTimeout(30)->run();
        $output = $process->getOutput();

        return match (true) {
            $process->isSuccessful() && str_ends_with($output, 'LOADED') => 'loaded',
            ! $process->isSuccessful() && str_contains($output, 'must be compatible with') => 'refused by PHP',
            default => "exit {$process->getExitCode()}: {$output}{$process->getErrorOutput()}",
        };
    } finally {
        @unlink($file);
    }
}

it('lets PHP load an override with the present form of its method, and no other', function (string $parent, string $present, string $other): void {
    $class = "class OfAnApplication extends \\{$parent} {";

    expect([overriddenLoad($class, $present), overriddenLoad($class, $other)])->toBe(['loaded', 'refused by PHP']);
})->with([
    'a required parameter, stream' => [OpenAIStream::class, 'protected function mapTerminalFinishReason(array $response, bool $completed): FinishReason', 'protected function mapTerminalFinishReason(array $response): FinishReason'],
    'a required parameter, structured' => [GeminiStructured::class, 'protected function handleToolCalls(array $data, StructuredRequest $request, array $toolCalls): StructuredResponse', 'protected function handleToolCalls(array $data, StructuredRequest $request): StructuredResponse'],
    'a return type' => [AnthropicStream::class, 'protected function handleMessageStop(array $event): Generator', 'protected function handleMessageStop(array $event): ?StreamEndEvent'],
    'a narrower return type' => [PrismException::class, 'public static function malformedToolCallArguments(string $toolName, Throwable $previous): PrismMalformedToolCallArguments', 'public static function malformedToolCallArguments(string $toolName, Throwable $previous): PrismException'],
    'an optional parameter, text' => [MistralText::class, 'protected function addStep(array $data, TextRequest $request, ClientResponse $clientResponse, array $toolResults = [], ?array $toolCalls = null): void', 'protected function addStep(array $data, TextRequest $request, ClientResponse $clientResponse, array $toolResults = []): void'],
    'an optional parameter, structured' => [GeminiStructured::class, 'protected function addStep(array $data, StructuredRequest $request, FinishReason $finishReason, array $toolResults = [], ?array $toolCalls = null): void', 'protected function addStep(array $data, StructuredRequest $request, FinishReason $finishReason, array $toolResults = []): void'],
    'an optional parameter, stream' => [OllamaStream::class, 'protected function extractToolCalls(array $data, array $toolCalls, array $history = []): array', 'protected function extractToolCalls(array $data, array $toolCalls): array'],
    'an optional parameter, the calls of a reply' => [OllamaText::class, 'protected function mapToolCalls(array $toolCalls, array $history = []): array', 'protected function mapToolCalls(array $toolCalls): array'],
    'an optional parameter, a map of messages' => [MessageMap::class, 'protected static function mapAssistantMessage(AssistantMessage $message, array $answered = []): array', 'protected static function mapAssistantMessage(AssistantMessage $message): array'],
    'an optional parameter, a map of calls' => [ToolCallMap::class, 'public static function map(array $toolCalls, array $history = []): array', 'public static function map(array $toolCalls): array'],
    'optional parameters, the messages sent' => [ReplayableMessages::class, 'public static function of(array $messages, string $pairing = "", bool $continuesStoredResponse = false, bool $userTurnClosesStep = false, bool $callIdsPerResponse = false): array', 'public static function of(array $messages): array'],
    'an optional parameter, the tool runner of a handler' => [MistralText::class, 'protected function callTools(array $tools, array $toolCalls, StructuredRequest|TextRequest|null $request = null): array', 'protected function callTools(array $tools, array $toolCalls): array'],
]);

it('lets PHP load a class that uses the trait itself with either form of the method', function (string $method): void {
    expect(overriddenLoad('class OfAnApplication { use \\'.CallsTools::class.';', $method))->toBe('loaded');
})->with([
    'the present form' => ['protected function callTools(array $tools, array $toolCalls, StructuredRequest|TextRequest|null $request = null): array'],
    'fewer parameters' => ['protected function callTools(array $tools, array $toolCalls): array'],
]);
