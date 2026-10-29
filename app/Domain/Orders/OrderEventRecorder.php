<?php

namespace App\Domain\Orders;

use App\Models\Order;

/**
 * Appends a readable timeline entry inside the caller's transaction.
 */
final class OrderEventRecorder
{
    /**
     * Record one timeline entry for an order.
     *
     * @param  array<string, scalar|null>  $context
     */
    public function record(
        Order $order,
        string $type,
        string $message,
        ?string $from,
        ?string $to,
        array $context = [],
    ): void {
        $order->timelineEvents()->create([
            'type' => $type,
            'message' => $message,
            'from_state' => $from,
            'to_state' => $to,
            'correlation_id' => $order->correlation_id,
            'context' => $context,
        ]);
    }
}
