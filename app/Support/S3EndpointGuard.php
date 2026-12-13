<?php

namespace App\Support;

use App\Exceptions\S3EndpointNotAllowedException;

/**
 * Resolves an S3 endpoint once, refuses loopback, private, link-local and other
 * internal addresses, and returns HTTP client options that pin the connection to
 * the vetted addresses so a later DNS answer cannot redirect the request.
 */
class S3EndpointGuard
{
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:db8::/32',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /**
     * @return array{endpoint: string, http: array<string, mixed>}
     *
     * @throws S3EndpointNotAllowedException
     */
    public static function prepare(?string $endpoint): array
    {
        $endpoint = trim((string) $endpoint);
        $parts = parse_url($endpoint);
        if ($endpoint === '' || $parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new S3EndpointNotAllowedException('The S3 endpoint must be a valid http or https URL.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new S3EndpointNotAllowedException('The S3 endpoint must use http or https.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new S3EndpointNotAllowedException('The S3 endpoint must not contain credentials, a query string, or a fragment.');
        }

        $path = $parts['path'] ?? '';
        if ($path !== '' && ! preg_match('#^/[A-Za-z0-9._~/-]*$#', $path)) {
            throw new S3EndpointNotAllowedException('The S3 endpoint path contains invalid characters.');
        }

        $host = strtolower($parts['host']);
        $literal = trim($host, '[]');
        $isIpLiteral = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        if (! $isIpLiteral && ! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host)) {
            throw new S3EndpointNotAllowedException('The S3 endpoint host is not a valid hostname or IP address.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $urlHost = $isIpLiteral && str_contains($literal, ':') ? '['.$literal.']' : ($isIpLiteral ? $literal : $host);
        $canonical = $scheme.'://'.$urlHost.(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($path, '/');

        $http = ['allow_redirects' => false];

        if (self::isHostAllowedByAdministrator($isIpLiteral ? $literal : $host)) {
            return ['endpoint' => $canonical, 'http' => $http];
        }

        $addresses = $isIpLiteral ? [$literal] : self::resolve($host);
        if ($addresses === []) {
            throw new S3EndpointNotAllowedException('The S3 endpoint host could not be resolved.');
        }
        foreach ($addresses as $address) {
            if (self::isInternalAddress($address)) {
                throw new S3EndpointNotAllowedException(
                    'The S3 endpoint resolves to a loopback, private, link-local, or other internal address, which is not allowed. '.
                    'An instance administrator can allow this host with the S3_ALLOWED_INTERNAL_HOSTS environment variable.'
                );
            }
        }

        if (! $isIpLiteral) {
            if (! defined('CURLOPT_RESOLVE')) {
                throw new S3EndpointNotAllowedException('The PHP curl extension is required to connect to S3 storage.');
            }
            $pinned = implode(',', array_map(
                fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip,
                $addresses
            ));
            $http['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]];
        }

        return ['endpoint' => $canonical, 'http' => $http];
    }

    public static function isInternalAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        $packed = inet_pton($ip);
        foreach (self::BLOCKED_CIDRS as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $networkPacked = inet_pton($network);
            if (strlen($networkPacked) !== strlen($packed)) {
                continue;
            }
            if (self::inPrefix($packed, $networkPacked, (int) $bits)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        $records = @dns_get_record($host, DNS_AAAA);
        foreach ($records ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function isHostAllowedByAdministrator(string $host): bool
    {
        $allowed = config('constants.s3.allowed_internal_hosts', []);
        if (is_string($allowed)) {
            $allowed = explode(',', $allowed);
        }

        $allowed = array_filter(array_map(fn ($entry) => strtolower(trim((string) $entry, " \t\n\r\0\x0B[]")), $allowed));

        return in_array($host, $allowed, true);
    }

    private static function inPrefix(string $address, string $network, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}
