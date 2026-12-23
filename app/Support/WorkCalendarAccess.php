<?php

namespace App\Support;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\User;

class WorkCalendarAccess
{
    public static function manages(Business $business): bool
    {
        return in_array($business->pivot?->role, [BusinessUser::ROLE_OWNER, BusinessUser::ROLE_ADMIN], true);
    }

    public static function profiles(Business $business, User $user)
    {
        return $business->professionals()->where('is_active', true)
            ->when(! self::manages($business), fn ($query) => $query->where('user_id', $user->id));
    }

    public static function authorizeProfessional(Business $business, ?int $professional): void
    {
        if ($business->pivot?->role === BusinessUser::ROLE_PROFESSIONAL) {
            abort_unless($professional && self::profiles($business, auth()->user())->whereKey($professional)->exists(), 403);
        }
    }
}
