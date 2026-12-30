<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saas_invoices', function (Blueprint $table): void {
            $table->dateTime('cancelled_at')->nullable()->after('issued_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('platform_users')->restrictOnDelete();
            $table->string('cancel_reason', 300)->nullable()->after('cancelled_by');
            $table->index(['cancelled_at', 'issued_at'], 'saas_invoices_cancelled_issued_idx');
        });
    }

    public function down(): void
    {
        Schema::table('saas_invoices', function (Blueprint $table): void {
            $table->dropIndex('saas_invoices_cancelled_issued_idx');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason']);
        });
    }
};
