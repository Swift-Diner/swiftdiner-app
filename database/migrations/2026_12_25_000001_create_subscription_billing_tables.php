<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('description', 500)->default('');
            $table->unsignedSmallInteger('rank');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plan_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['plan_id', 'version']);
        });

        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->string('interval', 20);
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount');
            $table->string('provider_plan_code', 100)->nullable()->unique();
            $table->timestamp('provider_verified_at')->nullable();
            $table->timestamps();
            $table->unique(['plan_version_id', 'interval', 'currency']);
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_version_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 50);
            $table->boolean('enabled');
            $table->unique(['plan_version_id', 'feature']);
        });

        Schema::create('plan_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_version_id')->constrained()->cascadeOnDelete();
            $table->string('limit_key', 50);
            $table->unsignedInteger('value');
            $table->unique(['plan_version_id', 'limit_key']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_price_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source', 20);
            $table->string('status', 20);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('ended_at')->nullable();
            $table->string('provider_subscription_code', 100)->nullable()->unique();
            $table->text('provider_token')->nullable();
            // Set when SwiftDinner must create the provider subscription itself after an upgrade payment.
            $table->boolean('provider_setup_required')->default(false);
            $table->timestamps();
            // Lets the billing account's pointer be constrained to the same restaurant.
            $table->unique(['restaurant_id', 'id']);
            $table->index(['status', 'current_period_end']);
        });

        Schema::create('restaurant_billing_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->unique()->constrained()->restrictOnDelete();
            $table->string('contact_name', 190)->nullable();
            $table->string('contact_email')->nullable();
            $table->timestamp('contact_review_required_at')->nullable();
            $table->unsignedBigInteger('current_subscription_id')->nullable();
            // "report" records what would be blocked. "enforce" blocks it.
            $table->string('enforcement', 10)->default('report');
            $table->timestamp('online_payments_approved_at')->nullable();
            // One provider customer per restaurant keeps two restaurants with the same owner apart.
            $table->string('provider_email')->nullable()->unique();
            $table->unsignedBigInteger('provider_customer_id')->nullable()->unique();
            $table->string('provider_customer_code', 100)->nullable()->unique();
            $table->timestamp('provider_synced_at')->nullable();
            $table->timestamps();
            $table->foreign(['restaurant_id', 'current_subscription_id'], 'billing_accounts_current_subscription_foreign')
                ->references(['restaurant_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });

        Schema::create('trial_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('restaurant_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamp('claimed_at');
        });

        Schema::create('billing_checkouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_price_id')->constrained()->restrictOnDelete();
            // The subscription being replaced when the checkout started.
            $table->foreignId('base_subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('purpose', 20);
            $table->string('reference', 100)->unique();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->text('authorization_url')->nullable();
            $table->string('outcome', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'status']);
        });

        Schema::create('subscription_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->foreignId('to_plan_version_id')->nullable()->constrained('plan_versions')->restrictOnDelete();
            $table->foreignId('to_plan_price_id')->nullable()->constrained('plan_prices')->restrictOnDelete();
            $table->foreignId('checkout_id')->nullable()->constrained('billing_checkouts')->restrictOnDelete();
            $table->string('status', 20);
            $table->timestamp('effective_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('provider_subscription_code', 100)->nullable()->unique();
            $table->text('provider_token')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->string('outcome', 500)->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'status']);
        });

        Schema::create('billing_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('plan_price_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('provider_reference', 100)->nullable()->unique();
            $table->string('provider_invoice_code', 100)->nullable()->unique();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('description', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::create('billing_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_invoice_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 30);
            $table->string('provider_refund_id', 100)->nullable()->unique();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamps();
        });

        Schema::create('billing_events', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 100)->unique();
            $table->string('type', 100);
            // Encrypted because provider payloads carry customer details and subscription tokens.
            $table->longText('payload');
            $table->string('status', 20)->default('received');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 100)->nullable()->index();
            $table->string('outcome', 500)->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('usage_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('metric', 50);
            $table->date('period_start');
            $table->unsignedInteger('used')->default(0);
            $table->timestamps();
            $table->unique(['restaurant_id', 'metric', 'period_start']);
        });

        Schema::create('usage_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usage_period_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('previous');
            $table->unsignedInteger('corrected');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamp('created_at');
        });

        Schema::create('order_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 60);
            $table->string('submission_key', 100);
            $table->char('fingerprint', 64);
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->index();
            $table->unique(['restaurant_id', 'scope', 'submission_key']);
        });

        Schema::create('billing_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('event', 60);
            $table->string('period_key', 60);
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'event', 'period_key']);
        });

        Schema::create('entitlement_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->string('key', 50);
            $table->unsignedInteger('value');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->index();
            $table->string('reason', 500);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('restaurant_suspensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('reason', 500);
            $table->string('support_contact', 190)->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at');
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->string('lift_reason', 500)->nullable();
            $table->index(['restaurant_id', 'lifted_at']);
        });
    }

    public function down(): void
    {
        foreach ([
            'restaurant_suspensions', 'entitlement_overrides', 'billing_reminders', 'order_submissions',
            'usage_corrections', 'usage_periods', 'billing_events', 'billing_refunds', 'billing_invoices',
            'subscription_changes', 'billing_checkouts', 'trial_claims', 'restaurant_billing_accounts',
            'subscriptions', 'plan_limits', 'plan_features', 'plan_prices', 'plan_versions', 'plans',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
