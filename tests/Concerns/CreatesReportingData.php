<?php

namespace Tests\Concerns;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait CreatesReportingData
{
    protected function signIn(string $email, bool $verified = true): void
    {
        $user = User::firstOrCreate(['email' => $email], ['password' => Hash::make('browser-password')]);
        if ($verified && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }
        $this->signInBrowser($user, 'browser-password');
        $context = $this->getJson('/api/accounts')->headers->get('X-Session-Context');
        if ($context !== null) {
            $this->withHeader('X-Session-Context', $context);
        }
    }

    protected function account(string $balance): int
    {
        return $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => $balance])->assertCreated()->json('data.id');
    }

    protected function category(string $type, string $name = 'Category'): int
    {
        return $this->postJson('/api/categories', ['name' => $name, 'type' => $type])->assertCreated()->json('data.id');
    }

    protected function entry(string $path, int $account, int $category, string $amount, string $expected, ?string $actual = null): int
    {
        $fields = ['description' => 'Entry', 'amount' => $amount, 'expected_date' => $expected, 'account_id' => $account, 'category_id' => $category];
        if ($actual !== null) {
            $fields += ['status' => $path === 'income' ? 'received' : 'paid', 'actual_date' => $actual];
        }

        if ($path === 'expenses') {
            $fields['submission_id'] = (string) Str::uuid();
        }

        return $this->postJson('/api/'.$path, $fields)->assertCreated()->json('data.id');
    }

    protected function transfer(int $source, int $destination, string $amount, string $date): void
    {
        $this->postJson('/api/transfers', ['source_account_id' => (string) $source, 'destination_account_id' => (string) $destination, 'amount' => $amount, 'operation_date' => $date])->assertCreated();
    }
}
