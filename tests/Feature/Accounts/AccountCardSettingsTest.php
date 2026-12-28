<?php

namespace Tests\Feature\Accounts;

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class AccountCardSettingsTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private const array NO_CARD = ['has_credit_card' => false, 'card_due_day' => null, 'card_best_purchase_day' => null];

    private const array CARD = ['has_credit_card' => true, 'card_due_day' => 10, 'card_best_purchase_day' => 3];

    public function test_an_account_without_a_card_needs_neither_day(): void
    {
        $this->signIn('owner@example.test');

        $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => '10.00'])
            ->assertCreated()->assertJson(['data' => self::NO_CARD]);
        $this->postJson('/api/accounts', ['name' => 'Savings', 'opening_balance' => '0.00', 'has_credit_card' => false])
            ->assertCreated()->assertJson(['data' => self::NO_CARD]);
    }

    public function test_a_card_account_is_created_and_read_back_with_both_days(): void
    {
        $this->signIn('owner@example.test');

        $id = $this->postJson('/api/accounts', ['name' => 'Checking', 'opening_balance' => '10.00', ...self::CARD])
            ->assertCreated()->assertJson(['data' => self::CARD])->json('data.id');

        $this->getJson('/api/accounts')->assertOk()->assertJson(['data' => [self::CARD]]);
        $this->getJson("/api/accounts/{$id}")->assertOk()->assertJson(['data' => [...self::CARD, 'current_balance' => '10.00']]);
    }

    public static function incompleteCards(): array
    {
        return [
            'no days' => [[], ['card_due_day', 'card_best_purchase_day']],
            'no best purchase day' => [['card_due_day' => 10], ['card_best_purchase_day']],
            'no due day' => [['card_best_purchase_day' => 3], ['card_due_day']],
            'empty days' => [['card_due_day' => null, 'card_best_purchase_day' => null], ['card_due_day', 'card_best_purchase_day']],
        ];
    }

    #[DataProvider('incompleteCards')]
    public function test_a_card_cannot_be_on_without_both_days(array $days, array $errors): void
    {
        $this->signIn('owner@example.test');

        $this->postJson('/api/accounts', ['name' => 'Checking', 'opening_balance' => '0.00', 'has_credit_card' => true, ...$days])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors($errors);
        $this->assertDatabaseCount('accounts', 0);

        $id = $this->account('5.00');
        $this->patchJson("/api/accounts/{$id}", ['name' => 'Renamed', 'has_credit_card' => true, ...$days])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors($errors);
        $this->getJson("/api/accounts/{$id}")->assertJson(['data' => [...self::NO_CARD, 'name' => 'Wallet']]);
    }

    public function test_enabling_the_card_uses_the_stored_days(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();
        $this->patchJson("/api/accounts/{$id}", self::CARD)->assertOk()->assertJson(['data' => self::CARD]);

        // Turning it off keeps the days, so turning it on again needs nothing else.
        $this->patchJson("/api/accounts/{$id}", ['has_credit_card' => false])
            ->assertOk()->assertJson(['data' => [...self::CARD, 'has_credit_card' => false]]);
        $this->patchJson("/api/accounts/{$id}", ['has_credit_card' => true])->assertOk()->assertJson(['data' => self::CARD]);
    }

    public function test_one_stored_day_and_one_sent_day_enable_the_card(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();
        $this->patchJson("/api/accounts/{$id}", ['card_due_day' => 10])->assertOk();

        $this->patchJson("/api/accounts/{$id}", ['has_credit_card' => true, 'card_best_purchase_day' => 3])
            ->assertOk()->assertJson(['data' => self::CARD]);
    }

    public function test_a_day_cannot_be_removed_while_the_card_is_on(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();
        $this->patchJson("/api/accounts/{$id}", self::CARD)->assertOk();

        $this->patchJson("/api/accounts/{$id}", ['card_due_day' => null])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('card_due_day');
        $this->patchJson("/api/accounts/{$id}", ['card_best_purchase_day' => null])
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('card_best_purchase_day');
        $this->getJson("/api/accounts/{$id}")->assertJson(['data' => self::CARD]);

        // With the card off there is nothing to keep.
        $this->patchJson("/api/accounts/{$id}", ['has_credit_card' => false, 'card_due_day' => null, 'card_best_purchase_day' => null])
            ->assertOk()->assertJson(['data' => self::NO_CARD]);
    }

    public static function invalidSettings(): array
    {
        return [
            'day 0' => [['card_due_day' => 0], 'card_due_day'],
            'day 32' => [['card_best_purchase_day' => 32], 'card_best_purchase_day'],
            'fraction' => [['card_due_day' => 1.5], 'card_due_day'],
            'text' => [['card_best_purchase_day' => 'third'], 'card_best_purchase_day'],
            'not a boolean' => [['has_credit_card' => 'yes'], 'has_credit_card'],
            'no value' => [['has_credit_card' => null], 'has_credit_card'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_card_settings_are_rejected(array $settings, string $field): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();
        $this->patchJson("/api/accounts/{$id}", self::CARD)->assertOk();

        $this->patchJson("/api/accounts/{$id}", $settings)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->getJson("/api/accounts/{$id}")->assertJson(['data' => self::CARD]);
    }

    public function test_the_first_and_last_days_are_accepted(): void
    {
        $this->signIn('owner@example.test');

        $this->postJson('/api/accounts', ['name' => 'Card', 'opening_balance' => '0.00', 'has_credit_card' => true, 'card_due_day' => 1, 'card_best_purchase_day' => 31])
            ->assertCreated()->assertJson(['data' => ['card_due_day' => 1, 'card_best_purchase_day' => 31]]);
    }

    public function test_the_database_refuses_a_card_without_days_and_days_out_of_range(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();

        foreach ([['has_credit_card' => true], ['has_credit_card' => true, 'card_due_day' => 10], ['card_due_day' => 0], ['card_best_purchase_day' => 32]] as $invalid) {
            try {
                DB::transaction(fn () => DB::table('accounts')->where('id', $id)->update($invalid));
                $this->fail('Accepted '.json_encode($invalid));
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
        }
    }

    public function test_requests_of_the_previous_client_keep_the_card_settings(): void
    {
        $this->signIn('owner@example.test');
        $card = $this->account('10.00');
        $plain = $this->account('20.00');
        $this->patchJson("/api/accounts/{$card}", self::CARD)->assertOk();

        $this->patchJson("/api/accounts/{$card}", ['name' => 'Renamed'])->assertOk()->assertJson(['data' => self::CARD]);
        $this->patchJson("/api/accounts/{$card}", ['opening_balance' => '15.00'])
            ->assertOk()->assertJson(['data' => [...self::CARD, 'current_balance' => '15.00']]);
        $this->patchJson("/api/accounts/{$plain}", ['name' => 'Cash', 'opening_balance' => '25.00'])
            ->assertOk()->assertJson(['data' => [...self::NO_CARD, 'current_balance' => '25.00']]);
    }

    public function test_an_account_stored_before_the_card_settings_has_no_card(): void
    {
        $this->signIn('owner@example.test');
        $id = DB::table('accounts')->insertGetId([
            'user_id' => User::where('email', 'owner@example.test')->value('id'),
            'name' => 'Legacy', 'opening_balance' => '7.00', 'archived' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson("/api/accounts/{$id}")->assertOk()->assertJson(['data' => [...self::NO_CARD, 'current_balance' => '7.00']]);
    }

    public function test_saving_card_settings_changes_no_entry_and_no_balance(): void
    {
        $this->travelTo('2027-03-15 12:00:00');
        $this->signIn('owner@example.test');
        $account = $this->account('100.00');
        $category = $this->category();
        $this->entry('expenses', $account, $category, '10.00', '2027-03-01', '2027-03-01');
        $this->entry('expenses', $account, $category, '20.00', '2027-04-01');
        $before = DB::table('entries')->orderBy('id')->get()->all();

        // Allowed even though the account has movements, which lock only the opening balance.
        $this->patchJson("/api/accounts/{$account}", self::CARD)->assertOk()->assertJson(['data' => ['current_balance' => '90.00']]);
        $this->patchJson("/api/accounts/{$account}", ['has_credit_card' => false])->assertOk();

        $this->assertEquals($before, DB::table('entries')->orderBy('id')->get()->all());
        $this->assertBalance($account, '90.00');
    }

    public function test_the_endpoint_suggests_the_due_date_without_saving_anything(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();
        $this->patchJson("/api/accounts/{$id}", self::CARD)->assertOk();
        $before = DB::table('accounts')->where('id', $id)->first();

        $this->getJson("/api/accounts/{$id}/card-due-date?purchase_date=2027-01-02")
            ->assertOk()->assertExactJson(['data' => ['due_date' => '2027-01-10']]);
        $this->getJson("/api/accounts/{$id}/card-due-date?purchase_date=2027-12-03")
            ->assertOk()->assertExactJson(['data' => ['due_date' => '2028-01-10']]);

        $this->assertEquals($before, DB::table('accounts')->where('id', $id)->first());
    }

    public function test_the_endpoint_refuses_an_account_without_a_card_and_invalid_dates(): void
    {
        $this->signIn('owner@example.test');
        $id = $this->account();

        $this->getJson("/api/accounts/{$id}/card-due-date?purchase_date=2027-01-02")
            ->assertUnprocessable()->assertOnlyJsonValidationErrors('account');

        // Stored days do not count while the card is off.
        $this->patchJson("/api/accounts/{$id}", [...self::CARD, 'has_credit_card' => false])->assertOk();
        $this->getJson("/api/accounts/{$id}/card-due-date?purchase_date=2027-01-02")->assertUnprocessable();

        $this->patchJson("/api/accounts/{$id}", ['has_credit_card' => true])->assertOk();
        foreach (['', '?purchase_date=', '?purchase_date=2027-02-29', '?purchase_date=02/01/2027', '?purchase_date=0999-12-31'] as $query) {
            $this->getJson("/api/accounts/{$id}/card-due-date{$query}")->assertUnprocessable()->assertOnlyJsonValidationErrors('purchase_date');
        }
    }

    public function test_one_user_cannot_read_or_change_the_card_of_another(): void
    {
        $this->signIn('first@example.test');
        $first = $this->account('10.00');
        $this->patchJson("/api/accounts/{$first}", self::CARD)->assertOk();

        $this->signIn('second@example.test');
        $second = $this->account();
        $this->getJson('/api/accounts')->assertOk()->assertJson(['data' => [self::NO_CARD]])->assertJsonCount(1, 'data');
        $this->getJson("/api/accounts/{$first}")->assertNotFound();
        $this->getJson("/api/accounts/{$first}/card-due-date?purchase_date=2027-01-02")->assertNotFound();
        $this->getJson("/api/accounts/{$first}/card-due-date")->assertNotFound();
        $this->patchJson("/api/accounts/{$first}", ['has_credit_card' => false])->assertNotFound();
        $this->getJson("/api/accounts/{$second}")->assertJson(['data' => self::NO_CARD]);

        $this->signIn('first@example.test');
        $this->getJson("/api/accounts/{$first}")->assertJson(['data' => self::CARD]);
    }

    public function test_the_endpoint_needs_a_verified_session(): void
    {
        $this->getJson('/api/accounts/1/card-due-date?purchase_date=2027-01-02')->assertUnauthorized();

        $this->signIn('unverified@example.test', verified: false);
        $this->getJson('/api/accounts/1/card-due-date?purchase_date=2027-01-02')->assertForbidden();
    }
}
