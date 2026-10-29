<?php

namespace App\Domain\Orders;

use App\Domain\Payments\PaymentState;
use App\Models\IdempotencyRequest;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\Product;
use App\Models\ShippingQuote;
use App\Models\User;
use App\Outbox\OutboxState;
use App\Outbox\OutboxType;
use App\Outbox\PublishOutboxMessages;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Confirms an order, its payment identity, and the OrderPlaced outbox event in one transaction.
 */
final class PlaceOrder
{
    /**
     * Create the placement command.
     */
    public function __construct(
        private readonly CanonicalPayload $canonicalPayload,
        private readonly OrderEventRecorder $events,
        private readonly PublishOutboxMessages $publisher,
    ) {}

    /**
     * Place an order or replay the original response for the same key and payload.
     *
     * @param  array{quote_id: string, items: list<array{product_id: int|string, quantity: int|string}>}  $payload
     */
    public function place(User $user, string $idempotencyKey, array $payload): IdempotentResponse
    {
        $normalized = $this->normalize($payload);
        $hash = $this->canonicalPayload->hash($normalized);

        try {
            $response = DB::transaction(function () use ($user, $idempotencyKey, $hash, $normalized): IdempotentResponse {
                $record = IdempotencyRequest::query()->create([
                    'user_id' => $user->id,
                    'scope' => 'orders.place',
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $hash,
                ]);

                $body = $this->createPlacedOrder($user, $normalized);
                $record->response_status = 202;
                $record->response_body = $body;
                $record->save();

                return new IdempotentResponse(202, $body, false);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $response = $this->replay($user, $idempotencyKey, $hash, $exception);
        }

        $this->publishQuietly();

        return $response;
    }

    /**
     * @param  array{quote_id: string, items: list<array{product_id: int, quantity: int}>}  $payload
     * @return array<string, mixed>
     */
    private function createPlacedOrder(User $user, array $payload): array
    {
        $quote = ShippingQuote::query()
            ->whereKey($payload['quote_id'])
            ->where('user_id', $user->id)
            ->first();

        if ($quote === null || ! $quote->isUsable() || $quote->currency !== 'USD') {
            throw ValidationException::withMessages([
                'quote_id' => 'The shipping quote is missing, expired, or belongs to another account. Request a new quote before confirming the order.',
            ]);
        }

        $lines = $this->lines($payload['items']);
        $subtotal = array_sum(array_column($lines, 'line_total_cents'));
        $shipping = $quote->amount_cents;
        $correlationId = (string) Str::uuid();

        $order = Order::query()->create([
            'user_id' => $user->id,
            'status' => OrderStatus::Placed,
            'currency' => 'USD',
            'subtotal_cents' => $subtotal,
            'shipping_cents' => $shipping,
            'total_cents' => $subtotal + $shipping,
            'shipping_quote_id' => $quote->id,
            'destination_city' => $quote->city,
            'destination_country_code' => $quote->country_code,
            'correlation_id' => $correlationId,
        ]);

        $order->items()->createMany($lines);

        $payment = PaymentOperation::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'state' => PaymentState::Pending,
            'amount_cents' => $order->total_cents,
            'currency' => 'USD',
        ]);

        OutboxMessage::query()->create([
            'type' => OutboxType::OrderPlaced,
            'version' => 1,
            'payload' => [
                'order_id' => $order->id,
                'payment_operation_id' => $payment->id,
                'correlation_id' => $correlationId,
            ],
            'state' => OutboxState::Pending,
        ]);

        $this->events->record($order, 'order.placed', 'Order placed.', null, OrderStatus::Placed->value);

        return [
            'order_id' => $order->id,
            'status' => OrderStatus::Placed->value,
            'tracking_url' => url('/orders/'.$order->id),
            'correlation_id' => $correlationId,
        ];
    }

    /**
     * @param  list<array{product_id: int|string, quantity: int|string}>  $items
     * @return list<array{product_id: int, product_name: string, quantity: int, unit_price_cents: int, currency: string, line_total_cents: int}>
     */
    private function lines(array $items): array
    {
        $normalized = $this->normalizeItems($items);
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

        foreach ($normalized as $item) {
            /** @var Product $product */
            $product = $products->get($item['product_id']);

            if ($product->currency !== 'USD') {
                throw ValidationException::withMessages([
                    'items' => 'Every product on an order must be priced in USD.',
                ]);
            }

            $lines[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => $item['quantity'],
                'unit_price_cents' => $product->price_cents,
                'currency' => 'USD',
                'line_total_cents' => $product->price_cents * $item['quantity'],
            ];
        }

        return $lines;
    }

    /**
     * @param  array{quote_id: string, items: list<array{product_id: int|string, quantity: int|string}>}  $payload
     * @return array{quote_id: string, items: list<array{product_id: int, quantity: int}>}
     */
    private function normalize(array $payload): array
    {
        return [
            'quote_id' => $payload['quote_id'],
            'items' => $this->normalizeItems($payload['items']),
        ];
    }

    /**
     * @param  list<array{product_id: int|string, quantity: int|string}>  $items
     * @return list<array{product_id: int, quantity: int}>
     */
    private function normalizeItems(array $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            $normalized[] = [
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
            ];
        }

        return $normalized;
    }

    /**
     * Replay a committed response, or reject a key that was used for another payload.
     */
    private function replay(User $user, string $idempotencyKey, string $hash, UniqueConstraintViolationException $exception): IdempotentResponse
    {
        $existing = IdempotencyRequest::query()
            ->where('user_id', $user->id)
            ->where('scope', 'orders.place')
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing === null) {
            throw $exception;
        }

        if (! hash_equals($existing->payload_hash, $hash)) {
            throw new IdempotencyConflictException;
        }

        if ($existing->response_body === null || $existing->response_status === null) {
            throw new IdempotencyConflictException('A request with this Idempotency-Key is already in progress.');
        }

        return new IdempotentResponse($existing->response_status, $existing->response_body, true);
    }

    /**
     * Publish after the order transaction commits. A queue outage leaves the outbox pending.
     */
    private function publishQuietly(): void
    {
        try {
            $this->publisher->publish();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
