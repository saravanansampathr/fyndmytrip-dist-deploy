<?php

namespace App\Domains\Approvals\Exceptions;

use RuntimeException;

/**
 * The approved money action itself could not be done (the deposit was
 * already handled, the booking can no longer be refunded, …). Everything it
 * started is rolled back and the request is recorded as failed.
 */
class MoneyActionFailed extends RuntimeException {}
