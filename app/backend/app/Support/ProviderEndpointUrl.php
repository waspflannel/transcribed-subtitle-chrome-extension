<?php

namespace App\Support;

final class ProviderEndpointUrl
{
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

        if (self::isLoopbackHost($host)) {
            return in_array($scheme, ['http', 'https'], true);
        }

        if ($scheme !== 'https') {
            return false;
        }

        // Reject raw private, reserved, or link-local IP literals on public https:// endpoints.
        $unbracketed = trim($host, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return filter_var($unbracketed, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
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

    private static function isLoopbackHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }
}
