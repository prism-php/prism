<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismUrlRefused;

/**
 * Refuses a URL that would reach somewhere only the server can reach.
 *
 * WHAT THIS DEFENDS. A URL taken from user input or from model output, fetched
 * server-side, is a request the attacker gets to aim. The interesting targets
 * are not on the internet: a cloud instance's metadata endpoint at
 * 169.254.169.254 hands out role credentials to anything inside the network,
 * and the rest of the private ranges are the services behind the firewall.
 *
 * THREE THINGS HAVE TO BE CHECKED, and checking fewer is the usual mistake:
 *
 * 1. The SCHEME, so `file:///etc/passwd` cannot be passed to an HTTP client
 *    that would happily read it.
 * 2. The literal address, when the host is one.
 * 3. What the NAME RESOLVES TO. An attacker owns their own DNS, so
 *    `evil.example` pointing at 10.0.0.5 defeats a check that only reads the
 *    URL. This is the bypass that makes a URL-string allow-list worthless.
 *
 * And a redirect is a fourth: see Media::fetchPublicUrlContent(), which
 * re-checks every hop rather than letting the client follow one for it.
 *
 * NOT A SANDBOX. A resolution can change between this check and the request
 * (DNS rebinding), which is only closed by pinning the connection to the
 * address that was checked -- something the HTTP client, not this class, would
 * have to do. This raises the cost of the attack from trivial to awkward; it
 * does not make an untrusted URL safe to fetch.
 */
class PublicUrl
{
    /**
     * Every range a guarded fetch refuses: private, loopback, link-local,
     * shared (CGNAT), documentation, benchmarking, multicast, reserved, and the
     * IPv6 spellings that reach them: IPv4-compatible, IPv4-mapped, SIIT
     * IPv4-translated (`::ffff:0:0:0/96`), local-use NAT64 and Teredo.
     */
    protected const BLOCKED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
        ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
        ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
        ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['::', 96], ['::ffff:0:0', 96], ['::ffff:0:0:0', 96], ['64:ff9b:1::', 48], ['100::', 64],
        ['2001::', 32], ['2001:db8::', 32], ['fc00::', 7], ['fe80::', 10],
        ['fec0::', 10], ['ff00::', 8],
    ];

    /** Prefixes that embed an IPv4 address: [prefix, bits, byte offset]. */
    protected const EMBEDDING = [
        ['64:ff9b::', 96, 12],
        ['2002::', 16, 2],
    ];

    /**
     * @throws PrismUrlRefused when the URL is not one a public client could reach
     */
    public static function assert(string $url, HostResolver $resolver): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new PrismUrlRefused('scheme_not_allowed', 'A guarded fetch needs an absolute http or https URL.');
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new PrismUrlRefused('scheme_not_allowed', 'A guarded fetch fetches only http and https URLs.');
        }

        $host = trim($parts['host'], '[]');

        if ($host === '') {
            throw new PrismUrlRefused('scheme_not_allowed', 'A guarded fetch needs an absolute http or https URL.');
        }

        // parse_url() never decodes a percent escape in the host, and libcurl
        // decodes one before it connects; URL parsers also split a backslash in
        // different places. A host holding either would be checked as one name
        // and contacted as another, so it is refused before it is resolved.
        if (strpbrk(self::writtenHostPort($url), '%'.chr(92)) !== false) {
            throw new PrismUrlRefused('private_address_refused', 'A guarded fetch refuses a host written with escapes or a backslash.');
        }

        // Older Guzzle releases pass a non-ASCII host to libcurl, which may map
        // it to an ASCII address this check never judged. A name is given in
        // its punycode (xn--) form; nothing else outside printable ASCII is read.
        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            throw new PrismUrlRefused('private_address_refused', 'A guarded fetch refuses a host that is not printable ASCII. Give an international name in its punycode (xn--) form.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            self::assertPublicAddress($host, $host);

            return;
        }

        // The client reads every IPv4 spelling a resolver accepts (hex, octal,
        // decimal, shortened, with trailing dots) as the address it spells, so
        // a host whose last label is a number is judged as that address and
        // never resolved as a name. One that is not a valid spelling is refused.
        $labels = explode('.', rtrim(strtolower($host), '.'));

        if (! str_contains($host, ':') && preg_match('/\A(0x[0-9a-f]*|\d+)\z/', (string) end($labels)) === 1) {
            $address = PerCallUrl::ipv4($labels);

            if ($address === null) {
                throw new PrismUrlRefused('private_address_refused', 'A guarded fetch refuses a host that reads as an address but is not a valid one.');
            }

            self::assertPublicAddress($address, $address);

            return;
        }

        $addresses = $resolver->resolve($host);

        if ($addresses === []) {
            throw new PrismUrlRefused('host_did_not_resolve', 'The host of the URL did not resolve to a public address.');
        }

        // EVERY address, not the first. A host that answers with one public
        // and one private address is a host that reaches the private one.
        foreach ($addresses as $address) {
            self::assertPublicAddress($address, $host);
        }
    }

    /**
     * Whether a numeric address (IPv4 dotted quad or IPv6, no brackets) is one
     * a public client could reach. The same ranges as assert(), so a second
     * guard (PerCallUrl) never carries its own copy of the list.
     */
    public static function isPublicAddress(string $address): bool
    {
        try {
            self::assertPublicAddress($address, '');
        } catch (PrismUrlRefused) {
            return false;
        }

        return true;
    }

    /**
     * The authority as written, after its last `@`: from after `//` to the
     * first `/`, `?` or `#`. Nothing is decoded.
     */
    protected static function writtenHostPort(string $url): string
    {
        $rest = substr($url, (int) strpos($url, '//') + 2);
        $authority = substr($rest, 0, strcspn($rest, '/?#'));
        $at = strrpos($authority, '@');

        return $at === false ? $authority : substr($authority, $at + 1);
    }

    /**
     * @throws PrismUrlRefused
     */
    protected static function assertPublicAddress(string $address, string $host): void
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            throw new PrismUrlRefused('private_address_refused', 'The host of the URL is not a valid address, so it was not requested.');
        }

        // ISATAP (RFC 5214) puts an IPv4 address in the low 32 bits behind the
        // interface identifier 0000:5efe (0200:5efe with the u bit, and the g
        // bit may be set too), under ANY prefix. On an ISATAP site the packet
        // is tunnelled to that IPv4 address, so it is judged as well; the
        // prefix is still judged below.
        // Checked before NAT64 and 6to4, which return early, so a 6to4 prefix
        // cannot hide an ISATAP address.
        if (strlen($packed) === 16 && (ord($packed[8]) & 0xFC) === 0 && substr($packed, 9, 3) === "\x00\x5E\xFE") {
            self::assertPublicAddress((string) inet_ntop(substr($packed, 12, 4)), $host);
        }

        // NAT64 and 6to4 carry an IPv4 address inside an IPv6 one, and that
        // embedded address is where the packet goes: 64:ff9b::a9fe:a9fe IS the
        // metadata endpoint on a NAT64 network. Judge the embedded address. Not
        // refused outright, because a DNS64 resolver hands an IPv6-only host
        // 64:ff9b:: addresses for perfectly public sites.
        foreach (self::EMBEDDING as [$prefix, $bits, $offset]) {
            if (strlen($packed) === 16 && self::inRange($packed, $prefix, $bits)) {
                self::assertPublicAddress((string) inet_ntop(substr($packed, $offset, 4)), $host);

                return;
            }
        }

        // The explicit list is the contract, spelled identically in all three
        // languages (G-89). filter_var stays as a second layer, but it cannot be
        // the only one: its flags do not cover CGNAT, where Alibaba Cloud's
        // metadata endpoint lives, and they vary by PHP version.
        foreach (self::BLOCKED as [$network, $bits]) {
            if (self::inRange($packed, $network, $bits)) {
                throw new PrismUrlRefused('private_address_refused', 'The host of the URL is, or resolves to, a private or reserved address, so it was not requested.');
            }
        }

        // On a hex spelling: filter_var refuses an IPv6 address written with a
        // dotted IPv4 tail as reserved, even a public one, while its hex
        // spelling passes. Any IPv4 such a tail carries was judged above.
        // inet_ntop() is not used, because some platforms print a dotted tail.
        $canonical = strlen($packed) === 16
            ? implode(':', str_split(bin2hex($packed), 4))
            : (string) inet_ntop($packed);

        if (filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new PrismUrlRefused('private_address_refused', 'The host of the URL is, or resolves to, a private or reserved address, so it was not requested.');
        }
    }

    protected static function inRange(string $packed, string $network, int $bits): bool
    {
        $base = (string) inet_pton($network);

        if (strlen($packed) !== strlen($base)) {
            return false;
        }

        $bytes = intdiv($bits, 8);

        if (strncmp($packed, $base, $bytes) !== 0) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
