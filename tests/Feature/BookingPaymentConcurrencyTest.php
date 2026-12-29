<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BookingPaymentConcurrencyTest extends TestCase
{
    public function test_two_processes_cannot_hold_the_same_interval_in_mariadb(): void
    {
        $database = config('database.connections.mysql.database');
        if (DB::getDriverName() !== 'mysql' || config('database.connections.mysql.host') !== '127.0.0.1'
            || ! preg_match('/^trebbia_recaudos_test_[a-z0-9]+$/D', $database ?? '')) {
            $this->markTestSkipped('Requiere una base MariaDB local dedicada al test.');
        }
        $this->artisan('migrate')->assertSuccessful();
        $owner = User::factory()->create();
        $business = Business::create([
            'owner_id' => $owner->id, 'name' => 'Piloto concurrencia', 'slug' => 'piloto-concurrencia',
            'currency' => 'COP', 'timezone' => 'America/Bogota', 'status' => 'active',
        ]);
        $date = now($business->timezone)->addDays(2);
        $business->schedules()->create(['weekday' => $date->dayOfWeekIso, 'opens_at' => '08:00', 'closes_at' => '18:00', 'is_closed' => false]);
        $service = $business->services()->create(['name' => 'Sesión', 'price_type' => 'fixed', 'price_cents' => 5000000, 'duration_minutes' => 60, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Valeria', 'is_active' => true]);
        $business->bookingPaymentSetting()->create(['grant_mode' => 'courtesy', 'enabled' => true, 'mode' => 'full', 'provider' => 'simulated']);
        app(\App\Services\SubscriptionManager::class)->ensure($business);

        $workers = [];
        $barrier = storage_path('framework/'.\Illuminate\Support\Str::uuid().'.barrier');
        try {
            foreach (['one', 'two'] as $reference) {
                $worker = new Process([PHP_BINARY, base_path('tests/Support/booking-payment-worker.php'),
                    $business->id, $service->id, $professional->id, $date->toDateString().' 11:00:00', $reference, $barrier],
                    base_path(), ['APP_ENV' => 'testing', 'BOOKING_PAYMENTS_SIMULATOR' => 'true']);
                $worker->setTimeout(20)->start();
                $workers[] = $worker;
            }
            $limit = microtime(true) + 7;
            do {
                clearstatcache();
                $ready = is_file($barrier.'.one') && is_file($barrier.'.two');
                if (! $ready) {
                    usleep(10000);
                }
            } while (! $ready && microtime(true) < $limit);
            if (! $ready) {
                $this->fail(collect($workers)->map(fn (Process $worker) => $worker->getOutput().' '.$worker->getErrorOutput())->implode("\n"));
            }
            touch($barrier);
            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $results[] = trim(str_replace('ready', '', $worker->getOutput()));
            }
            $this->assertEqualsCanonicalizing(['won', 'occupied'], $results);
            $this->assertSame(1, $business->bookingPaymentHolds()->count());
            $this->assertSame(1, $business->bookingPaymentOrders()->count());
            $this->assertSame(0, $business->appointments()->count());
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            foreach ([$barrier, $barrier.'.one', $barrier.'.two'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
