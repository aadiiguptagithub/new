@use('App\Domain\Platform\Models\SoftwareProduct')
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Website software', 'description' => 'The software shown on the public website. Each one has its own page. A coming-soon page shows no prices and no sign-up.'])
    @slot('pageActions')
        <div class="row">
            <a class="button" href="{{ route('website.software') }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />Open website</a>
            <a class="button button-primary" href="{{ route('platform.software.create') }}"><x-icon name="add" />Add software</a>
        </div>
    @endslot

    @error('software')<div class="notice notice-error" role="alert">{{ $message }}</div>@enderror
    @error('admin_password')<div class="notice notice-error" role="alert">{{ $message }}</div>@enderror

    <x-kpi-cards aria-label="Website software summary" :items="[
        ['label' => 'On the website', 'value' => number_format($products->where('status', 'published')->count()), 'note' => 'With prices and sign-up', 'icon' => 'globe'],
        ['label' => 'Coming soon', 'value' => number_format($products->where('status', 'coming_soon')->count()), 'note' => 'Visitors can leave their number', 'icon' => 'clock'],
        ['label' => 'Hidden', 'value' => number_format($products->where('status', 'hidden')->count()), 'note' => 'Saved, not visible to visitors', 'icon' => 'edit'],
        ['label' => 'New enquiries', 'value' => number_format($enquiries), 'note' => 'About a software, in Website leads', 'icon' => 'bell'],
    ]" />

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Software list</h2>
                <p class="muted">The website shows them in this order. Change the order number inside a software to move it.</p>
            </div>
        </header>
        <div class="table-scroll" role="region" aria-label="Website software" tabindex="0">
            <table class="directory-table table-wide">
                <thead>
                    <tr>
                        <th scope="col">Software</th>
                        <th scope="col">Price shown</th>
                        <th scope="col">Sign-in button</th>
                        <th scope="col">Order</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($products as $product)
                        <tr>
                            <th scope="row">
                                <a class="software-name" href="{{ route('platform.software.edit', $product->slug) }}"><x-icon :name="$product->icon" /><strong>{{ $product->name }}</strong></a>
                                <div class="muted">/software/{{ $product->slug }}</div>
                            </th>
                            <td>
                                {{ $product->isComingSoon() ? 'Not shown yet' : ($prices[$product->id] ?? 'Price on request') }}
                                <div class="muted">{{ $product->pricing_source === 'workspace' ? 'From Plans & pricing' : count($product->plans).' '.(count($product->plans) === 1 ? 'price card' : 'price cards') }}</div>
                            </td>
                            <td>{{ ['none' => '—', 'workspace' => 'BOQ user panel', 'link' => 'Own address'][$product->login_mode] ?? '—' }}</td>
                            <td>{{ $product->position }}</td>
                            <td><x-badge :tone="['published' => 'success', 'coming_soon' => 'warning'][$product->status] ?? 'neutral'">{{ SoftwareProduct::STATUSES[$product->status] ?? 'Hidden' }}</x-badge></td>
                            <td>
                                <div class="row software-actions">
                                    <a class="button" href="{{ route('platform.software.edit', $product->slug) }}"><x-icon name="edit" />Edit</a>
                                    @if($product->status !== 'hidden')<a class="button" href="{{ $product->url() }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />View</a>@endif
                                    <form method="post" action="{{ route('platform.software.status', $product->slug) }}" data-submit-once>
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="{{ $product->status === 'published' ? 'hidden' : 'published' }}">
                                        <x-button><x-icon :name="$product->status === 'published' ? 'ban' : 'globe'" />{{ ['published' => 'Hide', 'coming_soon' => 'Open for sale'][$product->status] ?? 'Show' }}</x-button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty-state title="No software yet">Add the first software and it will get its own page on the website.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endcomponent
