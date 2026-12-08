<?php

namespace Tests\Feature\Entries;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class CreditCardPurchaseTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    public function test_expense_card_flag_defaults_off_requires_a_purchase_date_and_never_moves_money(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account('100.00');
        $category = $this->category();
        $fields = $this->fields($account, $category);

        $plain = $this->postJson('/api/expenses', $fields)->assertCreated()->assertJsonPath('data.is_credit_card', false)->assertJsonPath('data.purchase_date', null)->json('data');
        $this->postJson('/api/expenses', [...$fields, 'submission_id' => (string) Str::uuid(), 'is_credit_card' => true])->assertUnprocessable()->assertJsonValidationErrors('purchase_date');

        $this->postJson('/api/expenses', [...$fields, 'submission_id' => (string) Str::uuid(), 'purchase_date' => '2026-11-15'])->assertCreated()
            ->assertJsonPath('data.is_credit_card', false)->assertJsonPath('data.purchase_date', '2026-11-15');
        $card = [...$fields, 'submission_id' => (string) Str::uuid(), 'is_credit_card' => true, 'purchase_date' => '2026-11-20'];
        $created = $this->postJson('/api/expenses', $card)->assertCreated()->assertJsonPath('data.is_credit_card', true)->assertJsonPath('data.purchase_date', '2026-11-20')->json('data');
        $this->postJson('/api/expenses', $card)->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->assertDatabaseCount('entries', 3);

        $this->patchJson('/api/expenses/'.$created['id'], [...$this->withoutSubmission($card), 'status' => 'pending', 'purchase_date' => '2026-10-01'])->assertOk()
            ->assertJsonPath('data.purchase_date', '2026-10-01')->assertJsonPath('data.expected_date', '2026-12-08');
        $this->getJson('/api/expenses/'.$created['id'])->assertJsonPath('data.is_credit_card', true)->assertJsonPath('data.purchase_date', '2026-10-01');
        $this->getJson('/api/expenses/'.$plain['id'])->assertJsonPath('data.is_credit_card', false);
        $this->assertBalance($account, '100.00');
    }

    public function test_income_rejects_card_fields(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category('income');
        $this->postJson('/api/income', [...$this->fields($account, $category), 'is_credit_card' => true, 'purchase_date' => '2026-12-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['is_credit_card', 'purchase_date']);
    }

    public function test_installments_copy_the_card_fields_to_every_installment(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account('500.00');
        $category = $this->category();
        $fields = [
            'account_id' => $account, 'category_id' => $category, 'description' => 'Laptop', 'total_amount' => '100.00',
            'installment_count' => 3, 'first_date' => '2026-12-31', 'submission_id' => (string) Str::uuid(),
        ];
        $this->postJson('/api/installments', [...$fields, 'is_credit_card' => true])->assertUnprocessable()->assertJsonValidationErrors('purchase_date');
        $this->assertDatabaseCount('installment_plans', 0);

        $card = [...$fields, 'is_credit_card' => true, 'purchase_date' => '2026-12-01'];
        $plan = $this->postJson('/api/installments', $card)->assertCreated()->assertJsonPath('data.is_credit_card', true)->json('data');
        $this->postJson('/api/installments', $card)->assertCreated()->assertJsonPath('data.id', $plan['id']);
        $this->postJson('/api/installments', [...$card, 'purchase_date' => '2026-12-02'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');

        $items = $this->getJson('/api/installments/'.$plan['id'].'/items?through=2027-12-31')->assertOk()->json('data.items');
        $this->assertSame([true, true, true], array_column($items, 'is_credit_card'));
        $this->assertSame(['2026-12-01', '2026-12-01', '2026-12-01'], array_column($items, 'purchase_date'));
        $this->assertSame(['33.33', '33.33', '33.34'], array_column($items, 'amount'));
        $this->assertDatabaseCount('entries', 3);
    }

    public function test_another_user_cannot_read_or_edit_card_purchases(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        $category = $this->category();
        $fields = [...$this->fields($account, $category), 'is_credit_card' => true, 'purchase_date' => '2026-12-01'];
        $id = $this->postJson('/api/expenses', $fields)->assertCreated()->json('data.id');

        $this->signIn('second@example.test');
        $this->getJson('/api/expenses/'.$id)->assertNotFound();
        $this->patchJson('/api/expenses/'.$id, [...$this->withoutSubmission($fields), 'status' => 'pending', 'is_credit_card' => false])->assertNotFound();
        $this->assertDatabaseHas('entries', ['id' => $id, 'is_credit_card' => true, 'purchase_date' => '2026-12-01']);
    }

    private function fields(int $account, int $category): array
    {
        return [
            'submission_id' => (string) Str::uuid(), 'description' => 'Card purchase', 'amount' => '10.00',
            'expected_date' => '2026-12-08', 'account_id' => $account, 'category_id' => $category,
        ];
    }

    private function withoutSubmission(array $fields): array
    {
        unset($fields['submission_id']);

        return $fields;
    }
}
