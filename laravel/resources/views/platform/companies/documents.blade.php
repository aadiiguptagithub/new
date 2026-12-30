<section class="card">
    <header class="table-toolbar">
        <div>
            <h2>Private documents</h2>
            <p class="muted">Files become downloadable automatically after a clean antivirus scan.</p>
        </div>
        @if($scannerReady && $subscription && $company['status'] === 'active')
            <x-button type="button" :primary="true" data-dialog-open="company-document-upload"><x-icon name="cloud" />Upload document</x-button>
        @endif
    </header>
    @unless($scannerReady && $subscription && $company['status'] === 'active')
        <div class="card-body">
            <div class="ps-status-banner">
                <x-icon name="shield" />
                <span>Uploads need an active company, available subscription storage, and a configured document scanner.</span>
            </div>
        </div>
    @endunless
    <div class="table-scroll" role="region" aria-label="Private documents" tabindex="0">
        <table class="directory-table">
            <thead>
                <tr>
                    <th>Document</th>
                    <th>Size</th>
                    <th>Scan state</th>
                    <th>Download</th>
                </tr>
            </thead>
            <tbody>
                @forelse($documents as $document)
                    <tr>
                        <td><strong>{{ $document->label }}</strong></td>
                        <td>{{ number_format($document->size_bytes / 1024, 1) }} KB</td>
                        <td>
                            <x-badge :tone="$document->state === 'clean' ? 'success' : 'neutral'">{{ ucfirst($document->state) }}</x-badge>
                            @if($document->state === 'clean' && $document->scanned_at === null)<small>Contents checked, not virus-scanned</small>@endif
                        </td>
                        <td>
                            @if($document->state === 'clean')
                                <a class="button" href="{{ route('platform.companies.documents.download', [$company['public_id'], $document->public_id]) }}"><x-icon name="download" />Download</a>
                            @else
                                <span class="muted">Pending scan</span><small>Download is locked until the security scan passes. Refresh in a few minutes. If still pending, ask operations to check the document worker and scanner.</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4"><x-empty-state title="No documents">Uploaded company files appear here.</x-empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <footer class="table-footer">{{ $documents->links('components.directory-pagination') }}</footer>
</section>

<x-drawer id="company-document-upload" title="Upload document" description="Private files are quarantined and scanned before download access is enabled." :initial-open="$errors->has('document') || $errors->has('label') || $errors->has('onboarding_type')" icon-close>
    <form id="upload-company-document" class="stack" method="post" enctype="multipart/form-data" action="{{ route('platform.companies.documents.store', $company['public_id']) }}" data-submit-once>
        @csrf
        <x-input name="label" label="Document title *" required maxlength="100" />
        <label class="field">Checklist slot
            <select name="onboarding_type">
                <option value="">General document</option>
                @foreach($documentTypes as $type => $label)
                    <option value="{{ $type }}" @selected(old('onboarding_type') === $type)>{{ $label }}</option>
                @endforeach
            </select>
            @error('onboarding_type')<span class="field-error">{{ $message }}</span>@enderror
        </label>
        <x-input name="document" label="File *" type="file" accept=".pdf,.png,.jpg,.jpeg" required />
        <p class="muted">PDF, PNG or JPEG. Checklist files have a 1 MB limit; general documents have a 10 MB limit.</p>
        <input type="text" autocomplete="username" value="{{ $account->email }}" hidden readonly>
        <x-admin-password-confirm id="upload-doc-admin-password" compact />
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button form="upload-company-document" :primary="true"><x-icon name="cloud" />Upload for scan</x-button>
    </x-slot:footer>
</x-drawer>
