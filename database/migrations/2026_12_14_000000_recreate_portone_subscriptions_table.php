<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the self-billed subscription table with the mirror of PortOne subscriptions (EL-078), adds the
 * Subscription item records (EL-102) and subscription_billing_key of Customer records.
 *
 * Existing subscription rows are not migrated: no Application uses the self-billed subscriptions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('portone_payments')->whereNotNull('subscription_id')->update(['subscription_id' => null]);

        Schema::table('portone_payments', function (Blueprint $table): void {
            $table->dropForeign(['subscription_id']);
        });

        Schema::drop('portone_subscriptions');

        Schema::create('portone_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('billable_type');
            $table->string('billable_id');
            $table->string('portone_subscription_id')->unique();
            $table->string('name');
            $table->string('status');
            $table->string('interval')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();
            $table->timestamp('last_billed_at')->nullable();
            $table->boolean('send_invoice_email')->default(false);
            $table->json('discounts');
            $table->string('failed_invoice_id')->nullable();
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->text('registration_secret')->nullable();
            $table->string('end_reason')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['billable_type', 'billable_id']);
            $table->index(['status', 'next_retry_at']);
        });

        Schema::create('portone_subscription_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained('portone_subscriptions');
            $table->string('product_id');
            $table->unsignedInteger('quantity');
            $table->timestamp('removed_at')->nullable();
        });

        Schema::table('portone_payments', function (Blueprint $table): void {
            $table->foreign('subscription_id')->references('id')->on('portone_subscriptions');
        });

        Schema::table('portone_customers', function (Blueprint $table): void {
            $table->foreignId('subscription_billing_key_id')->nullable()->constrained('portone_billing_keys');
        });
    }

    public function down(): void
    {
        Schema::table('portone_customers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('subscription_billing_key_id');
        });

        DB::table('portone_payments')->whereNotNull('subscription_id')->update(['subscription_id' => null]);

        Schema::table('portone_payments', function (Blueprint $table): void {
            $table->dropForeign(['subscription_id']);
        });

        Schema::drop('portone_subscription_items');
        Schema::drop('portone_subscriptions');

        Schema::create('portone_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('billable_type');
            $table->string('billable_id');
            $table->foreignId('billing_key_id')->constrained('portone_billing_keys');
            $table->string('name');
            $table->unsignedBigInteger('amount');
            $table->string('order_name');
            $table->string('interval');
            $table->string('status');
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('next_charge_at');
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['billable_type', 'billable_id']);
            $table->index(['status', 'next_charge_at']);
        });

        Schema::table('portone_payments', function (Blueprint $table): void {
            $table->foreign('subscription_id')->references('id')->on('portone_subscriptions');
        });
    }
};
