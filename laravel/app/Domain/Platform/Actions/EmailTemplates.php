<?php

namespace App\Domain\Platform\Actions;

class EmailTemplates
{
    public const DEFAULTS = [
        'workspace-welcome' => ['name' => 'Workspace welcome', 'subject' => 'Welcome to {{company}}', 'body' => 'Accept your invitation to set up access to the {{company}} workspace.', 'trigger' => 'workspace-welcome'],
        'subscription-renewal' => ['name' => 'Subscription renewal', 'subject' => 'Please renew your subscription by {{renewal_date}}', 'body' => "The paid plan of {{company}} runs until {{renewal_date}}.\n\nTo go on without a break, sign in, open Plan & Billing and pay for the next period. If automatic payment is switched on, you do not need to do anything.", 'trigger' => 'subscription-renewal'],
        'subscription-invoice' => ['name' => 'Subscription invoice', 'subject' => 'Invoice {{invoice_no}}', 'body' => "Thank you for your payment. Invoice {{invoice_no}} for {{company}} is ready.\n\nView, print or download it here:\n{{invoice_link}}", 'trigger' => 'subscription-invoice'],
        'account-suspension' => ['name' => 'Account suspension', 'subject' => 'Workspace access update', 'body' => 'Access to {{company}} is suspended. Contact support for help.', 'trigger' => 'account-suspension'],
        'trial-ending' => ['name' => 'Trial ending', 'subject' => 'Your trial ends on {{date}}', 'body' => "The trial of {{plan}} for {{company}} ends on {{date}}.\n\nTo go on without a break, sign in, open Plan & Billing and choose a plan. Everything you saved stays.", 'trigger' => 'trial-ending'],
        'plan-grace' => ['name' => 'Plan ended, extra days running', 'subject' => 'Your {{plan}} plan ended on {{date}}', 'body' => "The {{plan}} plan of {{company}} ended on {{date}}. Everything keeps working until {{until}}.\n\nPlease renew it before that: sign in and open Plan & Billing.", 'trigger' => 'plan-grace'],
        'plan-ended' => ['name' => 'Plan or trial ended', 'subject' => 'Your {{plan}} plan has ended', 'body' => "The {{plan}} plan of {{company}} ended on {{date}}. Everything you saved is safe, but new work cannot be saved now.\n\nSign in and open Plan & Billing to renew it, or to switch to a free plan.", 'trigger' => 'plan-ended'],
        'plan-changed' => ['name' => 'Plan changed', 'subject' => '{{company}} is on the {{plan}} plan now', 'body' => "The plan of {{company}} changed from {{old_plan}} to {{plan}}.\n\nSign in and open Plan & Billing to see its limits and the date it runs to.", 'trigger' => 'plan-changed'],
        'plan-price-changed' => ['name' => 'New price of a plan', 'subject' => 'New price of your {{plan}} plan', 'body' => "The price of the {{plan}} plan of {{company}} changes from {{old_amount}} to {{amount}}.\n\nNothing changes for the time you already paid. The new price starts with your next payment on {{date}}.", 'trigger' => 'plan-price-changed'],
        'payment-rejected' => ['name' => 'Payment not verified', 'subject' => 'We could not verify your payment of {{amount}}', 'body' => "We could not verify the payment of {{amount}} that {{company}} sent for {{plan}}.\n\nReason: {{reason}}\n\nPlease check the transaction ID and send the details again from Plan & Billing, or reply in Support.", 'trigger' => 'payment-rejected'],
        'refund-approved' => ['name' => 'Refund approved', 'subject' => 'Your refund of {{amount}} is approved', 'body' => "A refund of {{amount}} for invoice {{invoice_no}} of {{company}} is approved. Your bank may take a few days to show it.\n\nYou can see it next to the invoice in Plan & Billing.", 'trigger' => 'refund-approved'],
        'whatsapp-stopped' => ['name' => 'WhatsApp number stopped', 'subject' => 'WhatsApp number {{number}} has stopped', 'body' => "The WhatsApp number {{number}} of {{company}} does not work right now.\n\n{{reason}}\n\nNew messages may not reach your CRM until it works again. Sign in, open WhatsApp > Connections and follow the note next to the number.", 'trigger' => 'whatsapp-stopped'],
        'over-limit' => ['name' => 'More data than the Free plan', 'subject' => 'Choose a plan to go on with all your data', 'body' => "{{company}} has no paid plan now and keeps more than the Free plan allows: {{data}}.\n\nSign in, open Plan & Billing and choose a plan to go on adding new work. You can also download your data there.", 'trigger' => 'over-limit'],
        'over-limit-deletion' => ['name' => 'Old data will be deleted', 'subject' => 'Old data of {{company}} will be deleted on {{date}}', 'body' => "{{company}} has no paid plan now and keeps more than the Free plan allows: {{data}}.\n\nOn {{date}} the part above this limit will be deleted and cannot be brought back: {{deleted}}.\n\nTo keep everything, sign in, open Plan & Billing and choose a plan before that day. You can also download all your data there first.", 'trigger' => 'over-limit-deletion'],
        'over-limit-deleted' => ['name' => 'Old data was deleted', 'subject' => 'Old data of {{company}} was deleted', 'body' => "{{company}} had no paid plan and kept more than the Free plan allows. As announced, the oldest part was deleted: {{deleted}}.\n\nYour leads, clients and everything within the Free plan are still there.", 'trigger' => 'over-limit-deleted'],
    ];

    public const TRIGGERS = [
        'workspace-welcome' => 'Workspace welcome / onboarding',
        'subscription-renewal' => 'Subscription renewal reminder',
        'subscription-invoice' => 'Subscription invoice issued',
        'account-suspension' => 'Account suspension notice',
        'trial-ending' => 'Trial ends in 3 days',
        'plan-grace' => 'Plan ended, extra days running',
        'plan-ended' => 'Plan or trial ended',
        'plan-changed' => 'Plan changed',
        'plan-price-changed' => 'New price of a plan for existing customers',
        'payment-rejected' => 'Payment sent by the customer not verified',
        'refund-approved' => 'Refund approved',
        'whatsapp-stopped' => 'WhatsApp number stopped working',
        'over-limit' => 'No plan and more data than the Free plan',
        'over-limit-deletion' => 'Old data above the Free plan will be deleted',
        'over-limit-deleted' => 'Old data above the Free plan was deleted',
    ];

    public const SAMPLE = ['company' => 'Example Studio', 'renewal_date' => '15 December 2026', 'invoice_no' => 'INV-SAMPLE', 'invoice_link' => 'https://example.com/invoice/INV-SAMPLE',
        'plan' => 'Studio Pro', 'old_plan' => 'Starter', 'date' => '15 December 2026', 'until' => '22 December 2026', 'amount' => '₹1,999.00', 'old_amount' => '₹1,499.00',
        'number' => 'Studio main', 'reason' => 'The phone removed this link. Reconnect and scan the QR code again.',
        'data' => '62 confirmed projects (Free allows 50)', 'deleted' => 'the 12 oldest projects with their BOQs and quotations'];

    public static function sampleFor(string $key): array
    {
        $fields = match ($key) {
            'workspace-welcome', 'account-suspension' => ['company'],
            'subscription-renewal' => ['company', 'renewal_date'],
            'subscription-invoice' => ['company', 'invoice_no', 'invoice_link', 'plan', 'amount'],
            'trial-ending', 'plan-ended' => ['company', 'plan', 'date'],
            'plan-grace' => ['company', 'plan', 'date', 'until'],
            'plan-changed' => ['company', 'plan', 'old_plan'],
            'plan-price-changed' => ['company', 'plan', 'old_amount', 'amount', 'date'],
            'payment-rejected' => ['company', 'plan', 'amount', 'reason'],
            'refund-approved' => ['company', 'amount', 'invoice_no'],
            'whatsapp-stopped' => ['company', 'number', 'reason'],
            'over-limit' => ['company', 'data'],
            'over-limit-deletion' => ['company', 'data', 'date', 'deleted'],
            'over-limit-deleted' => ['company', 'deleted'],
            'smtp-test' => [],
            default => array_keys(self::SAMPLE),
        };

        return array_intersect_key(self::SAMPLE, array_flip($fields));
    }

    public static function library(array $values): array
    {
        return array_replace(self::DEFAULTS, $values['library'] ?? [], ['smtp-test' => [
            'name' => 'SMTP verification',
            'subject' => $values['template_subject'] ?? 'Atelier BOQ SMTP verification',
            'body' => $values['template_body'] ?? 'This message confirms your platform SMTP connection.',
        ]]);
    }

    public static function render(string $text, array $bindings): string
    {
        return strtr($text, array_combine(
            array_map(fn (string $key): string => '{{'.$key.'}}', array_keys($bindings)),
            array_values($bindings),
        ));
    }
}
