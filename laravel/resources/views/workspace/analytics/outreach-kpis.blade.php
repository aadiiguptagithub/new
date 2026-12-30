<div class="analytics-kpi-section">
<x-kpi-cards aria-label="Calling and outreach KPIs" :items="[
    ['label' => 'Calls logged', 'value' => $countNumber($callTotals->total), 'note' => $share($callTotals->connected, $callTotals->total).' connected', 'icon' => 'phone'],
    ['label' => 'Connected', 'value' => $countNumber($callTotals->connected ?? 0), 'note' => $share($callTotals->connected, $callTotals->total).' connection rate', 'icon' => 'check'],
    ['label' => 'Unanswered calls', 'value' => $countNumber($callTotals->unanswered ?? 0), 'note' => 'No answer or busy', 'icon' => 'clock'],
    ['label' => 'WhatsApp notes', 'value' => $countNumber($whatsappCount), 'note' => 'Logged conversations', 'icon' => 'whatsapp'],
]" />
</div>
