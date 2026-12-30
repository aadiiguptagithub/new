<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_announcements', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('platform_users')->restrictOnDelete();
            $table->string('title', 140);
            $table->text('message');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'withdrawn_at', 'starts_at', 'ends_at'], 'announcements_audience_dates_index');
        });
        DB::statement('ALTER TABLE platform_announcements ADD CONSTRAINT announcement_dates CHECK (starts_at < ends_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_announcements');
    }
};
