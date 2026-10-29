<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One readable entry on an order timeline.
 *
 * @property int $id
 * @property string $order_id
 * @property string $type
 * @property string $message
 * @property string|null $from_state
 * @property string|null $to_state
 * @property string $correlation_id
 * @property array<string, mixed>|null $context
 * @property Carbon|null $created_at
 */
class OrderEvent extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'type',
        'message',
        'from_state',
        'to_state',
        'correlation_id',
        'context',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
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
