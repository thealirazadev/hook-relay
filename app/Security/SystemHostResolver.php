<?php

namespace App\Security;

/**
 * Resolves through the operating system's resolver (hosts file included), the
 * same lookup the HTTP client would otherwise do on its own.
 */
class SystemHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        if ($addresses === []) {
            $records = @dns_get_record($host, DNS_AAAA) ?: [];
            $addresses = array_column($records, 'ipv6');
        }

        return array_values(array_unique($addresses));
    }
}
