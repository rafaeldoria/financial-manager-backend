<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\RunsConcurrentRequests;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** The cleanup after concurrency tests removes every committed row except the global categories. */
final class CommittedRowsCleanupTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, RunsConcurrentRequests, UsesBrowserSession {
        RunsConcurrentRequests::beginDatabaseTransaction insteadof RefreshDatabase;
    }

    public function test_the_cleanup_lists_every_table(): void
    {
        $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), ['migrations']));
        $listed = self::COMMITTED_TABLES;
        sort($tables);
        sort($listed);

        $this->assertSame($tables, $listed, 'Add every new table to COMMITTED_TABLES.');
    }

    public function test_the_cleanup_keeps_only_the_global_categories(): void
    {
        $global = DB::table('categories')->whereNull('user_id')->orderBy('id')->get();
        $this->assertNotEmpty($global);

        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
        $this->signIn('owner@example.test');
        $source = $this->account('100.00');
        $destination = $this->account();
        $category = $this->category('expense');
        $this->entry('expenses', $source, $category, '10.00', '2026-12-08');
        $this->transfer($source, $destination, '5.00', '2026-12-08');
        $this->postJson('/api/installments', [
            'account_id' => $source, 'category_id' => $category, 'description' => 'Laptop', 'total_amount' => '30.00',
            'installment_count' => 3, 'first_date' => '2026-12-10', 'submission_id' => (string) Str::uuid(),
        ])->assertCreated();
        $this->postJson('/api/recurrences', [
            'account_id' => $source, 'category_id' => $category, 'type' => 'expense', 'frequency' => 'monthly',
            'start_date' => '2026-12-01', 'amount' => '1.00', 'description' => 'Plan', 'submission_id' => (string) Str::uuid(),
        ])->assertCreated();
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-12'])->assertOk();
        DB::table('password_reset_tokens')->insert(['email' => 'owner@example.test', 'token' => 'hash', 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        foreach (self::COMMITTED_TABLES as $table) {
            $this->assertNotSame(0, DB::table($table)->count(), "The fixture leaves no row in {$table}.");
        }

        $this->deleteCommittedRows();

        foreach (array_diff(self::COMMITTED_TABLES, ['categories']) as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Rows remain in {$table}.");
        }
        $this->assertEquals($global, DB::table('categories')->orderBy('id')->get());
    }
}
