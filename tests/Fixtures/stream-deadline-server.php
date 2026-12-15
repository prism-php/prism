<?php

declare(strict_types=1);

// Synthetic streamed HTTP responses on a loopback port, for the stream
// deadline tests against the real HTTP handler. No provider, account or
// external address. Modes:
//   stall    - headers and one line, then silence;
//   trickle  - a keep-alive comment line every 50 ms;
//   silent   - reads the request and never answers;
//   redirect - /stream and /hop1 each answer a same-origin 302 after 0.4 s,
//              to /hop1 and then /hop2; /hop2 trickles;
//   trickleheaders - a status line, then one header line every 50 ms,
//              never ending the headers;
//   ok       - a 200 with a short body;
//   redirectprivate - a 302 to a private address (10.0.0.1), with a query;
//   redirectendless - /stream is a 302 to /final with an endless body; /final
//              answers "final body";
//   biglength - a 200 declaring a Content-Length of 1 GB, a few bytes of
//              body, then silence;
//   gzipbomb - a 200 with a small gzip body that inflates to 4 MiB;
//   record   - writes the request it receives to request.txt in the folder
//              and answers a 200 with an empty body;
//   redirectto - writes the request to request.txt, then answers a 302 to
//              the loopback port given as the third argument;
//   status300, status305 - /stream answers that status with a Location of
//              /final and an endless body, writing hop-closed.txt in the
//              folder once the client closes it; /final trickles.
// It gives up after 20 seconds, so it never outlives a test run.
$folder = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$targetPort = $argv[3] ?? '';
if (! is_dir($folder) || dirname((string) realpath($folder)) !== realpath(sys_get_temp_dir()) || ! str_starts_with(basename($folder), 'prism-deadline-') || ! in_array($mode, ['stall', 'trickle', 'silent', 'redirect', 'status300', 'status305', 'trickleheaders', 'biglength', 'redirectprivate', 'redirectendless', 'gzipbomb', 'record', 'redirectto', 'ok'], true)) {
    exit(2);
}
// Only ever another loopback port.
if ($mode === 'redirectto' && (preg_match('/^[1-9]\d{0,4}$/', $targetPort) !== 1 || (int) $targetPort > 65535)) {
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(3);
}
file_put_contents($folder.'/ready.tmp', json_encode(['url' => 'http://'.stream_socket_get_name($server, false).'/stream'], JSON_THROW_ON_ERROR));
rename($folder.'/ready.tmp', $folder.'/ready.json');

$giveUpAt = microtime(true) + 20;

$trickle = static function ($connection) use ($giveUpAt): void {
    while (microtime(true) < $giveUpAt && @fwrite($connection, ": ping\n") === 7) {
        usleep(50_000);
    }
};

$idle = static function () use ($giveUpAt): void {
    while (microtime(true) < $giveUpAt) {
        usleep(100_000);
    }
};

while (microtime(true) < $giveUpAt) {
    $connection = @stream_socket_accept($server, max(0.1, $giveUpAt - microtime(true)));
    if ($connection === false) {
        break;
    }
    stream_set_timeout($connection, 10);
    $headers = '';
    while (! str_ends_with($headers, "\r\n\r\n") && strlen($headers) < 8192 && ! feof($connection)) {
        $headers .= fread($connection, 1);
    }
    $path = preg_match('#^[A-Z]+ (\S+)#', $headers, $matches) === 1 ? $matches[1] : '';

    $stream = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n";

    if ($mode === 'record' || $mode === 'redirectto') {
        file_put_contents($folder.'/request.txt', $headers);
    }

    if ($mode === 'record') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    } elseif ($mode === 'redirectto') {
        @fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$targetPort}/openai/v1/chat/completions\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    } elseif ($mode === 'ok') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
    } elseif ($mode === 'redirectprivate') {
        // A redirect to a private address; a guarded fetch must not follow it.
        @fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: http://10.0.0.1/inside?sig=secret-target\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    } elseif ($mode === 'redirectendless' && $path === '/stream') {
        // A 302 whose body never ends; the client must not wait for it.
        @fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\n");
        while (microtime(true) < $giveUpAt && @fwrite($connection, str_repeat('x', 8192)) !== false) {
            usleep(1_000);
        }
        fclose($connection);

        continue;
    } elseif ($mode === 'redirectendless') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 10\r\nConnection: close\r\n\r\nfinal body");
    } elseif ($mode === 'gzipbomb') {
        // Small on the wire, 4 MiB once decoded: only the decoded size is the
        // size a byte cap can mean.
        $body = (string) gzencode(str_repeat("\0", 4 * 1024 * 1024));
        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nContent-Encoding: gzip\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    } elseif ($mode === 'biglength') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nContent-Length: 1000000000\r\nConnection: close\r\n\r\nshort");
        $idle();
    } elseif ($mode === 'trickleheaders') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\n");
        while (microtime(true) < $giveUpAt && @fwrite($connection, "X-Pad: a\r\n") !== false) {
            usleep(50_000);
        }
    } elseif ($mode === 'silent') {
        $idle();
    } elseif ($mode === 'stall') {
        @fwrite($connection, $stream.": hello\n");
        $idle();
    } elseif ($mode === 'trickle') {
        @fwrite($connection, $stream);
        $trickle($connection);
    } elseif (($mode === 'status300' || $mode === 'status305') && $path === '/stream') {
        $status = $mode === 'status300' ? '300 Multiple Choices' : '305 Use Proxy';
        @fwrite($connection, "HTTP/1.1 {$status}\r\nLocation: /final\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\n");
        // Blocks once the client stops reading; fails once it closes.
        while (microtime(true) < $giveUpAt && @fwrite($connection, str_repeat('x', 8192)) !== false) {
            usleep(1_000);
        }
        file_put_contents($folder.'/hop-closed.txt', 'closed');
        fclose($connection);

        continue;
    } elseif ($mode === 'redirect' && ($path === '/stream' || $path === '/hop1')) {
        usleep(400_000);
        $next = $path === '/stream' ? '/hop1' : '/hop2';
        @fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: {$next}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);

        continue;
    } else {
        @fwrite($connection, $stream);
        $trickle($connection);
    }

    fclose($connection);
    break;
}

fclose($server);
