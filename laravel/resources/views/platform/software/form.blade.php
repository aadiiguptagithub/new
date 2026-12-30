@use('App\Domain\Platform\Models\SoftwareProduct')
@php
    $icons = SoftwareProduct::ICONS;
    $isNew = ! $product->exists;
    $imagePreview = match (true) {
        ! $product->image_path => null,
        str_starts_with($product->image_path, 'site/') => asset($product->image_path),
        default => route('platform.software.image', $product->image_path),
    };
    $pricingSource = old('pricing_source', $product->pricing_source);
    $loginMode = old('login_mode', $product->login_mode);
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $isNew ? 'Add software' : $product->name, 'description' => $isNew ? 'Fill in the page once. It stays hidden until you put it on the website.' : 'Everything on this software\'s website page.'])
    @slot('pageActions')
        <div class="row">
            <a class="button" href="{{ route('platform.software.index') }}">All software</a>
            @if(! $isNew && $product->status !== 'hidden')
                <a class="button" href="{{ $product->url() }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />View page</a>
            @endif
        </div>
    @endslot

    <form class="stack software-form" method="post" enctype="multipart/form-data" action="{{ $isNew ? route('platform.software.store') : route('platform.software.update', $product->slug) }}" data-submit-once>
        @unless($isNew) @method('PATCH') @endunless
        <x-plan-mutation-fields form="software" :revision="$isNew ? null : $product->revision" />

        <x-card title="1 · Name and list card" description="Shown on the home page and in the software list.">
            <div class="form-grid">
                <x-input name="name" label="Software name" :value="$product->name" maxlength="80" required />
                <x-input name="category" label="Small line above the name" :value="$product->category" maxlength="60" placeholder="For whom it is" />
                @if($builtIn)
                    <div class="field"><span>Web address</span><input value="/software/{{ $product->slug }}" disabled aria-label="Web address"><p class="muted">Other pages link here, so this address stays the same.</p></div>
                @else
                    <x-input name="slug" label="Web address (/software/…)" :value="$product->slug" maxlength="80" placeholder="Made from the name when empty" />
                @endif
                <label class="field">Icon
                    <select name="icon">
                        @foreach($icons as $value => $label)<option value="{{ $value }}" @selected(old('icon', $product->icon) === $value)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="field">Status
                    <select name="status">
                        @foreach(SoftwareProduct::STATUSES as $value => $label)<option value="{{ $value }}" @selected(old('status', $product->status) === $value)>{{ $label }}</option>@endforeach
                    </select>
                    <span class="muted">Coming soon: the page shows only the name and summary, and visitors can leave their number.</span>
                </label>
                <x-input name="position" type="number" label="Order in the list (small number first)" :value="$product->position" min="0" max="9999" required />
            </div>
            <label class="field">Summary
                <textarea name="summary" rows="2" maxlength="220" required>{{ old('summary', $product->summary) }}</textarea>
            </label>
            @error('summary')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </x-card>

        <x-card title="2 · Top of the page" description="The first thing a visitor reads.">
            <div class="form-grid">
                <x-input name="hero_title" label="Heading" :value="$product->hero_title" maxlength="140" required />
                <x-input name="hero_accent" label="Coloured end of the heading" :value="$product->hero_accent" maxlength="80" />
            </div>
            <label class="field">Text under the heading
                <textarea name="hero_text" rows="3" maxlength="600" required>{{ old('hero_text', $product->hero_text) }}</textarea>
            </label>
            @error('hero_text')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <div class="field ps-upload-box">
                <label for="image_file">Picture (PNG, JPG or WEBP, up to 4 MB)</label>
                <input id="image_file" name="image_file" type="file" accept="image/png,image/jpeg,image/webp">
                @error('image_file')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                @if($imagePreview)
                    <div class="row software-image-row">
                        <img src="{{ $imagePreview }}" alt="Current picture of {{ $product->name }}">
                        <label><input type="checkbox" name="remove_image" value="1"> Remove picture</label>
                    </div>
                @endif
            </div>
            <h3>Figures under the heading</h3>
            @include('platform.software.rows', ['key' => 'highlights', 'partial' => 'platform.software.row-highlight', 'add' => 'Add a figure'])
        </x-card>

        <x-card title="3 · Features" description="Each row is one feature card on the page.">
            @include('platform.software.rows', ['key' => 'features', 'partial' => 'platform.software.row-feature', 'add' => 'Add a feature'])
        </x-card>

        <x-card title="4 · Pricing" description="Choose where the price cards come from.">
            <div class="form-grid">
                <label class="field">Price cards
                    <select name="pricing_source" data-toggle-source="pricing">
                        @foreach(SoftwareProduct::PRICING_SOURCES as $value => $label)<option value="{{ $value }}" @selected($pricingSource === $value)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <x-input name="pricing_note" label="Line above the cards" :value="$product->pricing_note" maxlength="200" placeholder="Prices exclude GST · No setup fee" />
            </div>
            <p class="muted" data-toggle-pricing="workspace" @if($pricingSource !== 'workspace') hidden @endif>The page shows every published plan from <a href="{{ route('platform.plans.index') }}">Plans &amp; pricing</a>. Change a price there and the website changes too.</p>
            <div data-toggle-pricing="custom" @if($pricingSource !== 'custom') hidden @endif>
                @if($product->slug === \App\Domain\Platform\Actions\SoftwareCatalog::MAIN_CRM)<p class="muted">These cards are also the website's Pricing page. The home page has its own fixed prices.</p>@endif
                @include('platform.software.rows', ['key' => 'plans', 'partial' => 'platform.software.row-plan', 'add' => 'Add a price card'])
            </div>
        </x-card>

        <x-card title="5 · Sign in and free trial" description="The page shows these buttons only when the software has a sign-in address.">
            <div class="form-grid">
                <label class="field">Sign-in button opens
                    <select name="login_mode" data-toggle-source="login">
                        @foreach(SoftwareProduct::LOGIN_MODES as $value => $label)<option value="{{ $value }}" @selected($loginMode === $value)>{{ $label }}</option>@endforeach
                    </select>
                </label>
            </div>
            <div class="form-grid" data-toggle-login="link" @if($loginMode !== 'link') hidden @endif>
                <x-input name="login_url" type="url" label="Sign-in address (https)" :value="$product->login_url" maxlength="255" placeholder="https://app.example.com/login" />
                <x-input name="register_url" type="url" label="New account address (optional)" :value="$product->register_url" maxlength="255" placeholder="https://app.example.com/register" />
            </div>
        </x-card>

        <x-card title="6 · Questions and answers" description="Shown at the end of the page.">
            @include('platform.software.rows', ['key' => 'faqs', 'partial' => 'platform.software.row-faq', 'add' => 'Add a question'])
        </x-card>

        <x-admin-password-confirm id="software-admin-password" />
        <div class="platform-save-actions">
            <x-button primary><x-icon name="check" />{{ $isNew ? 'Add software' : 'Save software page' }}</x-button>
        </div>
    </form>

    @if(! $isNew && ! $builtIn)
        <x-card title="Delete this software" description="Its page disappears from the website. Enquiries already received stay in Website leads.">
            <form class="stack" method="post" action="{{ route('platform.software.destroy', $product->slug) }}" data-confirm="Delete {{ $product->name }} from the website? This cannot be undone." data-submit-once>
                @csrf
                @method('DELETE')
                <x-admin-password-confirm id="software-delete-password" />
                <div><x-button><x-icon name="trash" />Delete software</x-button></div>
            </form>
        </x-card>
    @endif
@endcomponent
