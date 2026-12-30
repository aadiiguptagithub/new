@use('App\Support\DisplayTime')
@use('App\Support\ReadableId')
@php
    $outboxKpis = $outboxKpis ?? ['total' => $items->total(), 'sent' => 0, 'pending' => 0, 'attention' => 0];
    $kpiItems = [
        ['label' => 'Total outbox', 'value' => number_format((int) $outboxKpis['total']), 'note' => 'Transactional SaaS emails logged', 'icon' => 'mail'],
        ['label' => 'Delivered', 'value' => number_format((int) $outboxKpis['sent']), 'note' => 'Handed off to SMTP transport', 'icon' => 'check'],
        ['label' => 'Pending queue', 'value' => number_format((int) $outboxKpis['pending']), 'note' => 'Awaiting scheduled delivery', 'icon' => 'clock'],
        ['label' => 'Needs attention', 'value' => number_format((int) $outboxKpis['attention']), 'note' => 'Uncertain or skipped deliveries', 'icon' => 'alert'],
    ];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Email outbox', 'description' => 'Monitor transactional SaaS email delivery status, retry counts and re-queue failed messages.'])
    <x-kpi-cards aria-label="Email outbox summary" :items="$kpiItems" />

    @if($errors->has('admin_password') && old('form') === 'email-outbox-retry')
        <div class="notice notice-error" role="alert">{{ $errors->first('admin_password') }}</div>
    @endif

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Delivery log</h2>
                <p class="muted">Subscription renewals, invoices and account lifecycle messages.</p>
            </div>
        </header>

        <form class="preview-table-toolbar platform-filter-fields" method="get" action="{{ route('platform.email-outbox.index') }}">
            <x-input name="q" label="Search" placeholder="Company, template or reference…" :value="$filters['q'] ?? ''" maxlength="80" />
            <label class="field">
                <span>Delivery status</span>
                <select name="state">
                    <option value="">All statuses</option>
                    @foreach(['pending' => 'Pending', 'sending' => 'Sending', 'sent' => 'Sent', 'uncertain' => 'Uncertain / failed', 'skipped' => 'Skipped'] as $val => $label)
                        <option value="{{ $val }}" @selected(($filters['state'] ?? '') === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <x-button>Filter outbox</x-button>
            <a class="button" href="{{ route('platform.email-outbox.index') }}">Clear</a>
        </form>

        <div class="table-scroll" role="region" aria-label="Email delivery outbox" tabindex="0">
            <table class="directory-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Template</th>
                        <th scope="col">Event reference</th>
                        <th scope="col">Status</th>
                        <th scope="col">Attempts</th>
                        <th scope="col">Updated</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $row)
                        @php
                            $tone = match ($row->state) {
                                'sent' => 'success',
                                'pending', 'sending' => 'warning',
                                'uncertain' => 'danger',
                                default => 'neutral',
                            };
                        @endphp
                        <tr>
                            <th scope="row">
                                <strong>{{ $row->company_name }}</strong>
                                <div class="muted">Company ID {{ ReadableId::company((string) $row->company_public_id) }}</div>
                            </th>
                            <td><code>{{ $row->template }}</code></td>
                            <td><strong>{{ \Illuminate\Support\Str::headline(str_replace('.', ' ', $row->template)) }}</strong><details><summary>Support reference</summary><code>{{ $row->event_key }}</code></details></td>
                            <td>
                                <x-badge :tone="$tone">{{ ucfirst($row->state) }}</x-badge>
                                @if(! empty($row->last_error))
                                    <div class="muted">{{ $row->last_error }}</div>
                                @endif
                            </td>
                            <td>{{ (int) ($row->attempts ?? 0) }}</td>
                            <td>{{ DisplayTime::format($row->updated_at, 'd M Y, g:i a', true) }}</td>
                            <td>
                                @if(in_array($row->state, ['uncertain', 'skipped'], true))
                                    <form method="post" class="stack" action="{{ route('platform.email-outbox.retry', $row->id) }}" data-submit-once>
                                        <x-plan-mutation-fields form="email-outbox-retry" />
                                        @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                            <input type="password" name="admin_password" autocomplete="current-password" placeholder="Admin password" required aria-label="Admin password">
                                        @endif
                                        <x-button>Retry</x-button>
                                    </form>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><x-empty-state :title="filled($filters['q'] ?? null) || filled($filters['state'] ?? null) ? 'No messages match your filters' : 'No outbox messages'">Queued SaaS emails will appear here as renewals, invoices, and notices fire.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $items->links('components.directory-pagination') }}</footer>
    </section>
@endcomponent
