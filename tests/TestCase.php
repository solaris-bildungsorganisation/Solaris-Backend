<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** R04-09: the only database the test suite may migrate and wipe (RefreshDatabase). */
    public const TESTING_DATABASE = 'solaris_testing';

    /**
     * R04-09: refuse to run against any database other than solaris_testing.
     * Runs before RefreshDatabase touches the connection, so a wrong DB_DATABASE fails fast
     * instead of wiping the development database.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        static::assertTestingDatabase(
            (string) $app['config']->get('database.default'),
            $app['config']->get('database.connections.'.$app['config']->get('database.default').'.database'),
        );

        return $app;
    }

    public static function assertTestingDatabase(string $connection, mixed $database): void
    {
        if ($database !== self::TESTING_DATABASE) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests on connection [%s] database [%s]: only [%s] is allowed (R04-09).',
                $connection,
                is_scalar($database) ? (string) $database : get_debug_type($database),
                self::TESTING_DATABASE,
            ));
        }
    }
}
