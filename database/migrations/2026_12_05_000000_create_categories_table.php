<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->index()->constrained('users');
            $table->string('name');
            $table->enum('type', ['income', 'expense']);
        });

        DB::table('categories')->insert([
            ['name' => 'Salary', 'type' => 'income'],
            ['name' => 'Self-employment', 'type' => 'income'],
            ['name' => 'Investment income', 'type' => 'income'],
            ['name' => 'Other income', 'type' => 'income'],
            ['name' => 'Housing', 'type' => 'expense'],
            ['name' => 'Food', 'type' => 'expense'],
            ['name' => 'Transport', 'type' => 'expense'],
            ['name' => 'Health', 'type' => 'expense'],
            ['name' => 'Education', 'type' => 'expense'],
            ['name' => 'Leisure', 'type' => 'expense'],
            ['name' => 'Other expenses', 'type' => 'expense'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
