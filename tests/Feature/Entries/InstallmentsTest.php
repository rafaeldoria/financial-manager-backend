<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class InstallmentsTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 3, 31)->setTime(12, 0));
    }

    public function test_split_creates_exact_monthly_installments_once_per_submission(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $fields = $this->fields($account, $category, ['total_amount' => '100.00', 'installment_count' => 3, 'first_date' => '2026-01-31']);

        $plan = $this->postJson('/api/installments', $fields)->assertCreated()->json('data');
        $replay = $this->postJson('/api/installments', $fields)->assertCreated()->json('data');
        $this->assertSame($plan['id'], $replay['id']);
        $this->assertDatabaseCount('installment_plans', 1);
        $this->assertDatabaseCount('entries', 3);

        $items = $this->getJson('/api/installments/'.$plan['id'].'/items?through=2026-12-31')->assertOk()->json('data.items');
        $this->assertSame(['33.34', '33.33', '33.33'], array_column($items, 'amount'));
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], array_column($items, 'expected_date'));
        $this->assertSame(['pending'], array_values(array_unique(array_column($items, 'status'))));
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', '500.00');
    }

    public function test_failed_creation_leaves_no_partial_plan(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $incomeCategory = $this->category('income');
        $this->postJson('/api/installments', $this->fields($account, $incomeCategory))->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->assertDatabaseCount('installment_plans', 0);
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_settlement_and_pending_only_cancellation_preserve_history(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $plan = $this->postJson('/api/installments', $this->fields($account, $category, ['installment_count' => 4]))->assertCreated()->json('data');
        $url = '/api/installments/'.$plan['id'];
        $items = array_column($this->getJson($url.'/items?through=2026-12-31')->assertOk()->json('data.items'), null, 'expected_date');

        $this->patchJson('/api/expenses/'.$items['2026-01-31']['id'], [
            'account_id' => $account, 'category_id' => $category, 'amount' => '25.00', 'description' => 'Laptop',
            'expected_date' => '2026-01-31', 'status' => 'paid', 'actual_date' => '2026-03-31',
        ])->assertOk();

        $change = ['action' => 'cancel'];
        $preview = $this->postJson($url.'/preview', $change)->assertOk()->json('data');
        $this->assertSame(['2026-03-31', '2026-04-30'], array_column($preview['affected'], 'expected_date'));
        $this->patchJson($url, [...$change, 'token' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->patchJson($url, [...$change, 'token' => $preview['token']])->assertOk();

        $remaining = $this->getJson($url.'/items?through=2026-12-31')->assertOk()->json('data.items');
        $this->assertSame(['2026-01-31', '2026-02-28'], array_column($remaining, 'expected_date'));
        $this->assertSame('paid', $remaining[0]['status']);
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', '475.00');
    }

    public function test_plan_edit_applies_to_affected_pending_installments_only(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $other = $this->account();
        $plan = $this->postJson('/api/installments', $this->fields($account, $category, ['installment_count' => 3]))->assertCreated()->json('data');
        $url = '/api/installments/'.$plan['id'];
        $replacement = ['description' => 'Renamed', 'account_id' => $other, 'category_id' => $category];
        $change = ['action' => 'edit', 'replacement' => $replacement];
        $token = $this->postJson($url.'/preview', $change)->assertOk()->json('data.token');
        $this->patchJson($url, [...$change, 'token' => $token])->assertOk();

        $items = $this->getJson($url.'/items?through=2026-12-31')->assertOk()->json('data.items');
        // Only the pending installment due today or later (2026-03-31) is affected.
        $this->assertSame(['Laptop', 'Laptop', 'Renamed'], array_column($items, 'description'));
        $this->assertSame([$account, $account, $other], array_column($items, 'account_id'));
    }

    public function test_tenants_are_isolated_and_plan_references_are_protected(): void
    {
        $this->getJson('/api/installments')->assertUnauthorized();
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $plan = $this->postJson('/api/installments', $this->fields($account, $category))->assertCreated()->json('data');
        $url = '/api/installments/'.$plan['id'];

        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertUnprocessable();
        $this->postJson('/api/accounts/'.$account.'/archive')->assertUnprocessable();

        $this->signIn('second@example.test');
        $foreignCategory = $this->category();
        $foreignAccount = $this->account();
        $this->getJson('/api/installments')->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson('/api/installments', $this->fields($foreignAccount, $category))
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->signIn('first@example.test');
        $this->postJson('/api/installments', $this->fields($foreignAccount, $category))
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson('/api/installments', $this->fields($account, $foreignCategory))
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->signIn('second@example.test');
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/items?through=2026-12-31')->assertNotFound();
        $this->postJson($url.'/preview', ['action' => 'cancel'])->assertNotFound();
        $this->patchJson($url, ['action' => 'cancel', 'token' => str_repeat('a', 64)])->assertNotFound();
    }

    public function test_each_installment_needs_at_least_one_cent_and_replays_must_match(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $this->postJson('/api/installments', $this->fields($account, $category, ['total_amount' => '0.01', 'installment_count' => 2]))
            ->assertUnprocessable()->assertJsonValidationErrors('total_amount');
        $this->assertDatabaseCount('installment_plans', 0);

        $fields = $this->fields($account, $category);
        $this->postJson('/api/installments', $fields)->assertCreated();
        $this->postJson('/api/installments', [...$fields, 'total_amount' => '200.00'])
            ->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('installment_plans', 1);
        $this->assertDatabaseCount('entries', 3);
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
        return $this->postJson('/api/accounts', ['name' => 'Card', 'opening_balance' => '500.00'])->assertCreated()->json('data.id');
    }

    private function category(string $type = 'expense'): int
    {
        return $this->postJson('/api/categories', ['name' => 'Purchases '.$type, 'type' => $type])->assertCreated()->json('data.id');
    }

    private function fields(int $account, int $category, array $overrides = []): array
    {
        return [...[
            'account_id' => $account, 'category_id' => $category, 'description' => 'Laptop',
            'total_amount' => '100.00', 'installment_count' => 3, 'first_date' => '2026-01-31',
            'submission_id' => (string) Str::uuid(),
        ], ...$overrides];
    }
}
