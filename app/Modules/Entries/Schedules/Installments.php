<?php

namespace App\Modules\Entries\Schedules;

use App\Modules\Entries\Models\Entry;
use App\Modules\Entries\Models\InstallmentPlan;
use App\Modules\Entries\PublicApi\Entries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class Installments
{
    public function __construct(private readonly Entries $entries) {}

    /**
     * Splits the total into exact two-decimal amounts. The regular amount rounds down to the cent and the last installment absorbs the difference.
     *
     * @return list<string>
     */
    public static function split(string $total, int $count): array
    {
        $cents = (int) str_replace('.', '', $total);
        $regular = intdiv($cents, $count);

        $amounts = [];
        for ($index = 1; $index <= $count; $index++) {
            $value = $index === $count ? $cents - $regular * ($count - 1) : $regular;
            $amounts[] = sprintf('%d.%02d', intdiv($value, 100), $value % 100);
        }

        return $amounts;
    }

    public function create(int|string $userId, array $fields, string $submissionId): InstallmentPlan
    {
        $plan = new InstallmentPlan($fields);
        $plan->user_id = $userId;
        $plan->submission_id = $submissionId;
        $plan->save();

        $first = CarbonImmutable::parse($fields['first_date'], 'UTC');
        foreach (self::split($fields['total_amount'], $fields['installment_count']) as $index => $amount) {
            $entry = $this->entries->save($userId, 'expense', [
                'account_id' => $fields['account_id'],
                'category_id' => $fields['category_id'],
                'description' => $fields['description'],
                'amount' => $amount,
                'expected_date' => $first->addMonthsNoOverflow($index)->toDateString(),
                'is_credit_card' => $fields['is_credit_card'],
                'purchase_date' => $fields['purchase_date'],
            ], null);
            DB::table('installment_items')->insert([
                'plan_id' => $plan->getKey(), 'sequence' => $index + 1, 'entry_id' => $entry['id'],
            ]);
        }

        return $plan;
    }

    /** @return Builder<Entry> */
    public function items(InstallmentPlan $plan): Builder
    {
        return Entry::whereIn('id', DB::table('installment_items')
            ->where('plan_id', $plan->getKey())->whereNotNull('entry_id')->select('entry_id'));
    }

    /** @return Collection<int, Entry> */
    public function affected(InstallmentPlan $plan, string $today, bool $lock): Collection
    {
        $query = $this->items($plan)->whereNull('actual_date')->where('expected_date', '>=', $today)
            ->orderBy('expected_date')->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /** @param Collection<int, Entry> $affected */
    public function preview(InstallmentPlan $plan, Collection $affected, string $today, ?array $replacement): array
    {
        $details = [
            'effective_date' => $today,
            'replacement' => $replacement,
            'affected' => $affected->map($this->entries->entryData(...))->all(),
        ];

        return [...$details, 'token' => hash('sha256', json_encode([$plan->getKey(), $plan->revision, $details], JSON_THROW_ON_ERROR))];
    }

    /**
     * Cancels the affected pending installments, or applies the replacement fields to them.
     * Paid and overdue installments and individually deleted ones are never touched.
     *
     * @param  Collection<int, Entry>  $affected
     */
    public function replace(InstallmentPlan $plan, int|string $userId, Collection $affected, ?array $replacement): void
    {
        if ($replacement === null) {
            Entry::whereKey($affected->modelKeys())->delete();
        } else {
            foreach ($affected as $entry) {
                $this->entries->save($userId, 'expense', [
                    'account_id' => $replacement['account_id'],
                    'category_id' => $replacement['category_id'],
                    'description' => $replacement['description'],
                    'amount' => $entry->amount,
                    'expected_date' => $entry->expected_date,
                    'is_credit_card' => $entry->is_credit_card,
                    'purchase_date' => $entry->purchase_date,
                ], (string) $entry->getKey());
            }
        }

        $plan->revision++;
        $plan->save();
    }
}
