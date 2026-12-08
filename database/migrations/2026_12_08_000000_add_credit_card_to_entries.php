<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['entries', 'installment_plans'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->boolean('is_credit_card')->default(false);
                $table->date('purchase_date')->nullable();
            });
        }

        // Serves the bulk payment read, which locks only one account's expenses in a date range.
        Schema::table('entries', fn (Blueprint $table) => $table->index(['user_id', 'type', 'account_id', 'expected_date'], 'entries_bulk_payment_index'));
    }

    public function down(): void
    {
        Schema::table('entries', fn (Blueprint $table) => $table->dropIndex('entries_bulk_payment_index'));

        foreach (['entries', 'installment_plans'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['is_credit_card', 'purchase_date']);
            });
        }
    }
};
