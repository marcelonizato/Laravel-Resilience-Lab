<?php

namespace App\Integrations;

/**
 * Classified result of one call to an external provider.
 */
enum ProviderOutcome: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Unknown = 'unknown';
    case Transient = 'transient';
}
