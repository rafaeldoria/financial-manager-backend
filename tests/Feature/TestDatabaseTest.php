<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TestDatabaseTest extends TestCase
{
    public function test_laravel_connects_to_the_test_database_with_the_dedicated_non_superuser_role(): void
    {
        $connection = DB::connection();

        $this->assertSame('pgsql', $connection->getDriverName());

        $identity = $connection->selectOne(
            'SELECT current_database() AS database_name, current_user AS role_name, rolsuper AS is_superuser
            FROM pg_roles WHERE rolname = current_user'
        );

        $this->assertSame(getenv('DB_TEST_DATABASE'), $identity->database_name);
        $this->assertSame(getenv('DB_TEST_USERNAME'), $identity->role_name);
        $this->assertFalse($identity->is_superuser);
    }
}
