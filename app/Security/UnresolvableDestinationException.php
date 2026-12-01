<?php

namespace App\Security;

use Illuminate\Http\Client\ConnectionException;

/** The destination host did not resolve, so there is no vetted address to connect to. */
class UnresolvableDestinationException extends ConnectionException {}
