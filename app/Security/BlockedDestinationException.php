<?php

namespace App\Security;

use Illuminate\Http\Client\ConnectionException;

/**
 * The destination URL points at an address hook-relay will not connect to.
 *
 * Extends ConnectionException so the delivery job records it as a failed
 * attempt with this message, exactly like a refused connection.
 */
class BlockedDestinationException extends ConnectionException {}
