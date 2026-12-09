<?php

namespace App\Support\Providers;

use InvalidArgumentException;

class ProviderResolver
{
    /**
     * The generic provider's replay settings; the container builds the resolver from
     * GENERIC_REQUIRE_SIGNED_TIMESTAMP and GENERIC_TIMESTAMP_TOLERANCE_SECONDS.
     */
    public function __construct(
        private readonly bool $genericRequiresSignedTimestamp = false,
        private readonly int $genericToleranceSeconds = 300,
    ) {}

    public function for(string $provider): Provider
    {
        return match ($provider) {
            'stripe' => new StripeProvider,
            'github' => new GithubProvider,
            'shopify' => new ShopifyProvider,
            'generic' => new GenericProvider($this->genericRequiresSignedTimestamp, $this->genericToleranceSeconds),
            default => throw new InvalidArgumentException("Unknown provider [{$provider}]."),
        };
    }
}
