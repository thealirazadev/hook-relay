<?php

namespace Tests\Support;

use App\Security\HostResolver;

/**
 * Deterministic resolver for tests: no real DNS. Hosts without an explicit
 * answer resolve to a public address, so ordinary delivery tests are unaffected.
 */
class FakeHostResolver implements HostResolver
{
    public const PUBLIC_ADDRESS = '93.184.215.14';

    /** @var array<string, list<string>> */
    private array $answers = [];

    /** @var list<string> */
    public array $lookups = [];

    /** @param  list<string>  $addresses */
    public function answer(string $host, array $addresses): static
    {
        $this->answers[strtolower($host)] = $addresses;

        return $this;
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;

        return $this->answers[strtolower($host)] ?? [self::PUBLIC_ADDRESS];
    }
}
