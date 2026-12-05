<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Node provisioning: one-time install tokens, plan/node assignment and the
 * liveness stamp the agent refreshes on every poll.
 *
 * Kept in its own migration rather than folded into create_panel_tables
 * because that file has already shipped; see docs/DEVELOPMENT.md §5.3.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Which plans a node belongs to. A plan with no rows here falls back to
         * every active node, so upgrading does not strip existing customers of
         * their lines.
         */
        Schema::create('node_plan', function (Blueprint $table) {
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->primary(['node_id', 'plan_id']);
        });

        /*
         * A single-use credential for `curl … | bash` on a fresh server. It
         * carries the metadata the operator typed in, so the node can create
         * itself without anyone filling in an IP by hand.
         */
        Schema::create('node_provision_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('name', 64);
            $table->string('group', 32)->default('默认');
            $table->string('country_code', 2)->default('JP');
            $table->unsignedSmallInteger('port');
            $table->string('method', 32)->default('aes-256-gcm');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('node_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        /*
         * The agent polls the user list every minute, which doubles as a
         * heartbeat: without it the panel cannot tell a dead node from a quiet
         * one, and `nodes.load` was the only signal an operator had.
         */
        Schema::table('nodes', function (Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('last_seen_at');
        });

        Schema::dropIfExists('node_provision_tokens');
        Schema::dropIfExists('node_plan');
    }
};
