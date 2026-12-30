<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Models\User;
use App\Services\BookingProposalExpiry;
use Illuminate\Support\Facades\Schedule;
use App\Models\Business;
use App\Models\ClinicalChart;
use App\Support\ClinicalAccess;
use Illuminate\Support\Facades\DB;

Artisan::command('booking-proposals:expire', function () {
    $count = app(BookingProposalExpiry::class)->run();
    $this->info("Propuestas vencidas: {$count}");
})->purpose('Expire unanswered booking proposals');

Schedule::command('booking-proposals:expire')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('booking-payments:expire', function (): void {
    $this->info('Órdenes vencidas: '.app(\App\Services\BookingPayments::class)->expire());
});

Schedule::command('booking-payments:expire')->everyMinute()->withoutOverlapping();

Artisan::command('booking-payments:reconcile-test {reference}', function (\App\Services\MercadoPagoSandbox $sandbox, \App\Services\BookingPayments $payments): int {
    if (! $sandbox->available()) {
        $this->error('Mercado Pago no está habilitado en este entorno de pruebas.');

        return 1;
    }
    $order = \App\Models\BookingPaymentOrder::query()->where('provider', 'mercado_pago_test')
        ->where('reference', $this->argument('reference'))->first();
    if (! $order) {
        $this->error('No existe esa orden de Mercado Pago de prueba.');

        return 1;
    }
    try {
        $records = $sandbox->paymentsFor($order);
        foreach ($records as $record) {
            $payments->applyVerifiedSandboxPayment($order, $record);
        }
    } catch (\Illuminate\Http\Client\ConnectionException|\Symfony\Component\HttpKernel\Exception\HttpException) {
        $this->error('La consulta de prueba falló o devolvió un pago que requiere revisión.');

        return 1;
    }
    $this->info('Pagos verificados: '.count($records).'. Estado: '.$order->refresh()->statusLabel());

    return 0;
});

Artisan::command('google-calendar:sync', function () {
    $count = app(\App\Services\GoogleCalendarSync::class)->run();
    $this->info("Operaciones de calendario revisadas: {$count}");
});

Schedule::command('google-calendar:sync')->everyMinute()->withoutOverlapping(10);

Artisan::command('clinical:access {businessId} {chartNumber} {email} {--revoke} {--actor=} {--reason=}', function (string $businessId, string $chartNumber, string $email): int {
    $business = Business::findOrFail($businessId);
    $chart = ClinicalChart::where('business_id', $business->id)->where('number', $chartNumber)->firstOrFail();
    $actor = User::where('email', $this->option('actor'))->first();
    $recipient = User::where('email', $email)->first();
    $professional = app(ClinicalAccess::class)->professional($business, $recipient);
    $reason = trim((string) $this->option('reason'));
    if (! $actor || ! $professional || $reason === '' || mb_strlen($reason) > 500) {
        $this->error('Indica un operador identificable, un profesional habilitado y un motivo de hasta 500 caracteres.');

        return self::FAILURE;
    }

    DB::transaction(function () use ($business, $chart, $actor, $professional, $reason): void {
        $grant = ['clinical_chart_id' => $chart->id, 'professional_id' => $professional->id, 'user_id' => $professional->user_id];
        $revoke = $this->option('revoke');
        $assignments = DB::table('clinical_chart_professional');
        if ($revoke) {
            $assignments->where($grant)->delete();
        } else {
            $assignments->insertOrIgnore($grant);
        }
        DB::table('clinical_audit_events')->insert([
            'business_id' => $business->id, 'actor_id' => $actor->id, 'clinical_chart_id' => $chart->id,
            'action' => $revoke ? 'access_revoked' : 'access_granted',
            'context' => json_encode(['professional_id' => $professional->id, 'user_id' => $professional->user_id, 'reason' => $reason], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
        ]);
    });
    $this->info('Autorización actualizada.');

    return self::SUCCESS;
})->purpose('Manage an authorized clinical chart grant from the restricted server console');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('platform:superadmin {email}', function (string $email): int {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error("No existe un usuario con el correo {$email}. Primero registralo en TREBBIA.");

        return self::FAILURE;
    }

    $user->update([
        'platform_role' => 'superadmin',
        'platform_permissions' => ['*'],
        'platform_access_enabled_at' => now(),
    ]);

    $this->info("{$email} ahora es Superadmin de TREBBIA.");

    return self::SUCCESS;
})->purpose('Promote an existing TREBBIA user to platform superadmin');
