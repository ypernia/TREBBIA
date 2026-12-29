<?php

use App\Models\Business;
use App\Services\BookingPayments;
use App\Support\BookingTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || ! preg_match('/^trebbia_recaudos_test_[a-z0-9]+$/D', config('database.connections.mysql.database') ?? '')
    || config('database.connections.mysql.host') !== '127.0.0.1' || config('database.default') !== 'mysql') {
    exit(3);
}

[$businessId, $serviceId, $professionalId, $clock, $reference, $barrier] = array_slice($argv, 1);
$business = Business::findOrFail($businessId);
touch($barrier.'.'.$reference);
$deadline = microtime(true) + 10;
while (! is_file($barrier)) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(10000);
    clearstatcache(true, $barrier);
}
try {
    app(BookingPayments::class)->start($business, [
        'service_id' => (int) $serviceId,
        'professional_id' => (int) $professionalId,
        'starts_at' => BookingTime::fromStorage($clock, $business->timezone),
        'source_reference' => $reference,
    ]);
    echo "won\n";
} catch (ValidationException $exception) {
    if (! isset($exception->errors()['starts_at'])) {
        throw $exception;
    }
    echo "occupied\n";
}
