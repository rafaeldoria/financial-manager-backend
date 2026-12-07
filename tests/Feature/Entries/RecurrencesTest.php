<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class RecurrencesTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 3, 31)->setTime(12, 0));
    }

    public function test_calendar_anchors_and_bounded_repeated_generation(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $fixtures = [
            ['monthly', '2026-01-31', '2026-03-31', ['2026-01-31', '2026-02-28', '2026-03-31']],
            ['yearly', '2024-02-29', '2028-02-29', ['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29']],
            ['weekly', '2026-03-17', '2026-03-31', ['2026-03-17', '2026-03-24', '2026-03-31']],
        ];
        foreach ($fixtures as [$frequency, $start, $through, $expected]) {
            $series = $this->postJson('/api/recurrences', [
                ...$this->fields($account, $category), 'frequency' => $frequency, 'start_date' => $start,
            ])->assertCreated()->json('data.id');
            $url = "/api/recurrences/{$series}/occurrences";
            $items = $this->postJson($url, ['through' => $through])->assertOk()->assertJsonPath('data.complete', true)->json('data.items');
            $this->assertSame($expected, array_column($items, 'expected_date'));
            $this->assertSame(['pending'], array_values(array_unique(array_column($items, 'status'))));
            $this->postJson($url, ['through' => $through])->assertOk()->assertJsonPath('data.items', $items);
        }
        $this->assertDatabaseCount('entries', 11);
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', '0.00');
    }

    public function test_edit_cancel_preserve_overdue_settled_and_individually_deleted_slots(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $fields = $this->fields($account, $category);
        $id = $this->postJson('/api/recurrences', $fields)->assertCreated()->json('data.id');
        $url = '/api/recurrences/'.$id;
        $through = ['through' => '2026-06-30'];
        $items = $this->postJson($url.'/occurrences', $through)->assertOk()->json('data.items');
        $entries = array_column($items, null, 'expected_date');
        $incomeFields = ['account_id' => $account, 'category_id' => $category, 'amount' => '12.34', 'description' => 'Recurring rent'];
        $this->patchJson('/api/income/'.$entries['2026-04-30']['id'], [
            ...$incomeFields, 'status' => 'received', 'actual_date' => '2026-03-31', 'expected_date' => '2026-04-30',
        ])->assertOk();
        $this->deleteJson('/api/income/'.$entries['2026-06-30']['id'], ['confirmed' => true])->assertNoContent();
        $change = ['action' => 'edit', 'replacement' => [...$fields, 'amount' => '20.01']];
        $preview = $this->postJson($url.'/preview', $change)->assertOk()->assertJsonPath('data.effective_date', '2026-03-31')->json('data');
        $this->assertSame(['2026-03-31', '2026-05-31'], array_column($preview['affected'], 'expected_date'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.amount', '12.34');
        $this->patchJson($url, [...$change, 'token' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->patchJson($url, [...$change, 'token' => $preview['token']])->assertOk()->assertJsonPath('data.amount', '20.01');
        $items = $this->postJson($url.'/occurrences', $through)->assertOk()->json('data.items');
        $entries = array_column($items, null, 'expected_date');
        $this->assertSame('12.34', $entries['2026-02-28']['amount']);
        $this->assertSame('20.01', $entries['2026-03-31']['amount']);
        $this->assertSame('received', $entries['2026-04-30']['status']);
        $this->assertArrayNotHasKey('2026-06-30', $entries);
        $cancellation = ['action' => 'cancel'];
        $token = $this->postJson($url.'/preview', $cancellation)->assertOk()
            ->assertJsonPath('data.current_schedule.end_date', null)->json('data.token');
        $this->patchJson($url, [...$cancellation, 'token' => $token])->assertOk()->assertJsonPath('data.cancelled', true);
        $retained = $this->postJson($url.'/occurrences', ['through' => '2027-01-01'])->assertOk()->json('data.items');
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-04-30'], array_column($retained, 'expected_date'));
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', '12.34');
    }

    public function test_series_links_protect_both_references_and_tenants_are_isolated(): void
    {
        $this->getJson('/api/recurrences')->assertUnauthorized();
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category('expense');
        $fields = [...$this->fields($account, $category), 'type' => 'expense', 'start_date' => '2026-05-01'];
        $id = $this->postJson('/api/recurrences', $fields)->assertCreated()->json('data.id');
        $url = '/api/recurrences/'.$id;
        $accountUrl = '/api/accounts/'.$account;
        $this->assertDatabaseCount('entries', 0);
        $this->postJson($accountUrl.'/archive')->assertUnprocessable();
        $this->deleteJson($accountUrl)->assertUnprocessable();
        $this->patchJson($accountUrl, ['opening_balance' => '1.00'])->assertUnprocessable();
        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertUnprocessable();

        $this->signIn('second@example.test');
        $other = $this->account();
        $otherCategory = $this->category('expense');
        $this->getJson('/api/recurrences')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/occurrences', ['through' => '2026-05-01'])->assertNotFound();
        $this->postJson($url.'/preview', ['action' => 'cancel'])->assertNotFound();
        $this->patchJson($url, ['action' => 'cancel', 'token' => str_repeat('a', 64)])->assertNotFound();
        $this->postJson('/api/recurrences', [...$fields, 'category_id' => $otherCategory])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson('/api/recurrences', [...$fields, 'account_id' => $other])->assertUnprocessable()->assertJsonValidationErrors('category_id');

        $this->signIn('first@example.test');
        $token = $this->postJson($url.'/preview', ['action' => 'cancel'])->assertOk()->assertJsonCount(0, 'data.affected')->json('data.token');
        $this->patchJson($url, ['action' => 'cancel', 'token' => $token])->assertOk();
        $this->postJson($accountUrl.'/archive')->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson($url.'/occurrences', ['through' => '2026-06-01'])->assertOk()->assertJsonCount(0, 'data.items');
        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertUnprocessable();
    }

    public function test_change_waits_until_past_occurrences_are_generated(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $url = '/api/recurrences/'.$this->postJson('/api/recurrences', [
            ...$this->fields($account, $category), 'start_date' => '2026-01-31',
        ])->assertCreated()->json('data.id');

        $this->postJson($url.'/preview', ['action' => 'cancel'])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson($url.'/occurrences', ['through' => '2026-03-30'])->assertOk()->assertJsonPath('data.complete', true);
        $token = $this->postJson($url.'/preview', ['action' => 'cancel'])->assertOk()->json('data.token');
        $this->patchJson($url, ['action' => 'cancel', 'token' => $token])->assertOk()->assertJsonPath('data.cancelled', true);
    }

    private function signIn(string $email): void
    {
        $user = User::firstOrCreate(['email' => $email], ['password' => Hash::make('test-password')]);
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }
        $this->signInBrowser($user, 'test-password');
        $this->withHeader('X-Session-Context', $this->getJson('/api/accounts')->headers->get('X-Session-Context'));
    }

    private function account(): int
    {
        return $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => '0.00'])->assertCreated()->json('data.id');
    }

    private function category(string $type = 'income'): int
    {
        return $this->postJson('/api/categories', ['name' => 'Recurring', 'type' => $type])->assertCreated()->json('data.id');
    }

    private function fields(int $account, int $category): array
    {
        return [
            'account_id' => $account, 'category_id' => $category, 'type' => 'income',
            'frequency' => 'monthly', 'start_date' => '2026-01-31', 'amount' => '12.34', 'description' => 'Recurring rent',
        ];
    }
}
