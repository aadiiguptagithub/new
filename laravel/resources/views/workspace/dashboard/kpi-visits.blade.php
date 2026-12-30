<x-kpi-card label="Site Visits" :value="number_format($visits['scheduled'])" :note="$visits['confirmed'].' confirmed · '.$visits['due'].' due'"
    :href="$access->visits ? route('workspace.site-visits.index') : route('workspace.leads.index', ['view' => 'visit_scheduled'])" />
