<?php

namespace Tests\Support;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;

/** A studio without a paid plan that keeps more than the Free plan allows, with every kind of data that counts. */
trait OverLimitStudio
{
    use PlanStates;

    /** What the Free plan on sale allows in these tests. */
    public const FREE = ['project_limit' => 1, 'boq_limit' => 2, 'quotation_limit' => 2, 'storage_limit_bytes' => 1_000_000];

    /** Sets the studio, its tenant id, the platform owner and the plans on sale. */
    protected function overLimitStudio(): void
    {
        $this->studio = Desk::studio($this);
        $this->tenant = $this->studio['tenant'];
        $this->admin = $this->studio['fixture']['actor'];
        $this->paid = $this->studio['fixture']['plan'];
        $this->free = $this->planOnSale('Free Starter', 0, self::FREE);
        $this->sellOnly($this->free, $this->paid);
        DB::table('saas_email_outbox')->update(['state' => 'sent']);
    }

    /** The files of a test go into a folder of their own: the number of a test company can be the number of a real one. */
    protected function ownStorage(): void
    {
        $this->root = storage_path('framework/testing/over-limit-'.Str::ulid());
        File::ensureDirectoryExists($this->root.'/app/private');
        app()->useStoragePath($this->root);
        config(['client_documents.disk.root' => $this->root.'/clients', 'filesystems.disks.local.root' => $this->root.'/app/private']);
        Storage::forgetDisk('local');
    }

    protected function overLimitRule(string $mode, int $days = FreeLimitRules::DAYS): void
    {
        app(PlatformSettings::class)->change(FreeLimitRules::SECTION, fn (): array => ['limit_mode' => $mode, 'limit_days' => $days]);
    }

    protected function moveToPlan(int $tenantId, object $plan): void
    {
        DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update(['plan_id' => $plan->id, 'plan_version_id' => $plan->published_version_id]);
    }

    /** One hourly check. */
    protected function followOverLimit(): array
    {
        return app(FreeLimitCountdown::class)->run();
    }

    /** Sends what waits in the outbox. */
    protected function sendOverLimitMails(): void
    {
        app(SaasEmails::class)->deliver(app(PlatformSettings::class));
    }

    /** @return list<string> the emails about the limit, as "template" or "template state" */
    protected function overLimitMails(?string $state = null, ?int $tenantId = null): array
    {
        return DB::table('saas_email_outbox')->where('tenant_id', $tenantId ?? $this->tenant)->where('template', 'like', 'over-limit%')
            ->when($state !== null, fn ($mails) => $mails->where('state', $state))->orderBy('id')->pluck('template')->all();
    }

    protected function overLimitNotice(?int $tenantId = null): ?object
    {
        return DB::table(FreeLimitRules::TABLE)->where('tenant_id', $tenantId ?? $this->tenant)->first();
    }

    /** BOQs without lines, each of a lead of its own. Returns their ids, oldest first. */
    protected function plainBoqs(int $number, ?array $studio = null): array
    {
        $studio ??= $this->studio;
        $ids = [];
        for ($i = 1; $i <= $number; $i++) {
            $lead = Desk::lead($studio, 'Plain '.$i, 'sara', 'switch');
            $ids[] = DB::table('boq_templates')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'name' => 'Plain BOQ '.$i,
                'kind' => 'scope', 'type' => 'project', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $ids;
    }

    /**
     * A private file with its place on the disk and its storage counted. Kinds: document, visit, quotation, whatsapp.
     * The quotation, the visit and the chat it belongs to come from $of.
     */
    protected function savedFile(string $kind, int $bytes, int $daysAgo, object $of, string $content = 'file'): object
    {
        $tenant = $this->tenant;
        $public = (string) Str::ulid();
        $at = now()->subDays($daysAgo);
        $owner = $this->studio['owner']->user->id;
        $row = ['public_id' => $public, 'tenant_id' => $tenant, 'created_at' => $at, 'updated_at' => $at];
        [$table, $row, $path, $claim] = match ($kind) {
            'document' => ['client_documents', $row + ['client_id' => $of->id, 'label' => 'Drawing '.$daysAgo, 'category' => 'drawings', 'extension' => 'png', 'mime' => 'image/png', 'size_bytes' => $bytes,
                'digest' => str_repeat('a', 64), 'state' => 'clean', 'uploaded_by' => $owner, 'scanned_at' => $at], config('client_documents.disk.root').'/'.$tenant.'/'.$public, 'client-document:'.$public],
            'visit' => ['lead_task_attachments', $row + ['task_id' => $of->id, 'lead_id' => $of->lead_id, 'uploaded_by' => $owner, 'kind' => 'photo', 'original_name' => 'Kitchen '.$daysAgo.'.webp',
                'stored_path' => $local = 'tenants/'.$tenant.'/visits/'.$of->public_id.'/'.$public.'.webp', 'mime_type' => 'image/webp', 'size_bytes' => $bytes, 'sha256' => str_repeat('b', 64)],
                Storage::disk('local')->path($local), 'visit-attachment:'.$public],
            'quotation' => ['boq_quotation_deliveries', $row + ['quotation_id' => $of->id, 'requested_by' => $owner, 'request_hash' => hash('sha256', $public), 'payload_hash' => hash('sha256', $public), 'mode' => 'pdf', 'status' => 'ready',
                'token_hash' => hash('sha256', 't'.$public), 'encrypted_token' => 'x', 'expires_at' => now()->addYear(), 'pdf_bytes' => $bytes, 'pdf_hash' => str_repeat('c', 64)],
                storage_path('app/private/quotations/'.$tenant.'/'.$public.'.pdf'), 'quotation-file:'.$public],
            'whatsapp' => ['whatsapp_messages', $row + ['conversation_id' => $of->id, 'direction' => 'in', 'type' => 'image', 'status' => 'received', 'sent_at' => $at, 'media_id' => 'meta-'.$daysAgo, 'media_state' => 'ready',
                'media_path' => $local = 'tenants/'.$tenant.'/whatsapp/'.Str::lower($public).'.jpg', 'media_mime' => 'image/jpeg', 'media_name' => 'Photo '.$daysAgo.'.jpg', 'media_size' => $bytes],
                Storage::disk('local')->path($local), 'whatsapp:'.Str::lower($public).'.jpg'],
        };
        $id = DB::table($table)->insertGetId($row);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
        app(TenantContext::class)->set($tenant);
        app(ManageQuota::class)->reserve(QuotaResource::Storage, $claim, $bytes);
        app(TenantContext::class)->clear();

        return (object) ['kind' => $kind, 'id' => $id, 'public_id' => $public, 'path' => $path, 'table' => $table];
    }

    protected function studioClient(string $name = 'Asha Client'): object
    {
        $id = DB::table('clients')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'name' => $name, 'phone' => '+919812312312', 'created_by' => $this->studio['owner']->user->id, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('clients')->where('id', $id)->firstOrFail();
    }

    protected function usedStorage(): int
    {
        return (int) DB::table('entitlement_usage')->where('tenant_id', $this->tenant)->where('resource', 'storage')->value('used');
    }

    protected function shownDate(string $stored): string
    {
        return DisplayTime::format($stored, 'd M Y');
    }
}
