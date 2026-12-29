<?php

namespace Tests\Feature\Entries;

use App\Modules\Entries\Models\Entry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class ExpenseRepetitionTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private int $account;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 29)->setTime(13, 0));
        $this->signIn('first@example.test');
        $this->account = $this->account('1000.00');
        $this->patchJson("/api/accounts/{$this->account}", ['has_credit_card' => true, 'card_due_day' => 8, 'card_best_purchase_day' => 1])->assertOk();
        $this->category = $this->category();
    }

    public function test_the_example_previews_and_creates_five_monthly_pending_expenses(): void
    {
        $source = $this->cardExpense(['amount' => '204.00', 'expected_date' => '2027-01-08', 'purchase_date' => '2026-12-20']);
        $original = $this->row($source);
        $expected = ['2027-02-08', '2027-03-08', '2027-04-08', '2027-05-08', '2027-06-08'];

        $preview = $this->preview($source, 5)->assertOk()
            ->assertJsonPath('data.count', 5)->assertJsonPath('data.amount', '204.00')->assertJsonPath('data.total_amount', '1020.00');
        $this->assertSame($expected, $preview->json('data.occurrences.*.due_date'));
        $this->assertSame([false, false, false, false, false], $preview->json('data.occurrences.*.already_recorded'));
        $this->assertDatabaseCount('entries', 1);

        $this->repeat($source, 5, $preview->json('data.token'))
            ->assertCreated()->assertExactJson(['data' => ['source_id' => $source, 'count' => 5]]);

        $copies = DB::table('entries')->where('id', '!=', $source)->orderBy('expected_date')->get();
        $this->assertSame($expected, $copies->pluck('expected_date')->all());
        foreach ($copies as $copy) {
            foreach (['user_id', 'account_id', 'category_id', 'type', 'amount', 'description', 'purchase_date', 'is_credit_card', 'payment_method'] as $column) {
                $this->assertEquals($original->$column, $copy->$column, $column);
            }
            $this->assertNull($copy->actual_date);
        }
        $this->assertEquals($original, $this->row($source));
        $this->getJson("/api/expenses/{$copies[0]->id}")
            ->assertJson(['data' => ['status' => 'pending', 'payment_method' => 'credit_card', 'purchase_date' => '2026-12-20', 'actual_date' => null]]);
        $this->assertBalance($this->account, '1000.00');
    }

    public static function monthEnds(): array
    {
        return [
            'day 31 through shorter months' => ['2027-01-31', ['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31']],
            'day 31 through a leap February' => ['2027-12-31', ['2028-01-31', '2028-02-29', '2028-03-31']],
            'day 30 through February' => ['2027-01-30', ['2027-02-28', '2027-03-30']],
            'last day of February stays on its day' => ['2027-02-28', ['2027-03-28', '2027-04-28']],
            'across the year' => ['2027-11-15', ['2027-12-15', '2028-01-15']],
        ];
    }

    #[DataProvider('monthEnds')]
    public function test_each_due_date_counts_from_the_original_and_clamps_to_the_month_end(string $original, array $expected): void
    {
        $source = $this->cardExpense(['expected_date' => $original]);

        $preview = $this->preview($source, count($expected));
        $this->assertSame($expected, $preview->json('data.occurrences.*.due_date'));
        $this->repeat($source, count($expected), $preview->json('data.token'))->assertCreated();
        $this->assertSame($expected, DB::table('entries')->where('id', '!=', $source)->orderBy('expected_date')->pluck('expected_date')->all());
    }

    public function test_the_total_is_exact_for_cents(): void
    {
        $source = $this->cardExpense(['amount' => '0.10']);

        $this->preview($source, 3)->assertJsonPath('data.total_amount', '0.30');
    }

    public function test_repeating_a_paid_expense_creates_pending_ones_and_leaves_the_payment_alone(): void
    {
        $source = $this->cardExpense(['amount' => '100.00', 'status' => 'paid', 'actual_date' => '2026-12-28']);
        $original = $this->row($source);

        $this->repeat($source, 2, $this->preview($source, 2)->json('data.token'))->assertCreated();

        $this->assertEquals($original, $this->row($source));
        $this->assertSame(2, DB::table('entries')->where('id', '!=', $source)->whereNull('actual_date')->count());
        $this->assertBalance($this->account, '900.00');
    }

    public function test_the_copies_are_edited_and_deleted_on_their_own(): void
    {
        $source = $this->cardExpense();
        $this->repeat($source, 3, $this->preview($source, 3)->json('data.token'))->assertCreated();
        [$first, $second, $third] = DB::table('entries')->where('id', '!=', $source)->orderBy('expected_date')->pluck('id')->all();
        $untouched = [$this->row($source), $this->row($third)];

        $this->patchJson("/api/expenses/{$first}", [
            'description' => 'Changed', 'amount' => '1.00', 'account_id' => $this->account, 'category_id' => $this->category,
            'expected_date' => '2027-09-09', 'status' => 'pending',
        ])->assertOk();
        $this->deleteJson("/api/expenses/{$second}", ['confirmed' => true])->assertNoContent();

        $this->assertEquals($untouched, [$this->row($source), $this->row($third)]);
        // Deleting the original keeps its copies.
        $this->deleteJson("/api/expenses/{$source}", ['confirmed' => true])->assertNoContent();
        $this->assertSame([$first, $third], DB::table('entries')->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseCount('installment_plans', 0);
        $this->assertDatabaseCount('recurring_series', 0);
    }

    public function test_an_existing_card_expense_on_an_account_without_card_settings_can_be_repeated(): void
    {
        $plain = $this->account('0.00');
        $source = $this->cardExpense(['account_id' => $plain, 'payment_method' => null, 'is_credit_card' => true]);

        $this->repeat($source, 1, $this->preview($source, 1)->assertOk()->json('data.token'))->assertCreated();

        $this->assertSame(2, DB::table('entries')->where(['account_id' => $plain, 'is_credit_card' => true])->count());
    }

    public static function otherMethods(): array
    {
        return ['pix' => ['pix'], 'debit card' => ['debit_card'], 'not informed' => [null]];
    }

    #[DataProvider('otherMethods')]
    public function test_only_credit_card_expenses_can_be_repeated(?string $method): void
    {
        $source = $this->cardExpense(['payment_method' => $method, 'purchase_date' => null]);
        $message = ['Only credit card expenses can be repeated.'];

        $this->preview($source, 2)->assertUnprocessable()->assertJsonPath('errors.entry', $message);
        $this->repeat($source, 2, str_repeat('a', 64))->assertUnprocessable()->assertJsonPath('errors.entry', $message);
        $this->assertDatabaseCount('entries', 1);
        $this->assertSame(0, DB::table('submissions')->where('kind', 'expense_repetition')->count());
    }

    public function test_income_cannot_be_repeated(): void
    {
        $income = $this->entry('income', $this->account, $this->category('income'), '10.00', '2027-01-08');

        $this->preview($income, 1)->assertNotFound();
        $this->repeat($income, 1, str_repeat('a', 64))->assertNotFound();
        $this->assertDatabaseCount('entries', 1);
    }

    public static function invalidCounts(): array
    {
        return ['missing' => [null], 'zero' => [0], 'negative' => [-1], 'too many' => [121], 'fraction' => [1.5], 'text' => ['two']];
    }

    #[DataProvider('invalidCounts')]
    public function test_an_invalid_quantity_is_rejected(mixed $count): void
    {
        $source = $this->cardExpense();

        $this->getJson("/api/expenses/{$source}/repetitions".($count === null ? '' : "?count={$count}"))
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('count');
        $this->repeat($source, $count, str_repeat('a', 64))->assertUnprocessable()->assertOnlyJsonValidationErrors('count');
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_the_largest_quantity_is_accepted(): void
    {
        $source = $this->cardExpense(['expected_date' => '2027-01-08']);
        $preview = $this->preview($source, 120)->assertOk()->assertJsonCount(120, 'data.occurrences')
            ->assertJsonPath('data.occurrences.119.due_date', '2037-01-08');

        $this->repeat($source, 120, $preview->json('data.token'))->assertCreated();

        $this->assertDatabaseCount('entries', 121);
    }

    public function test_due_dates_past_the_year_9999_are_rejected(): void
    {
        $source = $this->cardExpense(['expected_date' => '9999-11-08']);

        $this->preview($source, 1)->assertOk()->assertJsonPath('data.occurrences.0.due_date', '9999-12-08');
        $this->preview($source, 2)->assertUnprocessable()->assertOnlyJsonValidationErrors('count');
        $this->repeat($source, 2, str_repeat('a', 64))->assertUnprocessable()->assertOnlyJsonValidationErrors('count');
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_confirming_requires_the_token_and_the_submission_id(): void
    {
        $source = $this->cardExpense();

        $this->postJson("/api/expenses/{$source}/repetitions", ['count' => 2])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors(['token', 'submission_id']);
        $this->repeat($source, 2, str_repeat('a', 64))->assertUnprocessable()->assertOnlyJsonValidationErrors('token');
        // A token previewed for another quantity is not a confirmation of this one.
        $this->repeat($source, 3, $this->preview($source, 2)->json('data.token'))->assertUnprocessable()->assertOnlyJsonValidationErrors('token');
        $this->assertDatabaseCount('entries', 1);
        $this->assertSame(0, DB::table('submissions')->where('kind', 'expense_repetition')->count());
    }

    public function test_a_confirmation_of_an_outdated_preview_creates_nothing(): void
    {
        $source = $this->cardExpense(['amount' => '10.00']);
        $token = $this->preview($source, 2)->json('data.token');
        DB::table('entries')->where('id', $source)->update(['amount' => '99.00']);

        $this->repeat($source, 2, $token)->assertUnprocessable()->assertOnlyJsonValidationErrors('token');

        $this->assertDatabaseCount('entries', 1);
    }

    public function test_a_retry_of_the_same_submission_creates_nothing_more(): void
    {
        $source = $this->cardExpense();
        $token = $this->preview($source, 3)->json('data.token');
        $key = (string) Str::uuid();
        $expected = ['data' => ['source_id' => $source, 'count' => 3]];

        $this->repeat($source, 3, $token, $key)->assertCreated()->assertExactJson($expected);
        $this->repeat($source, 3, $token, strtoupper($key))->assertCreated()->assertExactJson($expected);
        $this->assertDatabaseCount('entries', 4);

        // The retry still succeeds, and creates nothing, after the original is gone and after a copy is deleted.
        $copy = DB::table('entries')->where('id', '!=', $source)->value('id');
        $this->deleteJson("/api/expenses/{$copy}", ['confirmed' => true])->assertNoContent();
        $this->deleteJson("/api/expenses/{$source}", ['confirmed' => true])->assertNoContent();
        $this->repeat($source, 3, $token, $key)->assertCreated()->assertExactJson($expected);
        $this->assertDatabaseCount('entries', 2);
    }

    public function test_a_submission_id_cannot_be_reused_for_another_quantity(): void
    {
        $source = $this->cardExpense();
        $key = (string) Str::uuid();
        $this->repeat($source, 1, $this->preview($source, 1)->json('data.token'), $key)->assertCreated();

        $this->repeat($source, 2, $this->preview($source, 2)->json('data.token'), $key)
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('submission_id');

        $this->assertDatabaseCount('entries', 2);
    }

    public function test_repeating_again_is_flagged_and_needs_a_new_preview(): void
    {
        $source = $this->cardExpense(['expected_date' => '2027-01-08']);
        $token = $this->preview($source, 2)->json('data.token');
        $this->repeat($source, 2, $token)->assertCreated();

        // A second page that previewed before the first confirmation cannot duplicate unnoticed.
        $this->repeat($source, 2, $token)->assertUnprocessable()->assertOnlyJsonValidationErrors('token');
        $this->assertDatabaseCount('entries', 3);

        $preview = $this->preview($source, 3)->assertOk();
        $this->assertSame([true, true, false], $preview->json('data.occurrences.*.already_recorded'));
        // Seeing the warning and confirming is a deliberate duplicate.
        $this->repeat($source, 3, $preview->json('data.token'))->assertCreated();
        $this->assertDatabaseCount('entries', 6);
    }

    public function test_an_archived_account_accepts_no_repetitions(): void
    {
        $account = $this->account('10.00');
        $source = $this->cardExpense([
            'account_id' => $account, 'payment_method' => null, 'is_credit_card' => true,
            'amount' => '10.00', 'status' => 'paid', 'actual_date' => '2026-12-28',
        ]);
        $token = $this->preview($source, 1)->json('data.token');
        $this->postJson("/api/accounts/{$account}/archive")->assertOk();

        $this->repeat($source, 1, $token)->assertUnprocessable()->assertOnlyJsonValidationErrors('account_id');

        $this->assertDatabaseCount('entries', 1);
    }

    public function test_a_failure_part_way_creates_nothing_and_the_retry_succeeds(): void
    {
        $source = $this->cardExpense();
        $token = $this->preview($source, 3)->json('data.token');
        $key = (string) Str::uuid();
        $created = 0;
        Entry::creating(function () use (&$created): void {
            if (++$created === 3) {
                throw new RuntimeException('Failure after two copies.');
            }
        });

        $this->repeat($source, 3, $token, $key)->assertInternalServerError();
        $this->assertDatabaseCount('entries', 1);
        $this->assertSame(0, DB::table('submissions')->where('kind', 'expense_repetition')->count());

        $this->repeat($source, 3, $token, $key)->assertCreated();
        $this->assertDatabaseCount('entries', 4);
    }

    public function test_another_user_can_neither_see_nor_repeat_the_expense(): void
    {
        $source = $this->cardExpense();
        $token = $this->preview($source, 2)->json('data.token');
        $key = (string) Str::uuid();
        $this->repeat($source, 2, $token, $key)->assertCreated();
        $before = DB::table('entries')->orderBy('id')->get();

        $this->signIn('second@example.test');

        $this->preview($source, 2)->assertNotFound();
        $this->repeat($source, 2, $token)->assertNotFound();
        // The first user's key means nothing here: it neither replays nor reveals that submission.
        $this->repeat($source, 2, $token, $key)->assertNotFound();
        $this->assertEquals($before, DB::table('entries')->orderBy('id')->get());
    }

    public function test_another_users_identical_expenses_are_not_flagged(): void
    {
        $first = $this->cardExpense(['expected_date' => '2027-01-08']);
        $this->repeat($first, 2, $this->preview($first, 2)->json('data.token'))->assertCreated();

        $this->signIn('second@example.test');
        $account = $this->account('0.00');
        $source = $this->cardExpense([
            'account_id' => $account, 'category_id' => $this->category(), 'payment_method' => null, 'is_credit_card' => true, 'expected_date' => '2027-01-08',
        ]);
        // The same account and category ids as the first user's rows, which the lookup must still not reach.
        DB::table('entries')->where('id', '!=', $source)->update(['account_id' => $account, 'category_id' => DB::table('entries')->where('id', $source)->value('category_id')]);

        $this->assertSame([false, false], $this->preview($source, 2)->json('data.occurrences.*.already_recorded'));
    }

    public function test_guests_cannot_repeat(): void
    {
        $source = $this->cardExpense();
        $this->postJson('/api/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->preview($source, 1)->assertUnauthorized();
        // Without the SPA's origin there is no session to protect, so the write reaches authentication.
        $this->withoutHeader('Referer');
        $this->repeat($source, 1, str_repeat('a', 64))->assertUnauthorized();
        $this->assertDatabaseCount('entries', 1);
    }

    /** @param array<string, mixed> $fields */
    private function cardExpense(array $fields = []): int
    {
        $fields = array_filter([
            'description' => 'Purchase', 'amount' => '50.00', 'expected_date' => '2027-01-08', 'purchase_date' => '2026-12-20',
            'account_id' => $this->account, 'category_id' => $this->category, 'payment_method' => 'credit_card',
            'submission_id' => (string) Str::uuid(), ...$fields,
        ], fn (mixed $value) => $value !== null);

        return $this->postJson('/api/expenses', $fields)->assertCreated()->json('data.id');
    }

    private function preview(int $source, int $count): TestResponse
    {
        return $this->getJson("/api/expenses/{$source}/repetitions?count={$count}");
    }

    private function repeat(int $source, mixed $count, string $token, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/expenses/{$source}/repetitions", [
            'count' => $count, 'token' => $token, 'submission_id' => $key ?? (string) Str::uuid(),
        ]);
    }

    private function row(int $id): object
    {
        return DB::table('entries')->where('id', $id)->sole();
    }
}
