<?php

use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $previous = app(PlatformSettings::class)->read('gateway');
        Schema::create('billing_merchant_key_aliases', function (Blueprint $table) {
            $table->char('legacy_key_fingerprint', 64)->primary();
            $table->char('merchant_fingerprint', 64)->index();
        });

        $key = $previous['key_id'] ?? null;
        $merchant = $previous['gateway_account_id'] ?? null;
        if (($previous['gateway_mode'] ?? null) === 'test' && is_string($key) && is_string($merchant)
            && preg_match('/\Arzp_test_[A-Za-z0-9]{1,70}\z/', $key) && preg_match('/\Aacc_[A-Za-z0-9]{1,40}\z/', $merchant)) {
            DB::table('billing_merchant_key_aliases')->insert([
                'legacy_key_fingerprint' => hash('sha256', $key),
                'merchant_fingerprint' => hash('sha256', 'razorpay:test:merchant:'.$merchant),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_merchant_key_aliases');
    }
};
