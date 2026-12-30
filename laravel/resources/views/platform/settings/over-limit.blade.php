@use('App\Domain\Retention\FreeLimitRules')
@use('Illuminate\Support\Str')
@php
    $v = $settings['values'];
    $mode = $rules->mode();
    $chosen = (string) old('limit_mode', $mode);
    $companies = $overLimit['companies'];
    $ready = FreeLimitRules::available();
@endphp

<x-kpi-cards aria-label="Companies above the Free limit" :items="[
    ['label' => 'Rule', 'value' => match ($mode) { FreeLimitRules::DELETE => 'Remind and delete', FreeLimitRules::REMIND => 'Remind only', default => 'Off' }, 'note' => $mode === FreeLimitRules::DELETE ? $rules->days().' days after the first warning' : 'Nothing is deleted', 'icon' => 'shield', 'tone' => $mode === FreeLimitRules::DELETE ? 'danger' : null],
    ['label' => 'Above the Free limit', 'value' => number_format($overLimit['over']), 'note' => 'Companies without a paid plan', 'icon' => 'warning', 'tone' => $overLimit['over'] > 0 ? 'warning' : null],
    ['label' => 'Days are running', 'value' => number_format($overLimit['counting']), 'note' => 'With a date for the deletion', 'icon' => 'clock'],
    ['label' => 'Left alone', 'value' => number_format($overLimit['exempt']), 'note' => 'Never deleted, you decided that', 'icon' => 'check'],
]" />

@if(! $ready)
    <div class="notice" role="status">{{ FreeLimitRules::NOT_READY }}</div>
@endif

<div class="ps-two-col platform-defaults">
    <x-card title="What should happen" description="For companies on the Free plan, or whose plan or trial is over, that keep more than the Free plan allows.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', FreeLimitRules::SECTION) }}" data-submit-once data-over-limit-rule>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />
            <label class="field">Rule<select name="limit_mode">
                @foreach([FreeLimitRules::OFF => 'Off: say nothing, delete nothing', FreeLimitRules::REMIND => 'Remind only: ask them to choose a plan', FreeLimitRules::DELETE => 'Remind, then delete the oldest data above the limit'] as $option => $label)
                    <option value="{{ $option }}" @selected($chosen === $option)>{{ $label }}</option>
                @endforeach
            </select>@error('limit_mode')<span class="field-error" role="alert">{{ $message }}</span>@enderror</label>
            <x-input name="limit_days" type="number" label="Days between the first warning and the deletion" :value="(string) $rules->days()" :min="FreeLimitRules::MIN_DAYS" :max="FreeLimitRules::MAX_DAYS" inputmode="numeric" />
            @if($mode !== FreeLimitRules::DELETE)
                <label class="check-row"><input type="checkbox" name="limit_understood" value="1" @checked(old('limit_understood'))> <span>For deleting: I checked the list below and know that deleted data cannot be brought back.</span></label>
                @error('limit_understood')<span class="field-error" role="alert">{{ $message }}</span>@enderror
            @endif
            <x-admin-password-confirm id="over-limit-admin-password" />
            <div class="platform-save-actions"><x-button primary><x-icon name="check" />Save rule</x-button></div>
        </form>
    </x-card>

    <x-card title="How it works" description="The list is checked every hour.">
        <ul class="settings-points muted">
            <li>The owner sees a pop-up once a day and gets emails: on the first day, and 7, 3 and 1 days before the deletion.</li>
            <li>What goes: the oldest projects, BOQs, quotations and files, only as much as is above the Free limit.</li>
            <li>What always stays: leads, clients, team, lead forms, WhatsApp chats and settings.</li>
            <li>It stops by itself when the company pays, or when its payment waits for your check.</li>
            <li>Nothing is deleted before the owner was really told, by an email that was sent or by the pop-up.</li>
            <li>The owner can download everything first, in Plan &amp; Billing.</li>
        </ul>
        @if(! $mailReady)<p class="notice">Emails are not set up, so only the pop-up tells the owners. <a href="{{ route('platform.settings.show', 'smtp') }}">Set up email</a></p>@endif
    </x-card>
</div>

<section class="card" id="over-limit-companies">
    <header class="table-toolbar">
        <div>
            <h2>Companies above the Free limit</h2>
            <p class="muted">Counted now{{ $mode === FreeLimitRules::OFF ? ', also while the rule is off' : '' }}. Companies with a payment on its way are not in this list.</p>
        </div>
    </header>
    <div class="table-scroll" role="region" aria-label="Companies above the Free limit" tabindex="0">
        <table class="directory-table">
            <thead><tr><th scope="col">Company</th><th scope="col">Keeps</th><th scope="col">Would be deleted</th><th scope="col">Status</th><th scope="col">Deletion on</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @forelse($companies as $company)
                    <tr>
                        <th scope="row">
                            <a class="table-link-clean" href="{{ route('platform.companies.show', $company->public_id) }}"><strong>{{ $company->name }}</strong></a>
                            <small class="muted sub-plan-meta">{{ $company->plan }} · {{ $company->plan_note }}</small>
                        </th>
                        <td>{{ $company->excess }}</td>
                        <td>{{ $company->exempt || $company->to_delete === null ? 'Nothing' : ucfirst($company->to_delete) }}</td>
                        <td><x-badge :tone="$company->tone">{{ $company->state }}</x-badge><small class="muted sub-plan-meta">{{ $company->note }}</small></td>
                        <td>{{ $company->date ?? 'No date' }}</td>
                        <td>
                            <div class="row company-directory-actions">
                                @if($company->date !== null)
                                    <form method="post" action="{{ route('platform.over-limit.extend', $company->public_id) }}" data-submit-once data-confirm="Give {{ $company->name }} 14 more days?">
                                        @csrf
                                        <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                                        <input type="hidden" name="days" value="14">
                                        <x-button :disabled="! $ready"><x-icon name="clock" />14 more days</x-button>
                                    </form>
                                @endif
                                <form method="post" action="{{ route('platform.over-limit.exempt', $company->public_id) }}" data-submit-once
                                    data-confirm="{{ $company->exempt ? 'Count '.$company->name.' again? It gets all days from the first one.' : 'Leave '.$company->name.' alone? Nothing of it will be deleted.' }}">
                                    @csrf
                                    <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                                    <input type="hidden" name="exempt" value="{{ $company->exempt ? 0 : 1 }}">
                                    <x-button :disabled="! $ready">{{ $company->exempt ? 'Count again' : 'Leave alone' }}</x-button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-empty-state title="No company is above the Free limit">Companies without a paid plan that keep more than the Free plan allows are listed here.</x-empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($companies->total() > 0)<footer class="table-footer">{{ $companies->fragment('over-limit-companies')->links() }}</footer>@endif
</section>
