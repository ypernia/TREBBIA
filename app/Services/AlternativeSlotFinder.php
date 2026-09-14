<?php

namespace App\Services;

use App\Models\BookingRequest;
use App\Models\Business;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AlternativeSlotFinder
{
    public function __construct(private BookingEngine $booking) {}

    public function forBookingRequest(BookingRequest $bookingRequest, int $sameProfessionalLimit = 5, int $otherProfessionalLimit = 4): array
    {
        $bookingRequest->loadMissing(['business', 'service', 'professional', 'resource']);

        $business = $bookingRequest->business;
        $service = $bookingRequest->service;
        $requestedAt = CarbonImmutable::parse($bookingRequest->starts_at, $business->timezone);
        $resourceId = $bookingRequest->resource_id ? (int) $bookingRequest->resource_id : null;

        return [
            'requested_at' => $requestedAt,
            'is_available' => $this->booking->validateSlot(
                $business,
                $service,
                $requestedAt,
                $bookingRequest->professional_id,
                $resourceId,
            ) === [],
            'same_professional' => $this->sameProfessional($business, $service, (int) $bookingRequest->professional_id, $requestedAt, $resourceId, $sameProfessionalLimit),
            'other_professionals' => $this->otherProfessionals($business, $service, (int) $bookingRequest->professional_id, $requestedAt, $resourceId, $otherProfessionalLimit),
        ];
    }

    private function sameProfessional(Business $business, Service $service, int $professionalId, CarbonImmutable $requestedAt, ?int $resourceId, int $limit): Collection
    {
        $sameDay = $this->rankedSlots($business, $service, $professionalId, $requestedAt, $resourceId)
            ->take($limit);

        if ($sameDay->count() >= $limit) {
            return $sameDay->values();
        }

        $nextDays = collect();
        $cursor = $requestedAt->addDay()->startOfDay();

        while ($nextDays->count() < ($limit - $sameDay->count()) && $cursor->lessThanOrEqualTo($requestedAt->addDays(7)->startOfDay())) {
            $nextDays = $nextDays->merge(
                $this->booking->availableSlots($business, $service, $professionalId, $cursor, $resourceId)
                    ->take($limit - $sameDay->count() - $nextDays->count())
                    ->map(fn (CarbonImmutable $slot): array => [
                        'starts_at' => $slot,
                        'professional_id' => $professionalId,
                        'professional_name' => null,
                        'same_day' => false,
                    ])
            );

            $cursor = $cursor->addDay();
        }

        return $sameDay->merge($nextDays)->take($limit)->values();
    }

    private function otherProfessionals(Business $business, Service $service, int $currentProfessionalId, CarbonImmutable $requestedAt, ?int $resourceId, int $limit): Collection
    {
        return $this->booking->professionalsForService($business, $service)
            ->reject(fn ($professional): bool => (int) $professional->id === $currentProfessionalId)
            ->flatMap(function ($professional) use ($business, $service, $requestedAt, $resourceId): Collection {
                return $this->rankedSlots($business, $service, (int) $professional->id, $requestedAt, $resourceId)
                    ->take(2)
                    ->map(fn (array $slot): array => [
                        ...$slot,
                        'professional_name' => $professional->name,
                    ]);
            })
            ->sortBy([
                fn (array $a, array $b): int => abs($a['starts_at']->diffInMinutes($requestedAt, false)) <=> abs($b['starts_at']->diffInMinutes($requestedAt, false)),
                fn (array $a, array $b): int => $a['starts_at']->timestamp <=> $b['starts_at']->timestamp,
            ])
            ->take($limit)
            ->values();
    }

    private function rankedSlots(Business $business, Service $service, int $professionalId, CarbonImmutable $requestedAt, ?int $resourceId): Collection
    {
        return $this->booking->availableSlots($business, $service, $professionalId, $requestedAt->startOfDay(), $resourceId)
            ->reject(fn (CarbonImmutable $slot): bool => $slot->equalTo($requestedAt))
            ->sortBy([
                fn (CarbonImmutable $a, CarbonImmutable $b): int => abs($a->diffInMinutes($requestedAt, false)) <=> abs($b->diffInMinutes($requestedAt, false)),
                fn (CarbonImmutable $a, CarbonImmutable $b): int => $a->timestamp <=> $b->timestamp,
            ])
            ->values()
            ->map(fn (CarbonImmutable $slot): array => [
                'starts_at' => $slot,
                'professional_id' => $professionalId,
                'professional_name' => null,
                'same_day' => $slot->isSameDay($requestedAt),
            ]);
    }
}
