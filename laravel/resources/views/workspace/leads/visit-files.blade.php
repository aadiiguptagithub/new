@use('Illuminate\Support\Str')
@php
    $editor = 'visit-'.$task->public_id;
    $modalId = 'visit-files-modal-'.$task->public_id;
    $filesEditable = ($canWorkVisit ?? false) && $task->state === 'open' && empty($task->visit_submitted_at);
    $visitKeys = [$task->lead_public_id, $task->public_id];
    $byFolder = $taskFiles->groupBy(fn ($item) => $item->folder_id ?? 0);
    $selected = $taskFolders->firstWhere('public_id', old('folder', request()->query('visit_folder')));
    $selectedFolder = $selected->public_id ?? '';
    $selectedName = $selected->name ?? 'General';
    $folders = collect([null])->concat($taskFolders);
    $hasFileErrors = old('visit_editor') === $editor && $errors->hasAny(['files', 'files.*', 'file', 'folder', 'name']);
    $uploadOpen = old('visit_editor') === $editor && $errors->hasAny(['files', 'files.*', 'file', 'folder']);
    $reopenModal = $hasFileErrors || request()->query('section') === 'files';
    $nonEmptyFolders = $folders->filter(fn ($f) => $byFolder->get($f->id ?? 0, collect())->isNotEmpty())->take(4);
    $openBeforeScript = ! ($inlineDrive ?? false) && $reopenModal && ! request()->attributes->has('atelier.initial_drawer');
    if ($openBeforeScript) {
        request()->attributes->set('atelier.initial_drawer', true);
    }
    $isInlineDrive = (bool) ($inlineDrive ?? false);
@endphp

@unless($isInlineDrive)
<section class="vm-summary-card" aria-label="Site files">
    <div class="vm-summary-head">
        <div class="vm-summary-title">
            <h3>Site files</h3>
            <span class="vm-count-pill">{{ $taskFiles->count() }}/20</span>
        </div>
        <span class="vm-summary-sub">{{ $folders->count() }} {{ Str::plural('folder', $folders->count()) }}</span>
    </div>

    <button type="button" class="vm-drive-launcher" data-vm-open-modal="{{ $modalId }}" data-vm-open-folder="{{ $selectedFolder }}">
        <span class="vm-drive-launcher-icon" aria-hidden="true">
            <svg width="38" height="34" viewBox="0 0 36 32"><path fill="#df9226" d="M1 6a3 3 0 0 1 3-3h9l4 4h15a3 3 0 0 1 3 3v16H1z"/><rect x="4" y="9" width="28" height="12" rx="2" fill="#fff3ce"/><rect x="1" y="12" width="34" height="17" rx="3" fill="#ffc557"/></svg>
        </span>
        <span class="vm-drive-launcher-copy">
            <strong>Site file manager</strong>
            <small>
                @if($taskFiles->isEmpty())
                    {{ $filesEditable ? 'Click to browse folders & upload files' : 'No files uploaded yet' }}
                @else
                    {{ $taskFiles->count() }} {{ Str::plural('file', $taskFiles->count()) }} across {{ $nonEmptyFolders->count() }} {{ Str::plural('folder', $nonEmptyFolders->count()) }}
                @endif
            </small>
        </span>
        <span class="vm-drive-launcher-cta">Open<x-icon name="forward" class="icon-inline" /></span>
    </button>

    @if($nonEmptyFolders->isNotEmpty())
        <div class="vm-quick-chips" aria-label="Folders with files">
            @foreach($nonEmptyFolders as $chipFolder)
                @php $chipCount = $byFolder->get($chipFolder->id ?? 0, collect())->count(); @endphp
                <button type="button" class="vm-quick-chip" data-vm-open-modal="{{ $modalId }}" data-vm-open-folder="{{ $chipFolder->public_id ?? '' }}">
                    <svg width="14" height="12" viewBox="0 0 36 32" aria-hidden="true"><path fill="#df9226" d="M1 6a3 3 0 0 1 3-3h9l4 4h15a3 3 0 0 1 3 3v16H1z"/><rect x="1" y="12" width="34" height="17" rx="3" fill="#ffc557"/></svg>
                    <span>{{ $chipFolder->name ?? 'General' }}</span>
                    <em>{{ $chipCount }}</em>
                </button>
            @endforeach
        </div>
    @endif

    @if($filesEditable)
        <div class="vm-summary-actions">
            <x-button type="button" data-vm-open-modal="{{ $modalId }}" data-vm-open-folder="{{ $selectedFolder }}">Open Drive</x-button>
            <x-button type="button" primary data-vm-open-modal="{{ $modalId }}" data-vm-open-folder="{{ $selectedFolder }}" data-vm-open-upload>
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-5 5 5-5 5 5M4 16v4h16v-4"/></svg>
                Upload files
            </x-button>
        </div>
    @endif
</section>
@endunless

@if($isInlineDrive)
<div class="vm-drive-inline-wrap">
@else
<dialog class="vm-drive-modal" id="{{ $modalId }}" aria-labelledby="{{ $modalId }}-title" closedby="any" @if($openBeforeScript) open data-initial-dialog @endif>
@endif
    <div class="vm-drive-dialog-content" data-visit-manager>
        <header class="vm-drive-header">
            <div class="vm-drive-header-left">
                <span class="vm-drive-brand-badge" aria-hidden="true">
                    <svg width="24" height="22" viewBox="0 0 36 32"><path fill="#df9226" d="M1 6a3 3 0 0 1 3-3h9l4 4h15a3 3 0 0 1 3 3v16H1z"/><rect x="4" y="9" width="28" height="12" rx="2" fill="#fff3ce"/><rect x="1" y="12" width="34" height="17" rx="3" fill="#ffc557"/></svg>
                </span>
                <div class="vm-drive-heading-copy">
                    <div class="vm-drive-title-row">
                        <h2 id="{{ $modalId }}-title">Site files</h2>
                        <span class="vm-count-pill">{{ $taskFiles->count() }}/20</span>
                    </div>
                    <p>{{ $task->title ?: 'Site visit' }} · {{ $folders->count() }} {{ Str::plural('folder', $folders->count()) }}</p>
                </div>
            </div>
            <div class="vm-drive-header-right">
                <label class="vm-drive-search">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                    <input type="search" placeholder="Search in folder..." aria-label="Search files in current folder" data-vm-search>
                </label>
                <div class="vm-view-toggle" role="group" aria-label="Layout view">
                    <button type="button" data-vm-view="grid" aria-pressed="true" title="Grid view" aria-label="Grid view">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    </button>
                    <button type="button" data-vm-view="list" aria-pressed="false" title="List view" aria-label="List view">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg>
                    </button>
                </div>
                @unless($isInlineDrive)
                <x-button type="button" class="button-icon" data-dialog-close aria-label="Close Site files">
                    <x-icon name="close" />
                </x-button>
                @endunless
            </div>
        </header>

        <div class="vm-drive-shell">
            <aside class="vm-drive-sidebar" aria-label="Folders">
                @if($filesEditable)
                    <div class="vm-drive-sidebar-actions">
                        <x-button type="button" primary class="vm-drive-upload-btn" data-vm-toggle=".visit-upload-form" aria-expanded="{{ $uploadOpen ? 'true' : 'false' }}">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-5 5 5-5 5 5M4 16v4h16v-4"/></svg>
                            Upload files
                        </x-button>
                        <x-button type="button" class="vm-drive-new-folder-btn" data-vm-toggle=".visit-new-folder" aria-expanded="false">
                            <x-icon name="add" />New folder
                        </x-button>
                    </div>
                    <form method="post" action="{{ route('workspace.site-visits.folders.store', $visitKeys) }}" class="vm-drive-new-folder-form visit-new-folder" data-submit-once hidden>
                        @csrf
                        <input type="hidden" name="visit_editor" value="{{ $editor }}">
                        <input name="name" aria-label="New folder name" placeholder="e.g. Living room" maxlength="80" required>
                        <x-button type="submit" primary>Create</x-button>
                    </form>
                @endif

                <p class="vm-drive-sidebar-label">Folders</p>
                <div class="vm-drive-folder-list" role="group" aria-label="Choose a folder">
                    @foreach($folders as $folder)
                        @php $count = $byFolder->get($folder->id ?? 0, collect())->count(); @endphp
                        <button type="button" class="vm-drive-folder-item" data-vm-folder="{{ $folder->public_id ?? '' }}" aria-pressed="{{ ($folder->public_id ?? '') === $selectedFolder ? 'true' : 'false' }}">
                            <svg width="20" height="18" viewBox="0 0 36 32" aria-hidden="true"><path fill="#df9226" d="M1 6a3 3 0 0 1 3-3h9l4 4h15a3 3 0 0 1 3 3v16H1z"/><rect x="4" y="9" width="28" height="12" rx="2" fill="#fff3ce"/><rect x="1" y="12" width="34" height="17" rx="3" fill="#ffc557"/></svg>
                            <strong>{{ $folder->name ?? 'General' }}</strong>
                            <small>{{ $count }}</small>
                        </button>
                    @endforeach
                </div>
            </aside>

            <div class="vm-drive-main" data-view="grid">
                {{-- One refusal, once, next to the files form (a rejected upload reports the same file under several keys). --}}
                @if($fileError = \App\Support\VisitFormErrors::for(\App\Support\VisitFormErrors::FILES, $errors))<p class="field-error" role="alert" data-visit-form-error="files">{{ $fileError }}</p>@endif

                @if($filesEditable)
                    <form method="post" action="{{ route('workspace.site-visits.attachments.store', $visitKeys) }}" enctype="multipart/form-data" class="stack visit-upload-form vm-drive-upload-box" @unless($uploadOpen) hidden @endunless data-submit-once>
                        @csrf
                        <input type="hidden" name="visit_editor" value="{{ $editor }}">
                        <input type="hidden" name="folder" value="{{ $selectedFolder }}">
                        <div class="vm-upload-head">
                            <label for="{{ $editor }}-files">Upload files to <strong data-upload-destination>{{ $selectedName }}</strong></label>
                            <button type="button" class="vm-upload-close" data-vm-toggle=".visit-upload-form" aria-label="Hide upload panel"><x-icon name="close" class="icon-inline" /></button>
                        </div>
                        <div class="field">
                            <input id="{{ $editor }}-files" type="file" name="files[]" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.mp4,.webm,.mov,.pdf,.docx,.xlsx" data-shrink-photos required>
                            <span role="alert" class="field-error" data-visit-file-error hidden></span>
                            <small class="muted">Photos up to 10 MB → WebP · Videos up to 10 MB → WebM · PDF, DOCX &amp; XLSX up to 5 MB each (max 10 files at once).</small>
                        </div>
                        <div class="row">
                            <x-button type="submit" primary>Upload now</x-button>
                        </div>
                    </form>
                @endif

                @foreach($folders as $folder)
                    @php $items = $byFolder->get($folder->id ?? 0, collect()); @endphp
                    <div class="vm-panel" data-vm-panel="{{ $folder->public_id ?? '' }}" @if(($folder->public_id ?? '') !== $selectedFolder) hidden @endif>
                        <div class="vm-toolbar vm-drive-panel-bar">
                            <div class="vm-path">
                                <span>Site files</span>
                                <span class="vm-path-sep">/</span>
                                <strong>{{ $folder->name ?? 'General' }}</strong>
                                <span class="vm-path-count">({{ $items->count() }} {{ Str::plural('file', $items->count()) }})</span>
                            </div>
                            @if($folder && $filesEditable)
                                @php $folderUrl = route('workspace.site-visits.folders.manage', [...$visitKeys, $folder->public_id]); @endphp
                                <div class="row">
                                    <x-button type="button" data-vm-toggle=".vm-rename" aria-expanded="false"><x-icon name="edit" />Rename</x-button>
                                    <form method="post" action="{{ $folderUrl }}" data-submit-once data-confirm="Permanently delete this folder and all {{ $items->count() }} files from the server?">
                                        @csrf @method('DELETE')
                                        <x-button type="submit" class="visit-remove">Delete folder</x-button>
                                    </form>
                                </div>
                            @endif
                        </div>

                        @if($folder && $filesEditable)
                            <form method="post" action="{{ $folderUrl }}" class="row vm-edit vm-rename" data-submit-once hidden>
                                @csrf @method('PATCH')
                                <input type="hidden" name="visit_editor" value="{{ $editor }}">
                                <input aria-label="Folder name" name="name" maxlength="80" value="{{ $folder->name }}" required>
                                <x-button type="submit" primary>Save name</x-button>
                            </form>
                        @endif

                        @if($items->isEmpty())
                            <div class="vm-empty vm-drive-empty">
                                <span class="vm-drive-empty-icon" aria-hidden="true">
                                    <svg width="44" height="40" viewBox="0 0 36 32"><path fill="#df9226" d="M1 6a3 3 0 0 1 3-3h9l4 4h15a3 3 0 0 1 3 3v16H1z"/><rect x="4" y="9" width="28" height="12" rx="2" fill="#fff3ce"/><rect x="1" y="12" width="34" height="17" rx="3" fill="#ffc557"/></svg>
                                </span>
                                <strong>This folder is empty</strong>
                                <span>{{ $filesEditable ? 'Upload photos, floor plans, videos or documents into ' . ($folder->name ?? 'General') . '.' : 'No files uploaded in this folder yet.' }}</span>
                                @if($filesEditable)
                                    <x-button type="button" primary data-vm-toggle=".visit-upload-form">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-5 5 5-5 5 5M4 16v4h16v-4"/></svg>
                                        Upload to {{ $folder->name ?? 'General' }}
                                    </x-button>
                                @endif
                            </div>
                        @else
                            <div class="visit-media-grid vm-drive-grid">
                                @foreach($items as $file)
                                    @php
                                        $leadVisitRef = $task->lead_reference ?? $task->lead_public_id;
                                        $taskVisitSlug = \App\Support\FriendlyUrl::id($task->public_id, $task->lead_name, 'visit');
                                        $fileVisitSlug = \App\Support\FriendlyUrl::id($file->public_id, pathinfo($file->original_name, PATHINFO_FILENAME));
                                        $fileUrl = route('workspace.site-visits.attachments.show', [$leadVisitRef, $taskVisitSlug, $fileVisitSlug]);
                                        $inlineUrl = route('workspace.site-visits.attachments.show', [$leadVisitRef, $taskVisitSlug, $fileVisitSlug, 'inline' => 1]);
                                        $ext = strtoupper(pathinfo($file->original_name, PATHINFO_EXTENSION));
                                        $kb = number_format(max(1, (int) ceil($file->size_bytes / 1024)));
                                    @endphp
                                    <article class="visit-media-card vm-drive-card" data-file-name="{{ mb_strtolower($file->original_name) }}">
                                        @if($file->kind === 'photo')
                                            <a href="{{ $inlineUrl }}" target="_blank" rel="noopener noreferrer" class="visit-media-thumb-link" data-no-soft-nav title="Open {{ $file->original_name }}">
                                                <img src="{{ $inlineUrl }}" alt="{{ $file->original_name }}" loading="lazy" class="visit-media-thumb">
                                            </a>
                                        @elseif($file->kind === 'video')
                                            <video class="visit-media-thumb" controls preload="none" playsinline src="{{ $inlineUrl }}" aria-label="{{ $file->original_name }}"></video>
                                        @else
                                            <a href="{{ $fileUrl }}" class="visit-media-pdf" data-no-soft-nav><x-icon name="file" /><span>{{ $ext }}</span></a>
                                        @endif
                                        <div class="visit-media-meta">
                                            <strong title="{{ $file->original_name }}">{{ Str::limit($file->original_name, 30) }}</strong>
                                            <small class="muted">{{ $ext }} · {{ $kb }} KB</small>
                                            <div class="row vm-drive-card-actions">
                                                <a class="button" href="{{ $fileUrl }}" data-no-soft-nav>Download</a>
                                                @if($filesEditable)
                                                    <form method="post" action="{{ route('workspace.site-visits.attachments.destroy', [$task->lead_public_id, $task->public_id, $file->public_id]) }}" data-submit-once data-confirm="Permanently remove this file from the server?">
                                                        @csrf @method('DELETE')
                                                        <input type="hidden" name="folder" value="{{ $folder->public_id ?? '' }}">
                                                        <x-button type="submit" class="visit-remove">Remove</x-button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                            <div class="vm-empty vm-search-empty" hidden>
                                <strong>No matching files</strong>
                                <span>Try a different search keyword in this folder.</span>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@if($isInlineDrive)
</div>
@else
</dialog>
@endif
