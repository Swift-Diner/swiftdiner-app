<?php

use App\Tenancy\RestaurantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->string('slug', 100)->unique();
            $table->string('timezone');
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('guest_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('migrated_legacy')->default(false);
            $table->timestamps();
        });

        Schema::create('restaurant_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['restaurant_id', 'user_id']);
        });

        Schema::create('restaurant_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->json('branch_ids');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'email']);
        });

        foreach (RestaurantTables::OWNED as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('restaurant_id')->nullable()->constrained()->restrictOnDelete());
        }

        Schema::create('restaurant_membership_branches', function (Blueprint $table) {
            $table->foreignId('restaurant_membership_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['restaurant_membership_id', 'branch_id']);
        });

        Schema::create('restaurant_ownership_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('previous_owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('new_owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('workspace_registered')->default(false);
            $table->timestamp('restaurant_email_verified_at')->nullable();
            $table->foreignId('created_for_restaurant_id')->nullable()->constrained('restaurants')->restrictOnDelete();
            $table->foreignId('last_restaurant_id')->nullable()->constrained('restaurants')->nullOnDelete();
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->text('opening_hours')->nullable();
            $table->timestamp('archived_at')->nullable();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('guest_receipt_token', 64)->nullable();
        });
        Schema::create('workspace_email_addresses', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        });
        Schema::table('password_resets', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_email_addresses');
        Schema::table('password_resets', fn (Blueprint $table) => $table->dropColumn('verified_at'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('guest_receipt_token'));
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['opening_hours', 'archived_at']));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('last_restaurant_id');
            $table->dropConstrainedForeignId('created_for_restaurant_id');
            $table->dropColumn(['workspace_registered', 'restaurant_email_verified_at']);
        });
        Schema::dropIfExists('restaurant_ownership_transfers');
        Schema::dropIfExists('restaurant_membership_branches');
        Schema::dropIfExists('restaurant_invitations');
        Schema::dropIfExists('restaurant_memberships');
        foreach (array_reverse(RestaurantTables::OWNED) as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('restaurant_id'));
        }
        Schema::dropIfExists('restaurants');
    }
};
