<?php

namespace App\Integrations;

use RuntimeException;

/**
 * The provider simulator could not be controlled.
 *
 * The message is safe to show to an administrator and does not include the internal token.
 */
final class SimulatorUnreachable extends RuntimeException {}
