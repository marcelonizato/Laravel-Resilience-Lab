<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Stored response for one user, scope, and Idempotency-Key.
 *
 * @property int $id
 * @property int $user_id
 * @property string $scope
 * @property string $idempotency_key
 * @property string $payload_hash
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_body
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IdempotencyRequest extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'scope',
        'idempotency_key',
        'payload_hash',
        'response_status',
        'response_body',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
