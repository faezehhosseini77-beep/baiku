<?php

/**
 * One checkout in its own PHP process, for ConcurrentCheckoutTest (architecture B-6-5:
 * "two real processes on baiku_test").
 *
 * Usage: php place-order-worker.php <base64 JSON>
 *   { user_id, key, lines: [[variant_id, quantity]], expected_total, dir, name, hold_ms }
 *
 * It boots the app under APP_ENV=testing and refuses to run unless the database is
 * baiku_test with the baiku_tester user. It then writes "<dir>/ready-<name>", waits for
 * "<dir>/go", places the order (holding the row locks for hold_ms) and prints one line of
 * JSON: the result and when it started and got the locks.
 */

use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Models\User;
use App\Services\Orders\OrderConflict;
use App\Services\Orders\OrderPlacer;
use App\Services\Shipping\ShippingRates;
use Illuminate\Contracts\Console\Kernel;

$base = dirname(__DIR__, 3);

require $base.'/vendor/autoload.php';

$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.default');
if (
    app()->environment() !== 'testing'
    || config("database.connections.{$connection}.driver") !== 'mysql'
    || config("database.connections.{$connection}.database") !== 'baiku_test'
    || config("database.connections.{$connection}.username") !== 'baiku_tester'
) {
    fwrite(STDERR, "Refusing to run: not the baiku_test database.\n");
    exit(2);
}

$job = json_decode(base64_decode($argv[1] ?? '', true) ?: 'null', true, flags: JSON_THROW_ON_ERROR);

$placer = new class(app(ShippingRates::class)) extends OrderPlacer
{
    public int $holdMs = 0;

    public ?float $lockedAt = null;

    protected function afterLocking(): void
    {
        $this->lockedAt = microtime(true);
        usleep($this->holdMs * 1000);
    }
};
$placer->holdMs = (int) $job['hold_ms'];

$user = User::query()->findOrFail($job['user_id']);
$lines = array_map(fn (array $line) => ['variant_id' => $line[0], 'quantity' => $line[1]], $job['lines']);

touch($job['dir'].'/ready-'.$job['name']);

$deadline = microtime(true) + 20;
while (! file_exists($job['dir'].'/go')) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Timed out waiting for the start signal.\n");
        exit(3);
    }
    usleep(2_000);
}

$startedAt = microtime(true);
$out = ['name' => $job['name'], 'started_at' => $startedAt];

try {
    $placed = $placer->place($user, $job['key'], $lines, (int) $job['expected_total'], [
        'recipient_name' => 'خریدار هم‌زمان',
        'recipient_phone' => '09120000000',
        'province' => 'تهران',
        'city' => 'تهران',
        'postal_code' => '1234567890',
        'address_line' => 'نشانی آزمون هم‌زمانی، پلاک ۱',
        'customer_note' => null,
    ], PaymentMethod::Online, ShippingMethod::Tipax);

    $out += ['result' => $placed->created ? 'created' : 'existing', 'order_number' => $placed->order->order_number];
} catch (OrderConflict $conflict) {
    $out += ['result' => 'conflict', 'reason' => $conflict->reason];
} catch (Throwable $e) {
    $out += ['result' => 'error', 'message' => get_class($e).': '.$e->getMessage()];
}

$out += ['locked_at' => $placer->lockedAt, 'finished_at' => microtime(true)];

echo json_encode($out, JSON_UNESCAPED_UNICODE), "\n";
