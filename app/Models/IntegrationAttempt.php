<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One recorded call to an external provider.
 *
 * Rows older than the configured retention window are deleted by the scheduler.
 *
 * @property int $id
 * @property string $provider
 * @property string $operation
 * @property string|null $order_id
 * @property string|null $operation_id
 * @property string|null $correlation_id
 * @property int $duration_ms
 * @property string $outcome
 * @property int|null $http_status
 * @property Carbon|null $created_at
 */
class IntegrationAttempt extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'operation',
        'order_id',
        'operation_id',
        'correlation_id',
        'duration_ms',
        'outcome',
        'http_status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'http_status' => 'integer',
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
