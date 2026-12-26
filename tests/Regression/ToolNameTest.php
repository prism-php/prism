<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Tool as PrismTool;

// A tool is offered under its name, and a call reaches it by that name. A
// tool cannot be given an empty name, or one of invisible characters only:
// that is a programming error, raised where the name is given, before any
// request. Any other name is kept exactly as written.

it('refuses to name a tool with an empty or invisible name', function (string $name): void {
    expect(fn (): PrismTool => Tool::as($name))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'a space' => [' '],
    'a zero-width space' => ["\u{200B}"],
    'invisible characters only' => ["\u{FEFF}\u{200B}\t\u{3000}"],
]);

it('refuses to register a tool that was never given a name, and sends nothing', function (): void {
    config()->set('prism.providers.openai.api_key', 'k');
    Http::fake();
    $unnamed = new class extends PrismTool {};
    $unnamed->for('t')->using(fn (): string => 'ok');

    expect(fn (): mixed => Prism::text()->using('openai', 'm')->withTools([$unnamed])->withPrompt('go')->asText())
        ->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('keeps a visible name exactly as written, and offers the tool under it', function (string $name): void {
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::fake(['*' => Http::response(['id' => 'c', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]])]);
    $tool = Tool::as($name)->for('t')->using(fn (): string => 'ok');

    Prism::text()->using('openai', 'm')->withTools([$tool])->withPrompt('go')->asText();

    expect($tool->name())->toBe($name)
        ->and(json_decode((string) Http::recorded()[0][0]->body(), true)['tools'][0]['function']['name'])->toBe($name);
})->with([
    'a plain name' => ['lookup'],
    'a padded name' => [' lookup '],
    'a Mongolian vowel separator' => ["\u{180E}"],
    'a word joiner, outside the invisible set' => ["\u{2060}"],
]);
