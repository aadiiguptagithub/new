<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('phone_normalized', 20)->nullable()->after('phone');
            $table->unsignedInteger('submission_count')->default(1)->after('source');
            $table->json('alternate_emails')->nullable()->after('email');
            $table->json('alternate_phones')->nullable()->after('phone_normalized');
            $table->timestamp('last_submitted_at')->nullable()->after('updated_at');
            $table->index(['tenant_id', 'phone_normalized'], 'leads_tenant_phone_norm_idx');
            $table->index(['tenant_id', 'email'], 'leads_tenant_email_idx');
        });

        DB::table('leads')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $norm = null;
                if (is_string($row->phone) && $row->phone !== '') {
                    $digits = preg_replace('/\D+/', '', $row->phone) ?? '';
                    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                        $digits = substr($digits, 1);
                    } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
                        $digits = substr($digits, 2);
                    }
                    $norm = $digits !== '' ? substr($digits, 0, 20) : null;
                }
                DB::table('leads')->where('id', $row->id)->update([
                    'phone_normalized' => $norm,
                    'last_submitted_at' => $row->created_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropIndex('leads_tenant_phone_norm_idx');
            $table->dropIndex('leads_tenant_email_idx');
            $table->dropColumn([
                'phone_normalized',
                'submission_count',
                'alternate_emails',
                'alternate_phones',
                'last_submitted_at',
            ]);
        });
    }
};
