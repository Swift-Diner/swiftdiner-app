<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('role', 40);
            $table->json('extra_permissions')->nullable();
            $table->text('totp_secret')->nullable();
            $table->timestamp('totp_confirmed_at')->nullable();
            // The last accepted time step, so a code cannot be used twice.
            $table->unsignedBigInteger('totp_last_step')->nullable();
            $table->text('recovery_codes')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_verifications', function (Blueprint $table) {
            $table->foreignId('token_id')->primary()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('verified_at');
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->id();
            // Kept without a foreign key so the record survives whatever happens to its subject.
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('actor_label', 190);
            $table->string('action', 80)->index();
            $table->string('result', 20);
            $table->string('target_type', 60);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->unsignedBigInteger('restaurant_id')->nullable()->index();
            $table->string('reason', 500)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('correlation_id', 64);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['target_type', 'target_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('platform_suspended_at')->nullable();
            $table->unsignedTinyInteger('platform_prior_status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['platform_suspended_at', 'platform_prior_status']));
        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_verifications');
        Schema::dropIfExists('platform_staff');
    }
};
