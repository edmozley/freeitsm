<?php
/**
 * Telling administrators about storage changes (storage series N1).
 *
 * Pointing storage somewhere new copies every stored file there - the change an
 * administrator most needs to hear about, as soon as it happens. So every active
 * administrator gets a bell and, when a mailbox can send, an email whenever Files'
 * storage location changes (Files -> Settings -> Storage) or a move between locations
 * ends. The same pattern as the API threat protection alerts (apiSecurityNotifyAdmins
 * in includes/api_security.php).
 *
 * The administrator who made the change is not told about their own action. Never
 * throws: telling people must never break the change itself.
 */

/**
 * Tests replace the email sender so a test never emails anyone (as MandatoryFields::$mailer):
 * fn(string $to, string $subject, string $html): void. Null: mail goes out as normal.
 */
final class StorageNotify
{
    public static $mailer = null;
}

/**
 * @param string $event  the storage change or migration outcome
 * @param array $values  display labels and counts only, never secrets
 * @param string $entity   the notification's entity: 'files_storage' (Files -> Settings -> Storage)
 * @param ?int   $actorId  who did it (not told); null = the system (a job)
 */
function storageNotifyAdmins(PDO $conn, string $event, array $values, string $entity = 'files_storage', ?int $actorId = null): void
{
    try {
        $admins = $conn->query("SELECT id, email FROM analysts WHERE is_admin = 1 AND is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[storage] could not list administrators to tell: ' . $e->getMessage());
        return;
    }
    $admins = array_values(array_filter($admins, fn($a) => (int)$a['id'] !== $actorId));
    if (!$admins) return;
    try {
        require_once __DIR__ . '/../services/notifications.php';
        $languages = NotificationsService::languages($conn, array_column($admins, 'id'));
        foreach ($admins as $a) {
            $locale = $languages[$a['id']] ?? 'en';
            [$title, $message] = storageAlertText($locale, $event, $values);
            NotificationsService::notify($conn, [
                'analyst_id' => (int)$a['id'], 'event_type' => 'storage.changed', 'entity_type' => $entity, 'entity_id' => 1,
                'title' => mb_substr($title, 0, 255), 'body' => mb_substr($message, 0, 500),
                'actor_id' => $actorId, 'actor_name' => null,
            ]);
        }
    } catch (Throwable $e) {
        error_log('[storage] bell: ' . $e->getMessage());
    }
    try {
        require_once __DIR__ . '/../mailbox_send.php';
        require_once __DIR__ . '/../mailbox_graph.php';
        $mailbox = null;
        foreach ($conn->query("SELECT * FROM target_mailboxes WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $c = decryptMailboxRow($row);
            if (mailboxCanSend($c)) { $mailbox = $c; break; }
        }
        if (!$mailbox && !StorageNotify::$mailer) { error_log('[storage] no mailbox can send: administrators were told by the bell only (' . $event . ')'); return; }

        foreach ($admins as $a) {
            $locale = $languages[$a['id']] ?? 'en';
            [$title, $message] = storageAlertText($locale, $event, $values);
            $html = '<p>' . htmlspecialchars($message) . '</p><p>'
                . htmlspecialchars(I18n::tFor($locale, 'common.bell.storage_log')) . '</p>';
            if (!filter_var((string)$a['email'], FILTER_VALIDATE_EMAIL)) continue;
            if (StorageNotify::$mailer) { (StorageNotify::$mailer)((string)$a['email'], 'FreeITSM: ' . $title, $html); continue; }
            mailboxSendSimple($conn, $mailbox, (string)$a['email'], 'FreeITSM: ' . $title, $html, 'storage');
        }
    } catch (Throwable $e) {
        error_log('[storage] email: ' . $e->getMessage());
    }
}

/** One description for both channels, in the administrator's saved language. */
function storageAlertText(string $locale, string $event, array $values): array
{
    $tr = fn(string $key, array $args = []) => I18n::tFor($locale, 'common.bell.' . $key, $args);
    if ($event === 'location') {
        $message = $tr('location_body', $values);
        if (($values['queued'] ?? 0) > 0) $message .= ' ' . $tr('queued', $values);
    } else {
        $outcome = (string)($values['outcome'] ?? '');
        if (in_array($outcome, ['old_copies_removed', 'finished_kept_old_copies', 'ended_same_location_nothing_deleted'], true)) {
            $values['outcome'] = $tr($outcome);
        }
        $message = $tr('move_body', $values);
        if (($values['count'] ?? 0) > 0) $message .= ' ' . $tr('unfinished', $values);
    }
    return [$tr($event), $message];
}
