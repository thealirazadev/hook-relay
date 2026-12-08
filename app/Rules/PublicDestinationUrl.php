<?php

namespace App\Rules;

use App\Security\BlockedDestinationException;
use App\Security\DestinationGuard;
use App\Security\NonAsciiHostException;
use App\Security\UnresolvableDestinationException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects a destination URL that is, or currently resolves to, a non-public
 * address, so the operator hears about it when saving rather than from a dead
 * delivery. A host that does not resolve yet is accepted: delivery re-checks
 * every attempt, so this rule is early feedback, not the enforcement point.
 */
class PublicDestinationUrl implements ValidationRule
{
    public function __construct(private readonly DestinationGuard $guard) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        try {
            $this->guard->vet($value);
        } catch (NonAsciiHostException) {
            $fail('The :attribute host must be written in plain ASCII. Enter an internationalised domain name in its punycode (xn--) form.');
        } catch (BlockedDestinationException) {
            $fail('The :attribute points at a private, loopback or link-local address, which deliveries are not allowed to reach. Set DELIVERY_ALLOW_PRIVATE_NETWORKS=true for local development.');
        } catch (UnresolvableDestinationException) {
            // Accepted; checked again at delivery time.
        }
    }
}
