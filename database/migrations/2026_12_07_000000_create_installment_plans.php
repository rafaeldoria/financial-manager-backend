<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('submission_id', 36);
            $table->foreignId('account_id')->index()->constrained();
            $table->foreignId('category_id')->index()->constrained();
            $table->string('description');
            $table->decimal('total_amount', 15, 2);
            $table->unsignedSmallInteger('installment_count');
            $table->date('first_date');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'submission_id']);
            $table->index(['user_id', 'id']);
        });

        Schema::create('installment_items', function (Blueprint $table): void {
            $table->foreignId('plan_id')->constrained('installment_plans');
            $table->unsignedSmallInteger('sequence');
            $table->foreignId('entry_id')->nullable()->unique()->constrained('entries')->nullOnDelete();
            $table->primary(['plan_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_items');
        Schema::dropIfExists('installment_plans');
    }
};
