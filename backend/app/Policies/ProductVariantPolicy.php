<?php

namespace App\Policies;

use App\Models\ProductVariant;
use App\Models\User;

/**
 * Variants on the panel's stock page (stage 7-6). Staff and admin may see them and set the
 * stock count (updateStock, through StockAdjuster). Everything else about a variant (price,
 * SKU, label) is edited only with its product (ProductPolicy: admin), so update stays false.
 */
class ProductVariantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, ProductVariant $variant): bool
    {
        return $user->isStaff();
    }

    public function updateStock(User $user, ProductVariant $variant): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ProductVariant $variant): bool
    {
        return false;
    }

    public function delete(User $user, ProductVariant $variant): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, ProductVariant $variant): bool
    {
        return false;
    }

    public function forceDelete(User $user, ProductVariant $variant): bool
    {
        return false;
    }
}
