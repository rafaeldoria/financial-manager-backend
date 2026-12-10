<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('account_id')->index()->constrained();
            $table->foreignId('category_id')->index()->constrained();
            $table->enum('type', ['income', 'expense']);
            $table->decimal('amount', 15, 2);
            $table->string('description');
            $table->date('expected_date');
            $table->date('actual_date')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'type', 'id']);
            $table->index(['user_id', 'actual_date']);
            $table->index(['user_id', 'expected_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entries');
    }
};
