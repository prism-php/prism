<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\Azure\Handlers\Stream;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * The Azure v1 native stream sends the api-key header with PHP's own http
 * stream, which follows redirects unless told not to, and re-sends the
 * request headers to wherever a redirect points. This drives the handler
 * against two loopback listeners: the configured endpoint answers a 302 to
 * the second, and the second must receive no request at all.
 *
 * Network guard, from the first line: the native stream bypasses
 * Http::fake(), so https is replaced by a wrapper that refuses everything,
 * the HTTP client may reach only loopback, and the only URLs the handler is
 * given are 127.0.0.1 listeners this test starts.
 */

beforeEach(function (): void {
    expect(stream_wrapper_unregister('https'))->toBeTrue();
    expect(stream_wrapper_register('https', RefuseEveryHttpsStream::class))->toBeTrue();
    Http::preventStrayRequests();
    Http::allowStrayRequests(['http://127.0.0.1*']);
});

afterEach(function (): void {
    stream_wrapper_restore('https');
});

/** Refuses every https open: nothing in this file may leave the machine. */
class RefuseEveryHttpsStream
{
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        throw new LogicException('Network guard: https is refused in this test ('.parse_url($path, PHP_URL_HOST).').');
    }
}

/**
 * A loopback listener in $mode; $targetPort for `redirectto`.
 *
 * @return array{url: string, port: int, folder: string, stop: Closure(): void}
 */
function startCredentialListener(string $mode, ?int $targetPort = null): array
{
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-deadline-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $command = [PHP_BINARY, __DIR__.'/../Fixtures/stream-deadline-server.php', $folder, $mode];

    if ($targetPort !== null) {
        $command[] = (string) $targetPort;
    }

    $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    $readyAt = microtime(true) + 10;
    while (! is_file($folder.'/ready.json') && microtime(true) < $readyAt) {
        usleep(20_000);
    }
    $url = json_decode((string) file_get_contents($folder.'/ready.json'), true, flags: JSON_THROW_ON_ERROR)['url'];
    expect($url)->toStartWith('http://127.0.0.1:');

    return [
        'url' => $url,
        'port' => (int) parse_url((string) $url, PHP_URL_PORT),
        'folder' => $folder,
        'stop' => function () use ($process, $folder): void {
            proc_terminate($process);
            proc_close($process);
            @unlink($folder.'/ready.json');
            @unlink($folder.'/request.txt');
            @rmdir($folder);
        },
    ];
}

it('does not carry the Azure api-key across a redirect from the v1 endpoint', function (): void {
    config()->set('prism.stream_deadline', 5);
    $elsewhere = startCredentialListener('record');
    $endpoint = startCredentialListener('redirectto', $elsewhere['port']);
    $reporting = error_reporting(E_ALL & ~E_WARNING);

    try {
        $base = 'http://127.0.0.1:'.$endpoint['port'].'/openai/v1';
        expect($base)->toStartWith('http://127.0.0.1:');

        $handler = new Stream(Http::baseUrl($base), new Azure($base, 'redirect-test-key', 'v1'));

        try {
            foreach ($handler->handle(new Request(model: 'owned', messages: [new UserMessage('hi')])) as $event) {
                // Drain.
            }
        } catch (Throwable) {
            // How the handler reports a 302 is not this test's concern.
        }

        // The configured endpoint got the key (the control: the header is sent)...
        $toEndpoint = (string) @file_get_contents($endpoint['folder'].'/request.txt');
        // ...and the redirect target got nothing at all.
        $toElsewhere = is_file($elsewhere['folder'].'/request.txt')
            ? (string) file_get_contents($elsewhere['folder'].'/request.txt')
            : null;
    } finally {
        error_reporting($reporting);
        ($endpoint['stop'])();
        ($elsewhere['stop'])();
    }

    expect($toEndpoint)->toContain('api-key: redirect-test-key')
        ->and($toElsewhere)->toBeNull($toElsewhere === null ? '' : 'the redirect target received: '.strtok($toElsewhere, "\r\n"));
});
