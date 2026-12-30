<?php
/**
 * Editing and deleting a ticket's notes and the replies sent from it (GH #626).
 *
 * A note or reply saved by mistake - sensitive details pasted in, the wrong ticket, a
 * real error - could not be corrected or removed once it was saved. This is the one
 * place that does both, for the Tickets screen and the REST API alike.
 *
 *   TicketEntries::rights($conn, $analystId)              what this analyst may do
 *   TicketEntries::edit($conn, $ctx, $ticket, $kind, $id, $text)
 *   TicketEntries::delete($conn, $ctx, $ticket, $kind, $id)
 *
 * $kind is 'note' (a ticket_notes row) or 'reply' (an OUTBOUND emails row: a reply,
 * forward or channel message sent from the ticket). What a requester or a third party
 * sent in is not an entry anyone here wrote, so it is not offered.
 *
 * Who: Cap::TICKETS_ENTRIES_OWN for the entries the analyst wrote, Cap::TICKETS_ENTRIES_ANY
 * for anyone's (and the System's, which nobody "owns"). Neither is held until granted in
 * System -> Roles; administrators hold both. And a WRITE of Tickets: Read only access to
 * the module edits nothing (#180 Part 3).
 *
 * TRAP: a delete BLANKS the text and keeps the row. Some forty places read ticket_notes
 * and emails (search, AI summaries, reports, the case report, merges...). Blanking means
 * none of them can show the removed words - the reason somebody deletes - without each
 * one learning a new rule. The row stays so the ticket can say who removed it and when;
 * the screens that show a conversation (the Tickets page, the portal) read deleted_datetime.
 *
 * TRAP: the ticket history records WHO and WHEN, never the earlier wording. Keeping a
 * copy would leave the accidental disclosure in the ticket after it was "deleted" - the
 * one thing the request was for (decided 26 Dec 2026, wiki Tickets-Developer-Guide).
 *
 * TRAP: the search index skips a blank note, so a re-index alone would LEAVE the old
 * words findable - the corpus rows are removed by name (searchCorpusDelete), not rebuilt.
 */

require_once __DIR__ . '/services/tickets.php';
require_once __DIR__ . '/documents.php';

final class TicketEntries
{
    /** The two kinds of entry, and the table each lives in. */
    private const KINDS = ['note' => 'ticket_notes', 'reply' => 'emails'];

    /** Has Database Verification added the edited / deleted columns to both tables? */
    public static function ready(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try {
                $ready[$k] = (bool)$conn->query("SHOW COLUMNS FROM ticket_notes LIKE 'deleted_by_analyst_id'")->fetchColumn()
                          && (bool)$conn->query("SHOW COLUMNS FROM emails LIKE 'deleted_by_analyst_id'")->fetchColumn()
                          && (bool)$conn->query("SHOW COLUMNS FROM emails LIKE 'sent_by_analyst_id'")->fetchColumn();
            } catch (Throwable $e) {
                $ready[$k] = false;
            }
        }
        return $ready[$k];
    }

    /**
     * What this analyst may change: their own entries, anyone's - both false before
     * Database Verification, or with Read only access to Tickets.
     *
     * @return array{own: bool, any: bool}
     */
    public static function rights(PDO $conn, int $analystId): array
    {
        if ($analystId <= 0 || !self::ready($conn) || !analystCanWriteModule($conn, $analystId, 'tickets')) {
            return ['own' => false, 'any' => false];
        }
        $any = analystHasCapability($conn, $analystId, Cap::TICKETS_ENTRIES_ANY);
        $own = $any || analystHasCapability($conn, $analystId, Cap::TICKETS_ENTRIES_OWN);
        return ['own' => $own, 'any' => $any];
    }

    /**
     * The SELECT columns a reader adds for the marks (edited / deleted, by whom), on the
     * table alias given - NULLs before Database Verification, so a reader's query never
     * names a column that is not there yet.
     *
     * @param string $alias  the ticket_notes or emails alias in the reader's query (a fixed identifier, never input)
     */
    public static function marksSql(PDO $conn, string $alias): string
    {
        if (!self::ready($conn)) {
            return ", NULL AS edited_datetime, NULL AS edited_by_name, NULL AS deleted_datetime, NULL AS deleted_by_name";
        }
        return ", $alias.edited_datetime, (SELECT ea.full_name FROM analysts ea WHERE ea.id = $alias.edited_by_analyst_id) AS edited_by_name"
             . ", $alias.deleted_datetime, (SELECT da.full_name FROM analysts da WHERE da.id = $alias.deleted_by_analyst_id) AS deleted_by_name";
    }

    /**
     * A reader's row, given its marks as the screens read them (edited_at, edited_by,
     * deleted_at, deleted_by - UTC ISO times without zone, like every other time on the
     * ticket) and can_change for the analyst looking.
     */
    public static function shape(array $row, array $rights, int $analystId, ?int $authorId): array
    {
        $iso = function ($v) { return $v ? date('Y-m-d\TH:i:s', strtotime((string)$v)) : null; };
        $row['edited_at']  = $iso($row['edited_datetime'] ?? null);
        $row['edited_by']  = $row['edited_by_name'] ?? null;
        $row['deleted_at'] = $iso($row['deleted_datetime'] ?? null);
        $row['deleted_by'] = $row['deleted_by_name'] ?? null;
        unset($row['edited_datetime'], $row['edited_by_name'], $row['deleted_datetime'], $row['deleted_by_name']);
        $row['can_change'] = $row['deleted_at'] === null && self::mayChange($rights, $analystId, $authorId);
        return $row;
    }

    /** May someone with these rights change an entry written by $authorId (null = the System)? */
    public static function mayChange(array $rights, int $analystId, ?int $authorId): bool
    {
        if ($rights['any']) return true;
        return $rights['own'] && $authorId !== null && $authorId === $analystId;
    }

    /**
     * The entry's text as stored, for the edit box - behind the same check as edit.
     * TRAP: not the conversation's copy: that one has the quoted history stripped
     * (stripQuotedThread), and saving it back would cut the history out of the record.
     *
     * @return array{text: string, html: bool, is_internal?: bool}
     */
    public static function text(PDO $conn, ActorContext $ctx, int $ticketId, string $kind, int $entryId): array
    {
        $row = self::load($conn, $ctx, $ticketId, $kind, $entryId);
        if ($row['deleted_datetime'] !== null) {
            throw new ServiceError('conflict', 'entry_deleted', 'This entry has been deleted.');
        }
        if ($kind === 'note') {
            return ['text' => (string)$row['note_text'], 'html' => false, 'is_internal' => (bool)$row['is_internal']];
        }
        $st = $conn->prepare("SELECT body_content FROM emails WHERE id = ?");
        $st->execute([$entryId]);
        return ['text' => (string)$st->fetchColumn(), 'html' => $kind === 'reply' && strtolower((string)$row['body_type']) === 'html'];
    }

    /**
     * Change an entry's text. A note stays plain text (its [image:N] markers keep their
     * pictures in place); a reply sent as HTML is cleaned by the house sanitiser.
     *
     * @param string $kind  'note' or 'reply'
     * @param string $text  the new text; required
     * @return array{id:int, kind:string, edited_at:string}
     * @throws ServiceError not_found (no such entry on this ticket), forbidden, conflict (deleted), validation
     */
    public static function edit(PDO $conn, ActorContext $ctx, int $ticketId, string $kind, int $entryId, string $text, array $images = []): array
    {
        $row = self::load($conn, $ctx, $ticketId, $kind, $entryId);
        if ($row['deleted_datetime'] !== null) {
            throw new ServiceError('conflict', 'entry_deleted', 'This entry has been deleted.');
        }
        $text = trim($text);
        if ($kind === 'reply' && strtolower((string)$row['body_type']) === 'html') {
            require_once __DIR__ . '/html_sanitise.php';
            $text = trim(sanitiseUserHtml($text));
        }
        if (trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '' && strpos($text, '[image:') === false) {
            throw new ServiceError('validation', 'missing_field', "'text' is required.");
        }

        if ($kind === 'note') {
            self::editNote($conn, $ctx, $ticketId, $entryId, $text, $images);
        } else {
            if ($images) {
                throw new ServiceError('validation', 'invalid_field', 'Pictures can only be uploaded to a note.');
            }
            $preview = mb_substr(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 255);
            $conn->prepare("UPDATE emails SET body_content = ?, body_preview = ?, edited_datetime = UTC_TIMESTAMP(), edited_by_analyst_id = ? WHERE id = ?")
                 ->execute([$text, $preview, $ctx->actorId, $entryId]);
            TicketsService::auditWriteBy($conn, $ticketId, $ctx, 'Reply edited', null, null, ['email_id' => $entryId]);
        }
        self::reindex($conn, $ticketId);

        $at = $conn->prepare("SELECT edited_datetime FROM " . self::KINDS[$kind] . " WHERE id = ?");
        $at->execute([$entryId]);
        return ['id' => $entryId, 'kind' => $kind, 'edited_at' => (string)$at->fetchColumn()];
    }

    /**
     * Ordinary files and Files links arrive after saving, each in its own request.
     * Only record successful attachments on edited notes, without storing names.
     */
    public static function auditAttachment(PDO $conn, int $noteId, int $documentId): void
    {
        if (!self::ready($conn)) return;
        try {
            $st = $conn->prepare("SELECT ticket_id FROM ticket_notes WHERE id = ? AND edited_datetime IS NOT NULL AND deleted_datetime IS NULL");
            $st->execute([$noteId]);
            $ticketId = (int)$st->fetchColumn();
            if ($ticketId) {
                TicketsService::auditWriteBy($conn, $ticketId, ActorContext::fromSession($conn), 'Note edited', null, null,
                    ['note_id' => $noteId, 'attachment_id' => $documentId]);
            }
        } catch (Throwable $e) {
            // The attachment is already committed. A retry would create a duplicate.
            error_log('[ticket_entries] Failed to record attachment ' . $documentId . ': ' . $e->getMessage());
        }
    }

    /**
     * Keep the original note, author and visibility. Never call createNote() here:
     * that would notify the requester again. Pictures are ordinary note documents.
     * Removing one from the text only removes its position, never a document link.
     */
    private static function editNote(PDO $conn, ActorContext $ctx, int $ticketId, int $noteId, string $text, array $images): void
    {
        require_once __DIR__ . '/note_images.php';
        require_once __DIR__ . '/knowledge/ticket_articles.php';
        $prose = noteProse($text);
        preg_match_all('/\[image:(new-\d+)\]/', $prose, $pending);
        $keys = array_unique($pending[1]);
        if (array_diff($keys, array_keys($images)) || array_diff(array_keys($images), $keys)) {
            throw new ServiceError('validation', 'invalid_field', 'A pasted picture is missing. Paste it again.');
        }
        if ($images && !documentCanWriteParent($conn, $ctx->actorId, analystAllowedModulesNow(), 'ticket_note', $noteId)) {
            throw new ServiceError('forbidden', 'forbidden', 'Cannot attach files to this note.');
        }

        $own = !$conn->inTransaction();
        $stored = [];
        if ($own) $conn->beginTransaction();
        try {
            // A delete while the editor was open must not resurrect a note or leave files behind.
            $lock = $conn->prepare("SELECT note_text FROM ticket_notes WHERE id = ? AND ticket_id = ? AND deleted_datetime IS NULL FOR UPDATE");
            $lock->execute([$noteId, $ticketId]);
            $original = $lock->fetchColumn();
            if ($original === false) {
                throw new ServiceError('conflict', 'entry_deleted', 'This entry has been deleted.');
            }
            $originalProse = noteProse($original);
            preg_match_all(NOTE_IMAGE_MARKER_RE, $originalProse, $before);
            preg_match_all(NOTE_IMAGE_MARKER_RE, $prose, $after);
            if ($images) {
                if (count(array_unique($after[1])) + count($images) > NOTE_IMAGE_MAX) {
                    throw new ServiceError('validation', 'invalid_field', 'A note can hold at most ' . NOTE_IMAGE_MAX . ' pictures.');
                }
                $tenantId = getActiveTenantId($conn, $ctx->actorId) ?: null;
                try {
                    $stored = noteImagesStore($conn, $ctx->actorId, $images, $tenantId);
                } catch (PDOException $e) {
                    throw $e;
                } catch (Exception $e) {
                    // Upload validation messages are safe. Keep the draft and explain the refusal.
                    throw new ServiceError('validation', 'invalid_field', $e->getMessage());
                }
                $text = noteImagesRewriteMarkers($text, $stored);
                foreach ($stored as $docId) {
                    documentInsertLink($conn, $docId, 'ticket_note', $noteId, $ctx->actorId);
                }
            }
            $conn->prepare("UPDATE ticket_notes SET note_text = ?, edited_datetime = UTC_TIMESTAMP(), edited_by_analyst_id = ? WHERE id = ?")
                 ->execute([$text, $ctx->actorId, $noteId]);

            // The history records ids, never the old wording or uploaded file names.
            $detail = ['note_id' => $noteId];
            if ($stored) $detail['pictures_added'] = array_values($stored);
            $removed = array_diff(array_unique($before[1]), $after[1]);
            if ($removed) $detail['pictures_unembedded'] = array_values(array_map('intval', $removed));
            TicketsService::auditWriteBy($conn, $ticketId, $ctx, 'Note edited', null, null, $detail);
            if ($own) $conn->commit();
        } catch (Throwable $e) {
            // Discard the files before a rollback removes the storage keys.
            if ($own && $conn->inTransaction()) {
                try {
                    if ($stored) noteImagesDiscard($conn, $stored);
                } finally {
                    $conn->rollBack();
                }
            }
            throw $e;
        }

        // Record only newly added article references, not a link someone deliberately unlinked.
        $added = array_diff(ticketArticleIdsInHtml($prose), ticketArticleIdsInHtml($originalProse));
        ticketArticlesRecord($conn, $ticketId, $added, 'note', $ctx->actorId);
    }

    /**
     * Delete an entry: its text is blanked, its files removed, and it leaves the search
     * index. The row stays, marked with who deleted it and when.
     *
     * @param string $kind  'note' or 'reply'
     * @throws ServiceError not_found (no such entry, or already deleted), forbidden
     */
    public static function delete(PDO $conn, ActorContext $ctx, int $ticketId, string $kind, int $entryId): void
    {
        $row = self::load($conn, $ctx, $ticketId, $kind, $entryId);
        if ($row['deleted_datetime'] !== null) {
            throw new ServiceError('not_found', 'not_found', 'This entry has already been deleted.');
        }

        require_once __DIR__ . '/search/corpus.php';
        if ($kind === 'note') {
            $conn->prepare("UPDATE ticket_notes SET note_text = '', deleted_datetime = UTC_TIMESTAMP(), deleted_by_analyst_id = ? WHERE id = ?")
                 ->execute([$ctx->actorId, $entryId]);
            self::removeNoteFiles($conn, $entryId);
            if (searchCorpusReady($conn)) searchCorpusDelete($conn, SEARCH_SOURCE_NOTE, $entryId);
        } else {
            $conn->prepare("UPDATE emails SET body_content = '', body_preview = '', has_attachments = 0,
                                   deleted_datetime = UTC_TIMESTAMP(), deleted_by_analyst_id = ? WHERE id = ?")
                 ->execute([$ctx->actorId, $entryId]);
            self::removeReplyFiles($conn, $entryId);
            if (searchCorpusReady($conn)) searchCorpusDelete($conn, SEARCH_SOURCE_EMAIL, $entryId);
        }

        TicketsService::auditWriteBy($conn, $ticketId, $ctx, $kind === 'note' ? 'Note deleted' : 'Reply deleted', null, null,
                                     [$kind === 'note' ? 'note_id' : 'email_id' => $entryId]);
    }

    /**
     * The entry, on a ticket the actor may see, after the permission check.
     *
     * @return array{author_id: ?int, deleted_datetime: ?string, body_type: ?string}
     */
    private static function load(PDO $conn, ActorContext $ctx, int $ticketId, string $kind, int $entryId): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new ServiceError('validation', 'invalid_field', "'kind' must be note or reply.");
        }
        if (!self::ready($conn)) {
            throw new ServiceError('conflict', 'not_ready', 'Run Database Verification (System -> Database) to edit and delete entries.');
        }
        TicketsService::loadTicket($conn, $ctx, $ticketId);   // 404 outside the actor's companies and departments

        if ($kind === 'note') {
            $st = $conn->prepare("SELECT analyst_id AS author_id, deleted_datetime, is_internal, note_text, NULL AS body_type
                                    FROM ticket_notes WHERE id = ? AND ticket_id = ?");
        } else {
            // TRAP: Outbound only - a message the requester or anyone else sent in is theirs, not ours to rewrite.
            $st = $conn->prepare("SELECT sent_by_analyst_id AS author_id, deleted_datetime, body_type
                                    FROM emails WHERE id = ? AND ticket_id = ? AND direction = 'Outbound'");
        }
        $st->execute([$entryId, $ticketId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Entry not found.');
        }
        $author = $row['author_id'] === null ? null : (int)$row['author_id'];
        if (!self::mayChange(self::rights($conn, $ctx->actorId), $ctx->actorId, $author)) {
            throw new ServiceError('forbidden', 'forbidden', $author === $ctx->actorId
                ? 'You do not have permission to edit or delete your notes and replies.'
                : 'You do not have permission to edit or delete other people\'s notes and replies.');
        }
        $row['author_id'] = $author;
        return $row;
    }

    /**
     * A deleted note's files: unlinked from it, and each one no other record still uses
     * is deleted with its file on disk - a pasted screenshot is often the very thing
     * that had to go. The same steps as documentsCollectOrphans(), for these ids only
     * (the install-wide sweep could catch a picture saved a moment before its note).
     */
    private static function removeNoteFiles(PDO $conn, int $noteId): void
    {
        $ids = $conn->prepare("SELECT document_id FROM document_links WHERE parent_type = 'ticket_note' AND parent_id = ?");
        $ids->execute([$noteId]);
        $docIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        documentsDetachParent($conn, 'ticket_note', $noteId);
        foreach ($docIds as $docId) {
            try {
                $still = $conn->prepare("SELECT COUNT(*) FROM document_links WHERE document_id = ?");
                $still->execute([$docId]);
                if ((int)$still->fetchColumn() > 0) continue;   // also on another record: it stays there
                $d = $conn->prepare("SELECT storage_key FROM documents WHERE id = ? AND deleted_datetime IS NULL");
                $d->execute([$docId]);
                $key = $d->fetchColumn();
                if ($key === false) continue;
                $conn->prepare("UPDATE documents SET deleted_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$docId]);
                if (!function_exists('searchUnindexDocument')) @include_once __DIR__ . '/search/documents_index.php';
                if (function_exists('searchUnindexDocument')) searchUnindexDocument($conn, $docId);
                $key = (string)$key;
                if ($key !== '') {
                    $chk = $conn->prepare("SELECT COUNT(*) FROM documents WHERE storage_key = ? AND deleted_datetime IS NULL");
                    $chk->execute([$key]);
                    if ((int)$chk->fetchColumn() === 0) {
                        $path = documentStoragePath($key);
                        if (is_file($path) && !@unlink($path)) error_log("[TicketEntries] could not remove the file of document $docId");
                    }
                }
            } catch (Throwable $e) {
                // The note is already blank and unlinked; a file left behind is logged, not hidden.
                error_log("[TicketEntries] document $docId of deleted note $noteId: " . $e->getMessage());
            }
        }
    }

    /** A deleted reply's attachments (inline pictures too): rows, extracted text, index rows and files. */
    private static function removeReplyFiles(PDO $conn, int $emailId): void
    {
        $st = $conn->prepare("SELECT id, file_path FROM email_attachments WHERE email_id = ?");
        $st->execute([$emailId]);
        $atts = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$atts) return;
        foreach ($atts as $a) {
            $aid = (int)$a['id'];
            try { $conn->prepare("DELETE FROM attachment_text WHERE attachment_id = ?")->execute([$aid]); } catch (Throwable $e) { /* no table before Database Verification */ }
            if (searchCorpusReady($conn)) searchCorpusDelete($conn, SEARCH_SOURCE_ATTACHMENT, $aid);
        }
        $conn->prepare("DELETE FROM email_attachments WHERE email_id = ?")->execute([$emailId]);
        // Files last: removing a file cannot be undone, so only once the rows are gone.
        $base = realpath(dirname(__DIR__) . '/tickets/attachments');
        foreach ($atts as $a) {
            $full = $base ? realpath($base . '/' . (string)$a['file_path']) : false;
            // Contained: a stored path never reaches outside the attachments folder.
            if ($full && strpos($full, $base . DIRECTORY_SEPARATOR) === 0 && is_file($full) && !@unlink($full)) {
                error_log("[TicketEntries] could not remove attachment {$a['id']} of deleted reply $emailId");
            }
        }
    }

    /** The ticket's search rows, rebuilt after an edit (best effort - never fails the edit). */
    private static function reindex(PDO $conn, int $ticketId): void
    {
        try {
            require_once __DIR__ . '/search/corpus.php';
            if (!searchCorpusReady($conn)) return;
            require_once __DIR__ . '/search/indexer.php';
            searchIndexTicket($conn, $ticketId);
        } catch (Throwable $e) {
            error_log('[TicketEntries] re-index of ticket ' . $ticketId . ': ' . $e->getMessage());
        }
    }
}
