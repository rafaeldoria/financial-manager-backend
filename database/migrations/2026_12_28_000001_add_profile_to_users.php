<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every column is nullable and has no default, so existing rows and the previous release keep working.
        Schema::table('users', function (Blueprint $table): void {
            $table->string('full_name')->nullable();
            $table->string('sex', 6)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['full_name', 'sex', 'birth_date', 'city', 'state']);
        });
    }
};
