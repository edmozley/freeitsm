<?php
/**
 * Files on a form: the File question (#625, discussion #600).
 *
 * The person filling a form in - an analyst, or a requester on the portal - attaches
 * files to a File question. They travel with the submission, and when the request raises
 * a ticket or a task, they are copied there too (a setting on the question, on by default).
 *
 *   formFileConfig($field)                 the question's settings, safe defaults
 *   formFilesFromRequest()                 $_FILES['files'][fieldId][] as fieldId => [file, ...]
 *   formFilesStore(...)                    validate and store them as documents, BEFORE the submission
 *   formFilesLink(...) / formFilesDiscard  after it is saved / when it was refused
 *   formFileDocs() / formFileNames()       a stored answer as its files
 *   formFilesCopyToMessage(...)            onto the raised ticket's first message
 *   formFilesLinkTo(...)                   onto another record (a task) as its documents
 *
 * The answer stored for a File question is a JSON list of document ids. A file is a
 * document (documents + document_links, parent 'form_submission'): stored under a name
 * FreeITSM chooses, with an allow-list and a content check (uploadStoreFile()).
 *
 * TRAP: a question can only NARROW what System -> Security -> Attachments allows, never
 * widen it - the types are intersected with attachmentAllowedTypes(), the size capped at
 * attachmentMaxBytes(). A form must not be a way round the install's own limits.
 *
 * TRAP: the ids in an answer are trusted only when this request stored them
 * (FormsService::submitForm() checks them against $link['file_docs']) - a crafted post
 * naming somebody else's document id must not attach it to a submission.
 */

require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/service_context.php';

/** What a question may narrow its files to. 'any' = whatever the install accepts. */
const FORM_FILE_KINDS = ['any', 'documents', 'pdf', 'images', 'spreadsheets'];
const FORM_FILE_MAX_COUNT = 10;

/**
 * A File question's settings, with today's safest answers as the defaults.
 *
 * @return array{max:int, kinds:string, max_bytes:int, copy:bool}
 */
function formFileConfig(array $field, ?PDO $conn = null): array
{
    $cfg = $field['config'] ?? [];
    if (is_string($cfg)) $cfg = json_decode($cfg, true) ?: [];
    $max = (int)($cfg['file_max'] ?? 1);
    $kinds = (string)($cfg['file_types'] ?? 'any');
    $mb = (int)($cfg['file_max_mb'] ?? 0);
    $limit = attachmentMaxBytes($conn);
    return [
        'max'       => max(1, min(FORM_FILE_MAX_COUNT, $max)),
        'kinds'     => in_array($kinds, FORM_FILE_KINDS, true) ? $kinds : 'any',
        'max_bytes' => $mb > 0 ? min($limit, $mb * 1048576) : $limit,
        'copy'      => !array_key_exists('file_copy', $cfg) || !empty($cfg['file_copy']),
    ];
}

/** The extensions (ext => mimes) a question accepts: its kind, within the install's list. */
function formFileAllowedTypes(PDO $conn, string $kinds): array
{
    $install = attachmentAllowedTypes($conn);
    $want = [
        'any'          => null,
        'documents'    => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf'],
        'pdf'          => ['pdf'],
        'images'       => array_keys(UPLOAD_TYPES_IMAGE),
        'spreadsheets' => ['xls', 'xlsx', 'csv'],
    ][$kinds] ?? null;
    if ($want === null) return $install;
    return array_intersect_key($install, array_flip($want));
}

/**
 * The files a multipart submit carries, by question: fieldId => [one $_FILES entry, ...].
 * The browser sends them as files[<fieldId>][].
 */
function formFilesFromRequest(): array
{
    $out = [];
    $f = $_FILES['files'] ?? null;
    if (!is_array($f) || !isset($f['name']) || !is_array($f['name'])) return [];
    foreach ($f['name'] as $fieldId => $names) {
        if (!ctype_digit((string)$fieldId)) continue;
        foreach ((array)$names as $i => $name) {
            if (($f['error'][$fieldId][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $out[(int)$fieldId][] = [
                'name'     => $name,
                'type'     => $f['type'][$fieldId][$i] ?? '',
                'tmp_name' => $f['tmp_name'][$fieldId][$i] ?? '',
                'error'    => $f['error'][$fieldId][$i] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $f['size'][$fieldId][$i] ?? 0,
            ];
        }
    }
    return $out;
}

/**
 * Validate and store the files of each File question, before the submission exists - so a
 * refused file refuses the whole submit and nothing is half-saved.
 *
 * @param array $fields  the form's live fields, id => row (field_type, label, config)
 * @param array $byField  from formFilesFromRequest()
 * @param ?int $analystId  who uploads (null for a portal requester)
 * @param ?int $tenantId  the company the documents belong to
 * @return array<int,int[]>  fieldId => document ids, in the order given
 * @throws ServiceError validation - a file refused, too many, or not a File question
 */
function formFilesStore(PDO $conn, array $fields, array $byField, ?int $analystId, ?int $tenantId): array
{
    $dir = dirname(__DIR__) . '/uploads/' . DOCUMENT_STORAGE_DIR;
    $stored = [];   // [fieldId, stored-file]
    $out = [];
    try {
        foreach ($byField as $fieldId => $files) {
            $field = $fields[$fieldId] ?? null;
            if (!$field || ($field['field_type'] ?? '') !== 'file') {
                throw new ServiceError('validation', 'invalid_field', "Field {$fieldId} does not take files.");
            }
            $cfg = formFileConfig($field, $conn);
            if (count($files) > $cfg['max']) {
                throw new ServiceError('validation', 'invalid_field',
                    "'{$field['label']}' takes at most {$cfg['max']} " . ($cfg['max'] === 1 ? 'file' : 'files') . '.');
            }
            $allowed = formFileAllowedTypes($conn, $cfg['kinds']);
            foreach ($files as $file) {
                try {
                    $s = uploadStoreFile($file, $dir, $allowed, $cfg['max_bytes']);
                } catch (ServiceError $e) {
                    throw $e;
                } catch (Exception $e) {
                    // uploadStoreFile()'s messages are written for the person uploading.
                    throw new ServiceError('validation', 'invalid_file', "'{$field['label']}': " . $e->getMessage());
                }
                $stored[] = [$fieldId, $s];
            }
        }
        $ins = $conn->prepare(
            "INSERT INTO documents (kind, title, storage_key, original_name, mime_type, size_bytes, content_hash, tenant_id, uploaded_by_id)
             VALUES (?,?,?,?,?,?,?,?,?)"
        );
        foreach ($stored as [$fieldId, $s]) {
            $ins->execute([DOCUMENT_KIND_FILE, mb_substr($s['original_name'], 0, 255), documentStorageKey($s['stored_name']),
                           $s['original_name'], $s['mime'], $s['size'], @hash_file('sha256', $s['path']) ?: null, $tenantId, $analystId]);
            $out[$fieldId][] = (int)$conn->lastInsertId();
        }
        return $out;
    } catch (Throwable $e) {
        formFilesDiscard($conn, $out);
        foreach ($stored as [, $s]) { if (is_file($s['path'])) @unlink($s['path']); }
        throw $e;
    }
}

/** Remove documents stored by formFilesStore() for a submission that was never saved. */
function formFilesDiscard(PDO $conn, array $byField): void
{
    foreach ($byField as $ids) {
        foreach ((array)$ids as $id) {
            try {
                $st = $conn->prepare("SELECT storage_key FROM documents WHERE id = ?");
                $st->execute([(int)$id]);
                $key = (string)$st->fetchColumn();
                $conn->prepare("DELETE FROM document_links WHERE document_id = ?")->execute([(int)$id]);
                $conn->prepare("DELETE FROM documents WHERE id = ?")->execute([(int)$id]);
                if ($key !== '' && is_file(documentStoragePath($key))) @unlink(documentStoragePath($key));
            } catch (Throwable $e) {
                error_log('[formFilesDiscard] ' . $id . ': ' . $e->getMessage());
            }
        }
    }
}

/** The submission is saved: its files become its documents. */
function formFilesLink(PDO $conn, int $submissionId, array $byField, ?int $analystId): void
{
    foreach ($byField as $ids) {
        foreach ((array)$ids as $id) documentInsertLink($conn, (int)$id, 'form_submission', $submissionId, $analystId, true);
    }
}

/**
 * A stored File answer as its files - only documents linked to THIS submission, so an id
 * typed into an answer some other way names nothing.
 *
 * @return array<int,array{id:int,name:string,size:int,mime:string}>
 */
function formFileDocs(PDO $conn, ?string $raw, int $submissionId): array
{
    $ids = array_values(array_filter(array_map('intval', (array)(json_decode((string)$raw, true) ?: [])), fn($i) => $i > 0));
    if (!$ids || $submissionId <= 0) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT d.id, COALESCE(d.original_name, d.title) AS name, d.size_bytes, d.mime_type
                            FROM documents d JOIN document_links dl ON dl.document_id = d.id
                           WHERE dl.parent_type = 'form_submission' AND dl.parent_id = ? AND d.id IN ($in) AND d.deleted_datetime IS NULL");
    $st->execute(array_merge([$submissionId], $ids));
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $by[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'size' => (int)$r['size_bytes'], 'mime' => (string)$r['mime_type']];
    }
    $out = [];
    foreach ($ids as $id) if (isset($by[$id])) $out[] = $by[$id];
    return $out;
}

/** "quote.pdf, photo.jpg" - a File answer in words (approvals, the ticket, the PDF, workflows). */
function formFileNames(PDO $conn, ?string $raw, int $submissionId): string
{
    return implode(', ', array_column(formFileDocs($conn, $raw, $submissionId), 'name'));
}

/**
 * The files of every File question that says "copy" onto a message of the raised ticket -
 * as an emailed attachment would be: the ticket's Attachments list, and the requester sees
 * them on the request in the portal. Best effort: a file that cannot be copied is logged,
 * never a reason to fail the ticket.
 *
 * @return int how many were copied
 */
function formFilesCopyToMessage(PDO $conn, int $submissionId, int $emailId): int
{
    $base = realpath(dirname(__DIR__) . '/tickets/attachments');
    if (!$base) return 0;
    $sub = 'form-' . $submissionId;
    $n = 0;
    foreach (formFilesForSubmission($conn, $submissionId, true) as $d) {
        try {
            $src = documentStoragePath((string)$d['storage_key']);
            if (!is_file($src)) continue;
            if (!is_dir("$base/$sub")) @mkdir("$base/$sub", 0775, true);
            $ext = strtolower(pathinfo((string)$d['name'], PATHINFO_EXTENSION));
            $stored = bin2hex(random_bytes(12)) . ($ext !== '' && preg_match('/^[a-z0-9]{1,8}$/', $ext) ? ".$ext" : '');
            if (!@copy($src, "$base/$sub/$stored")) { error_log("[formFilesCopyToMessage] could not copy document {$d['id']}"); continue; }
            $conn->prepare("INSERT INTO email_attachments (email_id, filename, content_type, file_path, file_size, is_inline) VALUES (?, ?, ?, ?, ?, 0)")
                 ->execute([$emailId, mb_substr((string)$d['name'], 0, 255), mb_substr((string)$d['mime'], 0, 100), "$sub/$stored", (int)$d['size']]);
            $n++;
        } catch (Throwable $e) {
            error_log('[formFilesCopyToMessage] ' . $e->getMessage());
        }
    }
    if ($n) $conn->prepare("UPDATE emails SET has_attachments = 1 WHERE id = ?")->execute([$emailId]);
    return $n;
}

/** The files of every File question that says "copy" become documents of another record (a task). */
function formFilesLinkTo(PDO $conn, int $submissionId, string $parentType, int $parentId): int
{
    $n = 0;
    foreach (formFilesForSubmission($conn, $submissionId, true) as $d) {
        if (documentInsertLink($conn, (int)$d['id'], $parentType, $parentId, null, true)) $n++;
    }
    return $n;
}

/**
 * The submission's files, from its File answers (only questions that copy, when asked).
 *
 * @return array<int,array{id:int,name:string,size:int,mime:string,storage_key:string}>
 */
function formFilesForSubmission(PDO $conn, int $submissionId, bool $copyingOnly): array
{
    try {
        $st = $conn->prepare("SELECT f.id, f.label, f.field_type, f.config, d.field_value
                                FROM form_submission_data d JOIN form_fields f ON f.id = d.field_id
                               WHERE d.submission_id = ? AND f.field_type = 'file'");
        $st->execute([$submissionId]);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($copyingOnly && !formFileConfig($r, $conn)['copy']) continue;
        foreach (formFileDocs($conn, $r['field_value'], $submissionId) as $doc) {
            $k = $conn->prepare("SELECT storage_key FROM documents WHERE id = ?");
            $k->execute([$doc['id']]);
            $out[] = $doc + ['storage_key' => (string)$k->fetchColumn()];
        }
    }
    return $out;
}

/**
 * For a submit endpoint: the request's JSON (the body, or a multipart post's 'payload'
 * field) and the files it carries, stored and ready for FormsService::submitForm()'s
 * $link['file_docs'].
 *
 * @param int $formId  the form being submitted (its File questions are looked up here)
 * @return array{0: array, 1: array<int,int[]>}  [input, file_docs]
 * @throws ServiceError when a file is refused (nothing stored)
 */
function formFilesRequest(PDO $conn, int $formIdHint, ?int $analystId, ?int $tenantId): array
{
    $multipart = isset($_POST['payload']);
    $input = $multipart ? json_decode((string)$_POST['payload'], true) : json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) $input = [];
    $byField = $multipart ? formFilesFromRequest() : [];
    if (!$byField) return [$input, []];
    $formId = $formIdHint > 0 ? $formIdHint : (int)($input['form_id'] ?? 0);
    $st = $conn->prepare("SELECT id, label, field_type, config FROM form_fields WHERE form_id = ? AND is_deleted = 0 AND field_type = 'file'");
    $st->execute([$formId]);
    $fields = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $fields[(int)$r['id']] = $r;
    $docs = formFilesStore($conn, $fields, $byField, $analystId, $tenantId);
    // The answer to each File question is the ids just stored - the browser cannot know them.
    if (!isset($input['data']) || !is_array($input['data'])) $input['data'] = [];
    foreach ($docs as $fid => $ids) $input['data'][$fid] = json_encode(array_values($ids));
    return [$input, $docs];
}
