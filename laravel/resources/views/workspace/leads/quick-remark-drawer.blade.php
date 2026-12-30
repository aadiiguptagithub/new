@use('Illuminate\Support\Str')
<x-drawer id="quick-remark-drawer" title="Add lead remark" description="Record a quick call note, WhatsApp summary or follow-up remark." icon-close>
    <form id="quick-remark-form" method="post" action="" class="stack" data-submit-once>
        @csrf
        <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}" data-remark-key>
        <input type="hidden" name="from_list" value="1">
        <p class="muted" data-remark-lead-label></p>
        <label class="field">
            <span>Channel</span>
            <select name="channel" required>
                <option value="phone">Phone call</option>
                <option value="whatsapp">WhatsApp</option>
                <option value="meeting">Meeting / Visit</option>
                <option value="email">Email</option>
                <option value="other">Internal remark</option>
            </select>
        </label>
        <label class="field">
            <span>Remark *</span>
            <textarea name="notes" rows="4" maxlength="4000" placeholder="e.g. Spoke with client — shared 3BHK estimate range, site visit on Saturday…" required></textarea>
        </label>
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button form="quick-remark-form" primary>Save remark</x-button>
    </x-slot:footer>
</x-drawer>
