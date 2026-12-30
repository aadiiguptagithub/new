<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_email_unique');
            $this->identityColumns($table);
        });
        Schema::create('platform_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email', 254);
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 20)->default('owner');
            $table->rememberToken();
            $table->timestamps();
            $this->identityColumns($table);
        });
        Schema::create('platform_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::table('sessions', function (Blueprint $table) {
            $table->string('panel', 16)->nullable();
            $table->index(['panel', 'user_id']);
        });
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 16)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['actor_type', 'actor_id', 'created_at', 'id']);
        });
    }

    private function identityColumns(Blueprint $table): void
    {
        $table->ulid('public_id')->unique();
        $table->string('normalized_email', 254)->unique();
        $table->string('status', 20)->default('active');
        $table->unsignedInteger('security_version')->default(1);
        $table->text('two_factor_secret')->nullable();
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
        $table->unsignedBigInteger('last_totp_step')->nullable();
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
        Schema::table('sessions', function (Blueprint $table) {
            $table->dropIndex(['panel', 'user_id']);
            $table->dropColumn('panel');
        });
        Schema::dropIfExists('platform_password_reset_tokens');
        Schema::dropIfExists('platform_users');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['public_id', 'normalized_email', 'status', 'security_version', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'last_totp_step']);
            $table->unique('email');
        });
    }
};
