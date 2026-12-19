<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Architecture B-6-5: concurrent checkouts in real, separate PHP processes on baiku_test.
 *
 * RefreshDatabase would keep the test data inside an uncommitted transaction that the
 * worker processes cannot see, so this class commits its data (DatabaseTruncation) and
 * truncates every table again afterwards, so the tests after it start empty.
 *
 * Each worker holds its row locks for a moment (OrderPlacer::afterLocking). Lock times
 * that are at least that far apart prove the second checkout waited for the first.
 */
#[Group('concurrency')]
class ConcurrentCheckoutTest extends TestCase
{
    use DatabaseTruncation;

    private const HOLD_MS = 400;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/baiku-concurrency-'.Str::random(12);
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    public function test_two_buyers_of_the_last_unit_one_wins_and_stock_ends_at_zero(): void
    {
        $variant = $this->variant(price: 1_000_000, stock: 1);
        $buyers = User::factory()->count(2)->create();

        $results = $this->runWorkers([
            ['name' => 'a', 'user_id' => $buyers[0]->id, 'key' => (string) Str::uuid(), 'lines' => [[$variant->id, 1]], 'expected_total' => 1_000_000],
            ['name' => 'b', 'user_id' => $buyers[1]->id, 'key' => (string) Str::uuid(), 'lines' => [[$variant->id, 1]], 'expected_total' => 1_000_000],
        ]);

        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertSame(['conflict', 'created'], $outcomes, json_encode($results));
        $this->assertSame('cart_changed', $this->only($results, 'conflict')['reason']);

        $this->assertSame(0, $variant->fresh()->stock_quantity, 'zero, not negative');
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
        $this->assertSame(1, $variant->product->fresh()->sales_count);

        $this->assertStartedTogether($results);
        $this->assertLocksWereSerialized($results);
    }

    public function test_the_same_idempotency_key_twice_at_once_makes_one_order(): void
    {
        $variant = $this->variant(price: 500_000, stock: 5);
        $buyer = User::factory()->create();
        $key = (string) Str::uuid();

        $results = $this->runWorkers([
            ['name' => 'click-1', 'user_id' => $buyer->id, 'key' => $key, 'lines' => [[$variant->id, 2]], 'expected_total' => 1_000_000],
            ['name' => 'click-2', 'user_id' => $buyer->id, 'key' => $key, 'lines' => [[$variant->id, 2]], 'expected_total' => 1_000_000],
        ]);

        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertSame(['created', 'existing'], $outcomes, json_encode($results));
        $this->assertSame($results[0]['order_number'], $results[1]['order_number']);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3, $variant->fresh()->stock_quantity, 'stock taken once');
        $this->assertSame(2, $variant->product->fresh()->sales_count);
        $this->assertStartedTogether($results);
    }

    public function test_five_buyers_for_three_units(): void
    {
        $variant = $this->variant(price: 200_000, stock: 3);
        $jobs = [];
        foreach (User::factory()->count(5)->create() as $i => $buyer) {
            $jobs[] = ['name' => "buyer-{$i}", 'user_id' => $buyer->id, 'key' => (string) Str::uuid(), 'lines' => [[$variant->id, 1]], 'expected_total' => 200_000];
        }

        $results = $this->runWorkers($jobs, holdMs: 150);

        $counts = array_count_values(array_column($results, 'result'));
        $this->assertSame(['conflict' => 2, 'created' => 3], [...['conflict' => $counts['conflict'] ?? 0], 'created' => $counts['created'] ?? 0], json_encode($results));
        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(3, Order::query()->count());
        $this->assertSame(3, $variant->product->fresh()->sales_count);
    }

    /**
     * Starts one worker per job, waits until all have booted, starts them together and
     * returns their JSON results.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>>
     */
    private function runWorkers(array $jobs, int $holdMs = self::HOLD_MS): array
    {
        $worker = base_path('tests/Support/Concurrency/place-order-worker.php');

        /** @var list<InvokedProcess> $processes */
        $processes = array_map(fn (array $job) => Process::path(base_path())
            ->env(['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'baiku_test', 'DB_USERNAME' => 'baiku_tester'])
            ->timeout(60)
            ->start([PHP_BINARY, $worker, base64_encode(json_encode([...$job, 'dir' => $this->dir, 'hold_ms' => $holdMs]))]), $jobs);

        $deadline = microtime(true) + 30;
        while (count(glob($this->dir.'/ready-*')) < count($jobs)) {
            foreach ($processes as $process) {
                if (! $process->running()) {
                    $this->fail('A worker stopped before it was ready: '.$process->wait()->errorOutput().$process->wait()->output());
                }
            }
            if (microtime(true) > $deadline) {
                $this->fail('The workers did not get ready in time.');
            }
            usleep(5_000);
        }

        touch($this->dir.'/go');

        return array_map(function (InvokedProcess $process) {
            $result = $process->wait();
            $this->assertTrue($result->successful(), $result->errorOutput().$result->output());

            $decoded = json_decode(trim($result->output()), true);
            $this->assertIsArray($decoded, $result->output());
            $this->assertNotSame('error', $decoded['result'], $decoded['message'] ?? '');

            return $decoded;
        }, $processes);
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function assertStartedTogether(array $results): void
    {
        $starts = array_column($results, 'started_at');
        $this->assertLessThan(self::HOLD_MS / 2 / 1000, max($starts) - min($starts), 'the workers really ran at the same time');
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function assertLocksWereSerialized(array $results): void
    {
        $locks = array_column($results, 'locked_at');
        sort($locks);
        $this->assertGreaterThanOrEqual(self::HOLD_MS * 0.9 / 1000, $locks[1] - $locks[0], 'the second checkout waited for the first one\'s lock');

        $winner = $this->only($results, 'created');
        $this->assertSame($locks[0], $winner['locked_at'], 'whoever locked first won');
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    private function only(array $results, string $outcome): array
    {
        $matches = array_values(array_filter($results, fn (array $r) => $r['result'] === $outcome));
        $this->assertCount(1, $matches);

        return $matches[0];
    }

    private function variant(int $price, int $stock): ProductVariant
    {
        $variant = Product::factory()->tire()->create()->variants()->sole();
        $variant->update(['price' => $price, 'stock_quantity' => $stock]);

        return $variant->fresh();
    }
}
