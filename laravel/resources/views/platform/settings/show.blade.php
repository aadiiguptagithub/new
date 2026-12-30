@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $title, 'heroScreen' => match ($section) {'email-templates' => 'templates', 'smtp', 'backup', 'captcha', 'gateway', 'branding' => $section, default => null}, 'description' => match ($section) {
    'smtp' => 'One centralized email service for all customer workspaces.',
    'email-templates' => 'Manage common transactional messages used by the SaaS platform.',
    'general' => 'Manage your SaaS platform defaults, support contacts, and status notices.',
    'theme' => 'Light and dark themes for the buttons, cards, menu and highlights of this panel.',
    'branding' => 'Manage your platform identity, logo, favicon, and customer-facing legal links.',
    'website' => 'Title, contact details and footer text of the public website.',
    'captcha' => 'Configure login bot protection and review panel-wide authentication policies.',
    'gateway' => 'Configure Razorpay subscription payments and verify webhook setup.',
    'tax' => 'The GST companies pay on their plan, and what your tax invoices print.',
    'over-limit' => 'What happens to companies without a paid plan that keep more than the Free plan allows.',
    'cron' => 'See whether the server runs scheduled work, what is waiting, and how to connect it.',
    'backup' => 'Schedule encrypted MySQL database backups and verify recovery.',
    default => 'Manage platform configuration and verify saved settings.',
}])
    @if($section === 'email-templates')
        @slot('pageActions')
            <a class="button button-primary" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'add' => 1]) }}" aria-haspopup="dialog"><span aria-hidden="true">＋</span> Add template</a>
        @endslot
    @elseif($section === 'website')
        @slot('pageActions')
            <a class="button" href="{{ route('website.home') }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />Preview live website</a>
        @endslot
    @elseif($section === 'cron')
        @slot('pageActions')
            <a class="button button-primary" href="{{ route('platform.settings.show', 'cron') }}"><x-icon name="refresh" />Check again</a>
        @endslot
    @elseif($section === 'branding')
        @slot('pageActions')
            <a class="button" href="{{ route('platform.settings.show', 'theme') }}"><x-icon name="palette" />Theme &amp; appearance</a>
        @endslot
    @endif

    @switch($section)
        @case('general')
            @include('platform.settings.general')
            @break
        @case('theme')
            @include('platform.settings.appearance')
            @break
        @case('branding')
            @include('platform.settings.branding')
            @break
        @case('website')
            @include('platform.settings.website')
            @break
        @case('smtp')
            @include('platform.settings.smtp')
            @break
        @case('email-templates')
            @include('platform.settings.email-templates')
            @break
        @case('captcha')
            @include('platform.settings.captcha')
            @break
        @case('gateway')
            @include('platform.settings.gateway')
            @break
        @case('tax')
            @include('platform.settings.tax')
            @break
        @case('over-limit')
            @include('platform.settings.over-limit')
            @break
        @case('cron')
            @include('platform.settings.cron')
            @break
        @case('backup')
            @include('platform.settings.backup')
            @break
    @endswitch
@endcomponent
