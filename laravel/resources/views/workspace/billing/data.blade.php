@use('App\Domain\Entitlements\StorageAllowance')
@use('App\Support\DisplayTime')
@php
    $files = array_sum(array_column($parts, 'files'));
    $bytes = array_sum(array_column($parts, 'bytes'));
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Download my data', 'description' => 'A copy of everything your studio saved, for your own computer.'])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.account.billing') }}"><x-icon name="back" />Plan &amp; Billing</a>
    @endslot

    @if($overLimit?->deletes_on !== null)
        <div class="notice" role="status">On <strong>{{ $overLimit->deletes_on }}</strong> this will be deleted: {{ $overLimit->to_delete }}. Download it before that day, or choose a plan to keep it here.</div>
    @endif

    <form method="post" action="{{ route('workspace.billing.data.download') }}" class="stack" data-no-soft-nav>
        @csrf
        <x-card title="Confirm it is you" description="The files hold the names and phone numbers of your clients. Your password is asked once every 5 minutes.">
            <x-admin-password-confirm id="studio-data-password" compact />
            @error('part')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </x-card>

        <x-card title="Records" description="Leads with their history, follow-ups, site visits, clients, projects, BOQs and quotations. One ZIP with a sheet for each, to open in Excel.">
            <div><x-button primary name="part" value="records"><x-icon name="download" />Download records</x-button></div>
        </x-card>

        <x-card title="Files" :description="$files === 0 ? 'Client documents, site visit photos, quotation PDFs and WhatsApp files.' : number_format($files).' '.($files === 1 ? 'file' : 'files').', '.StorageAllowance::label($bytes).'. The oldest are in the first part.'">
            @if($parts === [])
                <x-empty-state title="No files yet">Files you add to leads, visits and clients will be here.</x-empty-state>
            @else
                <div class="table-scroll" role="region" aria-label="Files to download" tabindex="0">
                    <table>
                        <thead><tr><th scope="col">Part</th><th scope="col">Files</th><th scope="col">Added</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                            @foreach($parts as $part)
                                @php([$from, $to] = [DisplayTime::format($part['from'], 'd M Y'), DisplayTime::format($part['to'], 'd M Y')])
                                <tr>
                                    <th scope="row">Part {{ $part['number'] }}</th>
                                    <td>{{ number_format($part['files']) }}, {{ StorageAllowance::label($part['bytes']) }}</td>
                                    <td>{{ $from === $to ? $from : $from.' to '.$to }}</td>
                                    <td><x-button name="part" value="{{ $part['number'] }}"><x-icon name="download" />Download</x-button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    </form>
@endcomponent
