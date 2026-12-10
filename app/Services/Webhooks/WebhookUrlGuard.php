<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use Closure;

/**
 * SSRF guard for webhook URLs. A target must be https and resolve only to public addresses;
 * private, loopback, link-local and reserved ranges are refused (cloud metadata endpoints
 * included). helpdesk.webhooks.allow_private lifts both rules for local development.
 *
 * The check runs when an endpoint is saved and again before every delivery, and the delivery
 * is pinned to the address that passed, so a DNS answer that changes in between cannot point
 * a request at an internal host.
 */
class WebhookUrlGuard
{
    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  host => IP addresses (tests inject one)
     */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::dnsResolver(...);
    }

    /**
     * @return array{ok: bool, code?: string, host?: string, port?: int, ip?: string}
     */
    public function inspect(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($parts === false || $host === '' || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'code' => 'invalid_url'];
        }

        $allowPrivate = (bool) config('helpdesk.webhooks.allow_private', false);
        if ($scheme !== 'https' && ! $allowPrivate) {
            return ['ok' => false, 'code' => 'https_required'];
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($allowPrivate) {
            return ['ok' => true, 'host' => $host, 'port' => $port];
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            return ['ok' => false, 'code' => 'unresolvable_host'];
        }

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return ['ok' => false, 'code' => 'private_address'];
            }
        }

        return ['ok' => true, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Ranges PHP's flags do not cover: carrier-grade NAT, benchmarking, IPv4-mapped/NAT64 IPv6.
        foreach (['100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24'] as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }

        $lower = strtolower($ip);

        return ! str_starts_with($lower, '::ffff:') && ! str_starts_with($lower, '64:ff9b:');
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        [$subnet, $bits] = explode('/', $cidr);
        $mask = -1 << (32 - (int) $bits);

        return (ip2long($ip) & $mask) === (ip2long($subnet) & $mask);
    }

    /**
     * @return list<string>
     */
    private static function dnsResolver(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
