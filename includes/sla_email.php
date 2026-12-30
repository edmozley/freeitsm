<?php
/** SLA email rendering. No mailbox, cron or session bootstrap required. */
require_once __DIR__ . '/sla.php';
require_once __DIR__ . '/i18n.php';

/** Keep unmatched, unsupported and ambiguous addresses in the English group. */
function sla_group_by_language(array $recipients, array $rows): array {
    $locales = [];
    $supported = I18n::getSupportedLocales();
    foreach ($rows as $row) {
        $email = strtolower($row['email']);
        $locale = $row['preference_value'] ?? 'en';
        if (!isset($supported[$locale]) || (isset($locales[$email]) && $locales[$email] !== $locale)) {
            $locale = 'en';
        }
        $locales[$email] = $locale;
    }

    $groups = [];
    foreach ($recipients as $email) {
        $groups[$locales[strtolower($email)] ?? 'en'][] = $email;
    }
    return $groups;
}

/** Compose the plain subject and HTML body without touching the caller's locale. */
function sla_build_breach_email(array $merge, array $state, string $targetType, string $trigger, string $locale): array {
    $target = $state[$targetType];
    $breach = $trigger === 'breach';
    $kind = $targetType === 'response' ? 'response' : 'resolution';
    $event = $kind . ($breach ? '_breach' : '_warning');
    $label = static function (string $key, array $params = []) use ($locale): string {
        return htmlspecialchars(I18n::tFor($locale, $key, $params), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    // Separate sentences for each target: word order and gender vary by language.
    $subject = strtr(I18n::tFor($locale, 'tickets.sla_email.' . $event . '_subject'), [
        '{reference}' => $merge['ticket_reference'],
        '{priority}' => $state['priority']['name'] ?? '',
    ]);
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $headline = strtr($label('tickets.sla_email.' . $event . '_headline'), [
        '{strong}' => '<strong>', '{/strong}' => '</strong>',
    ]);
    $bannerColour = $breach ? '#dc2626' : '#f59e0b';
    $statusLine = $label($breach ? 'tickets.sla_email.over' : 'tickets.sla_email.remaining', [
        'time' => sla_format_minutes(abs((int)$target['remaining_minutes'])),
    ]);
    // TRAP: the row labels below are BORROWED from the ticket queue's column
    // headings and the preview panel (tickets.queue.columns.*, common.preview.*,
    // tickets.list.unassigned) so every language already has them. Renaming one
    // of those headings renames it in this email too; give the email its own
    // sla_email.* key first if the two ever need to differ (PR #666 review).
    $assignee = $merge['analyst_name'] !== '' ? htmlspecialchars($merge['analyst_name']) : '<em>' . $label('tickets.list.unassigned') . '</em>';

    $body = '
<div style="font-family: Arial, sans-serif; color: #333; line-height: 1.5; max-width: 600px;">
    <div style="background:' . $bannerColour . ';color:white;padding:14px 18px;border-radius:4px 4px 0 0;font-weight:600;font-size:15px;">
        ' . $headline . '
    </div>
    <div style="border:1px solid #e5e7eb;border-top:none;padding:18px;border-radius:0 0 4px 4px;">
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
            <tr><td style="padding:4px 0;color:#666;width:140px;">' . $label('tickets.queue.columns.ticket_number') . '</td><td><strong>' . htmlspecialchars($merge['ticket_reference']) . '</strong> &mdash; ' . htmlspecialchars($merge['ticket_subject']) . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">' . $label('common.preview.priority') . '</td><td>' . htmlspecialchars($merge['ticket_priority']) . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">' . $label('tickets.queue.columns.department_id') . '</td><td>' . htmlspecialchars($merge['department_name']) . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">' . $label('common.preview.assignee') . '</td><td>' . $assignee . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">' . $label('common.preview.requester') . '</td><td>' . htmlspecialchars($merge['requester_name']) . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">' . $label('tickets.queue.columns.created_datetime') . '</td><td>' . htmlspecialchars($merge['created_date']) . '</td></tr>
        </table>
        <div style="margin-top:14px;padding:12px 14px;background:#f9fafb;border-radius:4px;font-size:13px;">
            <strong>' . $label('tickets.sla_email.' . $kind) . '</strong> &middot;
            ' . $label('tickets.sla_email.target', ['time' => sla_format_minutes((int)$target['target_minutes'])]) . ' &middot;
            ' . $label('tickets.sla_email.elapsed', ['time' => sla_format_minutes((int)$target['elapsed_minutes'])]) . ' &middot;
            <strong style="color:' . $bannerColour . ';">' . $statusLine . '</strong>
        </div>
    </div>
    <div style="margin-top:12px;font-size:11px;color:#999;">
            ' . $label('tickets.sla_email.footer') . '
    </div>
</div>';
    return [$subject, $body];
}
