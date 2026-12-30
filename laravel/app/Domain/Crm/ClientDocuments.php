<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqAccess;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\UploadedContents;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClientDocuments
{
    public const CATEGORIES = ['requirements', 'drawings', 'approval', 'site-photos', 'other'];

    /** What the member reads when a file is not taken: the wrong kind, not what its name says, empty or too big. */
    public const REFUSED_FILE = 'Use a matching PDF, PNG or JPEG file up to 5 MB.';

    public function __construct(private TenantContext $tenant) {}

    public function disk(): FilesystemAdapter
    {
        $disk = app(FilesystemManager::class)->createLocalDriver(config('client_documents.disk'));
        if (! $disk instanceof FilesystemAdapter) {
            throw new \LogicException('Private client documents require the local filesystem adapter.');
        }

        return $disk;
    }

    public function query(): Builder
    {
        return DB::table('client_documents')->where('tenant_id', $this->tenant->id());
    }

    /** The documents the signed-in member may read: those of the clients and projects open to them. */
    public function readable(): Builder
    {
        $scope = app(ClientScope::class);
        $documents = $this->query();
        if (! $scope->limited()) {
            return $documents;
        }
        $scope->limitClients($documents, 'client_documents.client_id');
        $ownProjects = $scope->limitProjects(DB::table('projects')->where('projects.tenant_id', $this->tenant->id()))->select('projects.id');

        return $documents->where(fn (Builder $open) => $open->whereNull('client_documents.project_id')->orWhereIn('client_documents.project_id', $ownProjects));
    }

    public function event(object $row, string $kind, ?int $actor = null): void
    {
        DB::table('client_document_events')->insert(['tenant_id' => $this->tenant->id(), 'document_id' => $row->id, 'user_id' => $actor, 'kind' => $kind, 'created_at' => now()]);
    }

    public function upload(User $actor, array $data, UploadedFile $upload): string
    {
        Gate::forUser($actor)->authorize(Permission::EditBoq->value);
        $scanner = app(CompanyDocumentScanner::class);
        $scannerConfigured = $scanner->configured();
        abort_unless($scanner->available(), 503, 'Private document scanning is unavailable. Try again later.');
        $extension = strtolower($upload->getClientOriginalExtension());
        $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][$extension] ?? null;
        if ($mime === null || (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getPathname()) !== $mime || $upload->getSize() < 1 || $upload->getSize() > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => self::REFUSED_FILE]);
        }
        if (! $scannerConfigured && ! UploadedContents::safe($upload->getPathname(), $mime)) {
            throw ValidationException::withMessages(['file' => 'Choose a readable picture, or a PDF without scripts, forms that send data or files inside it.']);
        }
        $public = (string) Str::ulid();
        DB::transaction(function () use ($actor, $data, $upload, $extension, $mime, $public): void {
            app(BoqAccess::class)->lock();
            Gate::forUser($actor)->authorize(Permission::EditBoq->value);
            if ($this->query()->where('state', 'quarantine')->count() >= 20) {
                throw ValidationException::withMessages(['file' => 'Wait for pending document scans before uploading more files.']);
            }
            $directory = app(ClientProjects::class);
            $client = FriendlyUrl::where($directory->clientQuery(), $data['client'])->firstOrFail();
            $project = empty($data['project']) ? null : FriendlyUrl::where($directory->projectQuery()->where('client_id', $client->getKey()), $data['project'])->firstOrFail();
            app(ManageQuota::class)->reserve(QuotaResource::Storage, 'client-document:'.$public, $upload->getSize());
            $id = $this->query()->insertGetId(['tenant_id' => $this->tenant->id(), 'public_id' => $public, 'client_id' => $client->getKey(), 'project_id' => $project?->getKey(),
                'label' => $data['label'], 'category' => $data['category'], 'remarks' => $data['remarks'] ?? null, 'extension' => $extension, 'mime' => $mime,
                'size_bytes' => $upload->getSize(), 'digest' => hash_file('sha256', $upload->getPathname()), 'uploaded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->event($this->query()->where('id', $id)->firstOrFail(), 'uploaded', $actor->id);
        }, 3);
        try {
            $stored = $this->disk()->putFileAs((string) $this->tenant->id(), $upload, $public);
        } catch (\Throwable $failure) {
            report($failure);
            $stored = false;
        }
        if ($stored === false) {
            $this->failMissingUpload($public, checkAge: false);
            throw ValidationException::withMessages(['file' => 'The file could not be stored. Retry the upload.']);
        }
        if ($scannerConfigured) {
            $this->queueScan($public);
        } else {
            $row = $this->query()->where('public_id', $public)->first();
            if ($row !== null && $this->query()->where('id', $row->id)->where('state', 'quarantine')->update(['state' => 'clean', 'updated_at' => now()]) === 1) {
                $this->event($row, 'accepted_unscanned', $actor->id);
            }
        }

        return $public;
    }

    public function failMissingUpload(string $public, bool $checkAge = true): bool
    {
        return DB::transaction(function () use ($public, $checkAge): bool {
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->firstOrFail();
            $row = $this->query()->where('public_id', $public)->where('state', 'quarantine')->whereNull('archived_at')
                ->when($checkAge, fn ($query) => $query->where('updated_at', '<=', now()->subMinutes(15)))
                ->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $path = $this->tenant->id().'/'.$public;
            if ($checkAge && $this->disk()->exists($path)) {
                return false;
            }

            app(ManageQuota::class)->release(QuotaResource::Storage, 'client-document:'.$public);
            $this->query()->where('id', $row->id)->update(['state' => 'rejected', 'scanned_at' => now(), 'updated_at' => now()]);
            $this->event($row, 'upload_failed');
            if (! $checkAge) {
                DB::afterCommit(function () use ($path): void {
                    try {
                        $this->disk()->delete($path);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                });
            }

            return true;
        }, 3);
    }

    public function queueScan(string $public): bool
    {
        return DB::transaction(function () use ($public): bool {
            $row = $this->query()->where('public_id', $public)->where('state', 'quarantine')->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null || ! $this->disk()->exists($this->tenant->id().'/'.$public)) {
                return false;
            }
            $job = new ScanClientDocument($this->tenant->id(), $public);
            if (DB::table('jobs')->where(fn ($q) => $q->where('client_document_scan_key', $job->durableKey())->orWhere('payload', 'like', '%"client_document_scan_key":"'.addcslashes($job->durableKey(), '\\%_"').'"%'))->exists()) {
                return false;
            }
            // Only a database queue insert runs here. Workers cannot reserve it
            // until commit; the document row lock serializes competing producers.
            dispatch($job->beforeCommit());

            return true;
        }, 3);
    }

    public function archive(User $actor, string $public): void
    {
        DB::transaction(function () use ($actor, $public): void {
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize(Permission::FinalizeQuotation->value);
            $row = FriendlyUrl::where($this->query(), $public)->lockForUpdate()->firstOrFail();
            if ($row->archived_at !== null) {
                return;
            }
            $this->query()->where('id', $row->id)->update(['state' => 'archived', 'archived_at' => now(), 'updated_at' => now()]);
            $this->event($row, 'archived', $actor->id);
        }, 3);
    }

    public function prune(): int
    {
        $count = 0;
        foreach ($this->query()->where('archived_at', '<=', now()->subDays(30))->whereNull('removed_at')->orderBy('id')->limit(50)->get() as $row) {
            $count += (int) $this->discard((int) $row->id);
        }

        return $count;
    }

    /** Deletes the file of a document and gives its storage back. Its line stays in the list as removed. */
    public function discard(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->firstOrFail();
            $row = $this->query()->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $row->removed_at !== null) {
                return false;
            }
            $path = $this->tenant->id().'/'.$row->public_id;
            if ($this->disk()->exists($path) && ! $this->disk()->delete($path)) {
                throw new \RuntimeException('Private document removal failed.');
            }
            app(ManageQuota::class)->release(QuotaResource::Storage, 'client-document:'.$row->public_id);
            $this->query()->where('id', $row->id)->update(['state' => 'removed', 'archived_at' => $row->archived_at ?? now(), 'removed_at' => now(), 'updated_at' => now()]);
            $this->event($row, 'removed');

            return true;
        }, 3);
    }
}
