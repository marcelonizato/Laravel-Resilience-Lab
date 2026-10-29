<?php

namespace App\Models;

use App\Outbox\OutboxState;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A business event stored in the same transaction as the change it describes.
 *
 * @property string $id
 * @property string $type
 * @property int $version
 * @property array<string, mixed> $payload
 * @property OutboxState $state
 * @property int $attempts
 * @property CarbonInterface|null $available_at
 * @property string|null $lease_owner
 * @property CarbonInterface|null $lease_expires_at
 * @property CarbonInterface|null $published_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class OutboxMessage extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'version',
        'payload',
        'state',
        'attempts',
        'available_at',
        'lease_owner',
        'lease_expires_at',
        'published_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'payload' => 'array',
            'state' => OutboxState::class,
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }
}
