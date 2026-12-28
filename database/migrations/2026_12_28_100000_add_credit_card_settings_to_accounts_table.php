<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->boolean('has_credit_card')->default(false);
            $table->unsignedSmallInteger('card_due_day')->nullable();
            $table->unsignedSmallInteger('card_best_purchase_day')->nullable();
        });

        DB::statement('ALTER TABLE accounts
            ADD CONSTRAINT accounts_card_days_range_check CHECK (card_due_day BETWEEN 1 AND 31 AND card_best_purchase_day BETWEEN 1 AND 31),
            ADD CONSTRAINT accounts_card_days_required_check CHECK (NOT has_credit_card OR (card_due_day IS NOT NULL AND card_best_purchase_day IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn(['has_credit_card', 'card_due_day', 'card_best_purchase_day']);
        });
    }
};
