<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private const DEFAULT_TEST_DATABASE = 'carritos_test';

    /**
     * The test database name is set after the app boots, not in phpunit.xml: values defined there win over
     * every .env file, so it could never be changed from the environment. This must run before RefreshDatabase
     * migrates, which happens in setUpTraits() right after refreshApplication().
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $this->app['config']->set(
            'database.connections.pgsql.database',
            env('DB_DATABASE_TESTING', self::DEFAULT_TEST_DATABASE)
        );
    }
}
