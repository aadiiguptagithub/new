<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Actions\QueueCompanyDocument;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyDocumentController extends Controller
{
    public function store(Request $request, string $company, QueueCompanyDocument $documents, CompanyDocumentScanner $scanner): RedirectResponse
    {
        Gate::authorize('manageAccess', Tenant::class);
        abort_unless($scanner->available(), 503, 'The document scanner is unavailable.');
        $data = $request->validate(['label' => ['required', 'string', 'max:100'], 'onboarding_type' => ['nullable', 'string', Rule::in(array_keys(QueueCompanyDocument::ONBOARDING_TYPES))],
            'document' => ['required', 'file', $request->filled('onboarding_type') ? 'max:1024' : 'max:10240', 'extensions:pdf,png,jpg,jpeg', 'mimetypes:application/pdf,image/png,image/jpeg']]);
        $metadata = $documents->inspect($data['document'], 'document');
        $tenant = FriendlyUrl::where(Tenant::query(), $company)->firstOrFail();
        $id = (string) Str::ulid();
        try {
            DB::transaction(function () use ($tenant, $data, $documents, $request, $id, $metadata) {
                $type = $data['onboarding_type'] ?? null;
                if ($type !== null) {
                    Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                    $existing = DB::table('company_documents')->where('tenant_id', $tenant->id)->where('onboarding_type', $type)->lockForUpdate()->first();
                    if ($existing !== null && $existing->state !== 'rejected') {
                        throw ValidationException::withMessages(['onboarding_type' => 'This checklist document already exists.']);
                    }
                    if ($existing !== null) {
                        DB::table('company_documents')->where('id', $existing->id)->update(['onboarding_type' => null, 'updated_at' => now()]);
                    }
                }
                $documents->stage($tenant->id, $request->user()->id, $id, $data['label'], $data['document'], $metadata, $type);
            });
        } finally {
            $documents->removeRolledBackFiles([$id => $tenant->id.'/'.$id]);
        }

        return redirect()->route('platform.companies.show', [$company, 'tab' => 'documents'])->with('status', 'Document queued for scanning.');
    }

    public function download(Request $request, string $company, string $document, RecordPlatformAudit $audit): StreamedResponse
    {
        Gate::authorize('manageAccess', Tenant::class);
        $tenant = FriendlyUrl::where(Tenant::query(), $company)->firstOrFail();
        $row = FriendlyUrl::where(DB::table('company_documents')->where('tenant_id', $tenant->id), $document)->where('state', 'clean')->firstOrFail();
        $disk = Storage::disk('company-documents');
        $path = $tenant->id.'/'.$row->public_id;
        abort_unless($disk->exists($path) && hash_equals($row->digest, (string) hash_file('sha256', $disk->path($path))), 404);
        $audit->handle($request->user()->id, 'document.downloaded', $document, $tenant->id);

        $label = Str::slug((string) $row->label) ?: 'document';

        return $disk->download($path, 'company-'.$label.'-'.substr($row->public_id, -6).'.'.$row->extension, ['Content-Type' => 'application/octet-stream']);
    }
}
