<?php

namespace App\Security;

/**
 * Keeps outbound deliveries off private, loopback, link-local and other
 * non-public addresses (SSRF protection).
 *
 * The check runs against the addresses the host resolves to at delivery time,
 * and the request is then pinned to exactly those addresses, so a DNS answer
 * that changes between the check and the connect (DNS rebinding) cannot steer
 * the request somewhere else. Setting DELIVERY_ALLOW_PRIVATE_NETWORKS=true
 * turns the guard off for local development.
 */
class DestinationGuard
{
    public function __construct(private readonly HostResolver $resolver) {}

    public function allowsPrivateNetworks(): bool
    {
        return (bool) config('hook_relay.allow_private_networks');
    }

    /**
     * curl options that keep a delivery away from any proxy named in the worker's
     * environment (HTTP_PROXY, HTTPS_PROXY, ALL_PROXY, which Guzzle and curl both pick
     * up). A proxy resolves and connects to the destination itself, so the vetted
     * addresses and the pin from vet() would not apply to it. An empty CURLOPT_PROXY
     * turns proxying off and CURLOPT_NOPROXY "*" bypasses it for every host; both win
     * over the proxy Guzzle would set, since curl options passed in are applied last.
     * DELIVERY_USE_ENVIRONMENT_PROXY=true opts back in, for deployments whose egress
     * proxy enforces its own private-address rules.
     *
     * @return array<int, string>
     */
    public function proxyCurlOptions(): array
    {
        if (config('hook_relay.use_environment_proxy')) {
            return [];
        }

        return [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
    }

    /**
     * Vet a destination URL and return Guzzle request options that pin the
     * connection to the vetted addresses. Returns no options when private
     * networks are allowed, leaving resolution to the HTTP client.
     *
     * @return array<string, mixed>
     *
     * @throws BlockedDestinationException when the host is or resolves to a non-public address, or is not plain ASCII
     * @throws UnresolvableDestinationException when the host does not resolve
     */
    public function vet(string $url): array
    {
        if ($this->allowsPrivateNetworks()) {
            return [];
        }

        $parts = parse_url($url);
        $host = $parts['host'] ?? null;

        if (! is_string($host) || $host === '') {
            throw new BlockedDestinationException('Destination URL has no host.');
        }

        // The HTTP client percent-decodes the host and converts an internationalised
        // name to punycode before its own lookup, so a host written any other way
        // would be vetted under one name and connected to under another, which the
        // pin below (keyed by the name as written) would not cover.
        if (preg_match('/\A(?:[A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])\z/', $host) !== 1) {
            throw new NonAsciiHostException("Destination host {$host} must be written in plain ASCII (an internationalised name in its punycode xn-- form); delivery blocked.");
        }

        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicAddress($literal)) {
                throw new BlockedDestinationException("Destination address {$literal} is not a public address; delivery blocked.");
            }

            // An IP literal needs no resolving, so there is nothing to pin.
            return [];
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new UnresolvableDestinationException("Could not resolve destination host {$host}.");
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                throw new BlockedDestinationException("Destination host {$host} resolves to {$address}, which is not a public address; delivery blocked.");
            }
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        $port = $parts['port'] ?? ($scheme === 'http' ? 80 : 443);
        $pinned = implode(',', array_map(
            fn (string $address) => str_contains($address, ':') ? "[{$address}]" : $address,
            $addresses,
        ));

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]]];
    }

    /**
     * Whether an address is globally routable (RFC 6890): rejects private,
     * loopback, link-local (including cloud metadata at 169.254.169.254),
     * carrier-grade NAT, documentation, benchmarking, reserved and multicast
     * ranges, IPv6 site-local, IPv6 forms that embed a non-public IPv4 address,
     * and the deprecated IPv4-compatible and IPv4-translated forms.
     */
    public static function isPublicAddress(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            // NAT64 (64:ff9b::/96) and 6to4 (2002::/16) carry an IPv4 address
            // that the network will actually reach; judge that address instead.
            if (str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))) {
                return self::isPublicAddress((string) inet_ntop(substr($packed, 12, 4)));
            }

            if (str_starts_with($packed, "\x20\x02")) {
                return self::isPublicAddress((string) inet_ntop(substr($packed, 2, 4)));
            }

            // IPv4-compatible (::/96), IPv4-mapped (::ffff:0:0/96) and
            // IPv4-translated (::ffff:0:0:0/96) forms, deprecated or not
            // routable on the internet. PHP's range check only recognises
            // some of them, and only in some notations ("::127.0.0.1" but not
            // "::7f00:1"), so they are refused here whatever their notation.
            if (str_starts_with($packed, str_repeat("\x00", 12))
                || str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")
                || str_starts_with($packed, str_repeat("\x00", 8)."\xff\xff\x00\x00")) {
                return false;
            }

            if (ord($packed[0]) === 0xFF) {
                return false; // ff00::/8 multicast
            }

            if (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0xC0) {
                return false; // fec0::/10 site-local (deprecated, but still private where used)
            }
        } elseif ((ord($packed[0]) & 0xF0) === 0xE0) {
            return false; // 224.0.0.0/4 multicast
        }

        // Judge the canonical text form, so the verdict cannot depend on how the
        // address was written (zero padding, case, embedded dotted quad).
        return filter_var((string) inet_ntop($packed), FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
