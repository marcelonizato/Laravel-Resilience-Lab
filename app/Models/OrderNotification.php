<?php

namespace App\Models;

use App\Domain\Notifications\NotificationState;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The notification recorded for an order.
 *
 * @property string $id
 * @property string $order_id
 * @property string $idempotency_key
 * @property NotificationState $state
 * @property int $attempt_count
 * @property string|null $lease_owner
 * @property CarbonInterface|null $lease_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order|null $order
 */
class OrderNotification extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'notifications';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'idempotency_key',
        'state',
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
            'state' => NotificationState::class,
            'attempt_count' => 'integer',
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
