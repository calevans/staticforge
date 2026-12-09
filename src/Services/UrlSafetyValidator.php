<?php

declare(strict_types=1);

namespace EICC\StaticForge\Services;

use InvalidArgumentException;

/**
 * SSRF guard for commands that fetch an operator-supplied or content-scraped
 * URL (audit:live, audit:links): rejects non-http(s) schemes and hosts that
 * resolve to a private, loopback, or otherwise non-public address, so a
 * crafted URL can't be used to reach internal network services.
 */
final class UrlSafetyValidator
{
    /**
     * @throws InvalidArgumentException if $url is not safe to fetch
     */
    public static function assertSafe(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw new InvalidArgumentException("Invalid URL: {$url}");
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException("URL scheme must be http or https, got '{$scheme}': {$url}");
        }

        if (!isset($parts['host'])) {
            throw new InvalidArgumentException("Invalid URL: {$url}");
        }

        $host = $parts['host'];

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ip = $host;
        } else {
            $resolved = gethostbyname($host);
            if ($resolved === $host) {
                throw new InvalidArgumentException("Could not resolve host: {$host}");
            }
            $ip = $resolved;
        }

        if (!self::isPublicIp($ip)) {
            throw new InvalidArgumentException(
                "URL host resolves to a private, loopback, or reserved address: {$url}"
            );
        }
    }

    /**
     * IPv4 ranges PHP's NO_PRIV/NO_RES flags let through but that are not the public internet:
     * CGNAT (Tailscale, some cloud metadata), IETF protocol assignments, documentation,
     * benchmarking, multicast and the rest of 240/4.
     */
    private const NON_PUBLIC_V4 = [
        '0.0.0.0/8',
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            $long = ip2long($ip);
            foreach (self::NON_PUBLIC_V4 as $cidr) {
                [$network, $bits] = explode('/', $cidr);
                $mask = (-1 << (32 - (int)$bits)) & 0xFFFFFFFF;
                if (($long & $mask) === ((int)ip2long($network) & $mask)) {
                    return false;
                }
            }
            return true;
        }

        // Addresses that carry an IPv4 address the network may route to: IPv4-mapped,
        // NAT64 (64:ff9b::/96) and 6to4 (2002::/16). Judge them by that IPv4 address.
        $embedded = match (true) {
            str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") => substr($bin, 12, 4),
            str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8)) => substr($bin, 12, 4),
            str_starts_with($bin, "\x20\x02") => substr($bin, 2, 4),
            default => null,
        };
        if ($embedded !== null) {
            $v4 = inet_ntop($embedded);
            return $v4 !== false && self::isPublicIp($v4);
        }

        $first = ord($bin[0]);
        $second = ord($bin[1]);
        return !(
            $first === 0xff                                       // multicast ff00::/8
            || ($first === 0xfe && ($second & 0xc0) === 0xc0)     // deprecated site-local fec0::/10
            || str_starts_with($bin, "\x00\x64\xff\x9b\x00\x01")  // local-use NAT64 64:ff9b:1::/48
            || str_starts_with($bin, "\x20\x01\x0d\xb8")         // documentation 2001:db8::/32
        );
    }
}
