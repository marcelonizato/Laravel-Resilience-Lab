<?php

namespace ProviderSimulator;

/**
 * Pauses request handling so timeout scenarios can outlast a client deadline.
 */
interface Sleeper
{
    /**
     * Pause for the given number of milliseconds.
     */
    public function sleepMilliseconds(int $milliseconds): void;
}
