<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use PDOException;
use Tests\TestCase;

final class QueryExceptionHandlingTest extends TestCase
{
    public function test_a_database_failure_is_logged_without_its_bindings_and_never_rendered(): void
    {
        config(['app.debug' => true]);
        $logs = new TestHandler;
        Log::driver()->getLogger()->setHandlers([$logs]);
        Route::get('/api/failing-query', function (): never {
            $driver = new PDOException('Connection lost.');
            // pdo_pgsql puts the SQLSTATE first and always reports driver code 7 (PGRES_FATAL_ERROR).
            $driver->errorInfo = ['08006', 7, 'server closed the connection unexpectedly'];

            throw new QueryException('pgsql', 'select * from "users" where "email" = ?', ['private@example.test'], $driver);
        });

        $this->getJson('/api/failing-query')->assertInternalServerError()->assertExactJson(['message' => 'Server Error']);

        $records = $logs->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('Database query failed.', $records[0]->message);
        $this->assertSame(['sqlstate' => '08006', 'driver_code' => 7], $records[0]->context);
        $this->assertStringNotContainsString('private@example.test', json_encode($records[0]->toArray(), JSON_THROW_ON_ERROR));
    }
}
