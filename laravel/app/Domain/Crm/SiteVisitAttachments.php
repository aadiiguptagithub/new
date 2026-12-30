<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqAccess;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use App\Support\PhotoOrientation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SiteVisitAttachments
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_PER_VISIT = 20;

    public const DEFAULT_FOLDERS = [
        'Measurements',
        'Floor Plans',
        'Site Photos',
        'Design References',
        'Electrical & Plumbing',
        'Materials & Finishes',
    ];

    private const MAX_IMAGE_DIMENSION = 2048;

    public function __construct(private TenantContext $context, private LeadDirectory $leads, private ManageQuota $quota) {}

    /** @param array<int, int> $taskIds */
    public function forTasks(array $taskIds): Collection
    {
        if ($taskIds === []) {
            return collect();
        }

        return DB::table('lead_task_attachments as att')
            ->join('users as uploader', 'uploader.id', '=', 'att.uploaded_by')
            ->where('att.tenant_id', $this->context->id())
            ->whereIn('att.task_id', $taskIds)
            ->orderByDesc('att.id')
            ->get([
                'att.id', 'att.public_id', 'att.task_id', 'att.lead_id', 'att.kind',
                'att.folder_id', 'att.original_name', 'att.mime_type', 'att.size_bytes', 'att.created_at',
                'uploader.name as uploader_name',
            ])
            ->groupBy('task_id');
    }

    public function folders(array $ids): Collection
    {
        $this->ensureDefaultFolders($ids);

        return DB::table('visit_folders')->where('tenant_id', $this->context->id())
            ->whereIn('task_id', $ids)->orderBy('name')->get()->groupBy('task_id');
    }

    /** @param array<int, int> $taskIds */
    public function ensureDefaultFolders(array $taskIds): void
    {
        if ($taskIds === []) {
            return;
        }
        $tenantId = $this->context->id();
        DB::transaction(function () use ($tenantId, $taskIds): void {
            $tasks = DB::table('lead_tasks')->where('tenant_id', $tenantId)->whereIn('id', $taskIds)
                ->where('kind', 'site_visit')->whereNull('default_folders_created_at')
                ->orderBy('id')->lockForUpdate()->get(['id']);
            foreach ($tasks as $task) {
                foreach (self::DEFAULT_FOLDERS as $name) {
                    $folders = DB::table('visit_folders')->where('tenant_id', $tenantId)->where('task_id', $task->id);
                    if (! (clone $folders)->where('name', $name)->exists()) {
                        $folders->insert([
                            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId,
                            'task_id' => $task->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
                DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('id', $task->id)
                    ->update(['default_folders_created_at' => now()]);
            }
        }, 3);
    }

    public function folder(string $leadRef, string $taskRef, ?string $folderRef, ?string $name, int $actor): ?string
    {
        $tenant = $this->context->id();

        return DB::transaction(function () use ($tenant, $leadRef, $taskRef, $folderRef, $name, $actor) {
            $lead = $this->leads->find($leadRef, lock: true);
            $task = FriendlyUrl::where(DB::table('lead_tasks')->where('tenant_id', $tenant)
                ->where('lead_id', $lead->id)->where('kind', 'site_visit'), $taskRef)->lockForUpdate()->firstOrFail();
            app(SiteVisitWorkflow::class)->authorizeWork($task, $actor);
            $this->ensureDefaultFolders([(int) $task->id]);
            $scope = DB::table('visit_folders')->where('tenant_id', $tenant)->where('task_id', $task->id);
            $folder = $folderRef ? (clone $scope)->where('public_id', $folderRef)->firstOrFail() : null;
            if ($name === null) {
                abort_unless($folder !== null, 404);
                $items = DB::table('lead_task_attachments')->where('tenant_id', $tenant)
                    ->where('task_id', $task->id)->where('folder_id', $folder->id);
                $files = $items->lockForUpdate()->get();
                $items->delete();
                foreach ($files as $file) {
                    $this->quota->release(QuotaResource::Storage, 'visit-attachment:'.$file->public_id);
                }
                $scope->where('id', $folder->id)->delete();
                VisitFileCleanup::schedule($tenant, $files->pluck('stored_path')->all());
                $this->leads->activity($lead, $actor, 'visit.folder_deleted', details: ['name' => $folder->name, 'files' => $files->count()]);

                return null;
            }
            if ((clone $scope)->where('name', $name)->when($folder, fn ($q) => $q->where('id', '<>', $folder->id))->exists()) {
                throw ValidationException::withMessages(['name' => 'This visit already has a folder with that name.']);
            }
            $id = $folder->public_id ?? (string) Str::ulid();
            if ($folder) {
                $scope->where('id', $folder->id)->update(['name' => $name, 'updated_at' => now()]);
            } else {
                $scope->insert(['name' => $name, 'public_id' => $id, 'tenant_id' => $tenant,
                    'task_id' => $task->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->leads->activity($lead, $actor, $folder ? 'visit.folder_renamed' : 'visit.folder_created', details: ['name' => $name]);

            return $id;
        }, 3);
    }

    public function upload(string $leadId, string $taskId, UploadedFile $file, int $actor, ?string $folder = null): object
    {
        [$kind, $mime, $ext] = VisitMedia::inspect($file);
        $realPath = $file->getRealPath();

        $tenantId = $this->context->id();
        $lead = $this->leads->find($leadId);
        $task = FriendlyUrl::where(
            DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->where('kind', 'site_visit'),
            $taskId
        )->first();
        abort_unless($task !== null, 404);
        abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Closed visit files are read-only.');

        $existingCount = DB::table('lead_task_attachments')
            ->where('tenant_id', $tenantId)
            ->where('task_id', $task->id)
            ->count();
        if ($existingCount >= self::MAX_PER_VISIT) {
            throw ValidationException::withMessages(['file' => 'A site visit can store at most '.self::MAX_PER_VISIT.' attachments.']);
        }

        $publicId = (string) Str::ulid();
        $baseName = pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBase = Str::of($baseName)->replaceMatches('/[^A-Za-z0-9._ -]+/', '')->trim()->limit(120, '')->value();
        $safeBase = $safeBase ?: 'site-visit-'.$kind;
        $folderRow = $folder ? DB::table('visit_folders')->where('tenant_id', $tenantId)
            ->where('task_id', $task->id)->where('public_id', $folder)->firstOrFail() : null;
        $relativeDir = "tenants/{$tenantId}/visits/{$task->public_id}".($folderRow ? '/'.$folderRow->public_id : '');
        $converts = $kind === 'video' && VisitMedia::converts();
        $extension = match (true) {
            $kind === 'photo' => 'webp', $converts => 'webm', default => $ext
        };
        $storedRelative = "{$relativeDir}/{$publicId}.{$extension}";
        $absPath = storage_path('app/private/'.$storedRelative);
        $displayName = $safeBase.'.'.$extension;
        try {
            File::ensureDirectoryExists(dirname($absPath));
            $scanner = app(CompanyDocumentScanner::class);
            if ($scanner->configured() && ! $scanner->clean($realPath)) {
                throw ValidationException::withMessages(['file' => 'File failed security scanning.']);
            }
            if ($converts) {
                VisitMedia::transcode($realPath, $absPath, $ext);
                $mime = 'video/webm';
            } else {
                $bytes = File::get($realPath);
                if ($kind === 'photo') {
                    $bytes = $this->convertToWebp($bytes, $mime);
                    $mime = 'image/webp';
                }
                if (File::put($absPath, $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException('Could not store visit attachment.');
                }
            }
            $sizeBytes = filesize($absPath);
            $sha256 = hash_file('sha256', $absPath);
            $id = DB::transaction(function () use ($tenantId, $task, $lead, $actor, $publicId, $kind, $displayName, $storedRelative, $mime, $sizeBytes, $sha256, $folderRow): int {
                app(BoqAccess::class)->lock();
                $lockedLead = $this->leads->find($lead->public_id, lock: true);
                $lockedTask = DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('id', $task->id)->lockForUpdate()->firstOrFail();
                app(SiteVisitWorkflow::class)->authorizeWork($lockedTask, $actor);
                if ($folderRow) {
                    DB::table('visit_folders')->where('tenant_id', $tenantId)->where('task_id', $task->id)
                        ->where('id', $folderRow->id)->lockForUpdate()->firstOrFail();
                }

                // SEC-06: Enforce MAX_PER_VISIT inside the locked transaction to prevent TOCTOU races
                $lockedCount = DB::table('lead_task_attachments')
                    ->where('tenant_id', $tenantId)
                    ->where('task_id', $task->id)
                    ->lockForUpdate()
                    ->count();
                if ($lockedCount >= self::MAX_PER_VISIT) {
                    throw ValidationException::withMessages(['file' => 'A site visit can store at most '.self::MAX_PER_VISIT.' attachments.']);
                }
                $this->quota->reserve(QuotaResource::Storage, 'visit-attachment:'.$publicId, max(1, $sizeBytes));
                $attId = DB::table('lead_task_attachments')->insertGetId([
                    'public_id' => $publicId,
                    'tenant_id' => $tenantId,
                    'task_id' => $task->id,
                    'lead_id' => $lockedLead->id,
                    'uploaded_by' => $actor,
                    'folder_id' => $folderRow->id ?? null,
                    'kind' => $kind,
                    'original_name' => mb_substr($displayName, 0, 180),
                    'stored_path' => $storedRelative,
                    'mime_type' => $mime,
                    'size_bytes' => $sizeBytes,
                    'sha256' => $sha256,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->leads->activity($lockedLead, $actor, 'visit.file_added', details: [
                    'task' => $task->public_id,
                    'kind' => $kind,
                    'name' => $displayName,
                ]);

                return $attId;
            }, 3);
        } catch (\Throwable $exception) {
            File::delete($absPath);
            throw $exception;
        }

        return DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->where('id', $id)->firstOrFail();
    }

    /** @return array{attachment: object, path: string} */
    public function locate(string $leadId, string $taskId, string $attachmentPublicId): array
    {
        $tenantId = $this->context->id();
        $lead = $this->leads->find($leadId);
        $task = FriendlyUrl::where(
            DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->where('kind', 'site_visit'),
            $taskId
        )->first();
        abort_unless($task !== null, 404);

        $attachment = FriendlyUrl::where(
            DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->where('task_id', $task->id)->where('lead_id', $lead->id),
            $attachmentPublicId
        )->first();
        abort_unless($attachment !== null, 404);

        // SEC-05: Confine resolution strictly inside the tenant's private folder and verify SHA-256 integrity
        $tenantRoot = realpath(storage_path('app/private/tenants/'.$tenantId));
        $fullPath = realpath(storage_path('app/private/'.ltrim((string) $attachment->stored_path, '/\\')));
        abort_unless(
            is_string($tenantRoot)
            && is_string($fullPath)
            && str_starts_with($fullPath, $tenantRoot.DIRECTORY_SEPARATOR)
            && is_file($fullPath),
            404
        );
        if (! empty($attachment->sha256)) {
            $actualHash = hash_file('sha256', $fullPath);
            abort_unless(is_string($actualHash) && hash_equals((string) $attachment->sha256, $actualHash), 404);
        }

        return ['attachment' => $attachment, 'path' => $fullPath];
    }

    public function delete(string $leadId, string $taskId, string $attachmentPublicId, int $actor): void
    {
        $located = $this->locate($leadId, $taskId, $attachmentPublicId);
        $attachment = $located['attachment'];
        $tenantId = $this->context->id();

        DB::transaction(function () use ($tenantId, $leadId, $attachment, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $visit = DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('id', $attachment->task_id)->lockForUpdate()->firstOrFail();
            app(SiteVisitWorkflow::class)->authorizeWork($visit, $actor);
            $removed = DB::table('lead_task_attachments')->where('tenant_id', $tenantId)
                ->where('id', $attachment->id)->delete();
            abort_unless($removed > 0, 404);

            if (DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->exists()) {
                $this->quota->release(QuotaResource::Storage, 'visit-attachment:'.$attachment->public_id);
            }
            $this->leads->activity($lead, $actor, 'visit.file_removed', details: [
                'name' => $attachment->original_name,
            ]);
            VisitFileCleanup::schedule($tenantId, [$attachment->stored_path]);

        }, 3);
    }

    private function convertToWebp(string $rawBytes, string $detectedMime): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            if ($detectedMime === 'image/webp' && str_starts_with($rawBytes, 'RIFF') && substr($rawBytes, 8, 4) === 'WEBP') {
                return $rawBytes;
            }
            throw ValidationException::withMessages(['file' => 'WebP image conversion requires the PHP GD extension on the server.']);
        }

        if (function_exists('getimagesizefromstring')) {
            $dims = @getimagesizefromstring($rawBytes);
            if (! is_array($dims) || $dims[0] < 1 || $dims[1] < 1 || $dims[0] > 8000 || $dims[1] > 8000 || ($dims[0] * $dims[1]) > 40_000_000) {
                throw ValidationException::withMessages(['file' => 'Photo dimensions must not exceed 8000×8000 pixels (40 MP).']);
            }
        }

        $source = @imagecreatefromstring($rawBytes);
        if ($source === false) {
            throw ValidationException::withMessages(['file' => 'The uploaded photo is corrupted or unreadable.']);
        }

        try {
            $width = imagesx($source);
            $height = imagesy($source);

            if (! imageistruecolor($source)) {
                imagepalettetotruecolor($source);
            }
            imagealphablending($source, true);
            imagesavealpha($source, true);

            $target = $source;
            $maxSide = max($width, $height);
            if ($maxSide > self::MAX_IMAGE_DIMENSION) {
                $ratio = self::MAX_IMAGE_DIMENSION / $maxSide;
                $newW = max(1, (int) round($width * $ratio));
                $newH = max(1, (int) round($height * $ratio));
                $resized = imagecreatetruecolor($newW, $newH);
                if ($resized !== false) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $source, 0, 0, 0, 0, $newW, $newH, $width, $height);
                    $target = $resized;
                }
            }

            $target = PhotoOrientation::upright($target, $rawBytes);

            ob_start();
            $ok = imagewebp($target, null, 82);
            $webpBytes = (string) ob_get_clean();

            if ($target !== $source) {
                imagedestroy($target);
            }

            if (! $ok || $webpBytes === '' || ! str_starts_with($webpBytes, 'RIFF')) {
                throw ValidationException::withMessages(['file' => 'Could not convert photo to WebP format.']);
            }

            return $webpBytes;
        } finally {
            imagedestroy($source);
        }
    }
}
