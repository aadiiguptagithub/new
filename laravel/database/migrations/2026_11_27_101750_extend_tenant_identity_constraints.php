<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', fn (Blueprint $table) => $table->ulid('public_id')->nullable());
        DB::table('memberships')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                DB::table('memberships')->where('id', $row->id)->update(['public_id' => (string) Str::ulid()]);
            }
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->ulid('public_id')->nullable(false)->change();
            $table->unique('public_id');
        });
        Schema::table('sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('membership_id')->nullable();
            $table->foreign(['tenant_id', 'membership_id'])->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE sessions ADD CONSTRAINT sessions_membership_pair CHECK ((tenant_id IS NULL AND membership_id IS NULL) OR (tenant_id IS NOT NULL AND membership_id IS NOT NULL AND panel = 'workspace'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sessions DROP CHECK sessions_membership_pair');
        Schema::table('sessions', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'membership_id']);
            $table->dropColumn(['tenant_id', 'membership_id']);
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn('public_id');
        });
    }
};
