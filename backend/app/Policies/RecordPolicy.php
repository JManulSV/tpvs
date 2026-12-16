<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Record;
use App\Models\User;

class RecordPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [UserRole::EDITOR, UserRole::VIEWER], true);
    }

    public function view(User $user, Record $record): bool
    {
        return in_array($user->role, [UserRole::EDITOR, UserRole::VIEWER], true);
    }

    public function viewImage(User $user, Record $record): bool
    {
        return $this->view($user, $record);
    }

    public function viewDelivery(User $user, Record $record): bool
    {
        return $this->view($user, $record);
    }

    public function viewReports(User $user): bool
    {
        return in_array($user->role, [UserRole::EDITOR, UserRole::VIEWER], true);
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function update(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function uploadImage(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function prepareDelivery(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function generateDeliveryDocument(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function confirm(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function cancel(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }

    public function delete(User $user, Record $record): bool
    {
        return $user->role === UserRole::EDITOR;
    }
}
