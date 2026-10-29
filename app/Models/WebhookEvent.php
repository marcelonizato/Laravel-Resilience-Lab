<?php

namespace App\Models;

use App\Webhooks\WebhookState;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A validated provider webhook stored before any business effect.
 *
 * The provider and external id are unique, so a duplicate delivery is stored once.
 *
 * @property string $id
 * @property string $provider
 * @property string $external_id
 * @property string $event_type
 * @property int $event_version
 * @property array<string, mixed> $payload
 * @property string $signature_timestamp
 * @property CarbonInterface $received_at
 * @property WebhookState $state
 * @property int $attempts
 * @property CarbonInterface|null $available_at
 * @property string|null $lease_owner
 * @property CarbonInterface|null $lease_expires_at
 * @property CarbonInterface|null $processed_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class WebhookEvent extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'external_id',
        'event_type',
        'event_version',
        'payload',
        'signature_timestamp',
        'received_at',
        'state',
        'attempts',
        'available_at',
        'lease_owner',
        'lease_expires_at',
        'processed_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_version' => 'integer',
            'payload' => 'array',
            'state' => WebhookState::class,
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'available_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
