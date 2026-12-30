@php
    $v = $settings['values'];
    $enabled = (bool) ($v['backup_enabled'] ?? false);
    $freq = (string) ($v['backup_frequency'] ?? 'daily');
    $retention = (int) ($v['backup_retention'] ?? 30);
    $archiveCount = count($archives);
    $lastBackup = $archives === [] ? null : max(array_column($archives, 'created'));
@endphp

<x-kpi-cards aria-label="Database backup summary" :items="[
    ['label' => 'Automatic schedule', 'value' => $enabled ? ucfirst($freq) : 'Paused', 'note' => 'Retention: '.$retention.' days · encrypted MySQL dump', 'icon' => 'clock'],
    ['label' => 'Encryption status', 'value' => $backupConfigured ? 'Ready' : 'Key needed', 'note' => $backupConfigured ? 'Server encryption key active' : 'Set BACKUP_ENCRYPTION_KEY on server', 'icon' => 'shield'],
    ['label' => 'Last backup', 'value' => $lastBackup ? \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::createFromTimestamp($lastBackup, 'UTC'), 'd M Y') : 'None yet', 'note' => $lastBackup ? \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::createFromTimestamp($lastBackup, 'UTC'), 'g:i a') : 'Take the first one below', 'icon' => 'calendar'],
    ['label' => 'Saved archives', 'value' => number_format($archiveCount), 'note' => $restoreConfigured ? 'Isolated restore verification enabled' : 'Recovery database not configured', 'icon' => 'layers'],
]" />

<div class="ps-two-col platform-defaults">
    <x-card title="Backup policy" description="Configure automated encrypted MySQL backups and archive retention.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'backup') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="backup-policy" :revision="$settings['revision']" />
            <div class="form-grid smtp-fields">
                <label class="field">Frequency
                    <select name="backup_frequency">
                        <option value="daily" @selected(old('backup_frequency', $freq) === 'daily')>Daily</option>
                        <option value="weekly" @selected(old('backup_frequency', $freq) === 'weekly')>Weekly on Sunday</option>
                    </select>
                </label>
                <x-input name="backup_retention" type="number" label="Retention (days)" :value="$retention" min="7" max="90" required />
            </div>
            <div class="smtp-setting-row">
                <input type="hidden" name="backup_enabled" value="0">
                <div>
                    <label for="backup-enabled"><strong>Automatic backup</strong></label>
                    <p class="muted" id="backup-schedule-help">Run encrypted database backups on the saved schedule.</p>
                </div>
                <span class="smtp-switch">
                    <input id="backup-enabled" type="checkbox" role="switch" name="backup_enabled" value="1" aria-describedby="backup-schedule-help" @checked(old('backup_enabled', $enabled))>
                    <span aria-hidden="true"></span>
                </span>
            </div>
            <x-admin-password-confirm id="backup-policy-admin-password" />
            <div class="platform-save-actions">
                <x-button primary><x-icon name="check" />Save backup policy</x-button>
            </div>
        </form>
    </x-card>

    <div class="stack">
        <x-card title="Recovery controls" description="Queue an immediate encrypted snapshot or verify isolated recovery.">
            <div class="ps-status-banner">
                <x-icon name="shield" />
                <span>{{ $backupConfigured ? 'Encrypted MySQL database backups are available.' : 'Configure a backup encryption key on the server to enable archive creation.' }}</span>
            </div>
            <p class="muted">{{ $restoreConfigured ? 'Restore checks import an archive into a separate empty recovery database.' : 'Configure a separate empty recovery database and account to run a restore check.' }}</p>
            <form class="stack" method="post" action="{{ route('platform.settings.backup.create') }}" data-submit-once>
                <x-plan-mutation-fields form="backup-create" />
                <x-admin-password-confirm id="backup-create-admin-password" label="Admin password to create backup" compact />
                <div>
                    <x-button primary :disabled="! $backupConfigured"><x-icon name="add" />Create backup</x-button>
                </div>
            </form>
        </x-card>
    </div>
</div>

<x-card title="Encrypted database archives" description="Download encrypted .abq snapshots or verify recovery against the isolated restore database.">
    @forelse($archives as $archive)
        <div class="smtp-setting-row">
            <div>
                <strong>{{ $archive['id'] }}</strong>
                <p class="muted">{{ \App\Support\DisplayTime::format(gmdate('Y-m-d H:i:s', $archive['created']), 'd M Y, g:i a', true) }} · {{ number_format($archive['size'] / 1024, 1) }} KB · {{ $archive['verified'] ? 'Restore checked' : 'Awaiting restore check' }}</p>
            </div>
            <div class="stack">
                <form class="stack" method="post" action="{{ route('platform.settings.backup.download', $archive['id']) }}" data-no-soft-nav>
                    @csrf
                    <x-admin-password-confirm :id="'backup-dl-pw-'.$archive['id']" label="Admin password to download archive" compact always />
                    <div class="row">
                        <x-button><x-icon name="download" />Download encrypted file</x-button>
                    </div>
                </form>
                @if($restoreConfigured)
                    <form class="stack" method="post" action="{{ route('platform.settings.backup.restore', $archive['id']) }}" data-submit-once>
                        <x-plan-mutation-fields :form="'backup-restore-'.$archive['id']" />
                        <x-admin-password-confirm :id="'backup-restore-pw-'.$archive['id']" label="Admin password to verify restore" compact always />
                        <div class="row">
                            <label><input type="checkbox" name="confirm_restore" value="1" required> Confirm recovery check</label>
                            <x-button>Verify restore</x-button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @empty
        <p class="muted">No database archives yet.</p>
    @endforelse
</x-card>

@if($backupEvents->isNotEmpty())
    <x-card class="ps-backup-history" title="Recent backup activity" description="Immutable audit trail of scheduled, manual, and restore verification events.">
        <div class="ps-preview-list">
            @foreach($backupEvents as $event)
                <div class="ps-preview-row">
                    <span><strong>{{ ucfirst(str_replace('.', ' ', $event->action)) }}</strong> · <span class="muted">{{ $event->subject }}</span></span>
                    <time class="muted">{{ $event->created_at }} UTC</time>
                </div>
            @endforeach
        </div>
    </x-card>
@endif
