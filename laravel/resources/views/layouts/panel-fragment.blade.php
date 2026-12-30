<title>{{ $title }} · {{ $titleSuffix }}</title>
@if($panel->value === 'workspace')
    <div class="workspace-header"><x-context-bar :active-workspace="$activeWorkspace" :workspace-choices="$workspaceChoices" :boq-context="$boqContext ?? null" /></div>
@endif
<main id="main" class="content" data-asset-version="{{ \App\Support\AssetVersion::current() }}" @if($panel->value === 'workspace') data-v28-view="{{ $clientReferenceView }}" @endif>
    <div class="panel-page-body" data-panel-body>@isset($pageBeforeHeading){{ $pageBeforeHeading }}@endisset @unless($hidePageHeading ?? false)<section class="page-heading">@if($panel->value === 'workspace')<div class="page-heading-title {{ isset($pageIdentity) ? 'has-identity' : '' }}">@isset($pageIdentity)<div class="page-heading-identity">{{ $pageIdentity }}</div>@endisset<div class="page-heading-copy"><h1>{{ $title }}@isset($pageStatus) {{ $pageStatus }}@endisset</h1><p class="muted">{{ $description }}</p></div></div>@else<div class="page-heading-title">@isset($pageIdentity){{ $pageIdentity }}@endisset<h1>{{ $title }}@isset($pageStatus) {{ $pageStatus }}@endisset</h1><p class="muted">{{ $description }}</p></div>@endif
    @isset($pageActions)<div class="page-heading-actions">{{ $pageActions }}</div>@endisset</section>@endunless<div class="stack"><x-feedback />@if($panel->value === 'workspace')<x-plan-notice :active-workspace="$activeWorkspace ?? null" />@endif<x-visit-live-strip :panel="$panel" />{{ $slot }}</div></div>
</main>
