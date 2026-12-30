@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Support\DisplayTime')
<section class="wd-card">
    <header class="wd-card-head">
        <div><h2>Site Visit Reports</h2><p>{{ $access->reviewsVisits ? 'Waiting for your review first, then the latest.' : 'The latest reports and what the reviewer said.' }}</p></div>
        @if($access->visits)<a class="wd-link" href="{{ route('workspace.site-visits.completed') }}">View all <x-icon name="forward" class="icon-inline" /></a>@endif
    </header>
    @if($reports->isEmpty())
        <p class="wd-none">No report has been sent yet.</p>
    @else
        <div class="table-scroll" role="region" aria-label="Site visit reports" tabindex="0">
            <table class="wd-table">
                <thead><tr><th scope="col">Client</th>@if($visitors !== null)<th scope="col">Visitor</th>@endif<th scope="col">Sent</th><th scope="col">Review</th></tr></thead>
                <tbody>
                    @foreach($reports as $visit)
                        @php($review = SiteVisitBadges::review($visit))
                        <tr>
                            <th scope="row"><a href="{{ $access->visits ? route('workspace.site-visits.show', [$visit->lead_reference ?? $visit->lead_public_id, $visit->public_id]) : route('workspace.leads.show', $visit->lead_reference ?? $visit->lead_public_id) }}">{{ $visit->lead }}</a></th>
                            @if($visitors !== null)<td>{{ $visit->visitor ?? '—' }}</td>@endif
                            <td class="wd-when">{{ DisplayTime::format($visit->visit_submitted_at, 'd M, g:i a') }}</td>
                            <td><x-badge :tone="['approved' => 'success', 'needs_follow_up' => 'danger'][$visit->visit_review_state] ?? 'warning'">{{ $review['label'] }}</x-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
