<?php

namespace App\Support;

use Closure;

final class ProviderEndpointUrl
{
    private static ?Closure $dnsResolver = null;

    public static function setDnsResolver(?Closure $resolver): void
    {
        self::$dnsResolver = $resolver;
    }

    public static function isValid(mixed $url): bool
    {
        if (! is_string($url)) {
            return false;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > 512 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && preg_match('/(?:^|\/)\.\.(?:\/|$)/', $path) === 1) {
            return false;
        }

        if (self::isLoopbackHost($host)) {
            return in_array($scheme, ['http', 'https'], true);
        }

        if ($scheme !== 'https') {
            return false;
        }

        // Reject non-canonical numeric/octal/hex/shorthand IPv4 literals (e.g., 0177.0.0.1, 0x7f.0.0.1, 127.1).
        if (self::isNumericHostExpression($host) && preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.(?:0|[1-9][0-9]{0,2})){3}$/', $host) !== 1) {
            return false;
        }

        $unbracketed = trim($host, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($unbracketed);
        }

        return str_contains($host, '.');
    }

    public static function isLoopback(?string $url): bool
    {
        if (! is_string($url) || trim($url) === '') {
            return false;
        }

        $host = strtolower((string) (parse_url(trim($url), PHP_URL_HOST) ?? ''));

        return self::isLoopbackHost($host);
    }

    public static function origin(mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return null;
        }

        $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : null);
        $port = isset($parts['port']) ? (int) $parts['port'] : $defaultPort;

        return $port !== null ? "{$scheme}://{$host}:{$port}" : "{$scheme}://{$host}";
    }

    /**
     * Validate URL and resolve non-loopback hostnames to a verified public IP for pinning.
     *
     * @return array{host: string, port: int, ip: string}|null|false
     *                                                               Returns false when invalid or resolved to a non-public IP; null when loopback or skipped in unit tests.
     */
    public static function resolveAndValidate(mixed $url): array|null|false
    {
        if (! self::isValid($url)) {
            return false;
        }

        $trimmed = trim((string) $url);
        if (self::isLoopback($trimmed)) {
            return null;
        }

        $parts = parse_url($trimmed);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $unbracketed = trim($host, '[]');
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;

        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($unbracketed)
                ? ['host' => $unbracketed, 'port' => $port, 'ip' => $unbracketed]
                : false;
        }

        if (self::$dnsResolver === null && app()->runningUnitTests()) {
            return null;
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 16) {
            // Reject IPv4-mapped IPv6 (::ffff:0:0/96) pointing to private/reserved IPv4.
            if (substr($bin, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
                $mappedV4 = inet_ntop(substr($bin, 12, 4));

                return is_string($mappedV4) && filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            }

            // Reject NAT64 well-known prefix 64:ff9b::/96 and local-use 64:ff9b:1::/48.
            if (substr($bin, 0, 12) === "\x00\x64\xff\x9b".str_repeat("\0", 8)
                || substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        if (self::$dnsResolver !== null) {
            $ips = (self::$dnsResolver)($host);

            return is_array($ips) ? array_values(array_filter($ips, 'is_string')) : [];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }

        $ips = [];
        foreach ($records as $record) {
            $candidate = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $candidate;
            }
        }

        return $ips;
    }

    private static function isNumericHostExpression(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return false;
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if ($label === '' || preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|[0-9]+)$/i', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function isLoopbackHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }
}
