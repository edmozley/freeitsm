<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search's two new previews (design D8): a project and a document, each
 * seen by someone who may open it and refused - with the same null as a record
 * that does not exist - to someone who may not. Every refusal has a positive
 * control: the same record, previewed by someone who may see it.
 *
 *   php tests/global-search-previews.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/record_preview.php';
I18n::initFromSession();

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
/** The value of one field of a preview, by its label; null when absent. */
function field(?array $p, string $labelKey): ?string {
    foreach (($p['fields'] ?? []) as $fl) if ($fl['label'] === t($labelKey)) return $fl['value'];
    return null;
}

$f = [];
$noModules = 0;
try {
    $f = gsFixtures($conn, 'zzgsprev');
    $multi = isMultiTenant($conn);   // asked after the fixtures made two companies (cached per run)
    $full = $f['analyst']['full'];
    $onlyA = $f['analyst']['onlyA'];
    $member = $f['analyst']['member'];

    // An analyst with every company but no modules at all.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
                    VALUES (?, '!', 'ZZgs nomodules', ?, 1, 0, 0, 1)")
         ->execute([$f['tag'] . 'nomod', $f['tag'] . 'nomod@example.invalid']);
    $noModules = (int)$conn->lastInsertId();

    echo "Project\n";
    $p = recordPreview($conn, $full, 'project', $f['project']['A']);
    check('project_seen', [$p !== null, str_contains($p['heading'] ?? '', 'ZZgs project A')], [true, true]);
    check('...its status, in words', field($p, 'common.preview.status'), t('projects.status.proposed'));
    check('...a live project has a health', field($p, 'common.preview.health') !== null, true);
    check('...links to the project', $p['url'] ?? null, 'projects/view.php?id=' . $f['project']['A']);
    check('...company shown only on a multi-company install', field($p, 'common.preview.company') !== null, $multi);
    $conn->prepare("UPDATE projects SET status = 'closed' WHERE id = ?")->execute([$f['project']['A']]);
    check('a finished project has no health', field(recordPreview($conn, $full, 'project', $f['project']['A']), 'common.preview.health'), null);
    $conn->prepare("UPDATE projects SET status = 'proposed' WHERE id = ?")->execute([$f['project']['A']]);

    check('members_only_project_refused_to_a_non_member', recordPreview($conn, $onlyA, 'project', $f['project']['private']), null);
    check('...POSITIVE CONTROL: its member sees it', recordPreview($conn, $member, 'project', $f['project']['private']) !== null, true);
    if ($multi) {
        check('other_company_project_refused', recordPreview($conn, $onlyA, 'project', $f['project']['B']), null);
        check('...POSITIVE CONTROL: an analyst with that company sees it', recordPreview($conn, $full, 'project', $f['project']['B']) !== null, true);
    } else {
        echo "  skip other_company_project_refused (single-company install)\n";
    }
    check('no_projects_module_no_preview', recordPreview($conn, $noModules, 'project', $f['project']['A']), null);
    check('missing project looks like a refused one', recordPreview($conn, $full, 'project', 2147483000), null);

    echo "Document\n";
    $d = recordPreview($conn, $onlyA, 'document', $f['document']['live']);
    check('document_seen', [$d !== null, $d['heading'] ?? null], [true, 'ZZgs live document']);
    check('...says what it is attached to', str_contains((string)field($d, 'common.preview.attached_to'), 'ZZgs task A'), true);
    check('...opens through the download endpoint', $d['url'] ?? null, 'api/documents/download.php?id=' . $f['document']['live']);
    $conn->prepare("UPDATE documents SET kind = 'link', external_url = 'https://example.invalid/zz' WHERE id = ?")->execute([$f['document']['live']]);
    $d = recordPreview($conn, $onlyA, 'document', $f['document']['live']);
    check('a_link_document_has_no_open_link (download.php answers it with JSON)', [$d !== null, is_array($d) && array_key_exists('url', $d) ? $d['url'] : 'missing'], [true, null]);
    check('...and says it is a link', field($d, 'common.preview.type'), t('common.documents.kind_link'));
    $conn->prepare("UPDATE documents SET kind = 'file', external_url = NULL WHERE id = ?")->execute([$f['document']['live']]);
    check('deleted_document_refused', recordPreview($conn, $full, 'document', $f['document']['deleted']), null);
    if ($multi) {
        check('document_on_another_company_record_refused', recordPreview($conn, $onlyA, 'document', $f['document']['B']), null);
        check('...POSITIVE CONTROL: found through its parent in any company the analyst has', recordPreview($conn, $full, 'document', $f['document']['B']) !== null, true);
    } else {
        echo "  skip document_on_another_company_record_refused (single-company install)\n";
    }
    check('no_module_for_any_parent_no_preview', recordPreview($conn, $noModules, 'document', $f['document']['live']), null);

    // Attached to a members-only project as well: the hidden parent is not named.
    $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'project', ?)")
         ->execute([$f['document']['live'], $f['project']['private']]);
    $d = recordPreview($conn, $onlyA, 'document', $f['document']['live']);
    check('a_parent_the_reader_cannot_see_is_not_named', str_contains((string)field($d, 'common.preview.attached_to'), 'ZZgs private project'), false);
    $d = recordPreview($conn, $member, 'document', $f['document']['live']);
    check('...POSITIVE CONTROL: its member sees both', str_contains((string)field($d, 'common.preview.attached_to'), 'ZZgs private project'), true);
    $conn->prepare("DELETE FROM document_links WHERE document_id = ? AND parent_type = 'project'")->execute([$f['document']['live']]);

    // An orphan - attached to nothing - is visible to nobody.
    $conn->prepare("DELETE FROM document_links WHERE document_id = ?")->execute([$f['document']['B']]);
    check('orphan_document_refused_to_everyone', recordPreview($conn, $full, 'document', $f['document']['B']), null);

    echo "The endpoint's own refusals\n";
    check('unknown_type', recordPreview($conn, $full, 'documents', $f['document']['live']), null);
    check('id_zero', recordPreview($conn, $full, 'document', 0), null);
} finally {
    if ($noModules) $conn->prepare("DELETE FROM analysts WHERE id = ? AND full_name = 'ZZgs nomodules'")->execute([$noModules]);
    if ($f) gsFixturesDrop($conn, $f);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
