@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $title, 'description' => 'Check the services available to your workspace.'])
    @if($section === 'marketing')
        <x-card title="Published lead widgets" description="Use these URLs to collect enquiries on your website.">
            <div class="stack">@forelse($forms as $form)
                <div class="row"><strong>{{ $form->title }}</strong><a class="button" href="{{ route('public.widget.show', $form->public_id) }}">Open published widget</a><a class="button" href="{{ route('workspace.widget-studio.index', ['form' => $form->public_id]) }}">Widget settings</a></div>
            @empty<p>Publish a lead form to get a widget URL.</p>@endforelse</div>
            {{ $forms->links() }}
            <a class="button" href="{{ route('workspace.lead-forms.index') }}">Manage forms</a>
        </x-card>
        <x-card title="Lead & Ad Integrations Hub" description="Connect Meta Lead Ads, Meta Conversions API, Website, WordPress, Google Ads Lead Forms, and Google Ads Conversions.">
            <div class="row">
                <a class="button button-primary" href="{{ route('workspace.integrations.index') }}"><x-icon name="plug" />Open Integrations Hub</a>
                <a class="button" href="{{ route('workspace.integrations.setup-lab') }}"><x-icon name="code" />Setup Lab &amp; Laravel Guide</a>
            </div>
        </x-card>
    @elseif($section === 'email-settings')
        <x-card title="Quotation email delivery"><x-badge>{{ $mailReady ? 'Available' : 'Unavailable' }}</x-badge><p>Your SaaS administrator manages the shared email transport. Use the quotation page to create a PDF or send a quotation when email is available.</p><a class="button" href="{{ route('workspace.quotations.index') }}">Open quotations</a></x-card>
    @else
        <x-card title="Client login protection"><p>{{ $captchaProvider ? 'Active provider: '.$captchaProvider : 'No CAPTCHA provider is active for client login.' }}</p><p>Login CAPTCHA is managed by the SaaS administrator.</p></x-card>
    @endif
@endcomponent
