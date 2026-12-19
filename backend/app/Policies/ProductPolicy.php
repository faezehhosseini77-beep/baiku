<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

/**
 * Products (B-7-5): staff and admin add, edit and archive products. Nobody deletes one:
 * archive (is_active = false) keeps the rows that orders point to.
 */
class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Product $product): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, Product $product): bool
    {
        return $user->isStaff();
    }

    /**
     * Archive = hide from the store. Only for a product that is still active.
     */
    public function archive(User $user, Product $product): bool
    {
        return $user->isStaff() && $product->is_active;
    }

    public function delete(User $user, Product $product): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Product $product): bool
    {
        return false;
    }

    public function forceDelete(User $user, Product $product): bool
    {
        return false;
    }
}
