<div class="table-scroll" role="region" aria-label="Private files" tabindex="0">
    <table class="doc-files-table">
        <thead>
            <tr>
                <th>Document &amp; remarks</th>
                <th>Category</th>
                <th>Uploaded</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                @php
                    $isImage = in_array($row->mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true);
                    $isPdf = $row->mime === 'application/pdf';
                    $extLabel = match ($row->mime) {
                        'application/pdf' => 'PDF',
                        'image/png' => 'PNG',
                        'image/jpeg' => 'JPG',
                        'image/webp' => 'WEBP',
                        default => 'FILE',
                    };
                    $stateTone = match ($row->state) {
                        'clean' => 'success',
                        'pending' => 'warning',
                        default => 'neutral',
                    };
                @endphp
                <tr>
                    <th scope="row">
                        <div class="doc-file-cell">
                            <span class="doc-file-icon" data-kind="{{ $isImage ? 'image' : ($isPdf ? 'pdf' : 'file') }}" aria-hidden="true">
                                <x-icon :name="$isImage ? 'eye' : 'file'" />
                            </span>
                            <div class="doc-file-copy">
                                <div class="doc-file-title-row">
                                    <strong>{{ $row->label }}</strong>
                                    <x-badge :tone="$stateTone">{{ ucfirst($row->state) }}</x-badge>
                                </div>
                                @if($row->state === 'clean' && $row->scanned_at === null)
                                    <small class="doc-file-remarks">Contents checked, not virus-scanned</small>
                                @endif
                                @if(filled($row->remarks))
                                    <small class="doc-file-remarks">{{ $row->remarks }}</small>
                                @endif
                            </div>
                        </div>
                    </th>
                    <td>
                        <span class="doc-cat-pill">{{ ucfirst(str_replace('-', ' ', $row->category)) }}</span>
                    </td>
                    <td>
                        <div class="doc-date-cell">
                            <strong>{{ \App\Support\DisplayTime::format($row->created_at, 'd M Y') }}</strong>
                            <small class="muted">{{ $extLabel }}</small>
                        </div>
                    </td>
                    <td>
                        @if($row->state === 'clean' && ! $row->archived_at)
                            @php
                                $friendlyDoc = \App\Support\FriendlyUrl::id($row->public_id, $row->label);
                            @endphp
                            <div class="row doc-file-actions">
                                <a class="button" href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('workspace.documents.download', now()->addMinutes(10), ['document' => $friendlyDoc]) }}"><x-icon name="download" />Download</a>
                                @if($isImage)
                                    <a class="button button-soft" target="_blank" rel="noopener" href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('workspace.documents.download', now()->addMinutes(10), ['document' => $friendlyDoc, 'preview' => 1]) }}"><x-icon name="eye" />Preview</a>
                                @endif
                            </div>
                        @elseif($row->archived_at)
                            <x-badge tone="neutral">Archived</x-badge>
                        @else
                            <span class="muted">Awaiting scan</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4"><x-empty-state title="No documents uploaded yet">Upload floor plans, site photos, or approvals to keep project files organized.</x-empty-state></td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<footer class="table-footer">{{ $rows->links() }}</footer>
