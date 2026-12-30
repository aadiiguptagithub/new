<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\ClientProjects;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientDocumentController extends Controller
{
    public function index(Request $request, ClientDocuments $files, ClientProjects $directory, CompanyDocumentScanner $scanner): View
    {
        Gate::authorize(Permission::ViewBoq->value);
        $filter = $request->validate([
            'client' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'project' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $client = empty($filter['client']) ? null : FriendlyUrl::where($directory->clientQuery(), $filter['client'])->firstOrFail();
        $project = empty($filter['project']) ? null : FriendlyUrl::where($directory->projectQuery(), $filter['project'])->when($client !== null, fn ($rows) => $rows->where('client_id', $client->getKey()))->firstOrFail();
        $rows = $files->readable()->when($client !== null, fn ($rows) => $rows->where('client_id', $client->getKey()))->when($project !== null, fn ($rows) => $rows->where('project_id', $project->getKey()))
            ->orderByDesc('id')->paginate(PerPage::resolve(25, $request), ['public_id', 'label', 'category', 'remarks', 'state', 'scanned_at', 'size_bytes', 'archived_at', 'mime'])->withQueryString();

        return view('workspace.documents.index', ['panel' => Panel::Workspace, 'account' => $request->user(), 'rows' => $rows,
            'selectedClient' => $client?->getAttribute('public_id'), 'selectedProject' => $project?->getAttribute('public_id'),
            'clients' => $directory->clientQuery()->orderBy('name')->limit(100)->get(['public_id', 'name']),
            'projects' => $directory->projectQuery()->when($client !== null, fn ($rows) => $rows->where('client_id', $client->getKey()))->latest('id')->limit(100)->get(['public_id', 'name']), 'categories' => ClientDocuments::CATEGORIES, 'scans' => $scanner->configured()]);
    }

    public function store(Request $request, ClientDocuments $files): RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $data = $request->validate(['client' => ['required', 'ulid'], 'project' => ['nullable', 'ulid'], 'label' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(ClientDocuments::CATEGORIES)], 'remarks' => ['nullable', 'string', 'max:500'], 'file' => ['required', 'file', 'max:5120'], 'tenant_id' => ['prohibited']],
            // A file the server itself turned away (too big for the upload limit) gets the same plain answer as any other refused file.
            ['file.max' => ClientDocuments::REFUSED_FILE, 'file.uploaded' => ClientDocuments::REFUSED_FILE, 'file.file' => ClientDocuments::REFUSED_FILE]);
        $files->upload($request->user(), $data, $request->file('file'));

        return redirect()->route('workspace.documents.index', array_filter([
            'client' => FriendlyUrl::of('clients', $data['client']),
            'project' => empty($data['project']) ? null : FriendlyUrl::of('projects', $data['project']),
        ]))->with('status', app(CompanyDocumentScanner::class)->configured() ? 'Document quarantined and queued for scanning.' : 'Document saved. Its contents were checked; this server has no virus scanner.');
    }

    public function download(Request $request, string $document, ClientDocuments $files): StreamedResponse
    {
        Gate::authorize(Permission::ViewBoq->value);
        $row = FriendlyUrl::where($files->readable(), $document)->where('state', 'clean')->whereNull('archived_at')->firstOrFail();
        $path = $row->tenant_id.'/'.$row->public_id;
        abort_unless($files->disk()->exists($path) && hash_equals($row->digest, (string) hash_file('sha256', $files->disk()->path($path))), 404);
        $files->event($row, $request->boolean('preview') ? 'previewed' : 'downloaded', $request->user()->id);
        $headers = ['Content-Type' => $row->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "sandbox; default-src 'none'"];

        return $request->boolean('preview') && str_starts_with($row->mime, 'image/') ? $files->disk()->response($path, 'document.'.$row->extension, $headers, 'inline')
            : $files->disk()->download($path, 'document-'.$row->public_id.'.'.$row->extension, $headers);
    }

    public function archive(Request $request, string $document, ClientDocuments $files): RedirectResponse
    {
        $files->archive($request->user(), $document);

        return redirect()->route('workspace.documents.index')->with('status', 'Document archived. Private file removal is scheduled after 30 days.');
    }
}
