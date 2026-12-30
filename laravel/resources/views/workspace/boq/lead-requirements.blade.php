{{-- BOQ module · a lead's "Requirements" section: the project profile, the requirement lines and the client's
     questionnaire answers the salesperson gathered, for reading only. Needs $requirements and $questionnaires
     (App\Domain\Boq\BoqLeadBrief). --}}
@use('App\Support\DisplayTime')
<x-card title="Project profile" description="What the salesperson recorded about the property and the job." class="boq-handover" data-boq-brief-profile>
    @if($requirements['profile'] !== [])
        <dl class="lead-boq-request-facts">
            @foreach($requirements['profile'] as $label => $value)
                <div><dt class="lead-boq-request-term">{{ $label }}</dt><dd class="lead-boq-request-value">{{ $value }}</dd></div>
            @endforeach
        </dl>
    @else
        <p class="muted">No project profile recorded on the lead.</p>
    @endif
    @if($requirements['note'])
        <dl class="lead-boq-request-facts">
            <div class="lead-boq-request-wide"><dt class="lead-boq-request-term">Salesperson&rsquo;s note</dt><dd class="lead-boq-request-value">{{ $requirements['note'] }}</dd></div>
        </dl>
    @endif
</x-card>

<x-card title="Client requirements" description="The enquiry and what the client asked for, as written on the lead." class="boq-handover" data-boq-brief-requirements>
    @if($requirements['requirements'] !== [])
        <dl class="lead-boq-request-facts">
            @foreach($requirements['requirements'] as $line)
                <div class="lead-boq-request-wide">
                    @if($line['label'] !== null)<dt class="lead-boq-request-term">{{ $line['label'] }}</dt>@endif
                    <dd class="lead-boq-request-value">{{ $line['text'] }}</dd>
                </div>
            @endforeach
        </dl>
    @else
        <p class="muted">No requirements written on the lead.</p>
    @endif
</x-card>

<x-card title="Questionnaire answers" description="Questions the salesperson asked the client, with the answers." class="boq-handover" data-boq-brief-questionnaires>
    @forelse($questionnaires as $questionnaire)
        <details class="boq-brief-questionnaire" @if($loop->first) open @endif>
            <summary class="boq-brief-questionnaire-title">{{ $questionnaire->title }} &middot; {{ DisplayTime::format($questionnaire->answered_at, 'd M Y, g:i a', true) }}</summary>
            @if($questionnaire->answers !== [])
                <dl class="lead-boq-request-facts">
                    @foreach($questionnaire->answers as $pair)
                        <div><dt class="lead-boq-request-term">{{ $pair['question'] }}</dt><dd class="lead-boq-request-value">{{ $pair['answer'] }}</dd></div>
                    @endforeach
                </dl>
            @else
                <p class="muted">No answers were filled in.</p>
            @endif
        </details>
    @empty
        <p class="muted">No questionnaire was answered for this lead.</p>
    @endforelse
</x-card>
