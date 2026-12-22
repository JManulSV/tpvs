<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\User;

/** SPEC 41: only EDITOR writes the receivers catalog; reading it is covered by CompanyPolicy::view. */
class CompanyReceiverPolicy
{
    public function create(User $user, Company $company): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function update(User $user, CompanyReceiver $receiver): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function delete(User $user, CompanyReceiver $receiver): bool
    {
        return $user->role === UserRole::EDITOR;
    }
}
