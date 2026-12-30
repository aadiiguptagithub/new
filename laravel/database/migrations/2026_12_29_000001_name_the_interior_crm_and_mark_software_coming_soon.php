<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COMING_SOON = ['real-estate-crm', 'sales-crm', 'school-crm', 'whatsapp-automation'];

    /**
     * The BOQ software is sold as "Interior Design CRM" with its own page address, and it is the only one
     * people can sign up for today. The others stay on the website as "Coming soon" until SaaS Admin opens them.
     */
    public function up(): void
    {
        $page = DB::table('software_products')->where('slug', 'boq-software')->first();
        if ($page !== null && DB::table('software_products')->where('slug', 'interior-design-crm')->doesntExist()) {
            DB::table('software_products')->where('id', $page->id)->update([
                'slug' => 'interior-design-crm',
                'revision' => (int) $page->revision + 1,
                'updated_at' => now(),
            ] + $this->texts($page));
        }

        DB::table('software_products')->whereIn('slug', self::COMING_SOON)->where('status', 'published')
            ->update(['status' => 'coming_soon', 'revision' => DB::raw('revision + 1'), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('software_products')->where('status', 'coming_soon')->update(['status' => 'published']);
        DB::table('software_products')->where('slug', 'interior-design-crm')->update(['slug' => 'boq-software']);
    }

    /**
     * A page nobody has edited gets the whole new text. An edited page keeps its text;
     * only the old name and the old picture are replaced.
     *
     * @return array<string, mixed>
     */
    private function texts(object $page): array
    {
        $new = collect(require resource_path('data/website-software.php'))->firstWhere('slug', 'interior-design-crm');
        if ((int) $page->revision > 1) {
            return ($page->name === 'BOQ & Quotation Software' ? ['name' => $new['name']] : [])
                + ($page->image_path === 'site/images/software/boq-software.webp' ? ['image_path' => $new['image_path']] : []);
        }

        return array_map(
            fn (mixed $value): mixed => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value,
            array_diff_key($new, ['slug' => true]),
        );
    }
};
