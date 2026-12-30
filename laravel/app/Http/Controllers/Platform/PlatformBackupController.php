<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Jobs\RunDatabaseBackup;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PlatformBackupController extends Controller
{
    public function __construct(private DatabaseBackups $backups, private RecordPlatformAudit $audit, private RunPlanMutation $mutations) {}

    public function create(Request $request): RedirectResponse
    {
        return $this->queue($request, 'create', null);
    }

    public function restore(Request $request, string $archive): RedirectResponse
    {
        return $this->queue($request, 'restore', $archive);
    }

    public function download(Request $request, string $archive): BinaryFileResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $path = $this->backups->path($archive);
        abort_unless(is_file($path), 404);
        $this->audit->handle($request->user()->id, 'backup.download', $archive);

        return response()->download($path, 'atelier-'.$archive.'.abq', [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function queue(Request $request, string $operation, ?string $archive): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        $payload = $request->validate(['request_key' => ['required', 'uuid']] + ($operation === 'restore' ? ['confirm_restore' => ['accepted']] : []));
        if (! $this->backups->configured()) {
            if ($request->expectsJson()) {
                abort(409, 'Configure an encryption key and MySQL before running backups.');
            }
            throw ValidationException::withMessages([
                'backup' => 'Configure an encryption key and MySQL before running backups.',
            ]);
        }
        if ($archive !== null) {
            abort_unless(is_file($this->backups->path($archive)), 404);
            if (! $this->backups->canRestore()) {
                if ($request->expectsJson()) {
                    abort(409, 'Configure a separate empty recovery database and a restricted recovery account.');
                }
                throw ValidationException::withMessages([
                    'backup' => 'Configure a separate empty recovery database and a restricted recovery account.',
                ]);
            }
        }

        $this->mutations->handle($actor, $payload['request_key'], 'backup.'.$operation, ['archive' => $archive], function () use ($operation, $archive, $actor): array {
            $id = $archive ?? (string) Str::ulid();
            $this->audit->handle($actor->id, 'backup.'.$operation.'.queued', $id);
            RunDatabaseBackup::dispatch($id, $operation, $actor->id);

            return ['body' => [], 'status' => 202];
        }, PlatformUser::class);

        return redirect()->route('platform.settings.show', 'backup')->with('status', 'Backup operation queued. Check recent activity for the result.');
    }
}
