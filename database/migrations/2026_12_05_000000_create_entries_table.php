<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->boolean('archived')->default(false);
        });

        Schema::create('entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('category_id')->constrained();
            $table->string('type', 7);
            $table->decimal('amount', 15, 2);
            $table->string('description');
            $table->date('expected_date');
            $table->date('actual_date')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'type', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entries');
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('archived');
        });
    }
};
