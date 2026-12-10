<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_series', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('account_id')->index()->constrained();
            $table->foreignId('category_id')->index()->constrained();
            $table->enum('type', ['income', 'expense']);
            $table->string('description');
            $table->decimal('amount', 15, 2);
            $table->enum('frequency', ['weekly', 'monthly', 'yearly']);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_date')->nullable();
            $table->date('resolved_through')->nullable();
            $table->boolean('cancelled')->default(false);
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        Schema::create('recurring_occurrences', function (Blueprint $table): void {
            $table->foreignId('series_id')->constrained('recurring_series');
            $table->date('scheduled_date');
            $table->foreignId('entry_id')->nullable()->unique()->constrained('entries')->nullOnDelete();
            $table->primary(['series_id', 'scheduled_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_occurrences');
        Schema::dropIfExists('recurring_series');
    }
};
