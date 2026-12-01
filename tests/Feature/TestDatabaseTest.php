<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TestDatabaseTest extends TestCase
{
    public function test_laravel_connects_to_mysql_with_the_dedicated_test_account(): void
    {
        $connection = DB::connection();

        $this->assertSame('mysql', $connection->getDriverName());

        $identity = $connection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');

        $this->assertSame(getenv('DB_TEST_DATABASE'), $identity->schema_name);
        $this->assertSame(getenv('DB_TEST_USERNAME'), explode('@', $identity->account_name, 2)[0]);
    }
}
