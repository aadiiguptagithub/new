@use('App\Domain\Dashboard\DashboardTeam')
{{-- How far the member's own leads of the period have come. --}}
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>My Progress ({{ $period->label() }})</h2><p>How far the leads you received have come.</p></div>
        <span class="wd-pill wd-pill-blue">{{ DashboardTeam::percent($progress['converted'], $progress['leads']) }} converted</span>
    </header>
    <ol class="wd-steps">
        @foreach(['leads' => 'Leads received', 'called' => 'Called', 'booked' => 'Site visit booked', 'visited' => 'Site visit done', 'converted' => 'Converted'] as $step => $name)
            <li>
                <span>{{ $name }}</span>
                <progress max="{{ max(1, $progress['leads']) }}" value="{{ $progress[$step] }}" aria-label="{{ $name }}"></progress>
                <b>{{ number_format($progress[$step]) }}</b><small>{{ DashboardTeam::percent($progress[$step], $progress['leads']) }}</small>
            </li>
        @endforeach
    </ol>
</section>
