@component('layouts.auth', ['panel' => $panel, 'title' => 'Two sessions active', 'description' => 'Choose one browser to sign out before continuing here. The other browser will stay signed in.'])
    @include('auth.devices', ['choosing' => true])
    <form method="post" action="{{ route('platform.logout') }}">
        @csrf
        <x-button>Cancel sign-in</x-button>
    </form>
@endcomponent
