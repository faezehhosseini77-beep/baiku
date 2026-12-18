<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifies the database safety layers without ever running a destructive
 * command: prohibition is checked by reading each command's flag, and the
 * only query sent to the database is a read-only SELECT.
 */
class DatabaseSafetyTest extends TestCase
{
    private const DESTRUCTIVE_COMMANDS = [
        FreshCommand::class,     // migrate:fresh
        RefreshCommand::class,   // migrate:refresh
        ResetCommand::class,     // migrate:reset
        RollbackCommand::class,  // migrate:rollback
        WipeCommand::class,      // db:wipe
    ];

    public function test_tests_run_in_the_testing_environment(): void
    {
        $this->assertSame('testing', $this->app->environment());
        $this->assertTrue($this->app->runningUnitTests());
    }

    public function test_the_live_connection_is_the_dedicated_test_database_and_user(): void
    {
        $row = DB::selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS user');

        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('baiku_test', $row->db);
        $this->assertStringStartsWith('baiku_tester@', $row->user);
    }

    public function test_destructive_commands_are_allowed_against_the_test_database(): void
    {
        foreach (self::DESTRUCTIVE_COMMANDS as $command) {
            $this->assertFalse($this->isProhibited($command), "{$command} should be allowed on baiku_test.");
        }
    }

    public function test_destructive_commands_are_prohibited_on_any_other_database(): void
    {
        $key = 'database.connections.'.config('database.default').'.database';
        $original = config($key);

        try {
            config([$key => 'baiku']);
            (new AppServiceProvider($this->app))->boot();

            foreach (self::DESTRUCTIVE_COMMANDS as $command) {
                $this->assertTrue($this->isProhibited($command), "{$command} must be prohibited on baiku.");
            }
        } finally {
            config([$key => $original]);
            (new AppServiceProvider($this->app))->boot();
        }
    }

    public function test_destructive_commands_are_prohibited_outside_the_testing_environment(): void
    {
        $original = $this->app['env'];

        try {
            $this->app['env'] = 'local';
            (new AppServiceProvider($this->app))->boot();

            foreach (self::DESTRUCTIVE_COMMANDS as $command) {
                $this->assertTrue($this->isProhibited($command), "{$command} must be prohibited outside testing.");
            }
        } finally {
            $this->app['env'] = $original;
            (new AppServiceProvider($this->app))->boot();
        }
    }

    public function test_the_guard_accepts_the_current_test_settings(): void
    {
        static::assertSafeTestDatabase($this->app);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('unsafeSettings')]
    public function test_the_guard_rejects_unsafe_settings(string $field, string $value, string $expectedMessage): void
    {
        $connectionKey = 'database.connections.'.config('database.default');
        $originalEnv = $this->app['env'];
        $originalConfig = config($connectionKey);

        try {
            if ($field === 'environment') {
                $this->app['env'] = $value;
            } else {
                config(["{$connectionKey}.{$field}" => $value]);
            }

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($expectedMessage);

            static::assertSafeTestDatabase($this->app);
        } finally {
            $this->app['env'] = $originalEnv;
            config([$connectionKey => $originalConfig]);
        }
    }

    public static function unsafeSettings(): array
    {
        return [
            'wrong environment' => ['environment', 'local', 'environment is [local]'],
            'wrong driver' => ['driver', 'sqlite', 'driver is [sqlite]'],
            'wrong database' => ['database', 'baiku', 'database is [baiku]'],
            'wrong username' => ['username', 'baiku_app', 'username is [baiku_app]'],
        ];
    }

    private function isProhibited(string $command): bool
    {
        return (new ReflectionProperty($command, 'prohibitedFromRunning'))->getValue();
    }
}
