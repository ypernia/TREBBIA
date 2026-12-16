<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookingNotification extends Model
{
    public const ACCEPTED = 'proposal_accepted';

    public const REJECTED = 'proposal_rejected';

    public const REQUESTED = 'booking_requested';

    public const CANCELLED = 'booking_cancelled';

    public const RESCHEDULED = 'booking_rescheduled';

    public const EXPIRED = 'proposal_expired';

    public const LABELS = [
        self::ACCEPTED => 'Cliente aceptó el horario',
        self::REJECTED => 'Cliente rechazó el horario',
        self::REQUESTED => 'Nueva solicitud de reserva',
        self::CANCELLED => 'Cita cancelada',
        self::RESCHEDULED => 'Cita reprogramada',
        self::EXPIRED => 'Horario propuesto vencido',
    ];

    private const TEAM_ROLES = [BusinessUser::ROLE_OWNER, BusinessUser::ROLE_ADMIN, BusinessUser::ROLE_RECEPTIONIST];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'proposed_at' => 'immutable_datetime'];
    }

    public function bookingRequest()
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class)->withTrashed();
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
        self::record($business, $bookingRequest, $type,
            CarbonImmutable::parse($proposal['proposed_starts_at'])->utc(),
            (int) $proposal['professional_id'],
            $proposal['version'] ?? $proposal['proposed_at'] ?? 'legacy');
    }

    public static function recordSchedule(Business $business, Appointment|BookingRequest $reservation, string $type): void
    {
        self::record($business, $reservation, $type,
            CarbonImmutable::parse($reservation->getRawOriginal('starts_at'), $business->timezone)->utc(),
            $reservation->professional_id,
            (string) \Illuminate\Support\Str::uuid());
    }

    private static function record(Business $business, Appointment|BookingRequest $reservation, string $type, CarbonImmutable $startsAt, ?int $professionalId, string $version): void
    {
        $professional = $business->professionals()->find($professionalId);
        $members = $business->businessUsers()->where('is_active', true)->where(function (Builder $query) use ($professional): void {
            $query->whereIn('role', self::TEAM_ROLES);
            if ($professional?->is_active && $professional->user_id) {
                $query->orWhere(fn (Builder $assigned) => $assigned
                    ->where('role', BusinessUser::ROLE_PROFESSIONAL)->where('user_id', $professional->user_id));
            }
        })->pluck('user_id')->unique();
        $now = now();
        $eventKey = $type.':'.hash('sha256', implode(':', [$reservation->getTable(), $reservation->id, $version]));

        self::query()->upsert($members->map(fn ($userId) => [
            'business_id' => $business->id,
            'user_id' => $userId,
            'booking_request_id' => $reservation instanceof BookingRequest ? $reservation->id : null,
            'appointment_id' => $reservation instanceof Appointment ? $reservation->id : null,
            'event_key' => $eventKey,
            'professional_id' => $professional?->id,
            'type' => $type,
            'proposed_at' => $startsAt,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all(), ['user_id', 'event_key'], ['updated_at']);
    }

    public function title(): string
    {
        return self::LABELS[$this->type];
    }

    public function reservation(): Appointment|BookingRequest|null
    {
        return $this->appointment ?? $this->bookingRequest;
    }
}
