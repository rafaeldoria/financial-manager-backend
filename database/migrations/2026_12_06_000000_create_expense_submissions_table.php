<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_submissions', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained();
            $table->uuid('submission_id');
            $table->char('fingerprint', 64);
            $table->boolean('completed')->default(false);
            $table->foreignId('entry_id')->nullable()->constrained('entries')->nullOnDelete();
            $table->primary(['user_id', 'submission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_submissions');
    }
};
