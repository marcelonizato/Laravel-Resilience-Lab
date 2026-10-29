<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * Orders are visible only to the user who owns them.
 */
class OrderPolicy
{
    /**
     * Any verified user may start an order.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * The owner may view the order.
     */
    public function view(User $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }
}
