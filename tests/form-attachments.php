<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Files on a form - the File question (#625, includes/form_files.php).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/form-attachments.php
 *
 * The question's settings (cleaned, defaults dropped, a bad kind refused); over HTTP, a
 * portal requester and an analyst submitting with files (multipart): the files stored as
 * the submission's documents, the answer the document ids, a raised ticket's first message
 * carrying copies, a task (Create a task) carrying the documents; refused - too many files,
 * a kind the question does not take, a required File question left empty, a document id
 * that was not sent with this form (a crafted post) - with nothing left behind; the answer
 * in words is the file names; no files and a plain JSON post work exactly as before.
 * ZZ forms, submissions, tickets, tasks and files; all removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/forms.php';
require_once 'includes/form_files.php';
require_once 'includes/catalogue_approvals.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
$tag = 'ZZ625' . bin2hex(random_bytes(3));
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
$made = ['forms' => [], 'sessions' => [], 'tmp' => []];
try {
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $user  = $conn->query("SELECT id, email FROM users WHERE is_active = 1 AND email IS NOT NULL ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    echo "\nThe question's settings\n";
    $clean = new ReflectionMethod('FormsService', 'validateFieldConfig');
    $clean->setAccessible(true);
    $cfg = $clean->invoke(null, ['file_max' => 3, 'file_types' => 'pdf', 'file_max_mb' => 5, 'file_copy' => false], 0, [['label' => 'x']], [], 'file');
    check('kept: several files, PDF only, 5 MB, not copied', $cfg === ['file_max' => 3, 'file_types' => 'pdf', 'file_max_mb' => 5, 'file_copy' => false], json_encode($cfg));
    $cfg = $clean->invoke(null, ['file_max' => 1, 'file_types' => 'any', 'file_max_mb' => 0, 'file_copy' => true], 0, [['label' => 'x']], [], 'file');
    check('the defaults are not written down', $cfg === [] || $cfg === null, json_encode($cfg));
    $err = '';
    try { $clean->invoke(null, ['file_types' => 'php'], 0, [['label' => 'x']], [], 'file'); } catch (ServiceError $e) { $err = $e->errorCode; }
    check('an unknown kind is refused', $err === 'invalid_field');
    $cfg = $clean->invoke(null, ['file_max' => 3], 0, [['label' => 'x']], [], 'text');
    check('dropped from any other type', empty($cfg['file_max']), json_encode($cfg));

    // A form: a File question (2 files, PDF and pictures? - documents), a required one, and a
    // "when submitted" list that raises a ticket and a task.
    $act = [['type' => 'create_ticket', 'args' => ['subject' => "$tag ticket"]], ['type' => 'create_task', 'args' => ['title' => "$tag task"]]];
    $conn->prepare("INSERT INTO forms (title, description, is_active, is_portal_visible, created_by, submission_actions) VALUES (?, '', 1, 1, ?, ?)")
         ->execute(["$tag Laptop request", $admin, json_encode(['submitted' => $act])]);
    $form = $made['forms'][] = (int)$conn->lastInsertId();
    $field = function (string $label, string $type, int $req, array $cfg, int $order) use ($conn, $form): int {
        $conn->prepare("INSERT INTO form_fields (form_id, field_type, label, is_required, sort_order, config) VALUES (?, ?, ?, ?, ?, ?)")
             ->execute([$form, $type, $label, $req, $order, $cfg ? json_encode($cfg) : null]);
        return (int)$conn->lastInsertId();
    };
    $fName  = $field('Your name', 'text', 1, [], 1);
    $fQuote = $field('The quote', 'file', 0, ['file_max' => 2, 'file_types' => 'documents'], 2);
    $fPhoto = $field('A photo', 'file', 0, ['file_types' => 'images', 'file_copy' => false], 3);

    // Files to send.
    $tmp = sys_get_temp_dir() . "/$tag";
    @mkdir($tmp, 0775, true);
    $made['tmp'][] = $tmp;
    file_put_contents("$tmp/quote.pdf", "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    file_put_contents("$tmp/spec.txt", "$tag equipment specification");
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    file_put_contents("$tmp/photo.png", $png);
    file_put_contents("$tmp/run.php", "<?php echo 1;");

    $sid = 'zz625' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents($made['sessions'][] = "$sessDir/sess_$sid", 'ss_user_id|i:' . (int)$user['id'] . ';ss_user_name|s:2:"zz";ss_user_email|s:' . strlen((string)$user['email']) . ':"' . $user['email'] . '";csrf_token|s:64:"' . $csrf . '";');
    $asid = 'zz625a' . bin2hex(random_bytes(6));
    file_put_contents($made['sessions'][] = "$sessDir/sess_$asid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
    $post = function (string $path, string $sess, array $payload, array $files, bool $multipart = true) use ($base, $csrf): array {
        $ch = curl_init("$base/$path");
        $h = ['X-CSRF-Token: ' . $csrf];
        if ($multipart) {
            $body = ['payload' => json_encode($payload)];
            foreach ($files as $fid => $list) foreach ($list as $i => $p) $body["files[$fid][$i]"] = new CURLFile($p, '', basename($p));
        } else {
            $body = json_encode($payload); $h[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
                                CURLOPT_COOKIE => "PHPSESSID=$sess", CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
        $raw = (string)curl_exec($ch);
        return json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)];
    };
    $docCount = fn() => (int)$conn->query("SELECT COUNT(*) FROM documents WHERE original_name IN ('quote.pdf','spec.txt','photo.png','run.php') AND created_datetime > UTC_TIMESTAMP() - INTERVAL 1 HOUR")->fetchColumn();
    $before = $docCount();

    echo "\nThe portal: a request with files\n";
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']],
               [$fQuote => ["$tmp/quote.pdf", "$tmp/spec.txt"], $fPhoto => ["$tmp/photo.png"]]);
    $sub = (int)($j['submission_id'] ?? 0);
    check('submitted', !empty($j['success']) && $sub > 0, json_encode($j));
    $ans = $conn->query("SELECT field_id, field_value FROM form_submission_data WHERE submission_id = $sub")->fetchAll(PDO::FETCH_KEY_PAIR);
    $quoteDocs = formFileDocs($conn, $ans[$fQuote] ?? null, $sub);
    check('the quote answer is its two files, linked to the submission', array_column($quoteDocs, 'name') === ['quote.pdf', 'spec.txt'], json_encode($quoteDocs));
    check('the answer in words is the file names', catalogueAnswerText($ans[$fQuote] ?? null, 'file', ['submission_id' => $sub]) === 'quote.pdf, spec.txt');
    $tid = (int)$conn->query("SELECT ticket_id FROM form_submissions WHERE id = $sub")->fetchColumn();
    $atts = $tid ? $conn->query("SELECT a.filename, a.file_path FROM email_attachments a JOIN emails e ON e.id = a.email_id WHERE e.ticket_id = $tid AND e.is_initial = 1 ORDER BY a.id")->fetchAll(PDO::FETCH_ASSOC) : [];
    check('the raised ticket\'s first message carries the quote files', array_column($atts, 'filename') === ['quote.pdf', 'spec.txt'], "ticket $tid " . json_encode($atts));
    check('... not the photo, whose question says not to copy', !in_array('photo.png', array_column($atts, 'filename'), true));
    $okFiles = true;
    foreach ($atts as $a) if (!is_file("tickets/attachments/{$a['file_path']}")) $okFiles = false;
    check('... and the copies are on disk', $atts && $okFiles);
    $task = (int)$conn->query("SELECT id FROM tasks WHERE source_submission_id = $sub ORDER BY id LIMIT 1")->fetchColumn();
    $tdocs = $task ? (int)$conn->query("SELECT COUNT(*) FROM document_links WHERE parent_type = 'task' AND parent_id = $task")->fetchColumn() : -1;
    check('the task made from it has the two quote files as documents', $tdocs === 2, "task $task docs $tdocs");

    echo "\nRefused - and nothing left behind\n";
    $n0 = $docCount();
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']], [$fQuote => ["$tmp/quote.pdf", "$tmp/spec.txt", "$tmp/quote.pdf"]]);
    check('three files where two are allowed', empty($j['success']) && strpos((string)($j['error'] ?? ''), 'at most 2') !== false, json_encode($j));
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']], [$fPhoto => ["$tmp/quote.pdf"]]);
    check('a PDF for a pictures-only question', empty($j['success']), json_encode($j));
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']], [$fQuote => ["$tmp/run.php"]]);
    check('a PHP file', empty($j['success']), json_encode($j));
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => '']], [$fQuote => ["$tmp/quote.pdf"]]);
    check('a file sent with a required answer missing', empty($j['success']), json_encode($j));
    check('... none of them left a stored file', $docCount() === $n0, $docCount() . " vs $n0");
    $someDoc = (int)$conn->query("SELECT id FROM documents WHERE deleted_datetime IS NULL ORDER BY id LIMIT 1")->fetchColumn();
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam', $fQuote => json_encode([$someDoc])]], [], false);
    check("a crafted post naming another document's id", empty($j['success']) && strpos((string)($j['error'] ?? ''), 'not sent with this form') !== false, json_encode($j));
    $conn->prepare("UPDATE form_fields SET is_required = 1 WHERE id = ?")->execute([$fPhoto]);
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']], [], false);
    check('a required File question left empty', empty($j['success']) && strpos((string)($j['error'] ?? ''), 'is required') !== false, json_encode($j));
    $conn->prepare("UPDATE form_fields SET is_required = 0 WHERE id = ?")->execute([$fPhoto]);

    echo "\nAs before\n";
    $j = $post('api/self-service/submit_catalogue_form.php', $sid, ['form_id' => $form, 'data' => [$fName => 'Sam']], [], false);
    check('no files, a plain JSON post: submitted as always', !empty($j['success']), json_encode($j));
    $j = $post('api/forms/submit_form.php', $asid, ['form_id' => $form, 'data' => [$fName => 'Ana']], [$fQuote => ["$tmp/spec.txt"]]);
    $asub = (int)($j['submission_id'] ?? 0);
    check('an analyst filling it in attaches a file too', !empty($j['success']) && array_column(formFileDocs($conn, $conn->query("SELECT field_value FROM form_submission_data WHERE submission_id = $asub AND field_id = $fQuote")->fetchColumn() ?: null, $asub), 'name') === ['spec.txt'], json_encode($j));
} finally {
    foreach ($made['forms'] as $f) {
        $subs = $conn->query("SELECT id, ticket_id FROM form_submissions WHERE form_id = " . (int)$f)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($subs as $s) {
            $sid2 = (int)$s['id'];
            $docs = $conn->query("SELECT document_id FROM document_links WHERE parent_type = 'form_submission' AND parent_id = $sid2")->fetchAll(PDO::FETCH_COLUMN);
            if ($docs) formFilesDiscard($conn, [$docs]);
            foreach ($conn->query("SELECT id FROM tasks WHERE source_submission_id = $sid2")->fetchAll(PDO::FETCH_COLUMN) as $t) {
                $t = (int)$t;
                $conn->exec("DELETE FROM document_links WHERE parent_type = 'task' AND parent_id = $t");
                foreach (['task_history', 'task_comments', 'notifications'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE task_id = $t"); } catch (Throwable $e) {} }
                try { $conn->exec("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = $t"); } catch (Throwable $e) {}
                $conn->exec("DELETE FROM tasks WHERE id = $t");
            }
            if (!empty($s['ticket_id'])) {
                $t = (int)$s['ticket_id'];
                foreach ($conn->query("SELECT a.file_path FROM email_attachments a JOIN emails e ON e.id = a.email_id WHERE e.ticket_id = $t")->fetchAll(PDO::FETCH_COLUMN) as $fp) @unlink("tickets/attachments/$fp");
                @rmdir("tickets/attachments/form-$sid2");
                $conn->exec("UPDATE form_submissions SET ticket_id = NULL WHERE ticket_id = $t");
                $tables = $conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME NOT IN ('tickets','form_submissions')")->fetchAll(PDO::FETCH_COLUMN);
                $conn->exec("DELETE FROM email_attachments WHERE email_id IN (SELECT id FROM emails WHERE ticket_id = $t)");
                foreach ($tables as $tbl) { try { $conn->exec("DELETE FROM `$tbl` WHERE ticket_id = $t"); } catch (Throwable $e) {} }
                $conn->exec("DELETE FROM tickets WHERE id = $t");
            }
            foreach (['form_submission_data', 'catalogue_approval_steps', 'form_submission_history'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE submission_id = $sid2"); } catch (Throwable $e) {} }
            $conn->exec("DELETE FROM form_submissions WHERE id = $sid2");
        }
        $conn->exec("DELETE FROM form_fields WHERE form_id = " . (int)$f);
        $conn->exec("DELETE FROM forms WHERE id = " . (int)$f);
    }
    foreach ($made['sessions'] as $f) @unlink($f);
    foreach ($made['tmp'] as $d) { foreach (glob("$d/*") ?: [] as $x) @unlink($x); @rmdir($d); }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM forms WHERE title LIKE '$tag%') + (SELECT COUNT(*) FROM tasks WHERE title LIKE '$tag%') + (SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%')")->fetchColumn();
    check('everything it made is gone again', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
