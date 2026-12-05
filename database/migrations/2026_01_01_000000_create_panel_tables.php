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
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('tagline')->nullable();
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedInteger('traffic_gb')->default(100);
            $table->unsignedInteger('duration_days')->default(30);
            $table->unsignedTinyInteger('device_limit')->default(3);
            $table->unsignedSmallInteger('speed_limit_mbps')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('nodes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('group')->default('默认')->index();
            $table->string('country_code', 2)->default('JP');
            $table->string('host');
            $table->unsignedSmallInteger('port');
            $table->string('method', 32)->default('aes-256-gcm');
            $table->string('protocol', 32)->default('shadowsocks');
            $table->string('password')->nullable();
            $table->string('plugin')->nullable();
            $table->string('plugin_opts')->nullable();
            $table->unsignedSmallInteger('rate')->default(100);
            $table->unsignedTinyInteger('load')->default(0);
            $table->unsignedInteger('traffic_cap_gb')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 24)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plan_name');
            $table->decimal('amount', 10, 2)->default(0);
            $table->unsignedInteger('traffic_gb')->default(0);
            $table->unsignedInteger('duration_days')->default(30);
            $table->string('status', 16)->default('pending')->index();
            $table->string('payment_method', 24)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('traffic_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('upload')->default(0);
            $table->unsignedBigInteger('download')->default(0);
            $table->date('recorded_on')->index();
            $table->timestamps();

            $table->index(['user_id', 'recorded_on']);
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('level', 16)->default('info');
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_published')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject');
            $table->string('status', 16)->default('open')->index();
            $table->string('priority', 16)->default('normal');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_staff')->default(false);
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->string('group', 32)->default('general');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('traffic_logs');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('nodes');
        Schema::dropIfExists('plans');
    }
};
