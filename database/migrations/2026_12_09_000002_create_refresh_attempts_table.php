<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per upstream call, written before the request is sent.
        // A row that never gets an outcome means the worker died during the call.
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('profile_id')->constrained();
            $table->uuid('job_id')->index();
            $table->unsignedSmallInteger('number');
            $table->string('outcome')->nullable();
            $table->string('reason')->nullable();
            $table->timestamp('started_at', 3)->index();
            $table->timestamp('finished_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
