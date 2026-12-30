@use('App\Support\DisplayTime')
{{-- The amount is for whoever may see quotations; everybody else sees how many leads were won. --}}
<x-kpi-card label="Projects Won" :badge="$period->label()"
    :value="$access->boq ? '₹'.DisplayTime::formatInr($wins['amount'] / 100) : number_format($wins['projects'])"
    :note="($access->boq ? $wins['projects'].' '.Str::plural('Project', $wins['projects']).' Won · ' : '').$wins['clients'].' '.Str::plural('Client', $wins['clients']).' Converted'" />
