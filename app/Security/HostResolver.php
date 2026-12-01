<?php

namespace App\Security;

interface HostResolver
{
    /**
     * Resolve a hostname to the IP addresses an outbound request would use.
     *
     * @return list<string> IPv4 and/or IPv6 addresses; empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
