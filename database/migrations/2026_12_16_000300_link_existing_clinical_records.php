<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('businesses')->select('id')->chunkById(100, function ($businesses): void {
            foreach ($businesses as $business) {
                DB::transaction(function () use ($business): void {
                    DB::table('businesses')->where('id', $business->id)->lockForUpdate()->first();
                    $number = (int) DB::table('clinical_charts')->where('business_id', $business->id)
                        ->orderByDesc('number')->lockForUpdate()->value('number');

                    DB::table('clinical_records')->where('business_id', $business->id)->whereNull('clinical_chart_id')
                        ->whereExists(fn ($query) => $query->selectRaw('1')->from('clients')
                            ->whereColumn('clients.id', 'clinical_records.client_id')
                            ->whereColumn('clients.business_id', 'clinical_records.business_id'))
                        ->select('client_id')->distinct()->chunkById(200, function ($patients) use ($business, &$number): void {
                            foreach ($patients as $patient) {
                                $chart = DB::table('clinical_charts')->where('business_id', $business->id)
                                    ->where('client_id', $patient->client_id)->value('id');
                                if (! $chart) {
                                    $chart = DB::table('clinical_charts')->insertGetId([
                                        'business_id' => $business->id, 'client_id' => $patient->client_id,
                                        'number' => ++$number, 'created_at' => now(), 'updated_at' => now(),
                                    ]);
                                }

                                DB::table('clinical_records')->where('business_id', $business->id)->whereNull('clinical_chart_id')
                                    ->where('client_id', $patient->client_id)->update(['clinical_chart_id' => $chart]);
                            }
                        }, 'client_id');
                }, 3);
            }
        });
    }

    public function down(): void
    {
        throw new LogicException('La reversión requiere restaurar un respaldo para conservar la historia clínica.');
    }
};
