<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Editing and deleting a ticket's notes and sent replies (#626).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/ticket-entries.php
 *
 * Who may: nobody without a grant, "own" for the entries they wrote only (never another's or
 * the System's), "any" for everyone's, an administrator always, Read only access never. Edit:
 * the text changes, the entry is marked with who and when, the history line keeps NO earlier
 * wording, a reply's HTML is cleaned. Delete: the text blanked, a note's file deleted from disk,
 * a reply's attachments gone, the search rows gone, a second delete refused. Only OUTBOUND
 * messages. Then over HTTP: the screens' can_change and marks, the stored text for the edit box,
 * the portal not showing a deleted shared note or reply, and the REST PATCH / DELETE routes.
 * ZZ analysts, roles, tickets, files and keys - all removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/tickets.php';
require_once 'includes/documents.php';
require_once 'includes/ticket_entries.php';
require_once 'includes/search/corpus.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!TicketEntries::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
/** The ServiceError code a call throws, or 'ok'. */
function codeOf(callable $f): string
{
    try { $f(); return 'ok'; } catch (ServiceError $e) { return $e->kind; }
}

$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
$tag = 'ZZ626' . bin2hex(random_bytes(3));
$made = ['analysts' => [], 'roles' => [], 'tickets' => [], 'emails' => [], 'docs' => [], 'files' => [], 'sessions' => [], 'keys' => []];
try {
    $admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $tenant = getDefaultTenantId($conn);
    $user   = (int)$conn->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();

    // Every analyst made BEFORE the first check: capabilities and module levels are cached per process.
    $analyst = function (string $name, array $caps, string $module = 'tickets') use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules) VALUES (?, 'x', ?, ?, 1, 0, 0)")
             ->execute(["$tag$name", "$tag $name", "$tag.$name@example.invalid"]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, ?, 'full')")->execute([$id, $module]);
        if ($caps) {
            $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["$tag $name"]);
            $role = $made['roles'][] = (int)$conn->lastInsertId();
            foreach ($caps as $c) $conn->prepare("INSERT INTO rbac_role_capabilities (role_id, capability_key) VALUES (?, ?)")->execute([$role, $c]);
            $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$id, $role]);
        }
        return $id;
    };
    $own  = $analyst('own', ['tickets.entries_own']);
    $any  = $analyst('any', ['tickets.entries_any']);
    $none = $analyst('none', []);
    $ro   = $analyst('ro', ['tickets.entries_any'], 'tasks');   // the role, but no Tickets access
    $cx = fn(int $id) => new ActorContext($id, null, 'ui', 'en', 'ZZ');

    echo "\nWho may\n";
    $r = fn(int $id) => TicketEntries::rights($conn, $id);
    check('nobody without a grant', $r($none) === ['own' => false, 'any' => false], json_encode($r($none)));
    check('"own" is own only', $r($own) === ['own' => true, 'any' => false], json_encode($r($own)));
    check('"any" is both', $r($any) === ['own' => true, 'any' => true]);
    check('an administrator always', $r($admin) === ['own' => true, 'any' => true]);
    check('no Tickets access: nothing, whatever the role', $r($ro) === ['own' => false, 'any' => false], json_encode($r($ro)));

    $t1 = $made['tickets'][] = TicketsService::createTicket($conn, $cx($admin), $tenant, ['subject' => "$tag main", 'user_id' => $user], null, 'ZZ test');
    $t2 = $made['tickets'][] = TicketsService::createTicket($conn, $cx($admin), $tenant, ['subject' => "$tag other", 'user_id' => $user], null, 'ZZ test');
    $nOwn  = TicketsService::createNote($conn, $cx($own), $t1, ['text' => "$tag mine", 'is_internal' => true]);
    $nNone = TicketsService::createNote($conn, $cx($none), $t1, ['text' => "$tag theirs secret-password-626", 'is_internal' => false]);
    $conn->prepare("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal, created_datetime) VALUES (?, NULL, ?, 1, UTC_TIMESTAMP())")->execute([$t1, "$tag system"]);
    $nSys = (int)$conn->lastInsertId();

    echo "\nEditing a note\n";
    check('no grant: refused on their own note', codeOf(fn() => TicketEntries::edit($conn, $cx($none), $t1, 'note', $nNone, 'x')) === 'forbidden');
    check('"own": their own note changes', codeOf(fn() => TicketEntries::edit($conn, $cx($own), $t1, 'note', $nOwn, "$tag mine, corrected")) === 'ok');
    $row = $conn->query("SELECT note_text, edited_datetime, edited_by_analyst_id FROM ticket_notes WHERE id = $nOwn")->fetch(PDO::FETCH_ASSOC);
    check('... with the new text, who and when', $row['note_text'] === "$tag mine, corrected" && $row['edited_datetime'] !== null && (int)$row['edited_by_analyst_id'] === $own, json_encode($row));
    $aud = $conn->query("SELECT field_name, old_value, new_value FROM ticket_audit WHERE ticket_id = $t1 AND field_name = 'Note edited'")->fetchAll(PDO::FETCH_ASSOC);
    check('the history says a note was edited and keeps NO earlier wording', count($aud) === 1 && !array_filter($aud[0], fn($v, $k) => $k !== 'field_name' && $v !== null, ARRAY_FILTER_USE_BOTH), json_encode($aud));
    check('"own": refused on another analyst\'s note', codeOf(fn() => TicketEntries::edit($conn, $cx($own), $t1, 'note', $nNone, 'x')) === 'forbidden');
    check('"own": refused on the System\'s note', codeOf(fn() => TicketEntries::edit($conn, $cx($own), $t1, 'note', $nSys, 'x')) === 'forbidden');
    check('"any": another analyst\'s note', codeOf(fn() => TicketEntries::edit($conn, $cx($any), $t1, 'note', $nSys, "$tag system, corrected")) === 'ok');
    check('no Tickets access: refused (not found - the ticket is not theirs to see)', in_array(codeOf(fn() => TicketEntries::edit($conn, $cx($ro), $t1, 'note', $nSys, 'x')), ['forbidden', 'not_found'], true));
    check('empty text: refused', codeOf(fn() => TicketEntries::edit($conn, $cx($any), $t1, 'note', $nSys, "   ")) === 'validation');
    check('a note named under the wrong ticket: not found', codeOf(fn() => TicketEntries::edit($conn, $cx($any), $t2, 'note', $nSys, 'x')) === 'not_found');

    echo "\nDeleting a note\n";
    // The note's file, in document storage, and its search row.
    $key = "zz626/$tag.png";
    @mkdir(dirname(documentStoragePath($key)), 0775, true);
    file_put_contents($made['files'][] = $path = documentStoragePath($key), "$tag picture");
    $conn->prepare("INSERT INTO documents (kind, title, original_name, mime_type, size_bytes, storage_key) VALUES ('file', ?, 'shot.png', 'image/png', 10, ?)")->execute(["$tag shot", $key]);
    $doc = $made['docs'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'ticket_note', ?)")->execute([$doc, $nNone]);
    $corpus = searchCorpusReady($conn);
    if ($corpus) { require_once 'includes/search/indexer.php'; searchIndexTicket($conn, $t1); }
    $inIndex = fn(string $type, int $id) => (int)$conn->query("SELECT COUNT(*) FROM search_documents WHERE source_type = " . $conn->quote($type) . " AND source_id = $id")->fetchColumn();
    check('"any": deletes another analyst\'s note', codeOf(fn() => TicketEntries::delete($conn, $cx($any), $t1, 'note', $nNone)) === 'ok');
    $row = $conn->query("SELECT note_text, deleted_datetime, deleted_by_analyst_id FROM ticket_notes WHERE id = $nNone")->fetch(PDO::FETCH_ASSOC);
    check('... the row stays, its text gone, with who and when', $row && $row['note_text'] === '' && $row['deleted_datetime'] !== null && (int)$row['deleted_by_analyst_id'] === $any, json_encode($row));
    $d = $conn->query("SELECT deleted_datetime FROM documents WHERE id = $doc")->fetchColumn();
    $links = (int)$conn->query("SELECT COUNT(*) FROM document_links WHERE document_id = $doc")->fetchColumn();
    check('... its picture unlinked, deleted, and its file gone from disk', $links === 0 && $d !== null && !is_file($path), "links=$links deleted=" . var_export($d, true) . ' file=' . var_export(is_file($path), true));
    if ($corpus) check('... and out of search (a re-index alone would leave it: a blank note is skipped)', $inIndex(SEARCH_SOURCE_NOTE, $nNone) === 0);
    check('the history says a note was deleted', (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $t1 AND field_name = 'Note deleted' AND old_value IS NULL")->fetchColumn() === 1);
    check('deleting it again: not found', codeOf(fn() => TicketEntries::delete($conn, $cx($any), $t1, 'note', $nNone)) === 'not_found');
    check('editing a deleted note: refused', codeOf(fn() => TicketEntries::edit($conn, $cx($any), $t1, 'note', $nNone, 'x')) === 'conflict');

    echo "\nReplies\n";
    $mail = function (int $t, string $dir, ?int $by, string $body) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO emails (ticket_id, subject, direction, received_datetime, body_content, body_type, body_preview, sent_by_analyst_id) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'html', ?, ?)")
             ->execute([$t, "$tag mail", $dir, $body, strip_tags($body), $by]);
        return $made['emails'][] = (int)$conn->lastInsertId();
    };
    $out = $mail($t1, 'Outbound', $own, "<p>$tag sent reply</p>");
    $in  = $mail($t1, 'Inbound', null, "<p>$tag from the requester</p>");
    $dir = "tickets/attachments/$tag";
    @mkdir($dir, 0775, true);
    file_put_contents($made['files'][] = $attFile = "$dir/sent.bin", "$tag file");
    $conn->prepare("INSERT INTO email_attachments (email_id, filename, content_type, file_path, file_size, is_inline) VALUES (?, 'sent.pdf', 'application/pdf', ?, 9, 0)")->execute([$out, "$tag/sent.bin"]);
    check('a message the requester sent: not an entry anyone here may change', codeOf(fn() => TicketEntries::edit($conn, $cx($admin), $t1, 'reply', $in, 'x')) === 'not_found');
    check('"own": their own sent reply changes', codeOf(fn() => TicketEntries::edit($conn, $cx($own), $t1, 'reply', $out, "<p>$tag corrected</p><script>alert(1)</script><img src=x onerror=alert(2)>")) === 'ok');
    $row = $conn->query("SELECT body_content, body_preview, edited_by_analyst_id FROM emails WHERE id = $out")->fetch(PDO::FETCH_ASSOC);
    check('... its HTML cleaned by the sanitiser', strpos($row['body_content'], "$tag corrected") !== false && stripos($row['body_content'], '<script') === false && stripos($row['body_content'], 'onerror') === false, $row['body_content']);
    check('... its preview follows the text', strpos((string)$row['body_preview'], "$tag corrected") !== false && (int)$row['edited_by_analyst_id'] === $own);
    check('the stored text for the edit box (not the stripped screen copy)', TicketEntries::text($conn, $cx($own), $t1, 'reply', $out)['html'] === true);
    check('"own": deletes their own reply', codeOf(fn() => TicketEntries::delete($conn, $cx($own), $t1, 'reply', $out)) === 'ok');
    $row = $conn->query("SELECT body_content, body_preview, deleted_datetime FROM emails WHERE id = $out")->fetch(PDO::FETCH_ASSOC);
    $atts = (int)$conn->query("SELECT COUNT(*) FROM email_attachments WHERE email_id = $out")->fetchColumn();
    check('... its text gone, its attachment rows and file gone', $row['body_content'] === '' && $row['body_preview'] === '' && $row['deleted_datetime'] !== null && $atts === 0 && !is_file($attFile),
          json_encode($row) . " atts=$atts file=" . var_export(is_file($attFile), true));
    if ($corpus) check('... and out of search', $inIndex(SEARCH_SOURCE_EMAIL, $out) === 0);

    echo "\nThe screens (HTTP)\n";
    $sess = function (string $data) use ($sessDir, &$made): array {
        $sid = 'zz626' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
        file_put_contents($made['sessions'][] = "$sessDir/sess_$sid", $data . 'csrf_token|s:64:"' . $csrf . '";');
        return [$sid, $csrf];
    };
    $http = function (string $path, array $s, ?array $post = null) use ($base): array {
        $ch = curl_init("$base/$path");
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID={$s[0]}", CURLOPT_TIMEOUT => 60];
        if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $s[1]]];
        curl_setopt_array($ch, $o);
        $body = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($body, true) ?: ['raw' => substr($body, 0, 300)]];
    };
    $asOwn  = $sess('analyst_id|i:' . $own . ';analyst_name|s:2:"zz";is_admin|i:0;');
    $asNone = $sess('analyst_id|i:' . $none . ';analyst_name|s:2:"zz";is_admin|i:0;');
    [, $j] = $http("api/tickets/get_notes.php?ticket_id=$t1", $asOwn);
    $by = [];
    foreach ($j['notes'] ?? [] as $n) $by[(int)$n['id']] = $n;
    check('Notes: Edit offered on their own note, not on others', !empty($by[$nOwn]['can_change']) && empty($by[$nSys]['can_change']), json_encode(array_map(fn($n) => $n['can_change'] ?? null, $by)));
    check('... their edited note says who edited it', ($by[$nOwn]['edited_by'] ?? '') === "$tag own" && !empty($by[$nOwn]['edited_at']));
    check('... the deleted note stays, blank, with who deleted it', isset($by[$nNone]) && $by[$nNone]['note_text'] === '' && ($by[$nNone]['deleted_by'] ?? '') === "$tag any" && empty($by[$nNone]['can_change']));
    [, $j] = $http("api/tickets/get_ticket_thread.php?ticket_id=$t1", $asOwn);
    $byE = [];
    foreach ($j['emails'] ?? [] as $e) $byE[(int)$e['id']] = $e;
    check('Conversation: the deleted reply is marked, nothing offered on the requester\'s message', !empty($byE[$out]['deleted_at']) && empty($byE[$out]['can_change']) && empty($byE[$in]['can_change']) && !array_key_exists('sent_by_analyst_id', $byE[$in] ?? ['sent_by_analyst_id' => 1]), json_encode($byE));
    [$code, $j] = $http('api/tickets/ticket_entry.php', $asOwn, ['action' => 'get', 'ticket_id' => $t1, 'kind' => 'note', 'id' => $nOwn]);
    check('the edit box gets the stored text', $code === 200 && ($j['text'] ?? '') === "$tag mine, corrected", json_encode($j));
    check('the editor receives the existing visibility', ($j['is_internal'] ?? null) === true);

    $literal = "```sh\nprintf '[image:new-1] [image:42]'\n```";
    $changed = $http('api/tickets/ticket_entry.php', $asOwn, [
        'action' => 'edit', 'ticket_id' => $t1, 'kind' => 'note', 'id' => $nOwn, 'text' => $literal,
    ]);
    check('a code sample needs no picture upload', !empty($changed[1]['success'])
        && TicketEntries::text($conn, $cx($own), $t1, 'note', $nOwn)['text'] === $literal);
    check('only real picture markers change in storage or mail',
        noteImagesRewriteMarkers("$literal\n[image:new-1]", ['new-1' => 72]) === "$literal\n[image:72]"
        && noteImagesPlainText("$literal\n[image:72]") === "$literal\n[image]");
    TicketEntries::edit($conn, $cx($own), $t1, 'note', $nOwn, "$tag mine, corrected");

    // Use real multipart uploads. Even a rejected upload must leave the note
    // and its documents untouched. Register any files we create before checks.
    $png = $made['files'][] = tempnam(sys_get_temp_dir(), 'zz_note_');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    $picture = function (array $session, string $key) use ($base, $tag, $t1, $nOwn, $png): array {
        $ch = curl_init("$base/api/tickets/ticket_entry.php");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIE => "PHPSESSID={$session[0]}",
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $session[1]],
            CURLOPT_POSTFIELDS => [
                'action' => 'edit', 'kind' => 'note', 'ticket_id' => $t1, 'id' => $nOwn,
                'text' => "$tag with [image:new-1]", 'is_internal' => '0',
                'image_keys[0]' => $key, 'images[0]' => new CURLFile($png, 'image/png', "$tag.png"),
            ],
        ]);
        $out = json_decode((string)curl_exec($ch), true);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $out];
    };
    [$code] = $picture($asNone, 'new-1');
    check('a pasted picture cannot bypass the edit grant', $code === 403);
    [, $bad] = $picture($asOwn, 'new-2');
    $getNote = $conn->prepare("SELECT note_text, is_internal FROM ticket_notes WHERE id = ?");
    $getNote->execute([$nOwn]);
    check('mismatched picture rejected without overwriting text', empty($bad['success']) && $getNote->fetchColumn() === "$tag mine, corrected");
    [, $edited] = $picture($asOwn, 'new-1');
    $getNote->execute([$nOwn]);
    $savedNote = $getNote->fetch(PDO::FETCH_ASSOC);
    $links = $conn->prepare("SELECT d.id, d.storage_key FROM documents d JOIN document_links dl ON dl.document_id = d.id
                             WHERE dl.parent_type = 'ticket_note' AND dl.parent_id = ? AND d.uploaded_by_id = ?");
    $links->execute([$nOwn, $own]);
    $attached = $links->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($attached as $picId => $storageKey) {
        $made['docs'][] = (int)$picId;
        $made['files'][] = documentStoragePath($storageKey);
    }
    $picId = (int)array_key_first($attached);
    check('one picture stored on the same note, visibility unchanged', !empty($edited['success']) && count($attached) === 1
        && $savedNote['note_text'] === "$tag with [image:$picId]" && (int)$savedNote['is_internal'] === 1, json_encode($edited));
    [, $reopen] = $http('api/tickets/ticket_entry.php', $asOwn, ['action' => 'get', 'ticket_id' => $t1, 'kind' => 'note', 'id' => $nOwn]);
    check('reopening returns the saved image marker', $picId > 0 && ($reopen['text'] ?? '') === "$tag with [image:$picId]");
    TicketEntries::edit($conn, $cx($own), $t1, 'note', $nOwn, "$tag mine, corrected");
    $links->execute([$nOwn, $own]);
    check('removing an inline image leaves the file attached', $picId > 0 && (int)$links->fetchColumn() === $picId && is_file(documentStoragePath($attached[$picId])));

    $history = $conn->prepare("SELECT detail_json FROM ticket_audit WHERE ticket_id = ? AND field_name = 'Note edited' ORDER BY id DESC LIMIT 1");
    $history->execute([$t1]);
    $detail = json_decode((string)$history->fetchColumn(), true);
    check('history records removal from the text without the old wording', ($detail['pictures_unembedded'] ?? []) === [$picId]);

    $ch = curl_init("$base/api/documents/save.php");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIE => "PHPSESSID={$asOwn[0]}",
        CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $asOwn[1]],
        CURLOPT_POSTFIELDS => [
            'parent_type' => 'ticket_note', 'parent_id' => $nOwn,
            'document' => new CURLFile($png, 'image/png', "$tag-file.png"),
        ],
    ]);
    $uploaded = json_decode((string)curl_exec($ch), true);
    $links->execute([$nOwn, $own]);
    $files = array_diff_key($links->fetchAll(PDO::FETCH_KEY_PAIR), $attached);
    foreach ($files as $fileId => $storageKey) {
        $made['docs'][] = (int)$fileId;
        $made['files'][] = documentStoragePath($storageKey);
    }
    $history->execute([$t1]);
    $detail = json_decode((string)$history->fetchColumn(), true);
    check('ordinary attachment is recorded after an edit', !empty($uploaded['success']) && count($files) === 1
        && ($detail['attachment_id'] ?? 0) === (int)array_key_first($files) && ($detail['note_id'] ?? 0) === $nOwn, json_encode($uploaded));


    [$code, $j] = $http('api/tickets/ticket_entry.php', $asNone, ['action' => 'delete', 'ticket_id' => $t1, 'kind' => 'note', 'id' => $nOwn]);
    check('no grant over HTTP: 403, and the note is still there', $code === 403 && $conn->query("SELECT deleted_datetime FROM ticket_notes WHERE id = $nOwn")->fetchColumn() === null, "$code " . json_encode($j));

    // The portal: a deleted shared note and a deleted reply are not shown at all.
    $nShared = TicketsService::createNote($conn, $cx($admin), $t1, ['text' => "$tag shared still", 'is_internal' => false]);
    $u = $conn->query("SELECT id, email FROM users WHERE id = $user")->fetch(PDO::FETCH_ASSOC);
    $asUser = $sess('ss_user_id|i:' . $user . ';ss_user_name|s:2:"zz";ss_user_email|s:' . strlen((string)$u['email']) . ':"' . $u['email'] . '";');
    [, $j] = $http("api/self-service/get_ticket_detail.php?ticket_id=$t1", $asUser);
    $raw = json_encode($j);
    check('Portal: a live shared note still shows', strpos($raw, "$tag shared still") !== false, substr($raw, 0, 300));
    $ids = array_map(fn($n) => (int)$n['id'], $j['notes'] ?? $j['ticket']['notes'] ?? []);
    $thread = array_map(fn($m) => (int)$m['id'], $j['thread'] ?? $j['ticket']['thread'] ?? []);
    check('... the deleted shared note is not shown', !in_array($nNone, $ids, true) && strpos($raw, 'secret-password-626') === false, json_encode($ids));
    check('... nor the deleted reply', !in_array($out, $thread, true) && in_array($in, $thread, true), json_encode($thread));

    echo "\nREST\n";
    $mkKey = function (int $who, array $perms) use ($conn, &$made, $tag): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
             ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $who, json_encode($perms)]);
        $made['keys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $rest = function (string $method, string $path, string $key, ?array $body = null) use ($base): array {
        $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
                                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
                                CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: []];
    };
    $kNone = $mkKey($none, ['ticket_notes' => ['read', 'update', 'delete'], 'tickets' => ['read']]);
    $kAny  = $mkKey($any, ['ticket_notes' => ['read', 'update', 'delete'], 'tickets' => ['read']]);
    $kRead = $mkKey($any, ['ticket_notes' => ['read'], 'tickets' => ['read']]);
    [$c] = $rest('PATCH', "/tickets/$t1/notes/$nShared", $kRead, ['text' => 'x']);
    check('PATCH without ticket_notes.update: 403', $c === 403, (string)$c);
    [$c] = $rest('PATCH', "/tickets/$t1/notes/$nShared", $kNone, ['text' => 'x']);
    check('PATCH by a key whose analyst has no Tickets permission: 403', $c === 403, (string)$c);
    [$c, $j] = $rest('PATCH', "/tickets/$t1/notes/$nShared", $kAny, ['text' => "$tag via REST"]);
    check('PATCH: changed', $c === 200 && !empty($j['data']['edited_at']), "$c " . json_encode($j));
    [$c, $j] = $rest('DELETE', "/tickets/$t1/notes/$nShared", $kAny);
    check('DELETE: deleted', $c === 200 && !empty($j['data']['deleted']), "$c " . json_encode($j));
    [$c, $j] = $rest('GET', "/tickets/$t1/notes", $kAny);
    $byR = [];
    foreach ($j['data'] ?? [] as $n) $byR[(int)$n['id']] = $n;
    check('GET notes carries the marks', ($byR[$nShared]['deleted_by'] ?? '') === "$tag any" && ($byR[$nShared]['text'] ?? 'x') === '' && !empty($byR[$nOwn]['edited_at']), json_encode($byR[$nShared] ?? null));
} finally {
    $in = fn(array $a) => $a ? implode(',', array_map('intval', $a)) : '0';
    $conn->exec("DELETE FROM api_keys WHERE id IN (" . $in($made['keys']) . ")");
    if ($made['emails']) {
        $conn->exec("DELETE FROM email_attachments WHERE email_id IN (" . $in($made['emails']) . ")");
        $conn->exec("DELETE FROM emails WHERE id IN (" . $in($made['emails']) . ")");
    }
    require_once 'includes/search/documents_index.php';
    foreach ($made['docs'] as $documentId) searchUnindexDocument($conn, $documentId);
    if ($made['docs']) { $conn->exec("DELETE FROM document_links WHERE document_id IN (" . $in($made['docs']) . ")"); $conn->exec("DELETE FROM documents WHERE id IN (" . $in($made['docs']) . ")"); }
    $tickets = array_values(array_filter(array_map('intval', $made['tickets'])));
    if ($tickets) {
        $tin = implode(',', $tickets);
        $conn->exec("DELETE FROM document_links WHERE parent_type = 'ticket_note' AND parent_id IN (SELECT id FROM ticket_notes WHERE ticket_id IN ($tin))");
        $tables = $conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME <> 'tickets'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) { try { $conn->exec("DELETE FROM `$tbl` WHERE ticket_id IN ($tin)"); } catch (Throwable $x) {} }
        $conn->exec("DELETE FROM tickets WHERE id IN ($tin)");
    }
    $conn->exec("DELETE FROM rbac_analyst_roles WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM rbac_role_capabilities WHERE role_id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM rbac_roles WHERE id IN (" . $in($made['roles']) . ")");
    $conn->exec("DELETE FROM analyst_modules WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    foreach (['notifications' => 'analyst_id', 'ticket_audit' => 'analyst_id'] as $tbl => $col) { try { $conn->exec("DELETE FROM $tbl WHERE $col IN (" . $in($made['analysts']) . ")"); } catch (Throwable $x) {} }
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    foreach ($made['files'] as $f) @unlink($f);
    foreach ($made['sessions'] as $f) @unlink($f);
    @rmdir("tickets/attachments/$tag");
    @rmdir(dirname(documentStoragePath('zz626/x')));
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%') + (SELECT COUNT(*) FROM rbac_roles WHERE name LIKE '$tag%')")->fetchColumn();
    check('everything it made is gone again', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
