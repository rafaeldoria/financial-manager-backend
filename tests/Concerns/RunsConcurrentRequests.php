<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PDO;
use Throwable;

/**
 * Sends requests from separate processes, each with its own MySQL connection, so row locks and
 * transactions behave as they do under real simultaneous traffic.
 *
 * The test must not run inside a wrapping transaction: the children could not see its data.
 */
trait RunsConcurrentRequests
{
    /**
     * Holds a row lock on an independent connection while every request starts, then releases it, so
     * all of them are in flight and contend for the same rows.
     *
     * @param  list<callable(): TestResponse>  $requests
     * @param  string  $gateSql  A `SELECT ... FOR UPDATE` that takes the lock the requests will wait for.
     * @param  list<int|string>  $gateBindings
     * @return list<array{status: int, json: mixed}>
     */
    protected function concurrently(array $requests, string $gateSql, array $gateBindings): array
    {
        if (! function_exists('pcntl_fork')) {
            $this->fail('The pcntl extension is required to test concurrent requests.');
        }

        // The children and this process must not share a connection.
        DB::purge();
        $gate = $this->openGate($gateSql, $gateBindings);

        $children = [];
        foreach ($requests as $index => $request) {
            $file = tempnam(sys_get_temp_dir(), 'concurrent');
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Could not fork a request process.');

            if ($pid === 0) {
                file_put_contents($file, json_encode($this->outcome($request), JSON_THROW_ON_ERROR));
                // Skip PHPUnit's shutdown handling: only the parent reports results.
                posix_kill(posix_getpid(), SIGKILL);
            }
            $children[$index] = [$pid, $file];
        }

        // Give every child time to reach the lock, then let them compete for it.
        usleep(800_000);
        $gate->commit();

        $results = [];
        foreach ($children as $index => [$pid, $file]) {
            pcntl_waitpid($pid, $status);
            $results[$index] = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            unlink($file);
            $this->assertArrayNotHasKey('error', $results[$index], (string) ($results[$index]['error'] ?? ''));
        }

        return $results;
    }

    /** @param list<array{status: int, json: mixed}> $results */
    protected function statuses(array $results): array
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        return $statuses;
    }

    protected function beginDatabaseTransaction(): void
    {
        // Rows must be committed to be visible to the request processes.
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, ['migrations', 'categories'], true)) {
                DB::table($table)->truncate();
            }
        }
        DB::table('categories')->whereNotNull('user_id')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        parent::tearDown();
    }

    private function openGate(string $sql, array $bindings): PDO
    {
        $config = config('database.connections.'.config('database.default'));
        $gate = new PDO(
            "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}",
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $gate->beginTransaction();
        $statement = $gate->prepare($sql);
        $statement->execute($bindings);
        $statement->fetchAll();

        return $gate;
    }

    /** @return array{status: int, json: mixed}|array{error: string} */
    private function outcome(callable $request): array
    {
        try {
            $response = $request();

            return ['status' => $response->getStatusCode(), 'json' => $response->getContent() === '' ? null : $response->json()];
        } catch (Throwable $exception) {
            return ['error' => $exception::class.': '.$exception->getMessage()];
        }
    }
}
