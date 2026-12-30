{{-- Where the lead stands on the BOQ desk. Takes "stage" from BoqDesk::stage(). --}}
<span class="ld-stage-select-wrap ld-tone-{{ ['success' => 'green', 'warning' => 'amber', 'danger' => 'red'][$stage['tone']] ?? 'grey' }}"><span class="ld-stage-dot" aria-hidden="true"></span><span>{{ $stage['label'] }}</span></span>
