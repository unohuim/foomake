<?php

declare(strict_types=1);

namespace App\Support\Billing;

/** Normalize merchant-supplied installation labels without using them as network destinations. */
final class IqDeclaredSite
{
    /** Return a canonical WordPress base URL suitable for the signed transcript. */
    public static function canonical(string $url): ?string
    {
        if (! preg_match('~\A(https?)://([a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::([1-9][0-9]{0,4}))?(/[a-zA-Z0-9/_.-]*)?\z~', $url, $matches)) {
            return null;
        }

        [, $scheme, $host] = $matches;
        $host = strtolower($host);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = (int) (($matches[3] ?? '') ?: $defaultPort);
        $rawPath = $matches[4] ?? '';
        $path = '/' . trim($rawPath, '/');
        $validHost = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || (strlen($host) <= 253
                && preg_match('~^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$~D', $host));

        if (! $validHost || $port > 65535 || str_contains($rawPath, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return null;
        }

        $canonical = $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port) . rtrim($path, '/') . '/';

        return strlen($canonical) <= 2048 ? $canonical : null;
    }

    /** Scope a declared website to its tenant and preserve its assignment when HTTPS is enabled. */
    public static function digest(int $tenantId, string $canonicalSite): string
    {
        return hash('sha256', $tenantId . ':' . explode('://', $canonicalSite, 2)[1]);
    }
}
