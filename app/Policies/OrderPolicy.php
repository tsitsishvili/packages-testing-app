<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * An order is private to the user who placed it. Listing and placing orders
 * need no ability: the listing is already scoped to the signed-in user and a
 * new order is always created for them.
 */
class OrderPolicy
{
    /**
     * Determine whether the user can view the order or its shipment.
     */
    public function view(User $user, Order $order): bool
    {
        return $order->user()->is($user);
    }

    /**
     * Determine whether the user can change the order: update, cancel or ship it.
     */
    public function update(User $user, Order $order): bool
    {
        return $order->user()->is($user);
    }

    /**
     * Determine whether the user can delete the order.
     */
    public function delete(User $user, Order $order): bool
    {
        return $order->user()->is($user);
    }
}
