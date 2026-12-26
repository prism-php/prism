<?php

namespace Prism\Prism\ValueObjects\Media;

use finfo;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Prism\Prism\Concerns\CopiesWithProviderOptions;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\BoundedSink;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\Support\PublicUrl;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * @implements Arrayable<string, mixed>
 */
class Media implements Arrayable
{
    /** Guzzle's curl handler, named by string: the package does not depend on Guzzle directly. */
    protected const CURL_HANDLER = CurlHandler::class;

    /**
     * Guzzle 8's curl capability check, named by string: it does not exist on
     * Guzzle 7, which the package also supports.
     */
    protected const CURL_VERSION = 'GuzzleHttp\\Handler\\CurlVersion';

    /** @var array{allowLoopback?: bool, idleLimitSeconds?: int, clientTimeout?: int, curlAvailable?: bool} */
    private static array $testSeams = [];

    use CopiesWithProviderOptions;
    use HasProviderOptions;

    /**
     * What this media IS, written into the stored form under `kind`.
     *
     * Each concrete type overrides it — `image`, `audio`, `video`, `document` —
     * with the same key and values both ports store. Null only for a bare
     * `Media`, which is none of the four.
     */
    public const KIND = null;

    protected ?string $fileId = null;

    protected ?string $localPath = null;

    protected ?string $storagePath = null;

    protected ?string $rawContent = null;

    protected ?string $filename = null;

    public function __construct(
        public ?string $url = null,
        public ?string $base64 = null,
        public ?string $mimeType = null) {}

    public static function fromFileId(string $fileId): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;
        $instance->fileId = $fileId;

        return $instance;
    }

    /**
     * @deprecated Use `fromLocalPath()` instead.
     */
    public static function fromPath(string $path): static
    {
        return self::fromLocalPath($path);
    }

    public static function fromLocalPath(string $path, ?string $mimeType = null): static
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("$path is not a file");
        }

        // Not `?: ''` — a file holding just "0" is falsy but not empty.
        $content = file_get_contents($path);

        if ($content === false || $content === '') {
            throw new InvalidArgumentException("$path is empty");
        }

        if (! $mimeType && ! ($mimeType = File::mimeType($path))) {
            throw new InvalidArgumentException("Could not determine mime type for {$path}");
        }

        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->localPath = $path;
        $instance->rawContent = $content;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromStoragePath(string $path, ?string $diskName = null): static
    {
        /** @var FilesystemAdapter */
        $disk = Storage::disk($diskName);

        $diskName ??= 'default';

        if (! $disk->exists($path)) {
            throw new InvalidArgumentException("$path does not exist on the '$diskName' disk");
        }

        $content = $disk->get($path);

        if (! $content) {
            throw new InvalidArgumentException("$path on the '$diskName' disk is empty.");
        }

        $mimeType = $disk->mimeType($path);

        if (! $mimeType) {
            throw new InvalidArgumentException("Could not determine mime type for {$path} on the '$diskName' disk");
        }

        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->storagePath = $path;
        $instance->rawContent = $content;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromUrl(string $url, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->url = $url;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromRawContent(string $rawContent, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->rawContent = $rawContent;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromBase64(string $base64, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->base64 = $base64;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public function as(string $name): self
    {
        $this->filename = $name;

        return $this;
    }

    public function filename(): ?string
    {
        return $this->filename;
    }

    public function isFileId(): bool
    {
        return $this->fileId !== null;
    }

    public function isFile(): bool
    {
        return $this->localPath !== null || $this->storagePath !== null;
    }

    public function isUrl(): bool
    {
        return $this->url !== null;
    }

    /**
     * Are the bytes ALREADY IN HAND?
     *
     * This used to delegate to `hasRawContent()`, which answers a different
     * question — "can bytes be obtained" — and therefore returned true for a
     * URL that had never been fetched:
     *
     *     Audio::fromUrl('http://169.254.169.254/…')->hasBase64();  // was true
     *
     * The name states a fact about this object's contents, so it is the natural
     * predicate for a consumer deciding whether sending this media will cause
     * an outbound request. Every such consumer got the opposite of what they
     * asked, silently: the guard passed, the request was built, the fetch
     * happened. A downstream SSRF guard written this way does nothing at all.
     *
     * `fromLocalPath()` and `fromStoragePath()` still answer TRUE, and that is
     * correct rather than an exception — both read the file at construction, so
     * by the time anyone asks, the bytes really are held here.
     *
     * Ask `hasRawContent()` when you meant "can this be resolved". Both ports
     * already spell this the strict way; the reference was the odd one out.
     */
    public function hasBase64(): bool
    {
        return $this->base64 !== null || $this->rawContent !== null;
    }

    public function hasMimeType(): bool
    {
        return $this->mimeType !== null;
    }

    /**
     * Can this payload produce its bytes WITHOUT a network request?
     *
     * A URL used to answer true here, because reading its bytes fetched it.
     * That fetch is gone (see {@see self::rawContent()}), so a URL on its own
     * no longer has content this object can produce — call
     * {@see self::fetchUrlContent()} first if you mean to resolve it.
     *
     * A local or storage path still answers true: both read the file at
     * construction, so the bytes are already held.
     */
    public function hasRawContent(): bool
    {
        if ($this->base64 !== null) {
            return true;
        }
        if ($this->rawContent !== null) {
            return true;
        }

        return $this->isFile();
    }

    public function hasUrl(): bool
    {
        return $this->url !== null;
    }

    public function fileId(): ?string
    {
        return $this->fileId;
    }

    public function localPath(): ?string
    {
        return $this->localPath;
    }

    public function storagePath(): ?string
    {
        return $this->storagePath;
    }

    public function url(): ?string
    {
        return $this->url;
    }

    /**
     * The payload's bytes, or null when they are not already obtainable.
     *
     * READING THIS NEVER MAKES A NETWORK REQUEST. It used to: a URL payload
     * fetched itself here, through a bare `Http::get()` with no host allow-list,
     * no private-address check and redirects followed. And Prism reads media
     * bytes on ordinary provider calls, so an application that built
     * `fromUrl()` from request input and sent it to a provider that inlines
     * media had this process fetch whatever URL it named — a cloud metadata
     * endpoint included. Verified, not supposed.
     *
     * Both ports already refused to do this, and said why in their own words:
     * reading a property must never perform an outbound request. The reference
     * was the outlier and now agrees with them.
     *
     * To resolve a URL, call {@see self::fetchUrlContent()} — explicitly, with a
     * URL you have decided to trust. That call is unguarded in all three
     * languages, deliberately visible rather than implicit.
     *
     * Removing the URL branch also fixed an ordering defect: a payload carrying
     * BOTH a url and base64 used to fetch the url and ignore the bytes it
     * already held.
     */
    public function rawContent(): ?string
    {
        if ($this->rawContent !== null && $this->rawContent !== '') {
            return $this->rawContent;
        }
        if ($this->localPath) {
            // Not `?: null` — "0" is falsy but is real file content.
            $content = file_get_contents($this->localPath);

            $this->rawContent = $content === false ? null : $content;
        } elseif ($this->storagePath) {
            $this->rawContent = Storage::get($this->storagePath);
        } elseif ($this->base64 !== null) {
            $this->rawContent = base64_decode($this->base64);
        }

        return $this->rawContent;
    }

    /**
     * The payload as base64, or null when there are no bytes to encode.
     *
     * Null for a URL-only payload rather than `''`. It used to fetch the URL and
     * encode the result; with no fetch, encoding `(string) null` would cache and
     * return an empty string, which a provider mapper sends as an empty image
     * rather than failing. Null is what both ports return, and it is the value a
     * caller can actually branch on.
     */
    public function base64(): ?string
    {
        if ($this->base64 !== null && $this->base64 !== '') {
            return $this->base64;
        }

        $content = $this->rawContent();

        if ($content === null) {
            return null;
        }

        return $this->base64 = base64_encode($content);
    }

    /**
     * A copy with the same kind, address, file id, options and mime type, and a
     * placeholder for its bytes: what a map needs to say whether it takes this
     * media, and nothing it would encode or send. This object is not changed.
     *
     * @internal
     */
    public function withoutBytes(): static
    {
        $copy = clone $this;
        // Read while the bytes are there: an unknown type is found in them.
        $copy->mimeType();

        if (($copy->rawContent ?? '') !== '') {
            $copy->rawContent = '.';
        }

        if (($copy->base64 ?? '') !== '') {
            $copy->base64 = base64_encode('.');
        }

        return $copy;
    }

    public function mimeType(): ?string
    {
        if ($this->mimeType === null && $content = $this->rawContent()) {
            $this->mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: null;
        }

        $this->mimeType = match ($this->mimeType) {
            'audio/x-wav', 'audio/wave', 'audio/x-pn-wav', 'audio/vnd.wave' => 'audio/wav',
            default => $this->mimeType,
        };

        return $this->mimeType;
    }

    /**
     * @return resource
     */
    public function resource()
    {
        if ($this->localPath) {
            $resource = fopen($this->localPath, 'r');
            if ($resource === false) {
                throw new InvalidArgumentException("Cannot open file: {$this->localPath}");
            }

            return $resource;
        }

        if ($this->rawContent || $this->base64) {
            return $this->createStreamFromContent($this->rawContent());
        }

        // A URL is NOT fetched to make a stream. This path used to, and every
        // audio handler and OpenAI image edits reach it on an ordinary call —
        // so a request-derived `Audio::fromUrl()` had this process fetch the
        // URL. Refused with the explicit alternative named, because a caller
        // who meant to resolve a trusted URL needs to know how.
        if ($this->url !== null) {
            throw new InvalidArgumentException(
                'Media built from a URL has no bytes to stream, and Prism no longer fetches a URL implicitly. '
                .'Call fetchUrlContent() first, with a URL you have decided to trust — reading media bytes used '
                .'to fetch them automatically, which made any request-derived URL a server-side fetch.'
            );
        }

        throw new InvalidArgumentException('Cannot create resource from media');
    }

    /**
     * Resolve a URL payload's bytes. EXPLICIT, and the only thing that does.
     *
     * Nothing in Prism calls this for you any more. That is the point: reading
     * media bytes used to call it implicitly, which turned a request-derived URL
     * into a server-side fetch on ordinary provider calls.
     *
     * **This method is unguarded** — no host allow-list, no private-address
     * check — exactly as the TypeScript and Python ports' explicit fetch is.
     * Calling it with a URL taken from user input is still a server-side
     * request forgery; the difference is that it is now a line you wrote rather
     * than a side effect of reading a property. Validate the URL first.
     *
     * Returns the payload so the call reads as a step: `$image->fetchUrlContent()`.
     */
    public function fetchUrlContent(): static
    {
        if (! $this->url) {
            return $this;
        }

        try {
            /** @var Response */
            $response = Http::get($this->url);
            $content = $response->body();
        } catch (ConnectionException|GuzzleException|InvalidArgumentException $failure) {
            // The new error has no previous one and names no part of the URL.
            // Only the number cURL gives is kept.
            $text = preg_match('/^cURL error (\d{1,3}):/', $failure->getMessage(), $matches) === 1
                ? sprintf('The media URL could not be fetched (cURL error %d).', (int) $matches[1])
                : 'The media URL could not be fetched.';

            throw $failure instanceof ConnectionException ? new ConnectionException($text) : new PrismException($text);
        }

        $this->refuseErrorStatus($response);

        if (! $content) {
            throw new InvalidArgumentException('The media URL returned no content.');
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);

        if (! $mimeType) {
            throw new InvalidArgumentException('The mime type of the media could not be determined.');
        }

        $this->rawContent = $content;

        return $this;
    }

    /**
     * Fetch the URL, but only if it reaches somewhere the public internet can.
     *
     * FOR A URL YOU DO NOT TRUST -- one from a request, or from model output.
     * `fetchUrlContent()` is unguarded by design and stays that way; this is
     * the variant to reach for when the URL's origin is not yours, and the
     * migration that prompted it is the dangerous one: code that broke when
     * implicit fetching was removed gets an explicit fetch added wherever it
     * failed, often on exactly such a URL.
     *
     * Refused: a non-http scheme, a private, loopback or reserved address, a
     * NAME that resolves to one (the bypass an allow-list of URL strings
     * misses, since an attacker owns their own DNS), and -- the one worth
     * stating -- a REDIRECT into any of those. Redirects are followed by
     * default, so a public host answering `302 http://169.254.169.254/` would
     * defeat a guard that only checked the URL it was handed. Each hop is
     * checked before it is requested.
     *
     * NOT A SANDBOX. A name can resolve differently between the check and the
     * request, which only connection-level pinning closes. See
     * {@see PublicUrl}.
     *
     * BOUNDED. The URL is one the caller does not trust, so neither the size
     * nor the duration of its answer is the caller's to choose (G-90, G-422).
     * A public host can answer with gigabytes and take the worker's memory
     * with it. The body is written to a sink that stops the transfer past
     * `$maxBytes` (`media_too_large`), and a declared Content-Length over it
     * is refused when the headers arrive. The default, 32 MiB, is the largest
     * inline document the providers accept. Every request is bounded by the
     * stream deadline (`prism.stream_deadline`), in total, through curl, or by
     * the HTTP client's own timeout when that is stricter. With
     * the deadline off, the HTTP client's own timeout (Laravel's 30 seconds by
     * default) is the total bound, or 300 seconds when the client has none:
     * a fetch of an untrusted URL is never unbounded. curl still stops a
     * transfer under 1 byte a second for 30 seconds. Without ext-curl the fetch is refused
     * with a PrismException before any request: it cannot be bounded.
     *
     * @throws PrismUrlRefused when the URL, or a redirect from it, is not public, or the answer is over $maxBytes
     * @throws PrismStreamDeadlineExceededException when the fetch passes the stream deadline
     * @throws PrismException when the transfer fails for any other reason; the message names the URL without its query
     */
    public function fetchPublicUrlContent(int $maxRedirects = 5, int $maxBytes = 32 * 1024 * 1024): static
    {
        if (! $this->url) {
            return $this;
        }

        // Fail closed: only curl gives the fetch a total time bound,
        // including the wait for the response headers.
        if (! $this->curlAvailable()) {
            throw new PrismException('fetchPublicUrlContent() needs the curl PHP extension, with a libcurl Guzzle can use (7.34.0 or later with SSL on Guzzle 8, 7.21.2 or later on Guzzle 7): a fetch of an untrusted URL is refused unless it can be bounded in total, and only curl gives it that bound.');
        }

        $resolver = resolve(HostResolver::class);
        $url = $this->url;
        $response = null;

        // One stream deadline and one byte budget for the whole fetch, carried
        // across the hops.
        $startedAt = StreamDeadline::now();
        $spent = 0;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            try {
                $this->assertPublicUrl($url, $resolver);
            } catch (PrismUrlRefused $refused) {
                // A refusal on a LATER hop is a different finding from one on
                // the URL the caller passed: their input was fine and the
                // SERVER aimed them somewhere internal. A consumer seeing
                // `redirect_refused` has learned something about the host they
                // were given, not about their own input, so the two do not
                // share a code.
                throw $hop === 0 ? $refused : new PrismUrlRefused(
                    'redirect_refused',
                    parse_url($url, PHP_URL_HOST) === null || parse_url($url, PHP_URL_HOST) === false
                        ? 'The media URL redirected to an invalid URL.'
                        : 'The media URL redirected to a refused destination.',
                );
            }

            $response = $this->guardedRequest($url, $startedAt, $maxBytes - $spent, $spent);

            if (! $response->redirect()) {
                break;
            }

            $location = $response->header('Location');

            if ($location === '') {
                break;
            }

            // A redirect's body is discarded as it arrives (see
            // guardedRequest()); release whatever is left of this hop.
            $response->toPsrResponse()->getBody()->close();

            // A relative Location keeps the host it came from, which was just
            // checked; an absolute one is checked on the next pass.
            $url = str_contains($location, '://')
                ? $location
                : rtrim((string) preg_replace('#(?<!/)/[^/]*$#', '', $url), '/').'/'.ltrim($location, '/');

            if ($hop === $maxRedirects) {
                throw new PrismUrlRefused('too_many_redirects', 'The media URL redirected more than '.$maxRedirects.' times.');
            }
        }

        if ($response instanceof Response) {
            $this->refuseErrorStatus($response);
        }

        try {
            $content = $response instanceof Response ? $this->boundedBody($response, $maxBytes) : '';
        } catch (PrismStreamDeadlineExceededException $exception) {
            // Without the transport failure: it can name the URL, which may be signed.
            throw new PrismStreamDeadlineExceededException($exception->deadlineSeconds, $exception->elapsedSeconds);
        } catch (PrismUrlRefused $refused) {
            throw $refused;
        } catch (Throwable $failure) {
            // A read that failed after the deadline failed because of it.
            $this->enforceDeadline(StreamDeadline::fromOptions([], $startedAt));

            throw $failure;
        }

        if ($content === '' || $content === '0') {
            throw new InvalidArgumentException('The media URL returned no content.');
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);

        if (! $mimeType) {
            throw new InvalidArgumentException('The mime type of the media could not be determined.');
        }

        $this->rawContent = $content;
        $this->mimeType = $mimeType;

        return $this;
    }

    /**
     * The stored form: what a conversation is persisted as, and rebuilt from.
     *
     * The same keys and values as both ports' serialisation, pinned by the
     * `media-roundtrip` suite in prism-parity. Three things changed to get
     * there, and each was a defect rather than a style:
     *
     * - **The bytes are always here.** This used to write the `base64` FIELD,
     *   which is filled only when the media was built from base64 or something
     *   had since called `base64()`. So one object had two stored forms
     *   depending on what read it earlier, and a message saved before it was
     *   sent — a `fromRawContent()` image, a `Document::fromText()` — stored no
     *   content at all and could not be replayed. `base64()` is computed from
     *   bytes already held; it never makes a network request, so a URL-only
     *   payload still stores `null`.
     * - **No file paths.** `local_path` and `storage_path` recorded where the
     *   file lived on the machine that serialised it. Read back, that names a
     *   different file, or none, on any other host — and a temp upload path is
     *   reused. The bytes travel instead.
     * - **A `kind`.** An Image, an Audio and an untitled Document used to
     *   serialise identically, so anything rebuilding a message had to record
     *   the class separately or guess.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'kind' => static::KIND,
            'url' => $this->url,
            'base64' => $this->base64(),
            'mime_type' => $this->mimeType,
            'file_id' => $this->fileId,
            'filename' => $this->filename,
        ];
    }

    /**
     * Seams for Prism's own loopback tests of the guarded fetch: let
     * 127.0.0.1 past the address check, set the idle limit, a client
     * timeout, or report curl missing. Refused outside unit tests; null
     * clears them. The seams are process-wide and stay set until cleared, so a
     * test that sets them must clear them with null when it ends (an afterEach),
     * or a later test of the address check runs with loopback still allowed.
     *
     * @internal
     *
     * @param  array{allowLoopback?: bool, idleLimitSeconds?: int, clientTimeout?: int, curlAvailable?: bool}|null  $seams
     */
    public static function useTestSeams(?array $seams): void
    {
        if ($seams !== null && ! (function_exists('app') && app()->runningUnitTests())) {
            throw new LogicException('Media::useTestSeams() is a test seam and is refused outside unit tests.');
        }

        self::$testSeams = $seams ?? [];
    }

    /**
     * One request of a guarded fetch, bounded in TOTAL by the stream deadline
     * (G-422) and in size by `$maxBytes`.
     *
     * - The body is not streamed. It is written to a BoundedSink, which refuses
     *   a write past the cap or past the deadline, and a refused write stops
     *   the transfer at once.
     * - A declared Content-Length over the cap is refused when the headers
     *   arrive, before any body is written.
     * - With curl (the HTTP client's handler whenever ext-curl is loaded) the
     *   `timeout` is the time left of the deadline for the whole request,
     *   including the wait for the headers, and a transfer slower than 1 byte
     *   a second for the idle limit (30 seconds, or the time left if shorter)
     *   is stopped, with the deadline on or off.
     * - With the deadline off, the client's own `timeout` is the total bound,
     *   or 300 seconds when the client has none (see totalTimeout()).
     *   fetchPublicUrlContent() refuses to run without curl.
     * - A redirect's body is discarded as it arrives, so it neither counts
     *   against the cap nor delays the next hop; the hops share one byte budget
     *   through `$spent`.
     *
     * A failure that the deadline or the cap explains is reported as that. Any
     * other transport failure is reported as a PrismException without the
     * transport failure.
     *
     * @throws PrismUrlRefused
     * @throws PrismStreamDeadlineExceededException
     * @throws PrismException
     */
    final protected function guardedRequest(string $url, float $startedAt, int $maxBytes, int &$spent = 0): Response
    {
        $deadline = StreamDeadline::fromOptions([], $startedAt);
        $this->enforceDeadline($deadline);

        $sink = null;
        $id = null;
        $refusal = null;
        $declared = null;
        $redirect = null;

        try {
            [$sink, $id] = BoundedSink::open($maxBytes, $deadline);
            $options = [
                'sink' => $sink,
                'on_headers' => static function (ResponseInterface $response) use ($maxBytes, $id, &$declared, &$redirect): void {
                    // A redirect this fetch will follow: its body is never
                    // read, so the sink takes none of it and the transfer stops.
                    $status = $response->getStatusCode();

                    if ($status >= 300 && $status < 400 && $response->getHeaderLine('Location') !== '') {
                        $redirect = [$status, $response->getHeaderLine('Location')];
                        BoundedSink::discard($id);

                        return;
                    }

                    $length = $response->getHeaderLine('Content-Length');

                    if (preg_match('/^\d+$/', $length) === 1 && (int) $length > $maxBytes) {
                        $declared = $length;

                        throw new RuntimeException('The declared Content-Length is over the cap.');
                    }
                },
            ];
            $idle = $this->idleLimitSeconds();
            $client = $this->guardedClient();
            $configured = $client->getOptions()['timeout'] ?? null;
            $clientTimeout = is_numeric($configured) && (float) $configured > 0 ? (float) $configured : null;

            $remaining = null;

            if ($deadline instanceof StreamDeadline) {
                $remaining = max(StreamDeadline::MINIMUM_SECONDS, $deadline->seconds - $deadline->elapsed());
                $options['connect_timeout'] = min($remaining + 0.01, 10.0);
                $idle = min($idle, max(1, (int) ceil($remaining)));
            }

            $options['timeout'] = self::totalTimeout($remaining, $clientTimeout);

            $curl = $this->curlOptions($idle);

            if ($curl !== []) {
                $options['curl'] = $curl;
            }

            try {
                /** @var Response $response */
                $response = $client->withOptions($options)->get($url);
            } catch (Throwable $failure) {
                if ($declared !== null) {
                    throw new PrismUrlRefused('media_too_large', 'The media response declares '.$declared.' bytes, over the '.$maxBytes.'-byte cap.');
                }

                // The redirect's body was refused on purpose; the redirect is
                // all this hop needs.
                if ($redirect !== null && BoundedSink::refusal($id) === BoundedSink::REFUSED_DISCARDED) {
                    return new Response(Factory::psr7Response('', $redirect[0], ['Location' => $redirect[1]]));
                }

                $this->refuseBySink($id, $maxBytes, $deadline);
                $this->enforceDeadline($deadline);

                if ($failure instanceof PrismException) {
                    throw $failure;
                }

                throw new PrismException('The media URL could not be fetched.');
            }

            $refusal = BoundedSink::refusal($id);
            $spent += BoundedSink::written($id);
        } finally {
            if ($id !== null) {
                BoundedSink::release($id);
            }
        }

        if ($refusal !== null && is_resource($sink)) {
            fclose($sink);
        }

        if ($refusal !== BoundedSink::REFUSED_DISCARDED) {
            $this->refuseBy($refusal, $maxBytes, $deadline);
        }

        return $response;
    }

    /**
     * Whether curl, the only handler that bounds the fetch in total, is
     * available.
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected function curlAvailable(): bool
    {
        if (is_bool(self::$testSeams['curlAvailable'] ?? null)) {
            return self::$testSeams['curlAvailable'];
        }

        if (! class_exists(self::CURL_HANDLER) || ! function_exists('curl_exec') || ! function_exists('curl_version')) {
            return false;
        }

        // Guzzle 8 says itself whether its curl handler can run (libcurl
        // 7.34.0 or later, with SSL); Guzzle 7 needs libcurl 7.21.2.
        $supported = self::callIfDefined(self::CURL_VERSION, 'supportsCurlHandler');

        if ($supported !== null) {
            return $supported;
        }

        return version_compare((string) (curl_version()['version'] ?? '0'), '7.21.2', '>=');
    }

    /**
     * The boolean a static method returns, or null when the class or method
     * does not exist (a check that only some dependency versions have).
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected static function callIfDefined(string $class, string $method): ?bool
    {
        $callable = [$class, $method];

        return is_callable($callable) ? (bool) call_user_func($callable) : null;
    }

    /**
     * The total timeout of one guarded request, in seconds; never unbounded.
     *
     * - With the deadline on: a hair past the time left of it, so a transfer
     *   curl stops for time has passed the deadline by the clock that judges
     *   it (curl rounds to milliseconds and starts its timer later). A
     *   stricter timeout the client already has wins.
     * - With the deadline off: the client's own timeout, or
     *   StreamDeadline::DEFAULT_SECONDS when the client has none (a timeout
     *   of 0 means none to Guzzle).
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected static function totalTimeout(?float $remaining, ?float $clientTimeout): float
    {
        if ($remaining === null) {
            return $clientTimeout ?? (float) StreamDeadline::DEFAULT_SECONDS;
        }

        return $clientTimeout !== null ? min($remaining + 0.01, $clientTimeout) : $remaining + 0.01;
    }

    /**
     * The address check a guarded fetch applies to every URL it requests.
     *
     * @throws PrismUrlRefused
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected function assertPublicUrl(string $url, HostResolver $resolver): void
    {
        // Prism's own loopback tests only; useTestSeams() refuses outside
        // unit tests.
        if ((self::$testSeams['allowLoopback'] ?? false) === true && parse_url($url, PHP_URL_HOST) === '127.0.0.1') {
            return;
        }

        PublicUrl::assert($url, $resolver);
    }

    /**
     * The HTTP client a guarded fetch sends each request with; it never
     * follows a redirect itself.
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected function guardedClient(): PendingRequest
    {
        // Pinned to curl, whatever handler Guzzle would choose by default:
        // only curl bounds the fetch in total.
        $handler = self::CURL_HANDLER;
        $client = Http::withoutRedirecting()->setHandler(new $handler);
        $timeout = self::$testSeams['clientTimeout'] ?? null;

        return is_int($timeout) ? $client->timeout($timeout) : $client;
    }

    /**
     * curl options for a guarded fetch: stop a transfer under 1 byte a second
     * for $idleSeconds. Empty without ext-curl, where the HTTP client's
     * handler is not curl (and Guzzle 8's stream handler refuses them).
     *
     * @return array<int, int>
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected function curlOptions(int $idleSeconds): array
    {
        if (! defined('CURLOPT_LOW_SPEED_LIMIT') || ! defined('CURLOPT_LOW_SPEED_TIME')) {
            return [];
        }

        return [constant('CURLOPT_LOW_SPEED_LIMIT') => 1, constant('CURLOPT_LOW_SPEED_TIME') => $idleSeconds];
    }

    /**
     * Seconds a guarded fetch may run below 1 byte a second before curl stops
     * it.
     *
     * @internal Final, so no subclass can weaken the guarded fetch.
     */
    final protected function idleLimitSeconds(): int
    {
        $seam = self::$testSeams['idleLimitSeconds'] ?? null;

        return is_int($seam) ? $seam : 30;
    }

    /**
     * Throw, without a transport failure, once the deadline has passed.
     *
     * @throws PrismStreamDeadlineExceededException
     */
    final protected function enforceDeadline(?StreamDeadline $deadline): void
    {
        if ($deadline instanceof StreamDeadline && $deadline->elapsed() > $deadline->seconds) {
            throw new PrismStreamDeadlineExceededException($deadline->seconds, $deadline->elapsed());
        }
    }

    final protected function refuseBySink(string $id, int $maxBytes, ?StreamDeadline $deadline): void
    {
        $this->refuseBy(BoundedSink::refusal($id), $maxBytes, $deadline);
    }

    /**
     * @throws PrismUrlRefused
     * @throws PrismStreamDeadlineExceededException
     */
    final protected function refuseBy(?string $refusal, int $maxBytes, ?StreamDeadline $deadline): void
    {
        if ($refusal === BoundedSink::REFUSED_SIZE) {
            throw new PrismUrlRefused('media_too_large', 'The media response sent more than the '.$maxBytes.'-byte cap.');
        }

        if ($refusal === BoundedSink::REFUSED_DEADLINE && $deadline instanceof StreamDeadline) {
            throw new PrismStreamDeadlineExceededException($deadline->seconds, max($deadline->elapsed(), $deadline->seconds));
        }
    }

    /**
     * The body, read in chunks and refused the moment it passes `$maxBytes`,
     * so an oversized answer is never held whole. A declared Content-Length
     * over the cap is refused before reading anything. The body stops at its
     * stream deadline.
     *
     * @throws PrismUrlRefused
     * @throws PrismStreamDeadlineExceededException
     */
    final protected function boundedBody(Response $response, int $maxBytes): string
    {
        $declared = $response->header('Content-Length');

        if (preg_match('/^\d+$/', $declared) === 1 && (int) $declared > $maxBytes) {
            throw new PrismUrlRefused('media_too_large', 'The media response declares '.$declared.' bytes, over the '.$maxBytes.'-byte cap.');
        }

        $stream = $response->toPsrResponse()->getBody();
        $content = '';

        // The body was written to a sink (or, under Laravel's HTTP fake, read
        // into one), so it is read from the start.
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        while (! $stream->eof()) {
            $content .= $stream->read(65536);

            if (strlen($content) > $maxBytes) {
                $stream->close();

                throw new PrismUrlRefused('media_too_large', 'The media response sent more than the '.$maxBytes.'-byte cap.');
            }
        }

        return $content;
    }

    /**
     * The URL with the secret-bearing parts taken out, for a message that gets logged.
     *
     * An exception message is logged and shipped to an error tracker as a
     * matter of course, and a URL carries credentials often enough that it
     * belongs in neither: userinfo holds them outright
     * (`https://user:pass@host/…`), and a presigned object-storage URL puts a
     * bearer-equivalent token in the query string. Scheme, host and path say
     * WHICH fetch failed, which is the whole job of the message.
     *
     * A query string that was present is marked rather than dropped silently —
     * "there was one, and it is not shown" is a different fact from "there was
     * none", and the difference matters when reading the failure.
     */
    final protected function safeUrl(): string
    {
        $parts = parse_url((string) $this->url);

        if ($parts === false || ! isset($parts['host'])) {
            return '[url without a host]';
        }

        return sprintf(
            '%s%s%s%s%s',
            isset($parts['scheme']) ? $parts['scheme'].'://' : '',
            $parts['host'],
            isset($parts['port']) ? ':'.$parts['port'] : '',
            $parts['path'] ?? '',
            isset($parts['query']) ? '?[redacted]' : '',
        );
    }

    /**
     * @return resource
     */
    protected function createStreamFromContent(?string $content)
    {
        if ($content === null) {
            throw new InvalidArgumentException('Cannot create stream from null content');
        }

        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new InvalidArgumentException('Cannot create memory stream');
        }

        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    /**
     * The body of an error is a page about it, not the media.
     *
     * @throws PrismException
     */
    final protected function refuseErrorStatus(Response $response): void
    {
        if ($response->failed()) {
            throw new PrismException(sprintf('Could not fetch the media payload: the server responded %d.', $response->status()));
        }
    }
}
