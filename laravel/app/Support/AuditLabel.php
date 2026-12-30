<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Plain words for an audit action code, so screens never show "settings.updated" to a person.
 */
final class AuditLabel
{
    private const LABELS = [
        'announcement.created' => 'Announcement created',
        'announcement.updated' => 'Announcement draft edited',
        'announcement.deleted' => 'Announcement deleted',
        'announcement.publish' => 'Announcement published',
        'announcement.withdraw' => 'Announcement withdrawn',
        'audit.exported' => 'Audit log exported',
        'backup.download' => 'Backup file downloaded',
        'backup.create.queued' => 'Backup started',
        'backup.create.complete' => 'Backup finished',
        'backup.create.failed' => 'Backup failed',
        'backup.restore.queued' => 'Restore check started',
        'backup.restore.complete' => 'Restore check passed',
        'backup.restore.failed' => 'Restore check failed',
        'backup.scheduled.complete' => 'Scheduled backup finished',
        'backup.scheduled.failed' => 'Scheduled backup failed',
        'billing.manual.recorded' => 'Manual payment recorded',
        'billing.manual.approved' => 'Manual payment approved',
        'billing.manual.rejected' => 'Manual payment rejected',
        'billing.manual.proof.downloaded' => 'Payment proof downloaded',
        'billing.refund.recorded' => 'Refund recorded',
        'billing.refund.approved' => 'Refund approved',
        'billing.refund.rejected' => 'Refund rejected',
        'billing.invoice.cancelled' => 'Invoice cancelled',
        'billing.invoice.emailed' => 'Invoice emailed to the company',
        'billing.finance.exported' => 'Finance report exported',
        'billing.ledger.exported' => 'Invoice register exported',
        'billing.capture.retry' => 'Payment retried on subscription',
        'billing.capture.unapplied' => 'Payment could not be applied',
        'company.created' => 'Company created',
        'company.updated' => 'Company profile updated',
        'company.status' => 'Company access changed',
        'company.suspended' => 'Company suspended',
        'company.reactivated' => 'Company reactivated',
        'company.deleted' => 'Company deleted',
        'company.old-data-deleted' => 'Old data above the Free limit deleted',
        'company.over-limit.kept' => 'Company left out of data deletion',
        'company.over-limit.counted' => 'Company counted for data deletion again',
        'company.over-limit.extended' => 'More days before data deletion',
        'company.ai_on' => 'AI switched on for the company',
        'company.ai_off' => 'AI switched off for the company',
        'company.ai.changed' => 'Studio changed its AI connection',
        'company.access.revealed' => 'Login IDs viewed by SaaS Admin',
        'company.workspace-pin.changed' => 'Workspace PIN changed',
        'company.workspace-pin.emailed' => 'Workspace PIN emailed to owner',
        'company.directory.exported' => 'Company list exported',
        'document.uploaded' => 'Company document uploaded',
        'document.scanned' => 'Company document scanned',
        'document.downloaded' => 'Company document downloaded',
        'email-outbox.retried' => 'Email sent again',
        'website-lead.status' => 'Website lead status changed',
        'invitation.issued' => 'Owner invitation issued',
        'invitation.accepted' => 'Owner invitation accepted',
        'invitation.revoked' => 'Invitation cancelled',
        'plan.deleted' => 'Plan deleted',
        'plan.reopened' => 'Plan opened again',
        'plan.hidden' => 'Plan hidden from sale',
        'plan.shown' => 'Plan shown for sale',
        'plan.customers_moved' => 'Customers moved to the new prices',
        'subscription.own_plan' => 'Company got its own limits or price',
        'subscription.extend' => 'Extra days added',
        'platform.renewals.synced' => 'Renewal list refreshed',
        'platform.work_task.created' => 'Task added',
        'platform.work_task.updated' => 'Task updated',
        'platform.work_task.deleted' => 'Task deleted',
        'settings.updated' => 'Settings changed',
        'settings.ai.updated' => 'AI connect settings changed',
        'settings.gateway-checked' => 'Payment gateway checked',
        'settings.smtp-test-queued' => 'Test email sent',
        'staff.updated' => 'Team member updated',
    ];

    public static function for(?string $action): string
    {
        $action = (string) $action;

        return self::LABELS[$action] ?? Str::ucfirst(Str::lower(Str::headline(str_replace(['.', '-', '_'], ' ', $action))));
    }
}
