<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * Orders. A customer sees only their own orders (the API also looks them up only among the
 * user's orders, so another user's number is a 404). Staff and admin see all of them in the
 * panel (stage 7-6). Nobody edits or deletes an order; its status changes only through
 * OrderStatusChanger, by staff or admin (changeStatus), and only along OrderStatus::next().
 * Customers never cancel (stage 7 decision 7).
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Order $order): bool
    {
        return $order->user_id === $user->id || $user->isStaff();
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function changeStatus(User $user, Order $order): bool
    {
        return $user->isStaff();
    }

    /** The browser print page in the panel. */
    public function print(User $user, Order $order): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, Order $order): bool
    {
        return false;
    }

    public function delete(User $user, Order $order): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Order $order): bool
    {
        return false;
    }

    public function forceDelete(User $user, Order $order): bool
    {
        return false;
    }
}
