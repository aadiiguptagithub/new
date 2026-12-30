<?php

use App\Support\FriendlyUrl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Short readable addresses (/leads/sonal-mehta) for the records people open most. The older links keep working. */
return new class extends Migration
{
    /** @var array<string, bool> table => unique inside one studio (true) or everywhere (false) */
    private const TABLES = ['clients' => true, 'projects' => true, 'boq_templates' => true, 'support_tickets' => false, 'tenants' => false];

    public function up(): void
    {
        foreach (self::TABLES as $name => $perStudio) {
            if (Schema::hasColumn($name, 'url_reference')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($name, $perStudio): void {
                $table->string('url_reference', 160)->nullable()->after('public_id');
                $table->unique($perStudio ? ['tenant_id', 'url_reference'] : ['url_reference'], $name.'_url_reference_unique');
            });
        }

        $this->fill(DB::table('leads')->select(['id', 'tenant_id', 'name as label']), 'leads');
        $this->fill(DB::table('clients')->select(['id', 'tenant_id', 'name as label']), 'clients');
        $this->fill(DB::table('projects')->join('clients', 'clients.id', '=', 'projects.client_id')
            ->select(['projects.id', 'projects.tenant_id', 'clients.name as owner', 'projects.name as label']), 'projects');
        $this->fill(DB::table('boq_templates')->leftJoin('leads', 'leads.id', '=', 'boq_templates.lead_id')
            ->select(['boq_templates.id', 'boq_templates.tenant_id', 'leads.name as owner', 'boq_templates.name as label']), 'boq_templates');
        $this->fill(DB::table('support_tickets')->select(['id', DB::raw('0 as tenant_id'), 'subject as label']), 'support_tickets');
        $this->fill(DB::table('tenants')->select(['id', DB::raw('0 as tenant_id'), 'name as label']), 'tenants');
    }

    private function fill($rows, string $table): void
    {
        $reserved = FriendlyUrl::reserved($table);
        $used = [];
        $last = [];
        $rows->orderBy($table.'.id')->chunkById(500, function ($chunk) use ($table, $reserved, &$used, &$last): void {
            foreach ($chunk as $row) {
                $base = FriendlyUrl::slug($row->owner ?? null, $row->label);
                $reference = $base;
                $number = $last[$row->tenant_id][$base] ?? 1;
                while (isset($used[$row->tenant_id][$reference]) || ($reference === $base && in_array($base, $reserved, true))) {
                    $reference = $base.'-'.(++$number);
                }
                $last[$row->tenant_id][$base] = $number;
                $used[$row->tenant_id][$reference] = true;
                DB::table($table)->where('id', $row->id)->update(['url_reference' => $reference]);
            }
        }, $table.'.id', 'id');
    }

    public function down(): void
    {
        foreach (self::TABLES as $name => $perStudio) {
            if (Schema::hasColumn($name, 'url_reference')) {
                Schema::table($name, function (Blueprint $table) use ($name): void {
                    $table->dropUnique($name.'_url_reference_unique');
                    $table->dropColumn('url_reference');
                });
            }
        }
        DB::table('leads')->select(['id', 'public_id', 'name'])->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('leads')->where('id', $row->id)->update(['url_reference' => FriendlyUrl::id($row->public_id, $row->name)]);
            }
        });
    }
};
