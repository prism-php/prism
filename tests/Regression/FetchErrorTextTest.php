<?php

declare(strict_types=1);

use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Media\Image;

// An error about a URL that could not be fetched holds no part of the URL, in
// its text, in an earlier error, in its properties or in its trace. The
// connections are real ones to a closed local port, or errors as the HTTP
// library throws them.

function fetchErrorSecretsIn(Throwable $error): array
{
    $holds = [];
    $parts = [
        'message' => $error->getMessage(),
        'previous' => $error->getPrevious() instanceof Throwable ? $error->getPrevious()::class.' DUMMY' : '',
        'properties' => print_r(array_filter(get_object_vars($error), fn (mixed $value): bool => $value !== null), true),
        'trace text' => $error->getTraceAsString(),
        'trace arguments' => print_r(array_map(
            fn (array $frame): array => array_filter($frame['args'] ?? [], is_scalar(...)),
            $error->getTrace(),
        ), true),
    ];

    foreach ($parts as $part => $text) {
        if (str_contains($text, 'DUMMY')) {
            $holds[] = $part;
        }
    }

    return $holds;
}

/** @param  class-string  $class */
function fetchErrorExpect(?Throwable $error, string $class, string $text): void
{
    $seen = $error instanceof Throwable
        ? ['class' => $error::class, 'message' => $error->getMessage(), 'holds' => fetchErrorSecretsIn($error)]
        : null;

    expect($seen)->toBe(['class' => $class, 'message' => $text, 'holds' => []], (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
}

it('says that a media url could not be fetched without quoting it', function (string $case, string $number, string $class): void {
    // Looked up here, so that no argument of this row holds the url.
    [$url, $fake] = [
        'no connection' => ['http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/a.png?sig=DUMMYSIG', null],
        'a url the library cannot read' => ['http://DUMMYUSER:DUMMYPASS@127.0.0.1:99999999/a.png?sig=DUMMYSIG', null],
        'a timeout' => ['https://example.test/a.png?sig=DUMMYSIG', Http::failedConnection('cURL error 28: Operation timed out for https://example.test/a.png?sig=DUMMYSIG')],
        'too many redirects' => ['https://example.test/a.png?sig=DUMMYSIG', fn (Request $request) => throw new TooManyRedirectsException('Will not follow more than 5 redirects', $request->toPsrRequest(), new Response(302, ['Location' => 'https://example.test/b.png?sig=DUMMYSIG']))],
    ][$case];
    $fake instanceof Closure ? Http::fake($fake) : Http::allowStrayRequests();
    $image = Image::fromUrl($url);
    $error = null;

    try {
        $image->fetchUrlContent();
    } catch (Throwable $thrown) {
        $error = $thrown;
    }

    fetchErrorExpect($error, $class, "The media URL could not be fetched{$number}.");
})->with([
    ['no connection', ' (cURL error 7)', ConnectionException::class],
    ['a url the library cannot read', '', PrismException::class],
    ['a timeout', ' (cURL error 28)', ConnectionException::class],
    ['too many redirects', '', ConnectionException::class],
]);

it('says that the azure v1 stream could not be opened without quoting its url', function (): void {
    config()->set('prism.providers.azure', [
        'url' => 'http://DUMMYUSER:DUMMYPASS@127.0.0.1:9/openai/v1', 'api_key' => 'DUMMYKEY', 'api_version' => 'v1', 'deployment_name' => 'm',
    ]);
    $error = null;

    try {
        iterator_to_array(Prism::text()->using('azure', 'm')->withPrompt('go')->asStream(), false);
    } catch (Throwable $thrown) {
        $error = $thrown;
    }

    fetchErrorExpect($error, PrismException::class, 'The Azure v1 stream could not be opened.');
});
