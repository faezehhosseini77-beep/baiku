<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\User;

/**
 * B-7-5 and decision 2 of stage 6: staff may only look at categories; only admin changes them.
 * A category with products or subcategories is never deleted (deactivate it instead);
 * the foreign keys refuse it too.
 */
class CategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Category $category): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Category $category): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Category $category): bool
    {
        return $user->isAdmin()
            && ! $category->products()->exists()
            && ! $category->children()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false; // one at a time, each through delete()
    }

    public function restore(User $user, Category $category): bool
    {
        return false;
    }

    public function forceDelete(User $user, Category $category): bool
    {
        return false;
    }
}
