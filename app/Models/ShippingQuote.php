<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A priced shipping offer that must still be valid when an order is confirmed.
 *
 * @property string $id
 * @property int $user_id
 * @property string $city
 * @property string $country_code
 * @property int $amount_cents
 * @property string $currency
 * @property string $provider_reference
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingQuote extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'city',
        'country_code',
        'amount_cents',
        'currency',
        'provider_reference',
        'expires_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether the quote can still be used to confirm an order.
     */
    public function isUsable(): bool
    {
        return $this->expires_at->greaterThan(now());
    }
}
