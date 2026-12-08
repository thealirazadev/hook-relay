<?php

namespace App\Security;

/**
 * The destination host is not written as a plain ASCII name or IP literal
 * (an internationalised or percent-encoded name), so it cannot be vetted and
 * pinned under the same name the HTTP client would connect to.
 */
class NonAsciiHostException extends BlockedDestinationException {}
