<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Retry keys for creations whose resource has no key column of its own (see App\Support\Submissions).
        Schema::create('submissions', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained();
            $table->uuid('submission_id');
            $table->string('kind', 20);
            $table->char('fingerprint', 64);
            $table->boolean('completed')->default(false);
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->primary(['user_id', 'submission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submissions');
    }
};
