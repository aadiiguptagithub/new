<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_login_slots', function (Blueprint $table) {
            $table->foreignId('platform_user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('slot');
            $table->primary(['platform_user_id', 'slot']);
            $table->ulid('device')->unique();
            $table->unsignedBigInteger('security_version');
            $table->string('ip', 45)->nullable();
            $table->string('browser', 64);
            $table->unsignedBigInteger('signed_at');
            $table->unsignedBigInteger('seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_login_slots');
    }
};
