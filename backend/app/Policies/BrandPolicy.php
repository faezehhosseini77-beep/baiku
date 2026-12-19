<?php

namespace App\Policies;

use App\Models\Brand;
use App\Models\User;

/**
 * B-7-5 and decision 2 of stage 6: staff may only look at brands; only admin changes them.
 * A brand with products is never deleted (deactivate it instead);
 * the foreign keys refuse it too.
 */
class BrandPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Brand $brand): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Brand $brand): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Brand $brand): bool
    {
        return $user->isAdmin() && ! $brand->products()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false; // one at a time, each through delete()
    }

    public function restore(User $user, Brand $brand): bool
    {
        return false;
    }

    public function forceDelete(User $user, Brand $brand): bool
    {
        return false;
    }
}
