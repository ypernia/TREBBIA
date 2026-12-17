<?php

namespace App\Support;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\ClinicalChart;
use App\Models\Professional;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ClinicalAccess
{
    public function professional(?Business $business, ?User $user): ?Professional
    {
        if (! $business || ! $user || $user->platform_role === 'superadmin') {
            return null;
        }

        $membership = $user->businessUsers()->where('business_id', $business->id)->where('is_active', true)->first();

        if (! $membership || $membership->role === BusinessUser::ROLE_RECEPTIONIST) {
            return null;
        }

        return $business->professionals()->where('user_id', $user->id)->where('is_active', true)->first();
    }

    public function charts(Professional $professional): Builder
    {
        return ClinicalChart::query()->where('business_id', $professional->business_id)
            ->whereHas('professionals', fn (Builder $query) => $query->whereKey($professional->id)
                ->where('clinical_chart_professional.user_id', $professional->user_id));
    }

    public function audit(Professional $professional, string $action, ?ClinicalChart $chart = null, ?int $record = null, array $context = []): void
    {
        DB::table('clinical_audit_events')->insert([
            'business_id' => $professional->business_id,
            'actor_id' => $professional->user_id,
            'clinical_chart_id' => $chart?->id,
            'clinical_record_id' => $record,
            'action' => $action,
            'context' => $context ? json_encode($context, JSON_THROW_ON_ERROR) : null,
            'created_at' => now('UTC'),
        ]);
    }
}
