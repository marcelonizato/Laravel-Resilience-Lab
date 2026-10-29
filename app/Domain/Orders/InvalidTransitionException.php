<?php

namespace App\Domain\Orders;

use RuntimeException;

/**
 * Raised when a state change is not allowed.
 */
final class InvalidTransitionException extends RuntimeException {}
