<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class PaymentMethodTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private const string NO_CARD_MESSAGE = 'This account has no credit card. Choose another account or payment method.';

    private int $card;

    private int $plain;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
        $this->signIn('first@example.test');
        $this->card = $this->account('1000.00');
        $this->patchJson("/api/accounts/{$this->card}", ['has_credit_card' => true, 'card_due_day' => 10, 'card_best_purchase_day' => 3])->assertOk();
        $this->plain = $this->account('1000.00');
        $this->category = $this->category();
    }

    public function test_pix_and_debit_are_available_on_every_account_with_the_ordinary_rules(): void
    {
        foreach ([$this->plain, $this->card] as $account) {
            foreach (['pix', 'debit_card'] as $method) {
                // A manual due date and no purchase date, as for any ordinary expense.
                $id = $this->create($account, ['payment_method' => $method, 'expected_date' => '2026-12-31'])
                    ->assertCreated()->assertJson(['data' => ['payment_method' => $method, 'is_credit_card' => false, 'purchase_date' => null, 'expected_date' => '2026-12-31']])->json('data.id');
                $this->assertStored($id, $method, false);
                $this->getJson("/api/expenses/{$id}")->assertJsonPath('data.payment_method', $method);
            }
        }

        $this->create($this->plain, ['payment_method' => 'pix', 'purchase_date' => '2026-12-01'])->assertCreated()->assertJsonPath('data.purchase_date', '2026-12-01');
    }

    public function test_a_credit_card_expense_needs_a_purchase_date_and_saves_the_due_date_sent(): void
    {
        $this->create($this->card, ['payment_method' => 'credit_card'])->assertUnprocessable()->assertOnlyJsonValidationErrors('purchase_date');
        $this->create($this->card, ['payment_method' => 'credit_card', 'purchase_date' => null])->assertUnprocessable()->assertOnlyJsonValidationErrors('purchase_date');
        $this->assertDatabaseCount('entries', 0);

        // The rule would suggest 2027-01-10: the server keeps the date the user chose.
        $id = $this->create($this->card, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05', 'expected_date' => '2026-12-22'])
            ->assertCreated()->assertJson(['data' => ['payment_method' => 'credit_card', 'is_credit_card' => true, 'expected_date' => '2026-12-22']])->json('data.id');
        $this->assertStored($id, null, true);
    }

    public function test_a_credit_card_expense_needs_an_account_with_a_card(): void
    {
        $this->create($this->plain, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05'])
            ->assertUnprocessable()->assertExactJson(['message' => self::NO_CARD_MESSAGE, 'errors' => ['payment_method' => [self::NO_CARD_MESSAGE]]]);
        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('submissions', 0);
    }

    public static function contradictions(): array
    {
        return [
            'pix with the card flag' => ['pix', true],
            'debit with the card flag' => ['debit_card', true],
            'card without the flag' => ['credit_card', false],
        ];
    }

    #[DataProvider('contradictions')]
    public function test_a_method_that_contradicts_the_card_flag_is_rejected(string $method, bool $flag): void
    {
        $this->create($this->card, ['payment_method' => $method, 'is_credit_card' => $flag, 'purchase_date' => '2026-12-05'])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('payment_method');
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_a_method_that_agrees_with_the_card_flag_is_accepted(): void
    {
        $this->create($this->card, ['payment_method' => 'credit_card', 'is_credit_card' => true, 'purchase_date' => '2026-12-05'])->assertCreated();
        $this->create($this->card, ['payment_method' => 'pix', 'is_credit_card' => false])->assertCreated();
    }

    public function test_an_unknown_or_empty_method_is_rejected(): void
    {
        foreach (['cash', 'PIX', '', null, ['pix']] as $method) {
            $this->create($this->card, ['payment_method' => $method])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        }
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_the_database_stores_only_pix_and_debit_card(): void
    {
        $id = $this->create($this->plain)->assertCreated()->json('data.id');

        foreach (['credit_card', 'cash', ''] as $value) {
            try {
                DB::transaction(fn () => DB::table('entries')->where('id', $id)->update(['payment_method' => $value]));
                $this->fail("Accepted '{$value}'");
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
        }
    }

    public function test_income_rejects_the_method_and_reads_none(): void
    {
        $category = $this->category('income');
        $fields = [...$this->fields($this->plain), 'category_id' => $category];

        $this->postJson('/api/income', [...$fields, 'payment_method' => 'pix'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->postJson('/api/income', $fields)->assertCreated()->assertJsonPath('data.payment_method', null);
    }

    public function test_requests_of_the_previous_client_behave_as_before(): void
    {
        $ordinary = $this->create($this->plain, ['is_credit_card' => false])->assertCreated()->assertJsonPath('data.payment_method', null)->json('data.id');
        // As before, the previous request shape does not ask for a card on the account.
        $card = $this->create($this->plain, ['is_credit_card' => true, 'purchase_date' => '2026-12-05'])
            ->assertCreated()->assertJsonPath('data.payment_method', 'credit_card')->json('data.id');
        $this->assertStored($ordinary, null, false);
        $this->assertStored($card, null, true);
    }

    public function test_an_update_without_the_method_keeps_pix_and_debit_until_the_card_flag_is_set(): void
    {
        foreach (['pix', 'debit_card'] as $method) {
            $id = $this->create($this->plain, ['payment_method' => $method])->assertCreated()->json('data.id');

            $this->update($id, $this->plain, ['is_credit_card' => false, 'description' => 'Renamed'])->assertOk()->assertJsonPath('data.payment_method', $method);
            $this->update($id, $this->plain)->assertOk()->assertJsonPath('data.payment_method', $method);
            $this->assertStored($id, $method, false);

            $this->update($id, $this->plain, ['is_credit_card' => true, 'purchase_date' => '2026-12-05'])->assertOk()->assertJsonPath('data.payment_method', 'credit_card');
            $this->assertStored($id, null, true);
            $this->update($id, $this->plain, ['is_credit_card' => false])->assertOk()->assertJsonPath('data.payment_method', null);
        }
    }

    public function test_switching_the_method(): void
    {
        $id = $this->create($this->card, ['payment_method' => 'pix', 'purchase_date' => '2026-12-01'])->assertCreated()->json('data.id');

        $this->update($id, $this->card, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05'])->assertOk()->assertJsonPath('data.payment_method', 'credit_card');
        $this->assertStored($id, null, true);
        $this->update($id, $this->card, ['payment_method' => 'debit_card', 'purchase_date' => '2026-12-05'])->assertOk()
            ->assertJson(['data' => ['payment_method' => 'debit_card', 'is_credit_card' => false, 'purchase_date' => '2026-12-05']]);
        // A method sent alone leaves the purchase date as stored.
        $this->update($id, $this->card, ['payment_method' => 'pix'])->assertOk()->assertJsonPath('data.purchase_date', '2026-12-05');
    }

    public function test_switching_to_the_card_or_moving_a_card_expense_needs_a_card_on_the_account(): void
    {
        $card = ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05'];
        $pix = $this->create($this->plain, ['payment_method' => 'pix'])->assertCreated()->json('data.id');
        $this->update($pix, $this->plain, $card)->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertStored($pix, 'pix', false);
        $this->update($pix, $this->card, $card)->assertOk();

        $this->update($pix, $this->plain, $card)->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->getJson("/api/expenses/{$pix}")->assertJsonPath('data.account_id', $this->card);

        $second = $this->account('0.00');
        $this->patchJson("/api/accounts/{$second}", ['has_credit_card' => true, 'card_due_day' => 5, 'card_best_purchase_day' => 28])->assertOk();
        $this->update($pix, $second, $card)->assertOk()->assertJsonPath('data.account_id', $second);
        // The previous request shape moves it as before.
        $this->update($pix, $this->plain, ['is_credit_card' => true, 'purchase_date' => '2026-12-05'])->assertOk()->assertJsonPath('data.account_id', $this->plain);
    }

    public static function requestShapes(): array
    {
        return [
            'previous client' => [['is_credit_card' => true, 'purchase_date' => '2026-11-20']],
            'current client' => [['is_credit_card' => true, 'payment_method' => 'credit_card', 'purchase_date' => '2026-11-20']],
        ];
    }

    #[DataProvider('requestShapes')]
    public function test_an_existing_card_expense_on_an_account_without_card_settings_stays_usable(array $shape): void
    {
        [$edited, $bulk, $deleted] = [$this->legacyCardExpense(), $this->legacyCardExpense(), $this->legacyCardExpense()];
        $other = $this->category('expense', 'Other');
        $this->getJson("/api/expenses/{$edited}")->assertJson(['data' => ['payment_method' => 'credit_card', 'is_credit_card' => true]]);

        $this->update($edited, $this->plain, [...$shape, 'description' => 'Fixed', 'amount' => '12.00', 'category_id' => $other, 'expected_date' => '2026-12-20'])
            ->assertOk()->assertJson(['data' => ['payment_method' => 'credit_card', 'description' => 'Fixed', 'amount' => '12.00', 'expected_date' => '2026-12-20']]);
        $this->update($edited, $this->plain, [...$shape, 'amount' => '12.00', 'status' => 'paid', 'actual_date' => '2026-12-08'])
            ->assertOk()->assertJson(['data' => ['status' => 'paid', 'payment_method' => 'credit_card']]);
        $this->assertStored($edited, null, true);
        $this->assertBalance($this->plain, '988.00');

        $this->postJson('/api/cash-flow/bulk-payment', [
            'submission_id' => (string) Str::uuid(), 'account_id' => $this->plain, 'month' => '2026-12', 'expected_date' => '2026-12-10',
            'actual_date' => '2026-12-08', 'expense_ids' => [$bulk, $deleted], 'count' => 2, 'total' => '20.00',
        ])->assertOk()->assertJsonPath('data.items.0.payment_method', 'credit_card');
        $this->assertDatabaseHas('entries', ['id' => $bulk, 'expected_date' => '2026-12-10', 'actual_date' => '2026-12-08', 'is_credit_card' => true]);
        $this->assertBalance($this->plain, '968.00');

        $this->deleteJson("/api/expenses/{$deleted}", ['confirmed' => true])->assertNoContent();
        $this->assertBalance($this->plain, '978.00');
    }

    public function test_an_expense_without_a_method_is_saved_without_choosing_one(): void
    {
        $id = $this->create($this->plain)->assertCreated()->json('data.id');

        $this->update($id, $this->plain, ['is_credit_card' => false, 'purchase_date' => '2026-12-01', 'description' => 'Still not informed'])
            ->assertOk()->assertJson(['data' => ['payment_method' => null, 'purchase_date' => '2026-12-01']]);
    }

    public function test_card_settings_and_bulk_payment_never_recalculate_a_due_date(): void
    {
        $id = $this->create($this->card, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05', 'expected_date' => '2026-12-22'])->json('data.id');

        $this->patchJson("/api/accounts/{$this->card}", ['card_due_day' => 25, 'card_best_purchase_day' => 15])->assertOk();
        $this->patchJson("/api/accounts/{$this->card}", ['has_credit_card' => false])->assertOk();
        $this->getJson("/api/expenses/{$id}")->assertJson(['data' => ['expected_date' => '2026-12-22', 'payment_method' => 'credit_card']]);

        $this->postJson('/api/cash-flow/bulk-payment', [
            'submission_id' => (string) Str::uuid(), 'account_id' => $this->card, 'month' => '2026-12', 'expected_date' => '2026-12-22',
            'actual_date' => '2026-12-08', 'expense_ids' => [$id], 'count' => 1, 'total' => '10.00',
        ])->assertOk();
        $this->assertDatabaseHas('entries', ['id' => $id, 'expected_date' => '2026-12-22']);
    }

    public function test_an_installment_edit_keeps_the_method_and_due_date_of_each_installment(): void
    {
        $plan = $this->postJson('/api/installments', [
            'account_id' => $this->plain, 'category_id' => $this->category, 'description' => 'Sofa', 'total_amount' => '30.00',
            'installment_count' => 3, 'first_date' => '2027-01-15', 'submission_id' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $first = $this->getJson("/api/installments/{$plan}/items?through=2027-03-31")->assertOk()->json('data.items.0.id');
        $this->update($first, $this->plain, ['payment_method' => 'pix', 'expected_date' => '2027-01-15'])->assertOk();

        $change = ['action' => 'edit', 'replacement' => ['description' => 'Couch', 'account_id' => $this->card, 'category_id' => $this->category]];
        $token = $this->postJson("/api/installments/{$plan}/preview", $change)->assertOk()->json('data.token');
        $this->patchJson("/api/installments/{$plan}", [...$change, 'token' => $token])->assertOk();

        $this->getJson("/api/expenses/{$first}")->assertJson(['data' => ['description' => 'Couch', 'payment_method' => 'pix', 'expected_date' => '2027-01-15']]);
    }

    public function test_the_figures_do_not_depend_on_the_method(): void
    {
        foreach (['pix', 'debit_card', 'credit_card'] as $method) {
            $this->create($this->card, ['payment_method' => $method, 'purchase_date' => '2026-12-01', 'status' => 'paid', 'actual_date' => '2026-12-08'])->assertCreated();
            $this->create($this->card, ['payment_method' => $method, 'purchase_date' => '2026-12-01', 'expected_date' => '2026-12-20'])->assertCreated();
        }

        $this->assertBalance($this->card, '970.00');
        $this->getJson('/api/cash-flow/summary?month=2026-12&account_id='.$this->card)->assertOk()
            ->assertJsonPath('data.current_balance', '970.00')->assertJsonPath('data.projected_balance', '940.00');
        $this->getJson('/api/cash-flow/movements?month=2026-12')->assertOk()->assertJsonPath('data.subtotals.expense', '60.00');
        $this->getJson('/api/cash-flow/movements?month=2026-12&credit_card=1')->assertOk()->assertJsonPath('data.subtotals.expense', '20.00');
    }

    public function test_a_submission_made_before_the_method_existed_is_replayed(): void
    {
        $key = (string) Str::uuid();
        $request = [...$this->fields($this->plain), 'is_credit_card' => true, 'purchase_date' => '2026-12-05', 'submission_id' => $key];
        $id = $this->postJson('/api/expenses', $request)->assertCreated()->json('data.id');

        // The fingerprint of the release without payment methods: the same fields, in the same order.
        $previous = hash('sha256', 'expense'.json_encode([
            'account_id' => $this->plain, 'actual_date' => null, 'amount' => '10.00', 'category_id' => $this->category,
            'description' => 'Expense', 'expected_date' => '2026-12-10', 'is_credit_card' => true, 'purchase_date' => '2026-12-05',
        ]));
        $this->assertSame($previous, DB::table('submissions')->where('submission_id', $key)->value('fingerprint'));

        $this->postJson('/api/expenses', $request)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_a_retry_returns_the_record_and_another_method_is_a_different_submission(): void
    {
        $request = [...$this->fields($this->card), 'payment_method' => 'credit_card', 'purchase_date' => '2026-12-05', 'submission_id' => (string) Str::uuid()];
        $id = $this->postJson('/api/expenses', $request)->assertCreated()->json('data.id');

        // The card is not asked for again: the expense already exists.
        $this->patchJson("/api/accounts/{$this->card}", ['has_credit_card' => false])->assertOk();
        $this->postJson('/api/expenses', $request)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/expenses', [...$request, 'payment_method' => 'pix'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_an_archived_account_takes_no_change(): void
    {
        $id = $this->create($this->plain, ['payment_method' => 'pix', 'status' => 'paid', 'actual_date' => '2026-12-08', 'amount' => '1000.00'])->assertCreated()->json('data.id');
        $this->postJson("/api/accounts/{$this->plain}/archive")->assertOk();

        $this->create($this->plain, ['payment_method' => 'pix'])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->update($id, $this->plain, ['payment_method' => 'debit_card'])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertStored($id, 'pix', false);
    }

    public function test_one_user_cannot_use_or_change_the_data_of_another(): void
    {
        $id = $this->create($this->card, ['payment_method' => 'pix'])->assertCreated()->json('data.id');
        $category = $this->category;

        $this->signIn('second@example.test');
        $account = $this->account();
        $this->category = $this->category('expense', 'Mine');

        // A foreign account is refused as not owned, whether it has a card or not.
        foreach ([$this->card, $this->plain] as $foreign) {
            $this->create($foreign, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05'])
                ->assertUnprocessable()->assertOnlyJsonValidationErrors('account_id');
        }
        $this->create($account, ['payment_method' => 'credit_card', 'purchase_date' => '2026-12-05'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->update($id, $account, ['payment_method' => 'debit_card'])->assertNotFound();
        $this->getJson("/api/expenses/{$id}")->assertNotFound();

        $this->assertStored($id, 'pix', false);
        $this->assertDatabaseHas('entries', ['id' => $id, 'account_id' => $this->card, 'category_id' => $category]);
        $this->assertDatabaseCount('entries', 1);
    }

    private function legacyCardExpense(): int
    {
        return DB::table('entries')->insertGetId([
            'user_id' => User::where('email', 'first@example.test')->value('id'), 'account_id' => $this->plain, 'category_id' => $this->category,
            'type' => 'expense', 'amount' => '10.00', 'description' => 'Before the method', 'expected_date' => '2026-12-10',
            'is_credit_card' => true, 'purchase_date' => '2026-11-20', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fields(int $account): array
    {
        return ['account_id' => $account, 'category_id' => $this->category, 'description' => 'Expense', 'amount' => '10.00', 'expected_date' => '2026-12-10'];
    }

    private function create(int $account, array $extra = [])
    {
        return $this->postJson('/api/expenses', [...$this->fields($account), 'submission_id' => (string) Str::uuid(), ...$extra]);
    }

    private function update(int $id, int $account, array $extra = [])
    {
        return $this->patchJson("/api/expenses/{$id}", [...$this->fields($account), 'status' => 'pending', ...$extra]);
    }

    private function assertStored(int $id, ?string $method, bool $card): void
    {
        $this->assertDatabaseHas('entries', ['id' => $id, 'payment_method' => $method, 'is_credit_card' => $card]);
    }
}
