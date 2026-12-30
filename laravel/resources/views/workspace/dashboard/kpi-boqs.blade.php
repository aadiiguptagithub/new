<x-kpi-card label="BOQ" :value="number_format($boqs['total'])" :note="$boqs['draft'].' draft · '.$boqs['sent'].' sent'.($boqs['final'] > 0 ? ' · '.$boqs['final'].' final' : '')"
    :href="route('workspace.boq.index')" />
