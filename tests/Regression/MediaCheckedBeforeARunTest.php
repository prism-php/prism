<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * A provider takes some kinds of an image or a document and not others. One
 * it does not take is refused before an approved tool runs. The check reads
 * what kind it is, and the request holds the application's own object.
 */
const MEDIA_PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

/** @return array{refused: bool, text: string, ran: int, bodies: list<string>} */
function mediaResumed(string $provider, bool $stream, Image|Document $media): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.azure.url', 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');
    $bodies = [];
    $runs = 0;
    $text = '';
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = (string) $request->body();

        // The first request ends it: what comes after is not read here.
        return Http::response(['error' => ['message' => 'STOP HERE']], 400);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->requiresApproval()->using(function (string $to) use (&$runs): string {
        $runs++;

        return "PAID {$to}";
    });
    $pending = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(2)->withMessages([
        new UserMessage('GO', [$media]),
        new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'Bob'])], [], [new ToolApprovalRequest('apr_1', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);

    try {
        $stream ? iterator_count($pending->asStream()) : $pending->asText();
    } catch (Throwable $e) {
        $text = $e->getMessage();
    }

    return ['refused' => $bodies === [], 'text' => $text, 'ran' => $runs, 'bodies' => $bodies];
}

dataset('media ways', ['whole' => [false], 'streamed' => [true]]);

it('refuses a kind the provider does not take before an approved tool runs', function (string $provider, Closure $media, bool $stream): void {
    $one = $media();
    $before = serialize($one);
    $sent = mediaResumed($provider, $stream, $one);

    expect([$sent['ran'], $sent['bodies']])->toBe([0, []])
        ->and(strtolower($sent['text']))->toContain('provider')
        ->and(serialize($one))->toBe($before);
})->with([
    'gemini, an image by address' => ['gemini', fn (): Image => Image::fromUrl('https://media.example.test/a.png')],
    'gemini, a document by address' => ['gemini', fn (): Document => Document::fromUrl('https://media.example.test/a.pdf')],
    'vertex, an image by address' => ['vertex', fn (): Image => Image::fromUrl('https://media.example.test/a.png')],
    'ollama, an image by address' => ['ollama', fn (): Image => Image::fromUrl('https://media.example.test/a.png')],
    'mistral, a document by its bytes' => ['mistral', fn (): Document => Document::fromBase64(base64_encode('PAPER'), 'application/pdf')],
    'z, an image by its bytes' => ['z', fn (): Image => Image::fromBase64(MEDIA_PIXEL, 'image/png')],
    'openrouter, a document by file id' => ['openrouter', fn (): Document => Document::fromFileId('file_1')],
    'requesty, a document in pieces' => ['requesty', fn (): Document => Document::fromChunks(['ONE'])],
    'azure, an image by file id' => ['azure', fn (): Image => Image::fromFileId('file_1')],
    'groq, an image by file id' => ['groq', fn (): Image => Image::fromFileId('file_1')],
    'deepseek, an image by file id' => ['deepseek', fn (): Image => Image::fromFileId('file_1')],
    'qwen, an image by file id' => ['qwen', fn (): Image => Image::fromFileId('file_1')],
    'xai, an image by file id' => ['xai', fn (): Image => Image::fromFileId('file_1')],
    'openai, a document in pieces' => ['openai', fn (): Document => Document::fromChunks(['ONE'])],
    'anthropic, an image that holds nothing' => ['anthropic', fn (): Image => new Image],
])->with('media ways');

it('runs the approved tool once and sends a kind the provider takes', function (string $provider, Closure $media, string $holds, bool $stream): void {
    $sent = mediaResumed($provider, $stream, $media());

    expect([$sent['ran'], count($sent['bodies'])])->toBe([1, 1])
        ->and(str_replace('\/', '/', $sent['bodies'][0]))->toContain($holds)
        ->and($sent['bodies'][0])->toContain('PAID Bob');
})->with([
    'gemini, an image by its bytes' => ['gemini', fn (): Image => Image::fromBase64(MEDIA_PIXEL, 'image/png'), MEDIA_PIXEL],
    'gemini, an image by its bytes without a mime type' => ['gemini', fn (): Image => Image::fromBase64(MEDIA_PIXEL), 'image/png'],
    'gemini, a stored file' => ['gemini', fn (): Document => Document::fromUrl('https://generativelanguage.googleapis.com/v1beta/files/abc'), 'files/abc'],
    'vertex, an image by its bytes' => ['vertex', fn (): Image => Image::fromRawContent(base64_decode(MEDIA_PIXEL), 'image/png'), MEDIA_PIXEL],
    'ollama, an image by its bytes' => ['ollama', fn (): Image => Image::fromBase64(MEDIA_PIXEL, 'image/png'), MEDIA_PIXEL],
    'mistral, a document by address' => ['mistral', fn (): Document => Document::fromUrl('https://media.example.test/a.pdf'), 'https://media.example.test/a.pdf'],
    'z, an image by address' => ['z', fn (): Image => Image::fromUrl('https://media.example.test/a.png'), 'https://media.example.test/a.png'],
    'openrouter, a document by address' => ['openrouter', fn (): Document => Document::fromUrl('https://media.example.test/a.pdf'), 'https://media.example.test/a.pdf'],
    'openai, an image by file id' => ['openai', fn (): Image => Image::fromFileId('file_1'), 'file_1'],
    'openai, a document by its bytes' => ['openai', fn (): Document => Document::fromBase64(base64_encode('PAPER'), 'application/pdf', 'T'), base64_encode('PAPER')],
    'anthropic, a document of text' => ['anthropic', fn (): Document => Document::fromText('PAPER'), 'PAPER'],
    'anthropic, a document in pieces' => ['anthropic', fn (): Document => Document::fromChunks(['ONE']), 'ONE'],
])->with('media ways');
