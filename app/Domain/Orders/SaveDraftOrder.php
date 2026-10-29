<?php

namespace App\Domain\Orders;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves an order without a shipping quote, payment, or provider call.
 */
final class SaveDraftOrder
{
    /**
     * Save a draft for the authenticated user.
     *
     * @param  list<array{product_id: int|string, quantity: int|string}>  $items
     */
    public function save(User $user, array $items): Order
    {
        return DB::transaction(function () use ($user, $items): Order {
            $normalized = [];

            foreach ($items as $item) {
                $normalized[] = [
                    'product_id' => (int) $item['product_id'],
                    'quantity' => (int) $item['quantity'],
                ];
            }

            $products = Product::query()
                ->whereIn('id', array_column($normalized, 'product_id'))
                ->where('is_active', true)
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($normalized)) {
                throw ValidationException::withMessages([
                    'items' => 'One or more products are unavailable.',
                ]);
            }

            $lines = [];
            $subtotal = 0;

            foreach ($normalized as $item) {
                /** @var Product $product */
                $product = $products->get($item['product_id']);
                $lineTotal = $product->price_cents * $item['quantity'];
                $subtotal += $lineTotal;
                $lines[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $item['quantity'],
                    'unit_price_cents' => $product->price_cents,
                    'currency' => 'USD',
                    'line_total_cents' => $lineTotal,
                ];
            }

            $order = Order::query()->create([
                'user_id' => $user->id,
                'status' => OrderStatus::Draft,
                'currency' => 'USD',
                'subtotal_cents' => $subtotal,
                'shipping_cents' => 0,
                'total_cents' => $subtotal,
                'correlation_id' => (string) Str::uuid(),
            ]);

            $order->items()->createMany($lines);

            $order->timelineEvents()->create([
                'type' => 'order.draft_saved',
                'message' => 'Draft saved. Confirmation is blocked until a valid shipping quote is attached.',
                'to_state' => OrderStatus::Draft->value,
                'correlation_id' => $order->correlation_id,
            ]);

            return $order;
        });
    }
}
