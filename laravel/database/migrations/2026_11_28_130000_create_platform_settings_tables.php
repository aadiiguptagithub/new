<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('section', 24)->primary();
            $table->text('sealed_value');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('updated_at');
        });
        Schema::create('platform_mail_checks', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('actor_id')->constrained('platform_users')->restrictOnDelete();
            $table->string('status', 12)->default('queued');
            $table->timestamps();
            $table->index(['actor_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_mail_checks');
        Schema::dropIfExists('platform_settings');
    }
};
