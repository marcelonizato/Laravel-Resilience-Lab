<?php

namespace App\Models;

use App\Domain\Orders\OrderStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * An order owned by one demonstration user.
 *
 * Totals are integer USD cents. Payment and shipment state live on their own rows.
 *
 * @property string $id
 * @property int $user_id
 * @property OrderStatus $status
 * @property string $currency
 * @property int $subtotal_cents
 * @property int $shipping_cents
 * @property int $total_cents
 * @property string|null $shipping_quote_id
 * @property string|null $destination_city
 * @property string|null $destination_country_code
 * @property string $correlation_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read ShippingQuote|null $shippingQuote
 * @property-read PaymentOperation|null $payment
 * @property-read Shipment|null $shipment
 * @property-read OrderNotification|null $notification
 */
class Order extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'status',
        'currency',
        'subtotal_cents',
        'shipping_cents',
        'total_cents',
        'shipping_quote_id',
        'destination_city',
        'destination_country_code',
        'correlation_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'subtotal_cents' => 'integer',
            'shipping_cents' => 'integer',
            'total_cents' => 'integer',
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
     * @return BelongsTo<ShippingQuote, $this>
     */
    public function shippingQuote(): BelongsTo
    {
        return $this->belongsTo(ShippingQuote::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasOne<PaymentOperation, $this>
     */
    public function payment(): HasOne
    {
        return $this->hasOne(PaymentOperation::class);
    }

    /**
     * @return HasOne<Shipment, $this>
     */
    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class);
    }

    /**
     * @return HasOne<OrderNotification, $this>
     */
    public function notification(): HasOne
    {
        return $this->hasOne(OrderNotification::class);
    }

    /**
     * @return HasMany<OrderEvent, $this>
     */
    public function timelineEvents(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return HasMany<IntegrationAttempt, $this>
     */
    public function integrationAttempts(): HasMany
    {
        return $this->hasMany(IntegrationAttempt::class)->orderBy('created_at')->orderBy('id');
    }
}
