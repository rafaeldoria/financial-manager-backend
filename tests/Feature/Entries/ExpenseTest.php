<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class ExpenseTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    public function test_single_payment_purchases_retry_safely_and_remain_distinct_from_identical_purchases(): void
    {
        $this->signIn('owner@example.test');
        $account = $this->account('5.25');
        $fields = $this->fields($account, $this->category('expense'));
        $id = $this->postJson('/api/expenses', $fields)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.due', 'today')->json('data.id');
        $url = '/api/expenses/'.$id;
        $this->balance($account, '5.25');

        $this->postJson('/api/expenses', [...$fields, 'account_id' => (string) $account])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/expenses', [...$fields, 'amount' => '0.12'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $secondId = $this->postJson('/api/expenses', [...$fields, 'submission_id' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->assertNotSame($id, $secondId);

        $paid = [...$this->withoutSubmission($fields), 'status' => 'paid', 'actual_date' => '2026-12-05'];
        $this->patchJson($url, $paid)->assertOk()->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.expected_date', '2026-12-08')->assertJsonPath('data.actual_date', '2026-12-05');
        $this->patchJson($url, $paid)->assertOk();
        $this->postJson('/api/expenses', $fields)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'paid');
        $this->balance($account, '5.14');
        $this->deleteJson($url, ['confirmed' => true])->assertNoContent();
        $this->postJson('/api/expenses', $fields)->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->balance($account, '5.25');
        $this->getJson('/api/expenses')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $secondId);
    }

    public function test_negative_confirmation_is_rechecked_and_corrections_replace_the_previous_effect(): void
    {
        $this->signIn('owner@example.test');
        $account = $this->account('0.10');
        $destination = $this->account('0.03');
        $fields = $this->fields($account, $this->category('expense'));
        $paid = [...$fields, 'status' => 'paid', 'actual_date' => '2026-12-06'];
        $this->postJson('/api/expenses', $paid)->assertUnprocessable()->assertJsonPath('code', 'negative_balance')
            ->assertJsonPath('resulting_balance', '-0.01');
        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('expense_submissions', 0);

        $this->patchJson('/api/accounts/'.$account, ['opening_balance' => '0.09'])->assertOk();
        $this->postJson('/api/expenses', [...$paid, 'confirmed_balance' => '-0.01'])->assertUnprocessable()
            ->assertJsonPath('resulting_balance', '-0.02');
        $this->balance($account, '0.09');
        $id = $this->postJson('/api/expenses', [...$paid, 'confirmed_balance' => '-0.02'])->assertCreated()->json('data.id');
        $this->balance($account, '-0.02');

        $url = '/api/expenses/'.$id;
        $correction = [...$this->withoutSubmission($paid), 'amount' => '0.12', 'actual_date' => '2026-12-07'];
        $this->patchJson($url, $correction)->assertUnprocessable()->assertJsonPath('resulting_balance', '-0.03');
        $this->getJson($url)->assertOk()->assertJsonPath('data.amount', '0.11')->assertJsonPath('data.actual_date', '2026-12-06');
        $this->patchJson($url, [...$correction, 'confirmed_balance' => '-0.03'])->assertOk();
        $this->balance($account, '-0.03');

        $moved = [...$correction, 'account_id' => $destination];
        $this->patchJson($url, $moved)->assertUnprocessable()->assertJsonPath('resulting_balance', '-0.09');
        $this->balance($account, '-0.03');
        $this->balance($destination, '0.03');
        $this->patchJson($url, [...$moved, 'confirmed_balance' => '-0.09'])->assertOk();
        $this->balance($account, '0.09');
        $this->balance($destination, '-0.09');
        $this->patchJson($url, [...$moved, 'status' => 'pending'])->assertOk()->assertJsonPath('data.actual_date', null);
        $this->balance($destination, '0.03');
        $this->patchJson($url, [...$moved, 'confirmed_balance' => '-0.09'])->assertOk();
        $this->deleteJson($url)->assertUnprocessable();
        $this->balance($destination, '-0.09');
        $this->deleteJson($url, ['confirmed' => true])->assertNoContent();
        $this->balance($destination, '0.03');
    }

    public function test_expenses_protect_links_and_isolate_reads_writes_and_submissions_between_users(): void
    {
        $this->getJson('/api/expenses')->assertUnauthorized();
        $this->postJson('/api/expenses')->assertUnauthorized();
        $this->signIn('unverified@example.test', false);
        $this->getJson('/api/expenses')->assertForbidden();

        $this->signIn('first@example.test');
        $account = $this->account('0.11');
        $category = $this->category('expense');
        $fields = $this->fields($account, $category);
        $first = '/api/expenses/'.$this->postJson('/api/expenses', $fields)->assertCreated()->json('data.id');
        $accountUrl = '/api/accounts/'.$account;

        $this->patchJson($accountUrl, ['opening_balance' => '10.00'])->assertUnprocessable();
        $this->deleteJson($accountUrl)->assertUnprocessable();
        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertUnprocessable();
        $this->postJson($accountUrl.'/archive')->assertUnprocessable();
        $this->patchJson($first, [...$this->withoutSubmission($fields), 'status' => 'paid', 'actual_date' => '2026-12-07'])->assertOk();
        $this->postJson($accountUrl.'/archive')->assertOk();
        $this->postJson('/api/expenses', [...$fields, 'submission_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->signIn('second@example.test');
        $ownAccount = $this->account('1.00');
        $ownCategory = $this->category('expense');
        $ownFields = [...$fields, 'account_id' => $ownAccount, 'category_id' => $ownCategory];
        $second = $this->postJson('/api/expenses', $ownFields)->assertCreated()->json('data.id');
        $this->getJson('/api/expenses')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $second);
        $this->getJson($first)->assertNotFound();
        $this->patchJson($first, [...$this->withoutSubmission($ownFields), 'status' => 'pending'])->assertNotFound();
        $this->deleteJson($first, ['confirmed' => true])->assertNotFound();

        $wrongType = $this->category('income');
        $nextFields = [...$ownFields, 'submission_id' => (string) Str::uuid()];
        foreach ([
            ['account_id', $account], ['category_id', $category], ['category_id', $wrongType], ['category_id', 999999],
        ] as [$field, $value]) {
            $this->postJson('/api/expenses', [...$nextFields, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->patchJson('/api/expenses/'.$second, [...$this->withoutSubmission($nextFields), 'status' => 'pending', $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('entries', 2);
        $this->assertDatabaseCount('expense_submissions', 2);
        $this->balance($ownAccount, '1.00');

        $this->signIn('first@example.test');
        $this->getJson($first)->assertOk()->assertJsonPath('data.status', 'paid');
        $this->getJson('/api/expenses/'.$second)->assertNotFound();
        $this->balance($account, '0.00');
        $this->postJson($accountUrl.'/reactivate')->assertOk();
        $this->postJson('/api/expenses', [...$fields, 'submission_id' => (string) Str::uuid()])->assertCreated();
    }

    private function signIn(string $email, bool $verified = true): void
    {
        $user = User::firstOrCreate(['email' => $email], ['password' => Hash::make('browser-password')]);
        if ($verified && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        $this->signInBrowser($user, 'browser-password');
        $sessionContext = $this->getJson('/api/accounts')->headers->get('X-Session-Context');
        if ($sessionContext !== null) {
            $this->withHeader('X-Session-Context', $sessionContext);
        }
    }

    private function account(string $balance): int
    {
        return $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => $balance])->assertCreated()->json('data.id');
    }

    private function category(string $type): int
    {
        return $this->postJson('/api/categories', ['name' => 'Category', 'type' => $type])->assertCreated()->json('data.id');
    }

    private function fields(int $account, int $category): array
    {
        return [
            'submission_id' => (string) Str::uuid(), 'description' => 'Card purchase', 'amount' => '0.11',
            'expected_date' => '2026-12-08', 'account_id' => $account, 'category_id' => $category,
        ];
    }

    private function withoutSubmission(array $fields): array
    {
        unset($fields['submission_id']);

        return $fields;
    }

    private function balance(int $account, string $amount): void
    {
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', $amount);
    }
}
