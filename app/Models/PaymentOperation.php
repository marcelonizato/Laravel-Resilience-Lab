<?php

namespace App\Models;

use App\Domain\Payments\PaymentState;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single payment identity for an order.
 *
 * The idempotency key is created once and reused for every provider attempt.
 *
 * @property string $id
 * @property string $order_id
 * @property string $idempotency_key
 * @property PaymentState $state
 * @property int $amount_cents
 * @property string $currency
 * @property string|null $provider_reference
 * @property int $event_version
 * @property CarbonInterface|null $reconciliation_deadline
 * @property int $attempt_count
 * @property string|null $lease_owner
 * @property CarbonInterface|null $lease_expires_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Order|null $order
 */
class PaymentOperation extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'idempotency_key',
        'state',
        'amount_cents',
        'currency',
        'provider_reference',
        'event_version',
        'reconciliation_deadline',
        'attempt_count',
        'lease_owner',
        'lease_expires_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => PaymentState::class,
            'amount_cents' => 'integer',
            'event_version' => 'integer',
            'attempt_count' => 'integer',
            'reconciliation_deadline' => 'datetime',
            'lease_expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
