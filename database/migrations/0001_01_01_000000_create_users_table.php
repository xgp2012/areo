<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');

            // Panel profile
            $table->string('nickname')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('balance', 12, 2)->default(0);

            // Traffic accounting (bytes)
            $table->unsignedBigInteger('traffic_used')->default(0);
            $table->unsignedBigInteger('traffic_limit')->default(0);
            $table->timestamp('traffic_reset_at')->nullable();

            // Proxy credentials
            $table->string('uuid', 36)->nullable()->unique();
            $table->string('port', 8)->nullable();
            $table->string('method', 32)->default('aes-256-gcm');
            $table->string('protocol', 32)->default('shadowsocks');
            $table->string('secret', 64)->nullable();

            // Subscription
            $table->string('sub_token', 40)->nullable()->unique();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->string('invite_code', 12)->nullable()->unique();
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();

            $table->rememberToken();
            $table->timestamps();

            $table->index(['is_active', 'expired_at']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
