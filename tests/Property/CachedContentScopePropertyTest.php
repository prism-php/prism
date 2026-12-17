<?php

declare(strict_types=1);

namespace Tests\Property;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Support\CachedContentScope;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/*
| Property tests for CachedContentScope. The oracle is the WIRE: what the fake
| HTTP layer received. It does not reuse the scope's own normalisation; it only
| drops the noise headers this generator itself adds and the transport's own
| defaults. The single concession to the scope's intent is a minted Vertex
| token, which is mapped to its source identity (the documented reuse case).
*/

const PROP_SEED = 20261217;
const PROP_KEY_CASES = 800;
const PROP_SEND_CASES = 600;

final class PropClientFactory
{
    use InitializesClient;

    public function make(): PendingRequest
    {
        return $this->baseClient();
    }
}

final class PropWire
{
    /** @var array<string, mixed>|null */
    public static ?array $last = null;

    /** @var array{header: string, identity: string}|null */
    public static ?array $minted = null;

    /** @return array<string, mixed>|null what the fake last captured */
    public static function captured(): ?array
    {
        return self::$last;
    }

    /** Headers the generator adds as noise, plus the transport's own defaults. */
    private const NOISE = ['user-agent', 'traceparent', 'x-request-id', 'content-type', 'content-length', 'host', 'accept'];

    public static function capture(ClientRequest $request, array $options): void
    {
        $psr = $request->toPsrRequest();
        $headers = [];

        foreach ($psr->getHeaders() as $name => $values) {
            $lower = strtolower((string) $name);

            if (in_array($lower, self::NOISE, true)) {
                continue;
            }

            if ($lower === 'authorization' && self::$minted !== null) {
                $values = array_map(fn (string $v): string => $v === self::$minted['header'] ? 'minted-from:'.self::$minted['identity'] : $v, $values);
            }

            $headers[$lower] = array_values($values);
        }

        ksort($headers);

        $transport = [];

        foreach (['cert', 'ssl_key', 'proxy', 'curl', 'stream_context', 'auth'] as $name) {
            if (array_key_exists($name, $options) && ! in_array($options[$name], [null, false, '', []], true)) {
                $transport[$name] = $options[$name];
            }
        }

        if (($options['cookies'] ?? null) instanceof CookieJar) {
            $cookies = $options['cookies']->withCookieHeader($psr)->getHeaderLine('Cookie');

            if ($cookies !== '') {
                $transport['cookies'] = $cookies;
            }
        }

        self::$last = ['uri' => (string) $psr->getUri(), 'headers' => $headers, 'transport' => $transport];
    }
}

final class PropGen
{
    public function __construct(public Randomizer $r) {}

    public function int(int $a, int $b): int
    {
        return $this->r->getInt($a, $b);
    }

    public function pick(array $xs): mixed
    {
        return $xs[$this->r->pickArrayKeys($xs, 1)[0]];
    }

    public function chance(float $p): bool
    {
        // getInt() only: getFloat() needs PHP 8.3.
        return $this->r->getInt(0, 999_999) / 1_000_000 < $p;
    }

    public function token(int $min = 8, int $max = 40): string
    {
        // getInt() only: getBytesFromString() needs PHP 8.3.
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $token = '';

        for ($n = $this->int($min, $max); $n > 0; $n--) {
            $token .= $alphabet[$this->r->getInt(0, 63)];
        }

        return $token;
    }

    /** A value that differs from $s, by an encoding or homoglyph variant or a plain edit. */
    public function variant(string $s): string
    {
        $i = $this->int(0, max(0, strlen($s) - 1));
        $c = $s[$i] ?? 'a';

        $out = match ($this->int(0, 11)) {
            0 => substr_replace($s, ctype_upper($c) ? strtolower($c) : strtoupper($c), $i, 1),
            1 => $s.' ',
            2 => ' '.$s,
            3 => $s."\t",
            4 => substr_replace($s, rawurlencode($c) === $c ? '%'.strtoupper(bin2hex($c)) : rawurlencode($c), $i, 1),
            5 => substr_replace($s, "\u{0430}", $i, 1), // Cyrillic a
            6 => substr_replace($s, "\u{200B}", $i, 0), // zero-width space
            7 => substr_replace($s, "\u{FF41}", $i, 1), // full-width a
            8 => substr_replace($s, "\xFE", $i, 0), // invalid UTF-8
            9 => $s.$this->token(1, 1),
            10 => substr($s, 0, -1),
            11 => $this->token(),
        };

        return $out === $s ? $s.'x' : $out;
    }
}

/**
 * A client spec: everything that decides a client's scope.
 *
 * @return array<string, mixed>
 */
function propSpec(PropGen $g): array
{
    $provider = $g->pick(['gemini', 'vertex']);
    $project = 'proj-'.$g->token(4, 10);
    $region = $g->pick(['us-central1', 'europe-west4', 'asia-northeast1', 'global']);

    $spec = [
        'provider' => $provider,
        'project' => $project,
        'region' => $region,
        'host_case' => false,
        'trailing_slash' => false,
        'headers' => [],
        'noise' => ['User-Agent' => 'prism/'.$g->token(3, 5), 'traceparent' => '00-'.$g->token(32, 32).'-01'],
        'options' => [],
        'minted' => null,
        'content' => 'content-'.$g->token(),
    ];

    if ($provider === 'gemini') {
        if ($g->chance(0.8)) {
            $spec['headers']['x-goog-api-key'] = $g->token(20, 39);
        } else {
            $spec['options']['query']['key'] = $g->token(20, 39);
        }
    } else {
        $identity = 'sa-'.$g->token(6, 12).'@'.$project.'.iam';
        $tokenValue = 'Bearer ya29.'.$g->token(20, 40);
        $spec['minted'] = ['header' => $tokenValue, 'identity' => $identity];
        $spec['headers']['Authorization'] = $g->chance(0.75) ? $tokenValue : 'Bearer override-'.$g->token();
    }

    for ($n = $g->int(0, 3); $n > 0; $n--) {
        $name = $g->pick(['x-goog-user-project', 'x-tenant', 'X-Goog-Request-Params', 'x-goog-api-client']);
        $spec['headers'][$name] = $g->chance(0.25) ? [$g->token(3, 10), $g->token(3, 10)] : $g->token(3, 12);
    }

    if ($g->chance(0.4)) {
        $extra = ['alt' => $g->pick(['sse', 'json']), 'n' => $g->pick(['1000', '1e3', '0x10', ' 1']), 'q' => $g->pick(['a b', 'a+b', 'a%20b', "\u{00E9}"])];
        $spec['options']['query'] = [...($spec['options']['query'] ?? []), ...$g->r->shuffleArray($extra)];
    }

    if (isset($spec['options']['query']) && $g->chance(0.3)) {
        $spec['options']['query'] = http_build_query($spec['options']['query'], '', '&', $g->pick([PHP_QUERY_RFC3986, PHP_QUERY_RFC1738]));
    }

    if ($g->chance(0.2)) {
        $spec['options']['cert'] = $g->chance(0.5) ? 'tenant-'.$g->token(3, 6).'.pem' : ['tenant.pem', $g->token(4, 8)];
    }
    if ($g->chance(0.15)) {
        $spec['options']['proxy'] = 'http://'.$g->token(3, 6).':'.$g->token(3, 6).'@proxy.local:3128';
    }
    if ($g->chance(0.2)) {
        $spec['options']['verify'] = $g->pick([true, false]);
    }
    if ($g->chance(0.15)) {
        $spec['options']['x_custom'] = $g->token(3, 8);
    }
    if ($g->chance(0.05)) {
        $spec['options']['auth'] = [$g->token(3, 6), $g->token(3, 6)];
    }
    if ($g->chance(0.3)) {
        $spec['options']['timeout'] = $g->int(1, 120);
    }

    return $spec;
}

function propBaseUrl(array $spec): string
{
    $url = $spec['provider'] === 'gemini'
        ? 'https://generativelanguage.googleapis.com/v1beta/models'
        : "https://{$spec['region']}-aiplatform.googleapis.com/v1/projects/{$spec['project']}/locations/{$spec['region']}/publishers/google/models";

    if ($spec['host_case']) {
        $url = preg_replace_callback('#^https://([^/]+)#', fn ($m): string => 'https://'.strtoupper($m[1]), $url);
    }

    return $url.($spec['trailing_slash'] ? '/' : '');
}

/**
 * One mutation of a spec. Returns [spec, label].
 *
 * @return array{0: array<string, mixed>, 1: string}
 */
function propMutate(PropGen $g, array $s): array
{
    $credentialHeader = array_key_first(array_filter($s['headers'], fn ($v, $k): bool => in_array(strtolower((string) $k), ['x-goog-api-key', 'authorization'], true), ARRAY_FILTER_USE_BOTH));

    switch ($g->int(0, 17)) {
        case 0:
            if ($credentialHeader !== null && is_string($s['headers'][$credentialHeader])) {
                $s['headers'][$credentialHeader] = $g->variant($s['headers'][$credentialHeader]);

                return [$s, 'credential-variant'];
            }
            if (isset($s['options']['query']['key'])) {
                $s['options']['query']['key'] = $g->variant($s['options']['query']['key']);

                return [$s, 'query-key-variant'];
            }

            return [$s, 'none'];
        case 1:
            $s['project'] = $g->variant($s['project']);

            return [$s, 'project'];
        case 2:
            $s['region'] = $g->pick(['us-central1', 'europe-west4', 'asia-northeast1', 'global', 'us-east5']);

            return [$s, 'region'];
        case 3:
            $s['headers'][$g->pick(['x-goog-user-project', 'x-tenant', 'X-Tenant', 'x-goog-api-key', 'Authorization'])] = $g->token(3, 20);

            return [$s, 'header-set'];
        case 4:
            if ($s['headers'] !== []) {
                unset($s['headers'][$g->pick(array_keys($s['headers']))]);
            }

            return [$s, 'header-remove'];
        case 5:
            // Same name under another spelling, carrying another value.
            $name = $credentialHeader ?? 'x-tenant';
            $s['headers'][strtoupper((string) $name)] = $g->token(10, 30);

            return [$s, 'header-second-spelling'];
        case 6:
            foreach ($s['headers'] as $k => $v) {
                if (is_array($v) && count($v) > 1) {
                    $s['headers'][$k] = array_reverse($v);

                    return [$s, 'header-value-order'];
                }
            }
            if ($credentialHeader !== null && is_string($s['headers'][$credentialHeader])) {
                $s['headers'][$credentialHeader] = [$s['headers'][$credentialHeader], $g->token(10, 30)];

                return [$s, 'credential-multi-value'];
            }

            return [$s, 'none'];
        case 7:
            $q = $s['options']['query'] ?? [];
            if (is_array($q) && $q !== []) {
                $s['options']['query'] = http_build_query($q, '', '&', $g->pick([PHP_QUERY_RFC3986, PHP_QUERY_RFC1738]));

                return [$s, 'query-to-string'];
            }
            $s['options']['query'] = ['key' => $g->token()];

            return [$s, 'query-add'];
        case 8:
            if (is_array($s['options']['query'] ?? null) && count($s['options']['query']) > 1) {
                $s['options']['query'] = array_reverse($s['options']['query'], true);

                return [$s, 'query-reorder'];
            }
            if (is_string($s['options']['query'] ?? null)) {
                $s['options']['query'] = str_replace(['%20', '+'], ['+', '%20'], $s['options']['query']).($g->chance(0.5) ? '&' : '');

                return [$s, 'query-reencode'];
            }

            return [$s, 'none'];
        case 9:
            $s['options']['cert'] = 'tenant-'.$g->token(3, 6).'.pem';

            return [$s, 'cert'];
        case 10:
            $s['options']['proxy'] = 'http://'.$g->token(3, 6).'@proxy.local:3128';

            return [$s, 'proxy'];
        case 11:
            $s['options']['auth'] = [$g->token(3, 6), $g->token(3, 6), $g->pick(['basic', 'digest'])];

            return [$s, 'auth'];
        case 12:
            if ($s['minted'] !== null) {
                $s['minted']['identity'] = $g->variant($s['minted']['identity']);

                return [$s, 'minted-identity'];
            }

            return [$s, 'none'];
        case 13:
            if ($s['minted'] !== null && ($s['headers']['Authorization'] ?? null) === $s['minted']['header']) {
                // A fresh token minted from the same source: the documented reuse case.
                $s['minted']['header'] = 'Bearer ya29.'.$g->token(20, 40);
                $s['headers']['Authorization'] = $s['minted']['header'];

                return [$s, 'minted-token-refresh'];
            }

            return [$s, 'none'];
        case 14:
            $s['noise']['traceparent'] = '00-'.$g->token(32, 32).'-01';
            $s['options']['timeout'] = $g->int(1, 300);

            return [$s, 'noise'];
        case 15:
            $s['trailing_slash'] = ! $s['trailing_slash'];

            return [$s, 'trailing-slash'];
        case 16:
            $s['host_case'] = ! $s['host_case'];

            return [$s, 'host-case'];
        default:
            $s['options']['x_custom'] = $g->token(3, 8);

            return [$s, 'custom-option'];
    }
}

function propClient(array $spec): PendingRequest
{
    return (new PropClientFactory)->make()
        ->baseUrl(propBaseUrl($spec))
        ->withHeaders([...$spec['noise'], ...$spec['headers']])
        ->withOptions($spec['options']);
}

function propKey(array $spec, PendingRequest $client): ?string
{
    return CachedContentScope::key($spec['provider'], $client, propBaseUrl($spec), $spec['content'], $spec['minted']);
}

/** What one request with this client puts on the wire, or a marker when it cannot be sent. */
function propWire(array $spec, PendingRequest $client, array $perCall = []): array|string
{
    PropWire::$last = null;
    PropWire::$minted = $spec['minted'];

    try {
        $client->send('POST', 'cachedContents', [...$perCall, 'json' => ['ttl' => '3600s']]);
    } catch (Throwable $e) {
        return 'unsendable:'.$e::class;
    }

    return PropWire::captured() ?? 'not-captured';
}

function propFake(): void
{
    $created = 0;

    Http::fake(function (ClientRequest $request, array $options) use (&$created) {
        PropWire::capture($request, $options);
        $created++;

        return Http::response(['name' => 'cachedContents/r-'.$created]);
    });
}

function propRecord(string $file, array $entry): void
{
    file_put_contents($file, json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n", FILE_APPEND);
}

it('reuses a key only when the credential and every scoped option are identical on the wire', function (): void {
    propFake();
    $g = new PropGen(new Randomizer(new Mt19937(PROP_SEED)));
    $report = sys_get_temp_dir().'/prism-prop-key-mismatches.jsonl';
    @unlink($report);

    $stats = ['cases' => 0, 'mismatches' => 0, 'equal_keys' => 0, 'auth_keyed' => 0, 'identical_not_reused' => 0, 'null_keys' => 0, 'by_label' => []];

    for ($i = 0; $i < PROP_KEY_CASES; $i++) {
        $a = propSpec($g);
        $b = $a;
        $labels = [];

        for ($n = $g->int(0, 2); $n > 0; $n--) {
            if ($g->int(0, 2) === 0) {
                break;
            }
            [$b, $label] = propMutate($g, $b);
            $labels[] = $label;
        }

        $clientA = propClient($a);
        $clientB = propClient($b);
        $keyA = propKey($a, $clientA);
        $keyB = propKey($b, $clientB);
        $stats['cases']++;

        foreach ([[$a, $keyA], [$b, $keyB]] as [$spec, $key]) {
            if (array_key_exists('auth', $spec['options']) && $key !== null) {
                $stats['auth_keyed']++;
                $stats['mismatches']++;
                propRecord($report, ['case' => $i, 'kind' => 'auth-keyed', 'spec' => $spec]);
            }
        }

        if ($keyA === null || $keyB === null) {
            $stats['null_keys']++;

            continue;
        }

        $wireA = propWire($a, $clientA);
        $wireB = propWire($b, $clientB);
        $sameWire = $wireA === $wireB && is_array($wireA);
        $identical = $labels === [] || array_diff($labels, ['none', 'noise']) === [];

        if ($keyA === $keyB) {
            $stats['equal_keys']++;
            // Equal keys are allowed only when the wire is the same, or when both are unsendable and the specs differ only in noise.
            $sameSpec = array_diff_key($a, ['noise' => 1]) == array_diff_key($b, ['noise' => 1]) && ($a['options']['timeout'] ?? null) === ($b['options']['timeout'] ?? null);
            if (! $sameWire && ! (is_string($wireA) && is_string($wireB) && $identical)) {
                $stats['mismatches']++;
                propRecord($report, ['case' => $i, 'kind' => 'shared-key-different-wire', 'labels' => $labels, 'a' => $a, 'b' => $b, 'wireA' => $wireA, 'wireB' => $wireB]);
            }
        } elseif ($identical && is_array($wireA)) {
            $stats['identical_not_reused']++;
        }

        foreach ($labels as $label) {
            $stats['by_label'][$label][$keyA === $keyB ? 'same' : 'diff'] = ($stats['by_label'][$label][$keyA === $keyB ? 'same' : 'diff'] ?? 0) + 1;
        }
    }

    ksort($stats['by_label']);
    fwrite(STDERR, "\nKEY PROPERTY seed=".PROP_SEED.' '.json_encode($stats)."\n");

    expect($stats['cases'])->toBe(PROP_KEY_CASES)
        ->and($stats['equal_keys'])->toBeGreaterThan(100)
        ->and($stats['mismatches'])->toBe(0);
});

/**
 * A per-call perturbation of the create. Returns [options, label].
 *
 * @return array{0: array<string, mixed>, 1: string}
 */
function propPerCall(PropGen $g, array $spec): array
{
    $credentialHeader = array_key_first(array_filter($spec['headers'], fn ($v, $k): bool => in_array(strtolower((string) $k), ['x-goog-api-key', 'authorization'], true), ARRAY_FILTER_USE_BOTH));

    return match ($g->int(0, 13)) {
        0 => [[], 'none'],
        1 => [['timeout' => $g->int(1, 60)], 'timeout'],
        2 => [['headers' => ['traceparent' => '00-'.$g->token(32, 32).'-01']], 'noise-header'],
        3 => [['headers' => [($credentialHeader ?? 'x-goog-api-key') => $g->variant(is_string($spec['headers'][$credentialHeader] ?? null) ? $spec['headers'][$credentialHeader] : 'k')]], 'credential-header-variant'],
        4 => [['headers' => [strtoupper((string) ($credentialHeader ?? 'x-goog-api-key')) => $g->token(10, 30)]], 'credential-header-other-spelling'],
        5 => [['headers' => ['x-goog-user-project' => $g->token(4, 10)]], 'extra-header'],
        6 => [['query' => ['key' => $g->token()]], 'query-key'],
        7 => [['query' => is_array($spec['options']['query'] ?? null) ? http_build_query($spec['options']['query'], '', '&', PHP_QUERY_RFC1738) : 'alt=sse'], 'query-string-reencode'],
        8 => [['query' => is_array($spec['options']['query'] ?? null) ? $spec['options']['query'] : ['alt' => 'sse']], 'query-same-array'],
        9 => [['cert' => 'tenant-'.$g->token(3, 6).'.pem'], 'cert'],
        10 => [['proxy' => 'http://'.$g->token(3, 6).'@proxy.local:3128'], 'proxy'],
        11 => [['cookies' => CookieJar::fromArray(['session' => $g->token()], $spec['provider'] === 'gemini' ? 'generativelanguage.googleapis.com' : $spec['region'].'-aiplatform.googleapis.com')], 'cookie'],
        12 => [['auth' => [$g->token(3, 6), $g->token(3, 6)]], 'auth'],
        default => [['ssl_key' => 'k-'.$g->token(3, 6).'.pem'], 'ssl_key'],
    };
}

it('stores a created handle only when the create went out with exactly the scoped credential', function (): void {
    propFake();
    $g = new PropGen(new Randomizer(new Mt19937(PROP_SEED + 1)));
    $report = sys_get_temp_dir().'/prism-prop-send-mismatches.jsonl';
    @unlink($report);

    $stats = ['cases' => 0, 'keyed' => 0, 'mismatches' => 0, 'clean_stored' => 0, 'clean_refused' => 0, 'by_label' => []];

    for ($i = 0; $i < PROP_SEND_CASES; $i++) {
        $spec = propSpec($g);
        [$perCall, $label] = propPerCall($g, $spec);
        $stats['cases']++;

        $client = propClient($spec);
        $key = propKey($spec, $client);

        if ($key === null) {
            continue;
        }

        $stats['keyed']++;
        $scope = fn (): ?string => propKey($spec, $client);

        // The clean create: what this key's credential looks like on the wire.
        $clean = null;
        [, $cleanStored] = CachedContentScope::createFor($client, $scope, $key, function () use ($spec, $client, &$clean): string {
            $clean = propWire($spec, $client);

            return 'cachedContents/clean';
        });
        $stats[$cleanStored ? 'clean_stored' : 'clean_refused']++;

        $sent = null;
        [, $stored] = CachedContentScope::createFor($client, $scope, $key, function () use ($spec, $client, $perCall, &$sent): string {
            $sent = propWire($spec, $client, $perCall);

            return 'cachedContents/perturbed';
        });

        $stats['by_label'][$label][$stored ? 'stored' : 'refused'] = ($stats['by_label'][$label][$stored ? 'stored' : 'refused'] ?? 0) + 1;

        if ($stored && ! (is_array($clean) && $sent === $clean)) {
            $stats['mismatches']++;
            propRecord($report, ['case' => $i, 'kind' => 'stored-under-different-wire', 'label' => $label, 'spec' => $spec, 'perCall' => array_map(fn ($v): mixed => is_object($v) ? $v::class : $v, $perCall), 'clean' => $clean, 'sent' => $sent]);
        }
    }

    ksort($stats['by_label']);
    fwrite(STDERR, "\nSEND PROPERTY seed=".(PROP_SEED + 1).' '.json_encode($stats)."\n");

    expect($stats['cases'])->toBe(PROP_SEND_CASES)
        ->and($stats['clean_stored'])->toBeGreaterThan(100)
        ->and($stats['mismatches'])->toBe(0);
});
