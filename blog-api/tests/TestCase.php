<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Runs before RefreshDatabase, so a wrong database is never migrated or wiped.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        // Creating the connection object does not connect to the database yet
        $connection = $this->app['db']->connection();

        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException(sprintf(
                'Tests must run on in-memory SQLite, but the configured database is [%s: %s]. '
                .'If the configuration is cached, run "php artisan config:clear".',
                $connection->getDriverName(),
                $connection->getDatabaseName()
            ));
        }
    }
}
