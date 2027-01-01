<?php
/**
 * A saved secret belongs to the server it was typed for.
 *
 * Every settings form that keeps a password or key shows it masked, and a blank (or
 * masked) field means "keep the saved one". That convenience has one trap: change the
 * SERVER the secret is sent to, press Save, and the kept secret is sent to the new
 * server next time - so whoever may edit the settings, without knowing the secret,
 * could point it at their own server and receive it. So: change where a kept secret
 * goes, and the secret must be typed again.
 *
 * Used by the mailbox form (api/tickets/save_mailbox.php has its own copy of the rule,
 * for its two logins), Knowledge's SMTP, Mattermost and the AI providers' endpoints;
 * vCenter has had it since GH #445 (api/settings/save_system_settings.php).
 */

const SECRET_TARGET_AGAIN = 'To change the server or user name, type the password or key again - a saved one only goes to the server it was saved for.';

/**
 * Refuse (throw) when a secret is KEPT (not typed now, but one is stored) while a place it
 * goes to changes. Compares trimmed, case-insensitively; a target the caller did not send
 * (null in $new) is not a change.
 *
 * @param bool  $stored   a secret is saved now
 * @param bool  $typed    the caller typed a new one in this save
 * @param array $old      where it goes now, e.g. ['host' => 'mail.example.com', 'user' => 'x']
 * @param array $new      the same keys from this save; null = not sent
 * @throws InvalidArgumentException
 */
function secretTargetGuard(bool $stored, bool $typed, array $old, array $new): void
{
    if (!$stored || $typed) return;
    foreach ($new as $k => $v) {
        if ($v === null) continue;
        if (strcasecmp(trim((string)$v), trim((string)($old[$k] ?? ''))) !== 0) {
            throw new InvalidArgumentException(SECRET_TARGET_AGAIN);
        }
    }
}
