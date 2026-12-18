<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * The only database settings tests are ever allowed to use.
     */
    protected const TEST_ENVIRONMENT = 'testing';

    protected const TEST_DRIVER = 'mysql';

    protected const TEST_DATABASE = 'baiku_test';

    protected const TEST_USERNAME = 'baiku_tester';

    /**
     * Safety layer 4: runs after the app boots but before any test trait
     * (e.g. RefreshDatabase -> migrate:fresh) can reach the database.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        static::assertSafeTestDatabase($app);

        return $app;
    }

    protected static function assertSafeTestDatabase(Application $app): void
    {
        $config = $app['config'];
        $connection = $config->get('database.default');
        $settings = $config->get("database.connections.{$connection}", []);

        $actual = [
            'environment' => $app->environment(),
            'driver' => $settings['driver'] ?? null,
            'database' => $settings['database'] ?? null,
            'username' => $settings['username'] ?? null,
        ];

        $expected = [
            'environment' => self::TEST_ENVIRONMENT,
            'driver' => self::TEST_DRIVER,
            'database' => self::TEST_DATABASE,
            'username' => self::TEST_USERNAME,
        ];

        $mismatches = [];

        foreach ($expected as $key => $value) {
            if ($actual[$key] !== $value) {
                $mismatches[] = sprintf('%s is [%s], expected [%s]', $key, $actual[$key] ?? 'null', $value);
            }
        }

        if ($mismatches !== []) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests on connection [%s]: %s.',
                $connection,
                implode('; ', $mismatches),
            ));
        }
    }
}
