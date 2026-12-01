<?php

namespace App\Security;

use App\Support\NonRetryableDeliveryFailure;
use Illuminate\Http\Client\ConnectionException;

/**
 * The destination URL points at an address hook-relay will not connect to.
 *
 * Extends ConnectionException so the delivery job records it as a failed
 * attempt with this message, exactly like a refused connection. Retrying gets
 * the same refusal, so the delivery goes to the DLQ after this one attempt.
 */
class BlockedDestinationException extends ConnectionException implements NonRetryableDeliveryFailure {}
