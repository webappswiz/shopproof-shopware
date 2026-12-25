<?php declare(strict_types=1);

namespace Shopproof\Compliance\Withdrawal;

use Symfony\Component\HttpFoundation\Request;

/**
 * The visitor's address for the limits of the item picker and the cancel form, as in the
 * WooCommerce plugin since 0.42.2. Behind a CDN or the host's own proxy every visitor arrives from
 * the proxy's address, and Shopware believes forwarded headers only from the proxies named in
 * TRUSTED_PROXIES, which most shops never set. Then the whole shop counted as one visitor: after 20
 * item lookups an hour nobody saw their items, after 5 cancellations nobody could cancel.
 *
 * When the shop has set trusted proxies, Shopware's own answer is used. Otherwise forwarded headers
 * count only when the connection comes from a proxy we can trust: a private or loopback address
 * (the host's own proxy) or Cloudflare. Then the visitor is the last address in X-Forwarded-For
 * that is not itself such a proxy (each proxy adds the address it saw at the end, so anything a
 * visitor typed sits further left). CF-Connecting-IP counts only from Cloudflare itself.
 *
 * A Cloudflare Worker can call any shop that is not behind Cloudflare and set CF-Connecting-IP and
 * X-Forwarded-For to anything (https://developers.cloudflare.com/fundamentals/reference/http-headers/).
 * Cloudflare marks such requests with a CF-Worker header, so when it is present no Cloudflare
 * address is trusted: the request counts as the Cloudflare address it came from.
 */
final class VisitorAddress
{
    /** Cloudflare's published address ranges (https://www.cloudflare.com/ips/, checked 24 Dec 2026). */
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function of(Request $request): string
    {
        // Shopware's own HTTP cache (Symfony's HttpCache) adds 127.0.0.1 to the trusted proxies and
        // hands the request on as if it came from 127.0.0.1, dropping the forwarded headers it does
        // not trust. Only proxies the shop named itself count as its choice.
        if (array_diff(Request::getTrustedProxies(), ['127.0.0.1']) !== []) {
            return self::plain((string) $request->getClientIp()) ?: 'unknown';
        }
        // The connection as PHP received it, before the HTTP cache rewrote the request.
        $server = isset($_SERVER['REMOTE_ADDR']) && \is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER : $request->server->all();

        return self::fromHeaders(
            \is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '',
            \is_string($server['HTTP_X_FORWARDED_FOR'] ?? null) ? $server['HTTP_X_FORWARDED_FOR'] : null,
            \is_string($server['HTTP_CF_CONNECTING_IP'] ?? null) ? $server['HTTP_CF_CONNECTING_IP'] : null,
            isset($server['HTTP_CF_WORKER']),
        );
    }

    public static function fromHeaders(string $remote, ?string $forwardedFor, ?string $cfConnectingIp, bool $fromWorker = false): string
    {
        $remote = self::plain($remote);
        if ($remote === '') {
            return 'unknown';
        }
        $cloudflare = !$fromWorker;
        if (!self::trusted($remote, $cloudflare)) {
            return $remote;
        }
        if ($cloudflare && $cfConnectingIp !== null && self::inRanges($remote, self::CLOUDFLARE)) {
            $cf = self::plain($cfConnectingIp);
            if ($cf !== '') {
                return $cf;
            }
        }
        foreach (array_reverse(explode(',', (string) $forwardedFor)) as $hop) {
            $hop = self::plain($hop);
            if ($hop === '') {
                // Not an address: the chain cannot be read past this point.
                break;
            }
            if (!self::trusted($hop, $cloudflare)) {
                return $hop;
            }
        }

        return $remote;
    }

    /**
     * An address as a plain IP, or '' when it is not one. Ports ("1.2.3.4:50123",
     * "[2001:db8::1]:443") and IPv4 written as IPv6 ("::ffff:1.2.3.4") are read as the address.
     */
    public static function plain(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d{1,5})?$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $value, $m)) {
            $value = $m[1];
        }
        if (filter_var($value, \FILTER_VALIDATE_IP) === false) {
            return '';
        }
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $value, $m) && filter_var($m[1], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false) {
            return $m[1];
        }

        return $value;
    }

    private static function trusted(string $ip, bool $cloudflare): bool
    {
        return filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false
            || ($cloudflare && self::inRanges($ip, self::CLOUDFLARE));
    }

    /**
     * @param list<string> $ranges
     */
    private static function inRanges(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip);
        if (!\is_string($packed)) {
            return false;
        }
        foreach ($ranges as $range) {
            $parts = explode('/', $range, 2);
            $net = @inet_pton($parts[0]);
            if (!\is_string($net) || \strlen($net) !== \strlen($packed)) {
                continue;
            }
            $bits = isset($parts[1]) ? min((int) $parts[1], 8 * \strlen($net)) : 8 * \strlen($net);
            $full = intdiv($bits, 8);
            if (substr($packed, 0, $full) !== substr($net, 0, $full)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((\ord($packed[$full]) & $mask) === (\ord($net[$full]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
