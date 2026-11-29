<?php

namespace App\Policies;

use App\Models\ServiceCategory;
use App\Models\User;

final class ServiceCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isVerifiedAdmin($user);
    }

    public function view(User $user, ServiceCategory $category): bool
    {
        return $this->isVerifiedAdmin($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    public function update(User $user, ServiceCategory $category): bool
    {
        return $this->canManageCatalog($user);
    }

    public function publish(User $user, ServiceCategory $category): bool
    {
        return $this->canManageCatalog($user);
    }

    public function archive(User $user, ServiceCategory $category): bool
    {
        return $this->canManageCatalog($user);
    }

    public function restore(User $user, ServiceCategory $category): bool
    {
        return $this->canManageCatalog($user);
    }

    public function delete(User $user, ServiceCategory $category): bool
    {
        return $this->canManageCatalog($user);
    }

    private function canManageCatalog(User $user): bool
    {
        return $this->isVerifiedAdmin($user) && ($user->isOwner() || $user->can_manage_bookings === true);
    }

    private function isVerifiedAdmin(User $user): bool
    {
        return $user->hasVerifiedEmail() && $user->isAdmin();
    }
}
