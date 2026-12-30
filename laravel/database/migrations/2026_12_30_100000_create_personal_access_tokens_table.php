<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personal_access_tokens')) {
            Schema::table('personal_access_tokens', function (Blueprint $table): void {
                if (! Schema::hasColumn('personal_access_tokens', 'tenant_id')) {
                    $table->foreignId('tenant_id')->nullable()->after('tokenable_id')->constrained()->restrictOnDelete();
                }
                if (! Schema::hasColumn('personal_access_tokens', 'membership_id')) {
                    $table->unsignedBigInteger('membership_id')->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('personal_access_tokens', 'device_id')) {
                    $table->string('device_id', 100)->nullable()->after('membership_id');
                }
                if (! Schema::hasColumn('personal_access_tokens', 'device_name')) {
                    $table->string('device_name', 120)->nullable()->after('device_id');
                }
                if (! Schema::hasColumn('personal_access_tokens', 'security_version')) {
                    $table->unsignedInteger('security_version')->default(1)->after('device_name');
                }
            });

            return;
        }

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->string('device_id', 100);
            $table->string('device_name', 120)->nullable();
            $table->unsignedInteger('security_version')->default(1);
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->foreign(['tenant_id', 'membership_id'], 'pat_owned_membership_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->index(['tokenable_type', 'tokenable_id', 'tenant_id', 'device_id'], 'pat_user_tenant_device_idx');
            $table->index(['tenant_id', 'tokenable_id'], 'pat_tenant_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
