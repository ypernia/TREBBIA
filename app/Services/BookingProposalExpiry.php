<?php

namespace App\Services;

use App\Models\BookingNotification;
use App\Models\BookingRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BookingProposalExpiry
{
    public static function deadline(array $proposal): CarbonImmutable
    {
        return CarbonImmutable::parse($proposal['proposed_at'])->addDays(7)
            ->min(CarbonImmutable::parse($proposal['proposed_starts_at']));
    }

    public function run(): int
    {
        $count = 0;
        BookingRequest::query()
            ->where('status', BookingRequest::STATUS_PENDING)
            ->where('source_metadata->alternative_proposal->status', 'proposed')
            ->select('id')->chunkById(100, function ($requests) use (&$count): void {
                foreach ($requests as $request) {
                    $count += (int) DB::transaction(function () use ($request): bool {
                        $locked = BookingRequest::query()->lockForUpdate()->find($request->id);
                        $proposal = $locked?->source_metadata['alternative_proposal'] ?? [];

                        if ($locked?->status !== BookingRequest::STATUS_PENDING || ($proposal['status'] ?? null) !== 'proposed'
                            || now()->lt(self::deadline($proposal))) {
                            return false;
                        }

                        $metadata = $locked->source_metadata;
                        $metadata['alternative_proposal']['status'] = 'expired';
                        $metadata['alternative_proposal']['expired_at'] = now()->toISOString();
                        $locked->update(['source_metadata' => $metadata]);
                        BookingNotification::recordProposalResponse($locked->business, $locked, BookingNotification::EXPIRED);

                        return true;
                    });
                }
            });

        return $count;
    }
}
