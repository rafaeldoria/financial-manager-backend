<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pix or debit card only: `is_credit_card` stays the single record of a credit card expense. Existing rows keep null.
        // No check ties the two columns, so a previous release that flags such a row stays able to save it.
        Schema::table('entries', fn (Blueprint $table) => $table->string('payment_method', 20)->nullable());

        DB::statement("ALTER TABLE entries ADD CONSTRAINT entries_payment_method_check CHECK (payment_method IN ('pix', 'debit_card'))");
    }

    public function down(): void
    {
        Schema::table('entries', fn (Blueprint $table) => $table->dropColumn('payment_method'));
    }
};
