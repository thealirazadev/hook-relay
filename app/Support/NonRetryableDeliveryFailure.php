<?php

namespace App\Support;

use Throwable;

/**
 * Marks a delivery failure that retrying cannot fix.
 *
 * When an attempt fails with an exception implementing this interface,
 * `DeliverEvent` records the attempt and moves the delivery straight to
 * `dead` instead of spending the rest of its retry budget on the same answer.
 * An operator can still requeue it from the DLQ once the cause is fixed.
 */
interface NonRetryableDeliveryFailure extends Throwable {}
