@use('Carbon\CarbonImmutable')
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Announcements',
    'description' => 'Official studio notices, maintenance schedules, and feature updates published for your workspace.',
])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.notifications') }}"><x-icon name="back" />Notifications</a>
        <a class="button" href="{{ route('workspace.help.support') }}"><x-icon name="help" />Knowledge Base</a>
    @endslot

    <x-card title="Workspace announcements" description="Active notices targeted to your company workspace.">
        <div class="ntf-feed">
            @forelse($notices as $notice)
                @php
                    $publishedIst = $notice->published_at
                        ? CarbonImmutable::parse((string) $notice->published_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a')
                        : '';
                @endphp
                <article class="ntf-row ntf-row-notice">
                    <span class="ntf-row-icon" aria-hidden="true"><x-icon name="megaphone" /></span>
                    <div class="ntf-row-body">
                        <div class="ntf-row-top">
                            <span class="ntf-tag">Published Notice</span>
                            <small class="ntf-time">{{ $publishedIst !== '' ? $publishedIst.' IST' : $notice->published_at.' UTC' }}</small>
                        </div>
                        <h3 class="ntf-row-title">{{ $notice->title }}</h3>
                        <p class="ntf-row-desc">{{ $notice->message }}</p>
                    </div>
                </article>
            @empty
                <div class="ntf-empty-card">
                    <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="megaphone" /></span>
                    <div>
                        <strong>No announcements right now</strong>
                        <p class="muted ntf-empty-copy">Published platform updates and workspace notices will appear here.</p>
                    </div>
                </div>
            @endforelse
        </div>
        <footer class="table-footer">{{ $notices->links('components.directory-pagination') }}</footer>
    </x-card>
@endcomponent
