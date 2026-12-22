<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->string('account_id')->index();
            $table->string('username')->unique();
            $table->unsignedBigInteger('external_id')->nullable();
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->string('avatar')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->json('raw_payload')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->boolean('refresh_pending')->default(false)->index();
            $table->text('last_error')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
