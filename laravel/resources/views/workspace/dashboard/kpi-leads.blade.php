<x-kpi-card label="Leads" :value="number_format($leads['received'])" :note="number_format($leads['open']).' open now · '.number_format($leads['total']).' in all'"
    :href="route('workspace.leads.index', array_filter(['created_from' => $period->from->toDateString(), 'created_to' => $period->lastDay(), 'assignee' => $picked?->public_id]))" />
