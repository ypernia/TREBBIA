<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookingNotification extends Model
{
    public const ACCEPTED = 'proposal_accepted';

    public const REJECTED = 'proposal_rejected';

    private const TEAM_ROLES = [BusinessUser::ROLE_OWNER, BusinessUser::ROLE_ADMIN, BusinessUser::ROLE_RECEPTIONIST];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'proposed_at' => 'immutable_datetime'];
    }

    public function bookingRequest()
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public static function inbox(Business $business, User $user): Builder
    {
        $membership = $business->businessUsers()->where('user_id', $user->id)->where('is_active', true)->first();
        $query = self::query()->where('business_id', $business->id)->where('user_id', $user->id);

        if (in_array($membership?->role, self::TEAM_ROLES, true)) {
            return $query;
        }

        return $membership?->role === BusinessUser::ROLE_PROFESSIONAL
            ? $query->whereIn('professional_id', $business->professionals()->where('user_id', $user->id)->where('is_active', true)->select('id'))
            : $query->whereRaw('1 = 0');
    }

    public static function recordProposalResponse(Business $business, BookingRequest $bookingRequest, string $type): void
    {
        $proposal = $bookingRequest->source_metadata['alternative_proposal'];
        $professional = $business->professionals()->find($proposal['professional_id']);
        $members = $business->businessUsers()->where('is_active', true)->where(function (Builder $query) use ($professional): void {
            $query->whereIn('role', self::TEAM_ROLES);
            if ($professional?->is_active && $professional->user_id) {
                $query->orWhere(fn (Builder $assigned) => $assigned
                    ->where('role', BusinessUser::ROLE_PROFESSIONAL)->where('user_id', $professional->user_id));
            }
        })->pluck('user_id')->unique();
        $now = now();
        $proposedAt = CarbonImmutable::parse($proposal['proposed_starts_at'])->utc();

        self::query()->upsert($members->map(fn ($userId) => [
            'business_id' => $business->id,
            'user_id' => $userId,
            'booking_request_id' => $bookingRequest->id,
            'professional_id' => $professional?->id,
            'type' => $type,
            'proposed_at' => $proposedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all(), ['booking_request_id', 'user_id'], ['updated_at']);
    }

    public function title(): string
    {
        return $this->type === self::ACCEPTED ? 'Cliente aceptó el horario' : 'Cliente rechazó el horario';
    }
}
