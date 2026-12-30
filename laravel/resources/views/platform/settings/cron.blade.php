@php
    $running = $cron['state'] === 'running';
    $waiting = array_sum(array_column($cronTasks, 'waiting'));
    $ready = count(array_filter($connections, fn (array $row): bool => $row['ready']));
    $seen = $cron['at']?->diffForHumans();
    $guides = [
        'hostinger' => ['title' => 'Hostinger', 'about' => 'Shared or cloud hosting with hPanel.'],
        'vps' => ['title' => 'VPS or own server', 'about' => 'Ubuntu, Debian or any Linux server with SSH.'],
    ];
    if ($setup['host'] === 'vps') {
        $guides = array_reverse($guides, true);
    }
@endphp

<x-kpi-cards aria-label="Cron job summary" :items="[
    ['label' => 'Cron job', 'value' => match ($cron['state']) {'running' => 'Running', 'stopped' => 'Stopped', default => 'Not connected'}, 'note' => $seen ? 'Last run '.$seen : 'No run seen on this server yet', 'icon' => 'clock', 'tone' => $running ? 'success' : 'danger'],
    ['label' => 'Waiting work', 'value' => number_format($waiting), 'note' => $waiting === 0 ? 'Nothing is waiting' : ($running ? 'Being worked through' : 'Starts once cron is connected'), 'icon' => 'layers'],
    ['label' => 'Failed work', 'value' => number_format($failedJobs), 'note' => 'In the last 7 days', 'icon' => 'warning', 'tone' => $failedJobs > 0 ? 'danger' : null],
    ['label' => 'Connections ready', 'value' => $ready.' / '.count($connections), 'note' => $ready === count($connections) ? 'Everything is connected' : 'Finish the ones marked Pending', 'icon' => 'plug'],
]" />

<x-card title="Connections" description="What the scheduled work needs. Finish the ones marked Pending.">
    <div class="ps-preview-list">
        @foreach($connections as $connection)
            <div class="cron-connection">
                <x-badge :tone="$connection['ready'] ? 'success' : 'warning'">{{ $connection['ready'] ? 'Connected' : 'Pending' }}</x-badge>
                <div>
                    <strong>{{ $connection['name'] }}</strong>
                    <p class="muted">{{ $connection['note'] }}</p>
                </div>
                @if(! $connection['ready'])
                    <a class="button" href="{{ $connection['section'] ? route('platform.settings.show', $connection['section']) : '#cron-setup' }}">{{ $connection['section'] ? 'Open settings' : 'See steps' }}</a>
                @endif
            </div>
        @endforeach
    </div>
</x-card>

<x-card title="Work that uses the cron job" description="Times are IST. Emails, renewals and payment updates run only when there is something to do.">
    <div class="table-scroll" role="region" aria-label="Scheduled work" tabindex="0">
        <table class="directory-table">
            <thead><tr><th scope="col">Work</th><th scope="col">Runs</th><th scope="col">Waiting</th><th scope="col">Last run</th><th scope="col">Status</th></tr></thead>
            <tbody>
                @foreach($cronTasks as $task)
                    <tr>
                        <th scope="row">{{ $task['name'] }}<div class="muted cron-about">{{ $task['about'] }}</div>@if($task['alone'])<div class="muted cron-about">{{ $task['alone'] }}</div>@endif</th>
                        <td>{{ $task['every'] }}</td>
                        <td>{{ number_format($task['waiting']) }}</td>
                        <td>{{ $task['last'] ? \App\Support\DisplayTime::format($task['last']['at']->toDateTimeString(), 'd M, g:i a', true) : '—' }}</td>
                        <td>
                            @if($task['last'] && ! $task['last']['ok'])
                                <x-badge tone="danger">Last run failed</x-badge>
                            @elseif($task['off'])
                                <x-badge tone="neutral">Switched off</x-badge>
                            @elseif($running)
                                <x-badge>Working</x-badge>
                            @elseif($task['alone'])
                                <x-badge>Works without cron</x-badge>
                            @else
                                <x-badge tone="warning">{{ $task['waiting'] > 0 ? 'Waiting for cron' : 'Needs cron' }}</x-badge>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-card>

@if($setup['host'] === 'local')
    <div class="ps-status-banner" id="cron-local"><x-icon name="warning" /><span>This page is open on a local computer. Open it on your live website to copy the right commands for that server.</span></div>
@endif

<div class="cron-guides" id="cron-setup">
    @foreach($guides as $key => $guide)
        <x-card :title="$guide['title']" :description="$guide['about']">
            @if($setup['host'] === $key)
                <x-slot:actions><x-badge>Your server</x-badge></x-slot:actions>
            @endif
            @if($key === 'hostinger')
                <ol class="cron-steps">
                    <li>Sign in to <strong>hPanel</strong> and open <strong>Websites → Manage</strong> for this website.</li>
                    <li>Open <strong>Advanced → Cron Jobs</strong> and choose the type <strong>Custom</strong>.</li>
                    <li>Paste this command:
                        <div class="cron-copy"><code>{{ $setup['hostinger'] }}</code><x-button type="button" :data-copy-text="$setup['hostinger']"><x-icon name="copy" />Copy</x-button></div>
                    </li>
                    <li>Choose <strong>Every minute</strong> (all five boxes show <code>*</code>) and save.</li>
                    <li>Wait two minutes, then press <strong>Check again</strong> above. It should say Running.</li>
                </ol>
            @else
                <ol class="cron-steps">
                    <li>Connect to the server over SSH.</li>
                    <li>Open the cron list of the user that owns the website files:
                        <div class="cron-copy"><code>sudo crontab -u {{ $setup['owner'] }} -e</code><x-button type="button" :data-copy-text="'sudo crontab -u '.$setup['owner'].' -e'"><x-icon name="copy" />Copy</x-button></div>
                    </li>
                    <li>Add this line at the end, then save and close:
                        <div class="cron-copy"><code>{{ $setup['crontab'] }}</code><x-button type="button" :data-copy-text="$setup['crontab']"><x-icon name="copy" />Copy</x-button></div>
                    </li>
                    <li>To see the list of scheduled work, run:
                        <div class="cron-copy"><code>{{ $setup['check'] }}</code><x-button type="button" :data-copy-text="$setup['check']"><x-icon name="copy" />Copy</x-button></div>
                    </li>
                    <li>Wait two minutes, then press <strong>Check again</strong> above. It should say Running.</li>
                </ol>
            @endif
        </x-card>
    @endforeach
</div>

<x-card title="If it still says Not connected">
    <ul class="ps-web-sources">
        <li><strong>PHP version</strong> — this website runs PHP {{ $setup['version'] }}. The cron job must use the same version, so keep the PHP path from the command above.</li>
        <li><strong>One job only</strong> — a single cron job every minute is enough. Remove older ones for this website.</li>
        <li><strong>Moved the website?</strong> — the commands above always show the current folder. Copy the new command after a move.</li>
    </ul>
</x-card>
