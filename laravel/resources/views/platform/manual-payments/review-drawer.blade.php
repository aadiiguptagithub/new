<x-drawer id="manual-payment-review-drawer" title="Review payment" description="Check that the money has reached your account before you approve.">
    <form id="manual-payment-review-form" method="post" action="#" class="stack" data-mp-review-form data-submit-once>
        @csrf
        <input type="hidden" name="decision" value="approve" data-mp-decision-input>
        <input type="hidden" name="return_to" value="" data-mp-return-input>
        <div class="ps-preview-list">
            <div class="ps-preview-row"><span>Company</span><strong data-mp-company-label>—</strong></div>
            <div class="ps-preview-row"><span>Record ID</span><strong><code class="plan-code-pill" data-mp-ref-label>—</code></strong></div>
            <div class="ps-preview-row"><span>Payment</span><strong data-mp-amount-label>—</strong></div>
            <div class="ps-preview-row"><span>Reference</span><strong data-mp-txn-label>—</strong></div>
            <div class="ps-preview-row"><span>Action</span><strong data-mp-decision-label>Approve payment</strong></div>
        </div>
        <p class="notice" data-mp-change hidden></p>
        <label class="field"><span data-mp-note-label>Note for the customer (optional)</span>
            <textarea name="note" rows="2" maxlength="300" data-mp-note-input></textarea>
        </label>
        <x-admin-password-confirm id="mp-review-admin-password" compact />
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <button type="submit" form="manual-payment-review-form" class="button button-primary" data-mp-submit-btn>Confirm approval</button>
    </x-slot:footer>
</x-drawer>
