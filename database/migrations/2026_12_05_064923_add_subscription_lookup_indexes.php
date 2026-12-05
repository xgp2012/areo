<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes for the two lookups that run on every console request.
     *
     * `subscriptions.status` was already indexed on its own, which leaves the
     * `paid_at` range in the revenue totals and the 14-day series to a
     * row-by-row check of every paid order. `activePlan()` and
     * `activePlanName()` read an account's newest paid order on the console,
     * the plans page and the subscription endpoint, and only the bare foreign
     * key on `user_id` was indexed there.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->index(['status', 'paid_at'], 'subscriptions_status_paid_at_index');
            $table->index(['user_id', 'status'], 'subscriptions_user_id_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropIndex('subscriptions_status_paid_at_index');
            $table->dropIndex('subscriptions_user_id_status_index');
        });
    }
};
