<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer's id at the payment gateway — `cust_…` on Razorpay.
 *
 * ── On `users`, not only on `subscriptions` ─────────────────────────────────
 *
 * `subscriptions.gateway_customer_id` already exists, and nothing ever wrote it.
 * But a customer is a property of the PERSON, not of one subscription: they
 * upgrade, cancel and come back, and every one of those is a new subscription
 * row. Keyed per subscription, each checkout would mint (or at best look up) a
 * customer again. Keyed per user, it is created once and reused for life.
 *
 * The subscription column stays, and now records which customer Razorpay
 * actually attached to that subscription — which is decided by the mandate
 * authorisation, not by us. See `GatewayCustomerService`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('gateway_customer_id', 120)->nullable()->after('currency_code');
            $table->index('gateway_customer_id', 'idx_users_gateway_customer');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('idx_users_gateway_customer');
            $table->dropColumn('gateway_customer_id');
        });
    }
};
