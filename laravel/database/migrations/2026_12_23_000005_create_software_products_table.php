<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** The software sold on the public website. SaaS Admin edits it; the website shows the published rows. */
    public function up(): void
    {
        if (! Schema::hasTable('software_products')) {
            Schema::create('software_products', function (Blueprint $table): void {
                $table->id();
                $table->ulid('public_id')->unique();
                $table->string('slug', 80)->unique();
                $table->string('name', 80);
                $table->string('category', 60)->nullable();
                $table->string('icon', 40)->default('layers');
                $table->string('summary', 220);
                $table->string('hero_title', 140);
                $table->string('hero_accent', 80)->nullable();
                $table->string('hero_text', 600);
                $table->string('image_path', 160)->nullable();
                $table->json('highlights');
                $table->json('features');
                $table->string('pricing_source', 20)->default('custom');
                $table->string('pricing_note', 200)->nullable();
                $table->json('plans');
                $table->json('faqs');
                $table->string('login_mode', 20)->default('none');
                $table->string('login_url', 255)->nullable();
                $table->string('register_url', 255)->nullable();
                $table->string('status', 20)->default('hidden');
                $table->unsignedSmallInteger('position')->default(0);
                $table->unsignedInteger('revision')->default(1);
                $table->timestamps();
                $table->index(['status', 'position'], 'software_products_list_idx');
            });
        }

        if (! Schema::hasColumn('website_leads', 'interest')) {
            Schema::table('website_leads', function (Blueprint $table): void {
                $table->string('interest', 120)->nullable()->after('team_size');
            });
        }

        // The starting list. Everything in it can be changed or removed in SaaS Admin.
        if (DB::table('software_products')->doesntExist()) {
            foreach (require resource_path('data/website-software.php') as $position => $product) {
                DB::table('software_products')->insert([
                    'public_id' => (string) Str::ulid(),
                    'highlights' => json_encode($product['highlights'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'features' => json_encode($product['features'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'plans' => json_encode($product['plans'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'faqs' => json_encode($product['faqs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'status' => 'published',
                    'position' => ($position + 1) * 10,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + $product);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('website_leads', 'interest')) {
            Schema::table('website_leads', function (Blueprint $table): void {
                $table->dropColumn('interest');
            });
        }
        Schema::dropIfExists('software_products');
    }
};
