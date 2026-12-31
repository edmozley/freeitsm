<?php
/**
 * API Endpoint: Database Verification
 * Checks all tables and columns exist, creates any that are missing.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/setup_state.php';
require_once '../../includes/db_errors.php';    // dbErrorIsUnknownColumn(), used below
require_once '../../includes/encryption.php';   // seeds + migrates secret settings
require_once '../../includes/uploads.php';      // ATTACHMENT_QUARANTINE_EXT

header('Content-Type: application/json');

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

// ⚠️ Database Verification CREATES, ALTERS **AND DROPS**. TAKE A BACKUP FIRST.
//
// This comment used to say it "never drops anything". That was false, and had been
// for a long time: this file contains DROP COLUMN for tickets.status,
// tickets.priority, tickets.requester_email, tickets.requester_name,
// ticket_rota_entries.location, warroom_messages.team_id and
// warroom_presence.team_id, plus DROP INDEX and DROP FOREIGN KEY. Each drop is
// guarded and each is the tail end of a migration that has already copied the data
// somewhere better — but "the data was moved first" is a very different promise from
// "nothing is ever dropped", and an administrator who read the old sentence would
// reasonably have skipped their backup. Reported by Erlend Volden (F10).
//
// It IS idempotent: running it twice changes nothing the second time.
//
// To see what a run would do to a particular database before running it, call
// api/system/db_verify_preview.php — read-only, executes no DDL at all.
//
// It is unmistakably an administrator's action, and it once checked only that you were
// logged in: any analyst at all could run schema changes against the live database.
// (Found closing out the RBAC roll-out. D005 had missed it too, for two separate
// reasons — see that tool's write-detection and signature patterns.)
//
// There IS a real bootstrap problem underneath: on a fresh install no analyst exists yet,
// and this is the endpoint that builds the table they will log in against. That used to be
// solved with a $_SESSION['setup_access'] flag — but setup/index.php granted that flag to
// every anonymous visitor, so `GET /setup/` then `POST` here ran migrations with no
// credentials at any point. We now ask the database the question the flag was standing in
// for, so there is nothing left to forge: the unauthenticated path exists only while it is
// genuinely the only path. See includes/setup_state.php.
try {
    $conn = connectToDatabase();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

if (!installIsUnprovisioned($conn)) {
    if (!isset($_SESSION['analyst_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Not authenticated']);
        exit;
    }
    require_once '../../includes/admin_api_guard.php';   // administrators only
}

/**
 * Complete database schema definition (MySQL).
 * Each table maps to an array of columns.
 * Column format: 'column_name' => 'TYPE [NOT] NULL [DEFAULT ...]'
 * The first column with 'AUTO_INCREMENT' is the primary key.
 */
// The expected columns of every table, lifted into its own requirable file so
// the drift guard (and any future tooling) can read it — see the header there.
$schema = require __DIR__ . '/../../includes/db_verify_schema.php';

// Primary key definitions: table => pk_column (defaults to 'id')
$primaryKeys = [
    // ⚠️ No auto-increment id on purpose: counter_key being the PK is what lets
    // the read-and-increment happen in one statement (#1147).
    'ticket_number_counters'    => 'counter_key',
    'asset_tag_counters'        => 'counter_key',   // the same design, for asset tags (PR #164)
    'project_number_counters'   => 'counter_key',   // and for project numbers (6.4.0)
    'purchase_order_number_counters' => 'counter_key',   // and for purchase order numbers (7.0.0)
    'purchase_order_budget_number_counters' => 'counter_key',   // and PO budget ids (7.0.0 stage 3)
    'purchase_order_company_settings' => 'tenant_id',   // 7.0.0 stage 3: one row per company
    'job_schedules'             => 'job_key',       // one row per job, claimed by one atomic UPDATE (#233)
    'attachment_text'           => 'attachment_id',
    'document_text'             => 'document_id',
    'ai_activity_text'          => 'log_id',        // the AI activity log's optional prompt store
    'ticket_message_translations' => ['email_id', 'lang'],   // one translation per message per language
    'catalogue_item_audiences' => ['item_id', 'principal_type', 'principal_id'],   // #598
    'logistics_shipment_assets' => ['shipment_id', 'asset_id'],   // #554
    'system_settings'           => 'setting_key',
    'morningChecks_Checks'      => 'CheckID',
    'morningChecks_Results'     => 'ResultID',
    'morningChecks_Statuses'    => 'StatusID',
    // ⚠️ A new table whose PK is not literally `id` MUST be listed here. The
    // CREATE builder below falls back to PRIMARY KEY (`id`), so the table fails
    // to create with "Key column 'id' doesn't exist" — which is how these two
    // announced themselves. The $schema array carries columns and nothing else.
    'morningChecks_Groups'      => 'GroupID',
    'morningChecks_ResultLinks' => 'LinkID',
    // Composite keys are an ARRAY. They used to be `null` here and then named
    // again in an if/elseif chain inside the CREATE builder, which meant adding
    // one was a code change in two places and forgetting the second half failed
    // silently — the table simply fell through to PRIMARY KEY (`id`).
    'knowledge_article_tags'    => ['article_id', 'tag_id'],
    'task_tag_map'              => ['task_id', 'tag_id'],
    'project_number_values'     => ['project_id', 'list_id'],   // 6.4.0: one value per list per project
    'purchase_order_number_values' => ['purchase_order_id', 'list_id'],   // 7.0.0: one value per list per PO
    'purchase_order_budget_number_values' => ['budget_id', 'list_id'],    // 7.0.0 stage 3: per budget
    'purchase_order_tax_rate_companies' => ['rate_id', 'tenant_id'],      // 7.0.0 stage 3: a rate's companies
    // 3.3.0: one row per project, day and status - the cumulative flow diagram.
    'project_task_flow'         => ['project_id', 'day', 'status_id'],
    // Microsoft Teams alerts: one workflow per channel and alert.
    'msteams_channel_workflows' => ['channel_id', 'alert_key'],
    // GH #565: one row per shared reply template and department it is shown on.
    'ticket_reply_template_departments' => ['template_id', 'department_id'],
    // GH #199 Part B: one mapping per connection, one sync-owned row per relationship, one decision per object.
    'virt_cmdb_mappings'        => 'connection_id',
    'cmdb_relationship_sources' => 'relationship_id',
    'virt_cmdb_decisions'       => ['object_kind', 'virt_object_id'],
    // 🔴 GH #123. Both of these were missed, and the warning above is the one
    // they were missed in spite of. A table is only safe to leave out of this
    // map if its PK is literally `id`; neither of these has an `id` column at
    // all, so verification could not create them on a fresh install and
    // reported "Key column 'id' doesn't exist in table" twice, every run.
    'knowledge_gap_tickets'         => 'ticket_id',
    // Feature Bingo's "Not for us" list: one row per card, keyed on the card.
    'feature_bingo_dismissed'       => 'card_id',
    'knowledge_gap_cluster_tickets' => ['cluster_id', 'ticket_id'],
];

try {
    // $conn was opened above, before the authorisation gate — that gate has to ask
    // the database whether any analyst exists, so the connection has to come first.
    $results = [];
    $dbName = DB_NAME;

    // Multi-tenancy: was target_mailboxes.tenant_id absent *before* this run added
    // it? If so the post-schema section backfills existing mailboxes to the Default
    // company (pinning them) — but ONLY this once. Once multi-tenancy is live a NULL
    // tenant_id legitimately means "shared intake" (route by sender), so we must
    // never re-backfill on later verifies or we'd clobber that deliberate choice.
    $mailboxTenantColWasMissing = false;
    try {
        $mbProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'target_mailboxes' AND column_name = 'tenant_id'");
        $mbProbe->execute([$dbName]);
        $mailboxTenantColWasMissing = ((int)$mbProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Same one-time logic for tickets.tenant_id: backfill existing tickets to the
    // Default company only when the column is first added. After that a NULL
    // tenant_id is meaningful — it marks an inbound email that matched no company
    // and is waiting in the TRIAGE queue — so a repeated sweep would wrongly file
    // every triaged ticket under Default and empty the queue.
    $ticketsTenantColWasMissing = false;
    try {
        $tkProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'tickets' AND column_name = 'tenant_id'");
        $tkProbe->execute([$dbName]);
        $ticketsTenantColWasMissing = ((int)$tkProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // 5.12.0: the sign-in's IP ban moves to rate_guard (scope 'login'). Was the table
    // absent before this run? Then a ban still running in ip_login_bans is copied
    // across, ONLY this once - copying on every run would bring a ban back to life
    // after it had been lifted.
    $rateGuardWasMissing = false;
    try {
        $rgProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'rate_guard'");
        $rgProbe->execute([$dbName]);
        $rateGuardWasMissing = ((int)$rgProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // GH #449: knowledge_articles.embedding_model records which model made each vector.
    // Was it absent before this run? Then every vector already stored is stamped with
    // the only model that ever made one (OpenAI text-embedding-3-small) - ONLY this
    // once: afterwards an unstamped vector would be a bug, not a legacy row.
    $kbEmbedModelColWasMissing = false;
    try {
        $kbProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'knowledge_articles' AND column_name = 'embedding_model'");
        $kbProbe->execute([$dbName]);
        $kbEmbedModelColWasMissing = ((int)$kbProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Contracts and RFPs get an owning company (3.5.0). Was contracts.tenant_id
    // absent before this run? If so, the post-schema section files each existing
    // CUSTOMER contract under its customer's company - ONLY this once. Until now a
    // customer contract was hidden by its customer's company (#153), so this keeps
    // every analyst seeing exactly what they saw before. Supplier contracts and every
    // RFP stay NULL, which is the Default company. Never re-run: afterwards a contract
    // in Default with a customer elsewhere is a deliberate choice.
    $contractsTenantColWasMissing = false;
    try {
        $ctProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'contracts' AND column_name = 'tenant_id'");
        $ctProbe->execute([$dbName]);
        $contractsTenantColWasMissing = ((int)$ctProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // GH #160 stage 2: was contracts.cost_centre_id absent before this run? If so,
    // the post-schema section links each contract's old free-text cost centre to
    // the real one with that CODE in the contract's company - only this once.
    // Text that matches nothing stays, shown as "previously recorded" until
    // somebody chooses a cost centre.
    // GH #188: the same for domains.cost_centre_id.
    $domainsCcColWasMissing = false;
    try {
        $dcProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'domains' AND column_name = 'cost_centre_id'");
        $dcProbe->execute([$dbName]);
        $domainsCcColWasMissing = ((int)$dcProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    $contractsCcColWasMissing = false;
    try {
        $ccProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'contracts' AND column_name = 'cost_centre_id'");
        $ccProbe->execute([$dbName]);
        $contractsCcColWasMissing = ((int)$ccProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // SSO JIT split (discussion #155): was auth_providers.auto_create_analysts
    // absent before this run? Before the split, auto_create_users ALSO meant
    // "create an analyst" on the analyst login, so on the run that adds the new
    // column we copy the old value across. Only this once: after that the two
    // switches are set deliberately and must never be re-synced.
    $providerAutoAnalystsColWasMissing = false;
    try {
        $aaProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'auth_providers' AND column_name = 'auto_create_analysts'");
        $aaProbe->execute([$dbName]);
        $providerAutoAnalystsColWasMissing = ((int)$aaProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Did change_approvals exist before this run? If not, every change already past
    // submission predates approval records and gets a 'legacy' round (below), once.
    // Running it on every Verify would be wrong: a change moved straight to Scheduled
    // in Record mode after the upgrade has no round, and must not be dressed up as
    // "approved before records were kept".
    $changeApprovalsWasMissing = false;
    try {
        $caProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'change_approvals'");
        $caProbe->execute([$dbName]);
        $changeApprovalsWasMissing = ((int)$caProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Was analysts.is_admin absent *before* this run added it? If so, every existing
    // analyst predates the admin/non-admin split and must be grandfathered to admin
    // (below) so an upgrade never locks anyone out of System. Once the column exists
    // the flag is managed deliberately, so this backfill must run only this once.
    $analystIsAdminColWasMissing = false;
    try {
        $iaProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'analysts' AND column_name = 'is_admin'");
        $iaProbe->execute([$dbName]);
        $analystIsAdminColWasMissing = ((int)$iaProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Module access (issue #30): was analysts.can_access_all_modules absent before
    // this run? The column defaults to 1 (all modules), which is right for analysts
    // who were unrestricted — but analysts who already had analyst_modules rows were
    // RESTRICTED, so once the column is added we must flip them to 0 (see back-fill
    // below), or the upgrade would silently give restricted analysts every module.
    $analystAllModulesColWasMissing = false;
    try {
        $amProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'analysts' AND column_name = 'can_access_all_modules'");
        $amProbe->execute([$dbName]);
        $analystAllModulesColWasMissing = ((int)$amProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // Was users.tenant_id absent before this run? Requesters predate the column,
    // so on the run that adds it we pre-fill it from each address's domain (see
    // the back-fill below) rather than leaving every existing person company-less
    // and sending all their future portal tickets to triage.
    $userTenantColWasMissing = false;
    try {
        $utProbe = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'users' AND column_name = 'tenant_id'");
        $utProbe->execute([$dbName]);
        $userTenantColWasMissing = ((int)$utProbe->fetchColumn() === 0);
    } catch (Exception $e) {}

    // `users.email` was NOT NULL. A directory user may genuinely have no mailbox
    // (GitHub #47 — warehouse and shop-floor staff are never given one), so it
    // has to become nullable. Relaxing NOT NULL is safe in a way that tightening
    // never is: every existing row already satisfies the looser rule.
    //
    // Only ADDing columns is the convention for the $schema array, not a wall —
    // there are five MODIFY precedents in this file. Probed first, so it fires
    // once and is a no-op on every later run.
    try {
        $emailCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'users' AND column_name = 'email'"
        );
        $emailCol->execute([$dbName]);
        $emailRow = $emailCol->fetch(PDO::FETCH_ASSOC);
        if ($emailRow && strtoupper($emailRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `users` MODIFY `email` VARCHAR(255) NULL");

            // Any address already stored as '' must become NULL, or it occupies
            // the unique index and the NEXT mailbox-less person cannot be
            // created. '' and NULL look equally empty on screen, so this would
            // surface as an inexplicable "email already in use".
            $blanked = $conn->exec("UPDATE `users` SET `email` = NULL WHERE `email` = ''");

            $detail = "email: NOT NULL → NULL (directory users may have no mailbox)";
            if ($blanked > 0) {
                $detail .= "; converted $blanked empty address(es) to NULL so they stop occupying the unique index";
            }
            $results[] = ['table' => 'users', 'status' => 'updated', 'details' => [$detail]];
        }
    } catch (Exception $e) {
        // Non-fatal: the portal keeps working for everyone who has an address.
    }

    // `ticket_audit.analyst_id` was NOT NULL, and the workflow engine's
    // `add_ticket_note` action writes NULL there deliberately — its comment says
    // so: NULL marks the entry as written by automation rather than by a person.
    // The column never allowed it, so the action failed with
    //   SQLSTATE[23000] ... Column 'analyst_id' cannot be null
    // every single time it ran, on every installation, since it was written
    // (GitHub #120).
    //
    // Same probe-then-MODIFY shape as the two either side. Safe for the same
    // reason: every existing row already has an analyst, so relaxing the rule
    // cannot invalidate one. The `fk_ticket_audit_analyst` foreign key is
    // unaffected — a NULL never violates a foreign key, it simply has nothing
    // to check.
    try {
        $auditCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'ticket_audit' AND column_name = 'analyst_id'"
        );
        $auditCol->execute([$dbName]);
        $auditRow = $auditCol->fetch(PDO::FETCH_ASSOC);
        if ($auditRow && strtoupper($auditRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `ticket_audit` MODIFY `analyst_id` INT NULL");
            $results[] = [
                'table'   => 'ticket_audit',
                'status'  => 'updated',
                'details' => ["analyst_id: NOT NULL → NULL (a workflow writes history entries that no analyst made)"],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal: ticket history keeps working; only the workflow action stays broken.
    }

    // `asset_history.analyst_id` was NOT NULL, so a change nobody on the desk
    // made - an Intune rename, an inventory agent reporting a new hostname
    // (PR #164) - had no way to be recorded, and the write failed the whole
    // request. Same probe-then-MODIFY shape as ticket_audit above, and safe for
    // the same reason: every existing row already has an analyst. The foreign
    // key is left exactly as it is - a NULL never violates it.
    try {
        $ahCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'asset_history' AND column_name = 'analyst_id'"
        );
        $ahCol->execute([$dbName]);
        $ahRow = $ahCol->fetch(PDO::FETCH_ASSOC);
        if ($ahRow && strtoupper($ahRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `asset_history` MODIFY `analyst_id` INT NULL");
            $results[] = [
                'table'   => 'asset_history',
                'status'  => 'updated',
                'details' => ["analyst_id: NOT NULL → NULL (Intune and the inventory agent record changes no analyst made)"],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal: asset history keeps working for people; only automated entries stay broken.
    }

    // `ticket_notes.analyst_id` was NOT NULL, so a note no person wrote had no
    // honest value. The Jira / Azure DevOps comment import wrote 0, which the
    // `fk_notes_analysts` foreign key refuses - and every install created from
    // freeitsm.sql has that key - so on a fresh install imported comments never
    // arrived (GitHub #281). NULL now means System, as it does in ticket_audit.
    //
    // Three steps, each safe on its own and on a re-run:
    //  1. relax the column (every existing row has a value, so none is invalidated);
    //  2. turn the 0s that older installs WITHOUT the key did save into NULL -
    //     0 never named an analyst, and readers already show both as "System";
    //  3. drop comment-map rows for imports whose note was refused. Each one
    //     marked its comment "already imported", so it was skipped for ever.
    //     Removing them lets a comment Jira still reports be collected again.
    try {
        $notesCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'ticket_notes' AND column_name = 'analyst_id'"
        );
        $notesCol->execute([$dbName]);
        $notesRow = $notesCol->fetch(PDO::FETCH_ASSOC);
        $notesDetails = [];
        if ($notesRow && strtoupper($notesRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `ticket_notes` MODIFY `analyst_id` INT NULL");
            $notesDetails[] = "analyst_id: NOT NULL → NULL (a note no person wrote - an imported Jira comment - is System)";
        }
        if ($notesRow && strtoupper($notesRow['IS_NULLABLE']) === 'YES' || $notesDetails) {
            $zeros = $conn->exec("UPDATE `ticket_notes` SET `analyst_id` = NULL WHERE `analyst_id` = 0");
            if ($zeros) $notesDetails[] = "$zeros note(s) with no author (analyst 0) now marked System";
        }
        $stuck = 0;
        try {
            $stuck = (int)$conn->exec("DELETE FROM `integration_comment_map` WHERE `direction` = 'in' AND `local_note_id` IS NULL");
        } catch (Exception $e) { /* no comment map yet - nothing can be stuck */ }
        if ($stuck) $notesDetails[] = "$stuck imported comment(s) whose note was refused can now be collected again";
        if ($notesDetails) {
            $results[] = ['table' => 'ticket_notes', 'status' => 'updated', 'details' => $notesDetails];
        }
    } catch (Exception $e) {
        // Non-fatal: notes keep working for people; only imported comments stay refused.
    }

    // `task_comments.analyst_id` was NOT NULL, so a comment no person wrote - the
    // #627: `document_access_log.document_id` was NOT NULL, so a ticket message's file - an
    // email attachment, not a document - could not be logged, and the REST download of one
    // would have had to skip the download guard (a way round a key's download limits).
    // Same probe-then-MODIFY shape as below: relaxing it invalidates no existing row, and a
    // NULL never violates `fk_document_access_document`. Safe to re-run.
    try {
        $dalCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'document_access_log' AND column_name = 'document_id'"
        );
        $dalCol->execute([$dbName]);
        $dalRow = $dalCol->fetch(PDO::FETCH_ASSOC);
        if ($dalRow && strtoupper($dalRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `document_access_log` MODIFY `document_id` INT NULL");
            $results[] = ['table' => 'document_access_log', 'status' => 'updated',
                          'details' => ["document_id: NOT NULL → NULL (a ticket message's file is logged by email_attachment_id)"]];
        }
    } catch (Exception $e) {
        // Non-fatal: documents keep downloading; only ticket message files through the API are refused.
    }

    // workflow action "Add a comment to the task" (GitHub #274) - had no honest value,
    // and 0 is refused by `fk_task_comments_analyst`. NULL means System, as it does on
    // ticket notes (#281). Relaxing it invalidates no existing row; safe to re-run.
    try {
        $tcCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'task_comments' AND column_name = 'analyst_id'"
        );
        $tcCol->execute([$dbName]);
        $tcRow = $tcCol->fetch(PDO::FETCH_ASSOC);
        if ($tcRow && strtoupper($tcRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `task_comments` MODIFY `analyst_id` INT NULL");
            $results[] = ['table' => 'task_comments', 'status' => 'updated',
                          'details' => ["analyst_id: NOT NULL → NULL (a comment a workflow writes is System)"]];
        }
    } catch (Exception $e) {
        // Non-fatal: comments keep working for people; only a workflow's comment is refused.
    }

    // `users_assets.user_id` was NOT NULL, so an asset could only ever be
    // recorded against a REQUESTER. Analysts hold equipment too — and they are
    // not requesters: on a real install five of seven analysts had no `users`
    // row at all, so most of the desk could not be picked as a holder even by
    // somebody willing to type the name. `analyst_id` is added beside it by the
    // ordinary column pass; this relaxes the old rule so a row can name one
    // without the other.
    //
    // Same probe-then-MODIFY shape as the blocks above, and safe for the same
    // reason: every existing row already has a user, so nothing becomes invalid.
    // `fk_users_assets_user` is unaffected — a NULL never violates a foreign
    // key, it simply has nothing to check.
    try {
        $uaCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'users_assets' AND column_name = 'user_id'"
        );
        $uaCol->execute([$dbName]);
        $uaRow = $uaCol->fetch(PDO::FETCH_ASSOC);
        if ($uaRow && strtoupper($uaRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `users_assets` MODIFY `user_id` INT NULL");
            $results[] = [
                'table'   => 'users_assets',
                'status'  => 'updated',
                'details' => ["user_id: NOT NULL → NULL (an asset can be held by an analyst instead of a requester)"],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal: assigning to a requester keeps working, only assigning to
        // an analyst stays unavailable on this install.
    }

    // `emails.from_address` was NOT NULL. A portal requester who signs in
    // through a directory may have no mailbox at all (GitHub #47), and their
    // ticket has no sender address to record — the INSERT failed outright, so
    // the person could sign in and then not raise a ticket. Same probe-then-
    // MODIFY shape as users.email above; relaxing NOT NULL can't invalidate an
    // existing row.
    try {
        $fromCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'emails' AND column_name = 'from_address'"
        );
        $fromCol->execute([$dbName]);
        $fromRow = $fromCol->fetch(PDO::FETCH_ASSOC);
        if ($fromRow && strtoupper($fromRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `emails` MODIFY `from_address` VARCHAR(255) NULL");
            $results[] = [
                'table'   => 'emails',
                'status'  => 'updated',
                'details' => ['from_address: NOT NULL → NULL (a portal requester may have no mailbox)'],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal — everyone with an address is unaffected either way.
    }

    // `changes.risk_level` was VARCHAR(20), wide enough for the built-in words
    // ("Very High"). A risk policy (#246) uses the organisation's own words, so
    // it is 50 now. Same probe-then-MODIFY shape as above; widening a VARCHAR
    // cannot invalidate an existing row.
    try {
        $rlCol = $conn->prepare(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'changes' AND column_name = 'risk_level'"
        );
        $rlCol->execute([$dbName]);
        $rlLen = $rlCol->fetchColumn();
        if ($rlLen !== false && (int)$rlLen < 50) {
            $conn->exec("ALTER TABLE `changes` MODIFY `risk_level` VARCHAR(50) NULL");
            $results[] = [
                'table'   => 'changes',
                'status'  => 'updated',
                'details' => ['risk_level: VARCHAR(' . (int)$rlLen . ') → VARCHAR(50) (a risk policy uses its own words)'],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal — the built-in words fit either way; only a long policy word would be cut.
    }

    // `contracts.contract_value` was DECIMAL(18,2), but the currency registry includes
    // three-decimal currencies (KWD, BHD, IQD, JOD, LYD, OMR and TND). The schema loop
    // only ADDs missing columns, so widen the known old type here. DECIMAL(19,3) keeps
    // the old 16 integer digits while adding a third decimal; later or already-wider
    // column types are deliberately left alone.
    try {
        $cvCol = $conn->prepare(
            "SELECT COLUMN_TYPE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'contracts' AND column_name = 'contract_value'"
        );
        $cvCol->execute([$dbName]);
        $cvType = $cvCol->fetchColumn();
        if (is_string($cvType) && strtolower($cvType) === 'decimal(18,2)') {
            $conn->exec("ALTER TABLE `contracts` MODIFY `contract_value` DECIMAL(19,3) NULL");
            $results[] = [
                'table'   => 'contracts',
                'status'  => 'updated',
                'details' => ['contract_value: DECIMAL(18,2) → DECIMAL(19,3) (three-decimal currencies)'],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal — existing values remain readable; precise new values need this widening.
    }

    // `calendar_sync_events.ticket_id` was NOT NULL back when only a ticket
    // could reach a calendar. A task now can (#75), and a row belongs to one or
    // the other, never both — so a task's row has no ticket to name. Same
    // probe-then-MODIFY shape as the two above; relaxing NOT NULL cannot
    // invalidate a row that already exists.
    //
    // ⚠️ The UNIQUE index on (ticket_id, analyst_id) is deliberately left
    // alone. MySQL permits any number of NULLs in a unique index, so task rows
    // pass straight through it and get their own unique on
    // (task_id, analyst_id, kind) instead.
    try {
        $csCol = $conn->prepare(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'calendar_sync_events' AND column_name = 'ticket_id'"
        );
        $csCol->execute([$dbName]);
        $csRow = $csCol->fetch(PDO::FETCH_ASSOC);
        if ($csRow && strtoupper($csRow['IS_NULLABLE']) === 'NO') {
            $conn->exec("ALTER TABLE `calendar_sync_events` MODIFY `ticket_id` INT NULL");
            $results[] = [
                'table'   => 'calendar_sync_events',
                'status'  => 'updated',
                'details' => ['ticket_id: NOT NULL → NULL (a row can now belong to a task instead)'],
            ];
        }
    } catch (Exception $e) {
        // Non-fatal — the table may not exist yet on an install that has never
        // configured calendar sync, and $schema creates it correctly.
    }

    foreach ($schema as $tableName => $columns) {
        $tableResult = ['table' => $tableName, 'status' => 'ok', 'details' => []];

        // Check if table exists
        $check = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = ?");
        $check->execute([$dbName, $tableName]);
        $exists = (int)$check->fetch(PDO::FETCH_ASSOC)['cnt'] > 0;

        if (!$exists) {
            // Build CREATE TABLE statement
            $colDefs = [];
            foreach ($columns as $colName => $colDef) {
                $colDefs[] = "`$colName` $colDef";
            }

            /* Determine the primary key. One rule now, reading $primaryKeys:
               an array is a composite, a string is one column, and absent means
               `id`. The two composites used to be named here as well as in the
               map, so a third one had to be added in both places to work. */
            $pk = $primaryKeys[$tableName] ?? 'id';
            $pkCols = is_array($pk) ? $pk : [$pk];
            $colDefs[] = 'PRIMARY KEY (`' . implode('`, `', $pkCols) . '`)';

            $sql = "CREATE TABLE `$tableName` (\n    " . implode(",\n    ", $colDefs) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

            try {
                $conn->exec($sql);
                $tableResult['status'] = 'created';
                $tableResult['details'][] = 'Table created with ' . count($columns) . ' columns';
            } catch (Exception $e) {
                $tableResult['status'] = 'error';
                $tableResult['details'][] = 'Failed to create table: ' . $e->getMessage();
            }
        } else {
            // Table exists - check each column
            $addedColumns = [];
            foreach ($columns as $colName => $colDef) {
                $colCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?");
                $colCheck->execute([$dbName, $tableName, $colName]);
                $colExists = (int)$colCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0;

                if (!$colExists) {
                    // Strip AUTO_INCREMENT from ALTER TABLE ADD (can't add auto_increment column to existing table)
                    $alterDef = str_ireplace('AUTO_INCREMENT', '', $colDef);
                    $alterDef = trim(preg_replace('/\s+/', ' ', $alterDef));

                    // For NOT NULL columns without defaults, add a sensible default to avoid errors on existing rows
                    if (stripos($alterDef, 'NOT NULL') !== false && stripos($alterDef, 'DEFAULT') === false) {
                        if (stripos($alterDef, 'INT') === 0 || stripos($alterDef, 'DECIMAL') === 0 || stripos($alterDef, 'BIGINT') === 0) {
                            $alterDef .= ' DEFAULT 0';
                        } elseif (stripos($alterDef, 'TINYINT') === 0) {
                            $alterDef .= ' DEFAULT 0';
                        } elseif (stripos($alterDef, 'DATETIME') === 0 || stripos($alterDef, 'DATE') === 0) {
                            $alterDef .= ' DEFAULT CURRENT_TIMESTAMP';
                        } else {
                            $alterDef .= " DEFAULT ''";
                        }
                    }

                    try {
                        $conn->exec("ALTER TABLE `$tableName` ADD `$colName` $alterDef");
                        $addedColumns[] = $colName;
                    } catch (Exception $e) {
                        $tableResult['status'] = 'error';
                        $tableResult['details'][] = "Failed to add column $colName: " . $e->getMessage();
                    }
                }
            }

            if (count($addedColumns) > 0) {
                $tableResult['status'] = 'updated';
                $tableResult['details'][] = 'Added columns: ' . implode(', ', $addedColumns);
            }
        }
        $results[] = $tableResult;
    }

    // Existing installs may have encrypted mailbox values in VARCHAR columns
    // that are too small. AES-GCM ciphertext can far exceed the original
    // plaintext length (e.g. a ~72-char Google OAuth client ID encrypts to
    // ~140 chars and was silently truncated by the old VARCHAR(100), corrupting
    // the stored value so it could no longer be decrypted). The schema loop only
    // ADDs missing columns; it never widens existing ones — so widen them here.
    $mailboxEncryptedColumns = [
        'azure_tenant_id',
        'azure_client_id',
        'azure_client_secret',
        'oauth_redirect_uri',
        'imap_server',
        'target_mailbox',
    ];
    $modifiedMailboxColumns = [];
    foreach ($mailboxEncryptedColumns as $columnName) {
        $typeStmt = $conn->prepare(
            "SELECT DATA_TYPE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'target_mailboxes' AND column_name = ?"
        );
        $typeStmt->execute([$dbName, $columnName]);
        $dataType = strtolower((string)$typeStmt->fetchColumn());
        if ($dataType !== '' && $dataType !== 'text') {
            try {
                $conn->exec("ALTER TABLE `target_mailboxes` MODIFY `$columnName` TEXT NOT NULL");
                $modifiedMailboxColumns[] = $columnName;
            } catch (Exception $e) {
                $results[] = [
                    'table' => 'target_mailboxes',
                    'status' => 'error',
                    'details' => ["Failed to widen $columnName: " . $e->getMessage()]
                ];
            }
        }
    }
    if (count($modifiedMailboxColumns) > 0) {
        $results[] = [
            'table' => 'target_mailboxes',
            'status' => 'updated',
            'details' => ['Widened encrypted mailbox columns: ' . implode(', ', $modifiedMailboxColumns)]
        ];
    }

    // Licences: the old "Subscription" / "Perpetual" types become the term (Alisdair's
    // ask, 5.11.0). Only rows with no term yet, so running it again changes nothing.
    try {
        require_once __DIR__ . '/../../includes/services/software.php';
        $movedTerms = SoftwareService::migrateLegacyTerms($conn);
        if ($movedTerms > 0) {
            $results[] = ['table' => 'software_licences', 'status' => 'updated',
                          'details' => ["Moved {$movedTerms} licence(s) typed Subscription or Perpetual to the new Term field - pick how each is counted"]];
        }
    } catch (Throwable $e) { error_log('db_verify licence terms: ' . $e->getMessage()); }

    // One-time SSO JIT split (discussion #155). Keeps every existing provider
    // behaving exactly as it did before the upgrade:
    //  - analyst JIT stays on wherever the old single switch was on
    //  - someone with no analyst account is refused, as before, rather than
    //    being offered the portal; admins can choose 'confirm' deliberately
    if ($providerAutoAnalystsColWasMissing) {
        $copied = $conn->exec("UPDATE auth_providers SET auto_create_analysts = auto_create_users");
        $conn->exec("UPDATE auth_providers SET analyst_fallback_mode = 'block'");
        $results[] = [
            'table'   => 'auth_providers',
            'status'  => 'updated',
            'details' => ['Kept the auto-create setting for ' . (int)$copied . ' sign-in provider(s) (one-time upgrade)']
        ];
    }

    // One-time grandfather: if is_admin was just added, promote every existing
    // analyst to admin so the upgrade preserves today's behaviour (all analysts
    // could reach System) rather than locking everyone out. Admins then demote
    // people deliberately. Runs only on the run that first adds the column.
    if ($analystIsAdminColWasMissing) {
        $graduated = $conn->exec("UPDATE analysts SET is_admin = 1");
        $results[] = [
            'table' => 'analysts',
            'status' => 'updated',
            'details' => ['Granted admin to ' . (int)$graduated . ' existing analyst(s) (one-time upgrade — demote non-admins in System → Analysts)']
        ];
    }

    // One-time module-access grandfather (issue #30): analysts who already had
    // analyst_modules rows were restricted, so flip their new all-modules flag to 0
    // (the default 1 correctly leaves previously-unrestricted analysts untouched).
    // Runs only on the run that first adds the column, so a later deliberate
    // "all modules" choice is never clobbered.
    if ($analystAllModulesColWasMissing) {
        $restricted = $conn->exec("UPDATE analysts SET can_access_all_modules = 0
            WHERE id IN (SELECT analyst_id FROM (SELECT DISTINCT analyst_id FROM analyst_modules) t)");
        $results[] = [
            'table' => 'analysts',
            'status' => 'updated',
            'details' => ['Preserved module restrictions for ' . (int)$restricted . ' analyst(s) on upgrade (issue #30)']
        ];
    }

    // One-time company pre-fill for requesters (portal tickets were landing in
    // triage because nobody had a company). Runs ONLY on the run that first adds
    // the column, so an admin's later deliberate choice — including deliberately
    // clearing someone — is never overwritten on a subsequent verify.
    //
    // Domain match only. Freemail is skipped on purpose: two customers share
    // gmail.com, so a domain match there would be a guess, and a wrong company is
    // worse than a blank one. Those get set by hand in Tickets → Users.
    if ($userTenantColWasMissing) {
        require_once '../../includes/tenancy.php';
        $filled = 0;
        try {
            if (!isMultiTenant($conn)) {
                // Single-company install: everyone belongs to the silent Default.
                // Doing this now means that if a second company is added later,
                // these people stay on Default instead of falling into triage.
                $stmt = $conn->prepare("UPDATE users SET tenant_id = ? WHERE tenant_id IS NULL");
                $stmt->execute([getDefaultTenantId($conn)]);
                $filled = $stmt->rowCount();
            } else {
                $upd = $conn->prepare(
                    "UPDATE users SET tenant_id = ?
                     WHERE tenant_id IS NULL AND SUBSTRING_INDEX(email, '@', -1) = ?"
                );
                foreach ($conn->query("SELECT domain, tenant_id FROM tenant_domains") as $row) {
                    $domain = strtolower(trim($row['domain']));
                    if ($domain === '' || $row['tenant_id'] === null) continue;
                    if (isFreemailDomain($conn, $domain)) continue;
                    $upd->execute([(int)$row['tenant_id'], $domain]);
                    $filled += $upd->rowCount();
                }
            }
        } catch (Exception $e) {
            // tenancy tables missing / part-migrated install — leave them blank,
            // which is the safe state (triage), not a broken one.
        }

        $blank = 0;
        try {
            $blank = (int)$conn->query("SELECT COUNT(*) FROM users WHERE tenant_id IS NULL")->fetchColumn();
        } catch (Exception $e) {}

        $detail = 'Set the company for ' . $filled . ' requester(s) from their email domain (one-time upgrade)';
        if ($blank > 0) {
            $detail .= '; ' . $blank . ' left blank (freemail or unregistered domain) — set these in Tickets → Users or their tickets go to triage';
        }
        $results[] = [
            'table' => 'users',
            'status' => 'updated',
            'details' => [$detail]
        ];
    }

    // Seed default admin account if no analysts exist
    $countStmt = $conn->query("SELECT COUNT(*) FROM analysts");
    $analystCount = (int) $countStmt->fetchColumn();
    if ($analystCount === 0) {
        // must_change_password = 1: admin/freeitsm used to be permanent. There was no
        // column like this and nothing anywhere forced, warned about or nagged on the
        // change, so the published default credentials stayed valid on installs that
        // never got round to it. Now the first sign-in cannot go anywhere else.
        $defaultHash = password_hash('freeitsm', PASSWORD_DEFAULT);
        $seedStmt = $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, must_change_password, created_datetime) VALUES (?, ?, ?, ?, 1, 1, 1, UTC_TIMESTAMP())");
        $seedStmt->execute(['admin', $defaultHash, 'Administrator', 'admin@localhost']);
        $results[] = [
            'table' => 'analysts',
            'status' => 'seeded',
            'details' => ['Created default admin account (username: admin, password: freeitsm) — it must be changed at first sign-in']
        ];
    }

    // ⚠️ …and the same guarantee for installs that did NOT get their admin row from the
    // block above. database/freeitsm.sql is mounted as a docker-entrypoint-initdb.d
    // script, so on the Docker quickstart the row already exists by the time this runs
    // and `COUNT(*) === 0` is false — which left admin/freeitsm permanently valid there.
    // The SQL seed now sets the flag itself, but that only helps a fresh container; this
    // catches the installs already out there.
    //
    // Deliberately narrow: the flag is only forced when the published default password
    // STILL WORKS. Testing the password rather than the username means an admin who
    // long ago changed it is never nagged, and an account merely named "admin" with a
    // real password is left alone. password_verify() against the stored hash is the
    // only honest test of that — the hash is salted, so it cannot be compared literally.
    try {
        $defStmt = $conn->query("SELECT id, password_hash, must_change_password FROM analysts WHERE username = 'admin'");
        $defAdmin = $defStmt ? $defStmt->fetch(PDO::FETCH_ASSOC) : null;
        if ($defAdmin
            && (int)$defAdmin['must_change_password'] === 0
            && password_verify('freeitsm', (string)$defAdmin['password_hash'])) {
            $conn->prepare("UPDATE analysts SET must_change_password = 1 WHERE id = ?")
                 ->execute([$defAdmin['id']]);
            $results[] = [
                'table'   => 'analysts',
                'status'  => 'updated',
                'details' => ['The default admin account is still using the published password — it must now be changed at the next sign-in']
            ];
        }
    } catch (PDOException $e) {
        // must_change_password may not exist yet on a part-migrated install; the column
        // pass above creates it, and the next run of Database Verify will do this.
        if (!dbErrorIsUnknownColumn($e)) throw $e;
    }

    // Seed the silent Default tenant (multi-tenancy foundation) if none exists.
    // Single-company installs run entirely inside this one tenant; it stays
    // invisible until a second tenant is created.
    $tenantTableCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = 'tenants'");
    $tenantTableCheck->execute([DB_NAME]);
    if ((int)$tenantTableCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0) {
        $tenantCount = (int) $conn->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
        if ($tenantCount === 0) {
            $conn->exec("INSERT INTO tenants (name, is_default, is_active, created_datetime) VALUES ('Default', 1, 1, UTC_TIMESTAMP())");
            $results[] = [
                'table' => 'tenants',
                'status' => 'seeded',
                'details' => ['Created the default tenant (multi-tenancy foundation; invisible until a second tenant is added)']
            ];
        }
    }

    // Leases (3.5.0): the four starting outcomes, when the list is empty. Renamed,
    // added to or switched off in Assets -> Settings -> Leasing afterwards.
    try {
        if ($conn->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $conn->quote(DB_NAME) . " AND table_name = 'lease_outcomes'")->fetchColumn()
            && (int)$conn->query("SELECT COUNT(*) FROM lease_outcomes")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO lease_outcomes (name, kind, is_default, display_order) VALUES
                ('On lease', 'active', 1, 1), ('Extended', 'active', 0, 2), ('Returned', 'closed', 0, 3), ('Bought out', 'closed', 0, 4)");
            $results[] = ['table' => 'lease_outcomes', 'status' => 'seeded', 'details' => ['Added the four starting lease outcomes']];
        }
    } catch (Exception $e) {}

    // Seed default dashboard widgets if table is empty
    $widgetCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = 'asset_dashboard_widgets'");
    $widgetCheck->execute([DB_NAME]);
    if ((int)$widgetCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0) {
        $widgetCount = (int) $conn->query("SELECT COUNT(*) FROM asset_dashboard_widgets")->fetchColumn();
        if ($widgetCount === 0) {
            $conn->exec("INSERT INTO asset_dashboard_widgets (id, title, description, chart_type, aggregate_property, is_status_filterable, default_status_id, display_order) VALUES
                (1,  'OS Distribution',   'Distribution of operating systems across assets',       'doughnut', 'operating_system',  1, NULL, 1),
                (2,  'Manufacturer',      'Asset count by manufacturer',                           'bar',      'manufacturer',      1, NULL, 2),
                (3,  'Model',             'Asset count by model',                                  'bar',      'model',             1, NULL, 3),
                (4,  'Asset Type',        'Breakdown by asset type',                               'doughnut', 'asset_type_id',     1, NULL, 4),
                (5,  'Asset Status',      'Current status of all assets',                          'doughnut', 'asset_status_id',   0, NULL, 5),
                (6,  'Feature Release',   'Windows feature release versions',                      'bar',      'feature_release',   1, NULL, 6),
                (7,  'Domain',            'Assets grouped by domain',                              'doughnut', 'domain',            1, NULL, 7),
                (8,  'CPU',               'Processor models across the estate',                    'bar',      'cpu_name',          1, NULL, 8),
                (9,  'Memory',            'RAM distribution across assets',                        'bar',      'memory',            1, NULL, 9),
                (10, 'GPU',               'Graphics adapters across the estate',                   'bar',      'gpu_name',          1, NULL, 10),
                (11, 'TPM Version',       'TPM module versions',                                   'doughnut', 'tpm_version',       1, NULL, 11),
                (12, 'BitLocker Status',  'BitLocker encryption status',                           'doughnut', 'bitlocker_status',  1, NULL, 12),
                (13, 'BIOS Version',      'BIOS versions across the estate',                       'bar',      'bios_version',      1, NULL, 13)
            ");
            $results[] = [
                'table' => 'asset_dashboard_widgets',
                'status' => 'seeded',
                'details' => ['Inserted 13 default dashboard widgets']
            ];
        }
    }

    // Enterprise readiness roadmap item 6: the SLA compliance widget, offered in the dashboard's
    // widget library on existing installs too - once, by its aggregate, never twice.
    // TRAP: this sits above $tableExists (defined further down), so the table is probed directly.
    $slaWidgetTable = false;
    try { $conn->query("SELECT 1 FROM ticket_dashboard_widgets LIMIT 0"); $slaWidgetTable = true; } catch (Throwable $e) {}
    if ($slaWidgetTable) {
        if (!(int)$conn->query("SELECT COUNT(*) FROM ticket_dashboard_widgets WHERE aggregate_property = 'sla_compliance'")->fetchColumn()) {
            $ord = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM ticket_dashboard_widgets")->fetchColumn();
            $conn->prepare("INSERT INTO ticket_dashboard_widgets (title, description, chart_type, aggregate_property, is_status_filterable, date_range, display_order)
                            VALUES ('SLA compliance by priority', '% of response and resolution targets met, tickets closed in the last 30 days', 'bar', 'sla_compliance', 0, '30d', ?)")->execute([$ord]);
            $results[] = ['table' => 'ticket_dashboard_widgets', 'status' => 'seeded', 'details' => ['Added the SLA compliance widget']];
        }
    }

    // Migration: convert old aggregate_property values to new format with time_grouping
    $tktWidgetCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = 'ticket_dashboard_widgets'");
    $tktWidgetCheck->execute([DB_NAME]);
    if ((int)$tktWidgetCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0) {
        $migCheck = $conn->query("SELECT COUNT(*) FROM ticket_dashboard_widgets WHERE aggregate_property IN ('created_daily','created_monthly','closed_daily','closed_monthly','created_vs_closed_daily','created_vs_closed_monthly')");
        if ((int)$migCheck->fetchColumn() > 0) {
            $migrations = [
                ['created_daily',             'created',          'day',   'this_month'],
                ['created_monthly',           'created',          'month', '12m'],
                ['closed_daily',              'closed',           'day',   'this_month'],
                ['closed_monthly',            'closed',           'month', '12m'],
                ['created_vs_closed_daily',   'created_vs_closed','day',   'this_month'],
                ['created_vs_closed_monthly', 'created_vs_closed','month', '12m'],
            ];
            foreach ($migrations as [$old, $new, $grouping, $dateRange]) {
                $conn->prepare("UPDATE ticket_dashboard_widgets SET aggregate_property = ?, time_grouping = ?, date_range = COALESCE(date_range, ?) WHERE aggregate_property = ?")
                     ->execute([$new, $grouping, $dateRange, $old]);
            }
            $results[] = ['table' => 'ticket_dashboard_widgets', 'status' => 'migrated', 'details' => ['Converted legacy aggregate properties to new format with time_grouping']];
        }
    }

    // Seed default software dashboard widgets if table is empty
    $swWidgetCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = 'software_dashboard_widgets'");
    $swWidgetCheck->execute([DB_NAME]);
    if ((int)$swWidgetCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0) {
        $swWidgetCount = (int) $conn->query("SELECT COUNT(*) FROM software_dashboard_widgets")->fetchColumn();
        if ($swWidgetCount === 0) {
            $conn->exec("INSERT INTO software_dashboard_widgets (id, title, description, chart_type, aggregate_property, app_id, exclude_system_components, display_order) VALUES
                (1, 'Top Installed Applications', 'Most installed applications across all machines', 'bar', 'top_installed', NULL, 1, 1),
                (2, 'Publisher Distribution', 'Software distribution by publisher', 'doughnut', 'publisher_distribution', NULL, 1, 2)
            ");
            $results[] = [
                'table' => 'software_dashboard_widgets',
                'status' => 'seeded',
                'details' => ['Inserted 2 default software dashboard widgets']
            ];
        }
    }

    // ----------------------------------------------------------------------
    // Tickets normalisation: lookup tables, backfill, drop legacy columns
    // ----------------------------------------------------------------------
    $colExists = function($table, $col) use ($conn, $dbName) {
        $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?");
        $s->execute([$dbName, $table, $col]);
        return (int)$s->fetchColumn() > 0;
    };
    $tableExists = function($table) use ($conn, $dbName) {
        $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?");
        $s->execute([$dbName, $table]);
        return (int)$s->fetchColumn() > 0;
    };
    $fkExists = function($table, $fk) use ($conn, $dbName) {
        $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = ? AND table_name = ? AND constraint_name = ? AND constraint_type = 'FOREIGN KEY'");
        $s->execute([$dbName, $table, $fk]);
        return (int)$s->fetchColumn() > 0;
    };
    $idxExists = function($table, $idx) use ($conn, $dbName) {
        $s = $conn->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ?");
        $s->execute([$dbName, $table, $idx]);
        return (int)$s->fetchColumn() > 0;
    };

    // Seed default ticket statuses if table is empty
    if ($tableExists('ticket_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM ticket_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO ticket_statuses (name, is_closed, colour, is_default, display_order) VALUES
                ('Open',              0, '#2563eb', 1, 10),
                ('In Progress',       0, '#9333ea', 0, 20),
                ('On Hold',           0, '#f59e0b', 0, 30),
                ('Awaiting Response', 0, '#0891b2', 0, 40),
                ('Closed',            1, '#6b7280', 0, 50)");
            $results[] = ['table' => 'ticket_statuses', 'status' => 'seeded', 'details' => ['Inserted 5 default ticket statuses']];
        }
    }

    // Seed default ticket priorities if table is empty
    if ($tableExists('ticket_priorities')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM ticket_priorities")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO ticket_priorities (name, colour, is_default, display_order) VALUES
                ('Low',      '#16a34a', 0, 10),
                ('Normal',   '#2563eb', 1, 20),
                ('High',     '#f59e0b', 0, 30),
                ('Critical', '#dc2626', 0, 40),
                ('Urgent',   '#b91c1c', 0, 50)");
            $results[] = ['table' => 'ticket_priorities', 'status' => 'seeded', 'details' => ['Inserted 5 default ticket priorities']];
        }
    }

    // Seed default ticket types if table is empty. Parity with statuses/priorities
    // above (GitHub #42): a fresh install landed with an empty Type dropdown because
    // types were only ever created by the demo data. Global defaults (tenant_id NULL);
    // only ever seeded into an empty table, so a deliberately-cleared list is respected.
    // Seed the project roles (3.2.0) into an empty table only, so an edited list
    // is never put back. Same words as the freeitsm.sql seed.
    if ($tableExists('project_roles')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM project_roles")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO project_roles (name, description, display_order) VALUES
                ('Executive', 'Owns the business case and makes the final call at each gate', 1),
                ('Senior User', 'Speaks for the people who will use what the project delivers', 2),
                ('Senior Supplier', 'Speaks for the people building or supplying it', 3),
                ('Project Manager', 'Runs the project day to day', 4),
                ('Team Manager', 'Leads a team delivering part of the work', 5),
                ('Project Assurance', 'Checks independently that the project is being run properly', 6),
                ('Project Support', 'Helps with plans, records and admin', 7),
                ('Team member', 'Does the work', 8),
                ('Stakeholder', 'Needs to be kept informed', 9)");
            $results[] = ['table' => 'project_roles', 'status' => 'seeded', 'details' => ['Inserted 9 default project roles']];
        }
    }

    // News (wiki News-Design): two topics to start with, and the seven templates that ship -
    // the templates by builtin_key, so a template someone renamed or retired is never added twice.
    if ($tableExists('news_topics') && (int) $conn->query("SELECT COUNT(*) FROM news_topics")->fetchColumn() === 0) {
        $conn->exec("INSERT INTO news_topics (name, colour, display_order) VALUES ('IT', '#2563eb', 1), ('Announcements', '#7c3aed', 2)");
        $results[] = ['table' => 'news_topics', 'status' => 'seeded', 'details' => ['Inserted 2 default news topics']];
    }
    if ($tableExists('news_templates')) {
        require_once __DIR__ . '/../../includes/services/news.php';
        $added = NewsService::seedTemplates($conn);
        if ($added > 0) $results[] = ['table' => 'news_templates', 'status' => 'seeded', 'details' => ["Inserted $added news templates"]];
    }

    // Major incidents (wiki Major-Incidents-Design): the ITIL starter - four criteria and three
    // roles, the manager the one that always exists. Into empty tables only; a team renames,
    // adds and switches off its own.
    if ($tableExists('major_incident_criteria')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM major_incident_criteria")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO major_incident_criteria (name, description, display_order) VALUES
                ('Many people or more than one site affected', 'A whole site, a whole department or a large number of people cannot work normally.', 10),
                ('A business-critical service is down or badly degraded', 'A service the organisation cannot do without for long is unavailable or barely usable.', 20),
                ('Customers or the public are affected', 'People outside the organisation notice - orders, bookings, a public website, a contracted service.', 30),
                ('Security or personal data may be at risk', 'A suspected breach, ransomware, or data that may have been seen, changed or lost.', 40)");
            $results[] = ['table' => 'major_incident_criteria', 'status' => 'seeded', 'details' => ['Inserted 4 default major incident criteria']];
        }
    }
    // Stage 5: the ITIL starter playbook - four stages, a short checklist each. A War Room channel
    // on declare (inside the team); NOT a Service Status incident: what the public reads is a
    // person's decision (the Communication card prompts for it). Nothing else changes for anyone.
    if ($tableExists('major_incident_playbooks') && $tableExists('major_incident_playbook_stages') && $tableExists('major_incident_stage_items')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM major_incident_playbooks")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO major_incident_playbooks (name, description, is_default, is_active, display_order, on_declare_channel)
                         VALUES ('Service outage', 'The ITIL starter playbook: declare, investigate, fix, monitor - then resolve and review.', 1, 1, 10, 1)");
            $pb = (int) $conn->lastInsertId();
            $stages = [
                ['Declared', 'Get the right people in and tell the people affected.', ['The manager has confirmed it is a major incident', 'Roles given: communications lead, technical lead', 'Meeting link shared', 'First update sent']],
                ['Investigating', 'Find what is wrong and what is affected.', ['Affected services and CMDB objects recorded on the ticket', 'Child tickets linked', 'The supplier contacted, if it is theirs', 'A workaround found, or ruled out']],
                ['Fix applied', 'The fix is in.', ['The fix is written on the ticket', 'A change raised if the fix changed anything', 'The people affected told the fix is in']],
                ['Monitoring', 'Make sure it stays fixed before resolving.', ['The people affected confirm it works', 'Watched for at least 30 minutes', 'Ready to resolve']],
            ];
            $sIns = $conn->prepare("INSERT INTO major_incident_playbook_stages (playbook_id, name, description, display_order) VALUES (?, ?, ?, ?)");
            $iIns = $conn->prepare("INSERT INTO major_incident_stage_items (stage_id, item, display_order) VALUES (?, ?, ?)");
            foreach ($stages as $n => [$name, $desc, $items]) {
                $sIns->execute([$pb, $name, $desc, ($n + 1) * 10]);
                $sid = (int) $conn->lastInsertId();
                foreach ($items as $k => $it) $iIns->execute([$sid, $it, ($k + 1) * 10]);
            }
            $results[] = ['table' => 'major_incident_playbooks', 'status' => 'seeded', 'details' => ['Inserted the Service outage playbook (4 stages)']];
        }
    }
    // Stage 4: the review template - the questions ITIL's major incident review asks.
    if ($tableExists('major_incident_review_questions')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM major_incident_review_questions")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO major_incident_review_questions (question, hint, display_order) VALUES
                ('What happened?', 'In order: what was seen first, what was found, what fixed it. The timeline has the times.', 10),
                ('Who and what was affected, and for how long?', 'The services, the sites, the number of people, and any cost or harm to the business.', 20),
                ('What went well?', 'What helped - so it is done again next time.', 30),
                ('What did not go well?', 'Slow steps, missing information, people not told - without blame.', 40),
                ('What will we do differently?', 'Each change that needs doing becomes an action below, with a person and a date.', 50)");
            $results[] = ['table' => 'major_incident_review_questions', 'status' => 'seeded', 'details' => ['Inserted 5 default review questions']];
        }
    }
    if ($tableExists('major_incident_roles')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM major_incident_roles")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO major_incident_roles (name, description, is_manager, is_required, display_order) VALUES
                ('Major incident manager', 'Runs the major incident from declaration to the review: decides, coordinates, keeps everyone informed.', 1, 1, 10),
                ('Communications lead', 'Writes and sends the updates to the people affected, the business and management.', 0, 0, 20),
                ('Technical lead', 'Leads the investigation and the fix, and tells the manager how it is going.', 0, 0, 30)");
            $results[] = ['table' => 'major_incident_roles', 'status' => 'seeded', 'details' => ['Inserted 3 default major incident roles']];
        }
        // Stage 3: the Communications lead is reminded when an update is due - set ONCE (a flag),
        // so an administrator who later unticks it is never overruled by the next verification.
        try {
            $flag = $conn->query("SELECT 1 FROM system_settings WHERE setting_key = 'mi_reminder_roles_seeded'")->fetchColumn();
            if (!$flag) {
                $n = $conn->exec("UPDATE major_incident_roles SET gets_update_reminders = 1 WHERE name = 'Communications lead'");
                $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('mi_reminder_roles_seeded', '1')");
                if ($n) $results[] = ['table' => 'major_incident_roles', 'status' => 'seeded', 'details' => ['Communications lead reminded when an update is due']];
            }
        } catch (Throwable $e) { /* the column arrives with this verification's column pass */ }
    }

    // Logistics (#554): the purposes, per direction, and the states with the MEANING the
    // module acts on (wiki Asset-Logistics-Design). Into empty tables only, like the others -
    // a team renames, adds and switches off its own.
    if ($tableExists('logistics_purposes')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM logistics_purposes")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO logistics_purposes (name, direction, needs_ack, display_order) VALUES
                ('New joiner',          'out',      0, 10),
                ('Repair',              'out',      0, 20),
                ('Replacement',         'out',      0, 30),
                ('Lease / rental return','out',     0, 40),
                ('Other',               'out',      0, 50),
                ('Employee exit / asset recovery', 'in', 0, 60),
                ('Repair return',       'in',       0, 70),
                ('Purchase',            'in',       0, 80),
                ('Lease',               'in',       0, 90),
                ('Other',               'in',       0, 100),
                ('Between offices',     'transfer', 0, 110)");
            $results[] = ['table' => 'logistics_purposes', 'status' => 'seeded', 'details' => ['Inserted 11 default shipment purposes']];
        }
    }
    if ($tableExists('logistics_states')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM logistics_states")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO logistics_states (name, meaning, colour, is_default, display_order) VALUES
                ('Draft',              'draft',      '#64748b', 1, 10),
                ('Ready for dispatch', 'ready',      '#2563eb', 0, 20),
                ('Dispatched',         'in_transit', '#7c3aed', 0, 30),
                ('In transit',         'in_transit', '#9333ea', 0, 40),
                ('Out for delivery',   'in_transit', '#a855f7', 0, 50),
                ('Delivered',          'delivered',  '#0891b2', 0, 60),
                ('Received',           'received',   '#16a34a', 0, 70),
                ('Delivery exception', 'exception',  '#dc2626', 0, 80),
                ('Closed',             'closed',     '#475569', 0, 90),
                ('Cancelled',          'cancelled',  '#94a3b8', 0, 100)");
            $results[] = ['table' => 'logistics_states', 'status' => 'seeded', 'details' => ['Inserted 10 default shipment states']];
        }
    }
    // Logistics: which Supplier types are couriers (LogisticsService::SETTING_COURIER_TYPES).
    // ONCE - only while the setting has never been written: reuse a type already called Courier
    // (or Couriers), else add one, and tick it. After that it is the team's choice, by id.
    if ($tableExists('logistics_services') && $tableExists('supplier_types')) {
        $set = $conn->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'logistics_courier_supplier_types'");
        $set->execute();
        if ((int) $set->fetchColumn() === 0) {
            $typeId = (int) $conn->query("SELECT id FROM supplier_types WHERE LOWER(TRIM(name)) IN ('courier', 'couriers') ORDER BY id LIMIT 1")->fetchColumn();
            $made = false;
            if ($typeId === 0) {
                $order = (int) $conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM supplier_types")->fetchColumn();
                $conn->prepare("INSERT INTO supplier_types (name, description, display_order) VALUES ('Courier', 'Carries shipments - offered as a courier in Logistics', ?)")->execute([$order]);
                $typeId = (int) $conn->lastInsertId();
                $made = true;
            }
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('logistics_courier_supplier_types', ?)")->execute([json_encode([$typeId])]);
            $results[] = ['table' => 'supplier_types', 'status' => 'seeded', 'details' => [$made ? 'Added the Courier supplier type for Logistics' : 'Marked the existing Courier supplier type for Logistics']];
        }
    }

    // Purchase order statuses (7.0.0, discussion #559): @acelr22's nine, each with the
    // fixed STAGE the module acts on - so a team can rename them or add its own without
    // breaking anything. Into an empty table only, like the others.
    if ($tableExists('purchase_order_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM purchase_order_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO purchase_order_statuses (name, stage, colour, is_default, display_order) VALUES
                ('Received',                    'new',       '#64748b', 1, 10),
                ('Registered',                  'new',       '#2563eb', 0, 20),
                ('Awaiting documentation',      'documents', '#d97706', 0, 30),
                ('Awaiting supervisor approval','approval',  '#7c3aed', 0, 40),
                ('Awaiting manager approval',   'approval',  '#9333ea', 0, 50),
                ('Returned for corrections',    'returned',  '#ea580c', 0, 60),
                ('Rejected',                    'rejected',  '#dc2626', 0, 70),
                ('Fully approved',              'approved',  '#16a34a', 0, 80),
                ('Archived',                    'archived',  '#475569', 0, 90)");
            $results[] = ['table' => 'purchase_order_statuses', 'status' => 'seeded', 'details' => ['Inserted 9 default purchase order statuses']];
        }
        // 7.0.0 stage 3 (#533): Ordered and Delivered. A status for each meaning the list does
        // not have yet, at the end - a team that already made its own (or renamed ours) is
        // left alone, because this looks for the MEANING, not the name.
        // Discussion #603: Partially delivered (after Ordered) and Completed (after Delivered),
        // the same way - by meaning, placed straight after the status they follow.
        foreach ([['ordered', 'Ordered', '#0891b2', null], ['delivered', 'Delivered', '#0d9488', null],
                  ['part_delivered', 'Partially delivered', '#0e7490', 'ordered'], ['closed', 'Completed', '#15803d', 'delivered']] as [$stage, $name, $colour, $after]) {
            $has = $conn->prepare("SELECT 1 FROM purchase_order_statuses WHERE stage = ? LIMIT 1");
            $has->execute([$stage]);
            if ($has->fetchColumn()) continue;
            $pos = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_statuses")->fetchColumn();
            if ($after) {
                $prev = $conn->prepare("SELECT MAX(display_order) FROM purchase_order_statuses WHERE stage = ?");
                $prev->execute([$after]);
                $p = $prev->fetchColumn();
                if ($p !== null && $p !== false) {
                    // Make room: everything after the one it follows moves down one place.
                    $conn->prepare("UPDATE purchase_order_statuses SET display_order = display_order + 1 WHERE display_order > ?")->execute([(int)$p]);
                    $pos = (int)$p + 1;
                }
            }
            $conn->prepare("INSERT INTO purchase_order_statuses (name, stage, colour, is_default, display_order) VALUES (?, ?, ?, 0, ?)")->execute([$name, $stage, $colour, $pos]);
            $results[] = ['table' => 'purchase_order_statuses', 'status' => 'seeded', 'details' => ["Added the status $name"]];
        }
    }

    // Discussion #603: starter lists for the roles another organisation can have on a PO, and
    // what a supplier's contact does for us. Into an empty table only - renamed, added to or
    // switched off in Purchase orders -> Settings and Contracts -> Settings.
    foreach ([
        'purchase_order_org_roles' => ['Reseller', 'Manufacturer', 'Service provider', 'Installer', 'Finance company'],
        'contact_roles'            => ['Account manager', 'Sales', 'Service and support', 'Accounts and billing'],
    ] as $tbl => $names) {
        if (!$tableExists($tbl) || (int)$conn->query("SELECT COUNT(*) FROM $tbl")->fetchColumn() > 0) continue;
        $ins = $conn->prepare("INSERT INTO $tbl (name, display_order) VALUES (?, ?)");
        foreach ($names as $i => $n) $ins->execute([$n, ($i + 1) * 10]);
        $results[] = ['table' => $tbl, 'status' => 'seeded', 'details' => ['Inserted ' . count($names) . ' starter roles']];
    }

    // PO categories (7.0.0 stage 2): a short starter list, renamed or added to in
    // Purchase orders -> Settings. Into an empty table only, like the statuses.
    if ($tableExists('purchase_order_categories')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM purchase_order_categories")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO purchase_order_categories (name, display_order) VALUES
                ('Hardware', 10), ('Software', 20), ('Services', 30), ('Other', 40)");
            $results[] = ['table' => 'purchase_order_categories', 'status' => 'seeded', 'details' => ['Inserted 4 default purchase order categories']];
        }
    }

    // Seed default domain statuses (#154) into an empty table only, the same rule
    // as ticket types below. "Letting lapse" and "Cancelled" carry
    // alerts_enabled = 0: choosing them is how an operator stops the reminders.
    if ($tableExists('domain_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM domain_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO domain_statuses (name, colour, alerts_enabled, display_order) VALUES
                ('Active',               '#16a34a', 1, 1),
                ('Transfer in progress', '#2563eb', 1, 2),
                ('Parked',               '#64748b', 1, 3),
                ('Letting lapse',        '#d97706', 0, 4),
                ('Cancelled',            '#dc2626', 0, 5)");
            $results[] = ['table' => 'domain_statuses', 'status' => 'seeded', 'details' => ['Inserted 5 default domain statuses']];
        }
    }
    // Subdomains already in the register are linked to their parents ONCE, the
    // first time Database Verification sees the column - after that, adding a
    // domain links it (includes/domains/subdomains.php). Shortest names first,
    // so in a chain (example.org, a.example.org, x.a.example.org) every one is
    // linked to the domain itself, one level deep. A marker setting stops it
    // ever running again: an operator who unlinks one is never overruled.
    try {
        $colOk = (bool)$conn->query("SHOW COLUMNS FROM domains LIKE 'parent_domain_id'")->fetch();
        $done  = $colOk && $conn->query("SELECT 1 FROM system_settings WHERE setting_key = 'domain_subdomains_linked'")->fetchColumn();
        if ($colOk && !$done) {
            require_once dirname(__DIR__, 2) . '/includes/domains/subdomains.php';
            $linked = domainLinkExistingSubdomains($conn);
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('domain_subdomains_linked', ?)")->execute([gmdate('Y-m-d H:i:s')]);
            if ($linked) $results[] = ['table' => 'domains', 'status' => 'updated', 'details' => ["Linked $linked subdomain(s) to their parent domain"]];
        }
    } catch (Throwable $e) { /* the domains table is not there yet - next run */ }
    // Access services moved from Forms to the Access module (Access-Module-Design): once,
    // the roles and module lists that reached them through Forms reach them through Access.
    require_once dirname(__DIR__, 2) . '/includes/access_module.php';
    $accessLines = accessModuleUpgrade($conn);
    if ($accessLines) $results[] = ['table' => 'rbac_role_capabilities', 'status' => 'updated', 'details' => $accessLines];
    // The certificate types a recorded certificate can be - into an empty table only.
    if ($tableExists('domain_certificate_types')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM domain_certificate_types")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO domain_certificate_types (name, display_order) VALUES
                ('DV (domain validated)', 1), ('OV (organisation validated)', 2), ('EV (extended validation)', 3),
                ('Wildcard', 4), ('Multi-domain (SAN)', 5), ('Code signing', 6), ('Email (S/MIME)', 7),
                ('Client / device', 8), ('Internal CA', 9), ('Other', 10)");
            $results[] = ['table' => 'domain_certificate_types', 'status' => 'seeded', 'details' => ['Inserted 10 certificate types']];
        }
    }

    if ($tableExists('ticket_types')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM ticket_types")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO ticket_types (name, description, is_active, display_order, tenant_id) VALUES
                ('Incident',        'Something is broken or not working as expected',   1, 10, NULL),
                ('Service Request', 'A request for something new or a standard change',  1, 20, NULL),
                ('Question',        'A general query or how-to',                         1, 30, NULL)");
            $results[] = ['table' => 'ticket_types', 'status' => 'seeded', 'details' => ['Inserted 3 default ticket types']];
        }
    }

    // GH #640: the four levels most information-security policies use, when the table is new.
    // Nothing shows until Knowledge -> Settings -> Classifications -> Use classifications is ticked.
    if ($tableExists('knowledge_classifications')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM knowledge_classifications")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO knowledge_classifications (name, colour, sort_order, is_active) VALUES
                ('Public', 'green', 10, 1), ('Internal', 'blue', 20, 1), ('Confidential', 'amber', 30, 1), ('Restricted', 'red', 40, 1)");
            $results[] = ['table' => 'knowledge_classifications', 'status' => 'seeded', 'details' => ['Inserted 4 default classifications']];
        }
    }

    // Seed default ticket origins if table is empty (GitHub #42). WhatsApp is
    // deliberately excluded here — the WhatsApp origin is owned by its own seeder
    // further down (which adds it whether or not this base set exists).
    if ($tableExists('ticket_origins')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM ticket_origins")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES
                ('Email',   'Received by email',                     10, 1, NULL),
                ('Phone',   'Logged from a phone call',              20, 1, NULL),
                ('Portal',  'Raised via the self-service portal',    30, 1, NULL),
                ('Walk-up', 'Reported in person',                    40, 1, NULL)");
            $results[] = ['table' => 'ticket_origins', 'status' => 'seeded', 'details' => ['Inserted 4 default ticket origins']];
        }
    }

    // ----------------------------------------------------------
    // Multi-tenancy foundation — unique keys + FKs for the tenant tables
    // (the $schema loop builds columns + PK only). Added idempotently.
    // ----------------------------------------------------------
    // Native LMS content. The cascades are the point: deleting a course takes its
    // lessons, their questions and those questions' answers with it, so a deleted
    // course can't leave an orphaned answer key behind.
    if ($tableExists('lms_lessons') && $tableExists('lms_courses')) {
        if (!$fkExists('lms_lessons', 'fk_lms_lessons_course')) {
            try { $conn->exec("ALTER TABLE lms_lessons ADD CONSTRAINT fk_lms_lessons_course FOREIGN KEY (course_id) REFERENCES lms_courses (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('lms_questions') && $tableExists('lms_lessons')) {
        if (!$fkExists('lms_questions', 'fk_lms_questions_lesson')) {
            try { $conn->exec("ALTER TABLE lms_questions ADD CONSTRAINT fk_lms_questions_lesson FOREIGN KEY (lesson_id) REFERENCES lms_lessons (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('lms_answers') && $tableExists('lms_questions')) {
        if (!$fkExists('lms_answers', 'fk_lms_answers_question')) {
            try { $conn->exec("ALTER TABLE lms_answers ADD CONSTRAINT fk_lms_answers_question FOREIGN KEY (question_id) REFERENCES lms_questions (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }

    // Competency tests (3.0.0). A sitting outlives its test (SET NULL): its
    // snapshot holds everything the result needs, so deleting a test never
    // deletes a candidate's result - retention does that, on its own clock.
    $ctFks = [
        ['lms_ct_test_skills',    'fk_lcts_test',     "ALTER TABLE lms_ct_test_skills ADD CONSTRAINT fk_lcts_test FOREIGN KEY (test_id) REFERENCES lms_ct_tests (id) ON DELETE CASCADE"],
        ['lms_ct_test_questions', 'fk_lcttq_test',    "ALTER TABLE lms_ct_test_questions ADD CONSTRAINT fk_lcttq_test FOREIGN KEY (test_id) REFERENCES lms_ct_tests (id) ON DELETE CASCADE"],
        ['lms_ct_test_questions', 'fk_lcttq_question',"ALTER TABLE lms_ct_test_questions ADD CONSTRAINT fk_lcttq_question FOREIGN KEY (question_id) REFERENCES lms_ct_questions (id) ON DELETE CASCADE"],
        ['lms_ct_sittings',       'fk_lcs_test',      "ALTER TABLE lms_ct_sittings ADD CONSTRAINT fk_lcs_test FOREIGN KEY (test_id) REFERENCES lms_ct_tests (id) ON DELETE SET NULL"],
    ];
    foreach ($ctFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Documents. Deleting the document takes its links with it. Note the cascade
    // runs ONE way only, deliberately: removing a link must never remove the
    // document, because something else may still be using the same file.
    if ($tableExists('document_links') && $tableExists('documents')) {
        if (!$fkExists('document_links', 'fk_document_links_document')) {
            try { $conn->exec("ALTER TABLE document_links ADD CONSTRAINT fk_document_links_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // Per-company settings. Deleting a company takes its overrides with it —
    // they would otherwise outlive it and be inherited by a reused id.
    if ($tableExists('tenant_settings') && $tableExists('tenants')) {
        if (!$fkExists('tenant_settings', 'fk_tenant_settings_tenant')) {
            try { $conn->exec("ALTER TABLE tenant_settings ADD CONSTRAINT fk_tenant_settings_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('document_text') && $tableExists('documents')) {
        if (!$fkExists('document_text', 'fk_document_text_document')) {
            try { $conn->exec("ALTER TABLE document_text ADD CONSTRAINT fk_document_text_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('document_access_log') && $tableExists('documents')) {
        if (!$fkExists('document_access_log', 'fk_document_access_document')) {
            try { $conn->exec("ALTER TABLE document_access_log ADD CONSTRAINT fk_document_access_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }

    // Ticket numbering (#1147). ticket_number_history is defined BEFORE the
    // tickets table in freeitsm.sql, so its FK cannot be inline there — same
    // reason as fk_assets_supplier.
    if ($tableExists('ticket_number_history') && $tableExists('tickets')
        && !$fkExists('ticket_number_history', 'fk_tnh_ticket')) {
        try {
            $conn->exec("ALTER TABLE ticket_number_history ADD CONSTRAINT fk_tnh_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE");
        } catch (Exception $e) {}
    }

    // Ticket classification (#1540): categories + resolution codes.
    //
    // ⚠️ The three `tickets` constraints carry NO ON DELETE action, so MySQL
    // RESTRICTs. That is deliberate and load-bearing: a category or resolution
    // code that any ticket still references cannot be deleted at all, so a
    // closed ticket keeps the label it was closed with. Lists are RETIRED
    // (is_active = 0), never removed. The settings screen checks first and
    // explains why; this is the backstop for anything that doesn't.
    //
    // The category's own type link is SET NULL instead — deleting a ticket type
    // must not silently destroy the categories underneath it. They fall back to
    // "offered for every type", which is visible and fixable.
    $ticketClassificationFks = [
        ['ticket_categories',       'fk_ticket_categories_parent',         'ticket_categories',       'parent_id',           'id', null],
        ['ticket_categories',       'fk_ticket_categories_type',           'ticket_types',            'ticket_type_id',      'id', 'SET NULL'],
        ['ticket_categories',       'fk_ticket_categories_tenant',         'tenants',                 'tenant_id',           'id', 'CASCADE'],
        ['ticket_resolution_codes', 'fk_ticket_resolution_codes_tenant',   'tenants',                 'tenant_id',           'id', 'CASCADE'],
        ['tickets',                 'fk_tickets_category',                 'ticket_categories',       'category_id',         'id', null],
        ['tickets',                 'fk_tickets_closure_category',         'ticket_categories',       'closure_category_id', 'id', null],
        ['tickets',                 'fk_tickets_resolution_code',          'ticket_resolution_codes', 'resolution_code_id',  'id', null],
    ];
    foreach ($ticketClassificationFks as [$table, $name, $refTable, $col, $refCol, $onDelete]) {
        if ($tableExists($table) && $tableExists($refTable) && !$fkExists($table, $name)) {
            $action = $onDelete ? " ON DELETE {$onDelete}" : '';
            try {
                $conn->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$refTable} ({$refCol}){$action}");
            } catch (Exception $e) {}
        }
    }

    // Change approvals and evidence (#180). A revision goes with its change, and
    // outlives its editor (SET NULL): the text stays in the evidence when the person
    // who wrote it has left.
    $changeEvidenceFks = [
        ['change_text_revisions', 'fk_ctr_change', 'changes',  'change_id', 'id', 'CASCADE'],
        ['change_text_revisions', 'fk_ctr_editor', 'analysts', 'editor_id', 'id', 'SET NULL'],
        // TRAP: no ON DELETE action = RESTRICT, deliberately. A change that has approval
        // records is evidence; a stray DELETE must fail rather than wipe them.
        ['change_approvals',      'fk_change_approvals_change',     'changes',          'change_id',     'id', null],
        ['change_approvals',      'fk_change_approvals_opened_by',  'analysts',         'opened_by_id',  'id', 'SET NULL'],
        ['change_approvals',      'fk_change_approvals_decided_by', 'analysts',         'decided_by_id', 'id', 'SET NULL'],
        ['change_approval_votes', 'fk_cav_approval',                'change_approvals', 'approval_id',   'id', 'CASCADE'],
        ['change_approval_votes', 'fk_cav_analyst',                 'analysts',         'analyst_id',    'id', 'SET NULL'],
        // Templates (#180 §8): versions RESTRICT their template (evidence); teams go with it.
        ['change_template_versions', 'fk_ctv_template',    'change_templates', 'template_id',    'id', null],
        ['change_template_versions', 'fk_ctv_created_by',  'analysts',         'created_by_id',  'id', 'SET NULL'],
        ['change_template_versions', 'fk_ctv_approved_by', 'analysts',         'approved_by_id', 'id', 'SET NULL'],
        ['change_template_teams',    'fk_ctt_template',    'change_templates', 'template_id',    'id', 'CASCADE'],
        ['change_template_teams',    'fk_ctt_team',        'teams',            'team_id',        'id', 'CASCADE'],
    ];
    foreach ($changeEvidenceFks as [$table, $name, $refTable, $col, $refCol, $onDelete]) {
        if ($tableExists($table) && $tableExists($refTable) && !$fkExists($table, $name)) {
            $action = $onDelete ? " ON DELETE {$onDelete}" : '';
            try {
                $conn->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$refTable} ({$refCol}){$action}");
            } catch (Exception $e) {}
        }
    }

    // Group catalogue approvals (GH #220). A deleted team leaves its forms and waiting
    // requests unconfigured (SET NULL) - visible as stuck, never silently approved. A
    // vote or an administrator's action goes with its request, and outlives the
    // person (SET NULL), because it is the record of a decision.
    $groupApprovalFks = [
        ['forms',                           'fk_forms_approval_team',                        'teams',            'approval_team_id', 'id', 'SET NULL'],
        ['form_submissions',                'fk_form_submissions_approval_team',             'teams',            'approval_team_id', 'id', 'SET NULL'],
        ['form_submission_votes',           'fk_form_submission_votes_submission',           'form_submissions', 'submission_id',    'id', 'CASCADE'],
        ['form_submission_votes',           'fk_form_submission_votes_analyst',              'analysts',         'analyst_id',       'id', 'SET NULL'],
        ['form_submission_approval_events', 'fk_form_submission_approval_events_submission', 'form_submissions', 'submission_id',    'id', 'CASCADE'],
        ['form_submission_approval_events', 'fk_form_submission_approval_events_analyst',    'analysts',         'analyst_id',       'id', 'SET NULL'],
    ];
    foreach ($groupApprovalFks as [$table, $name, $refTable, $col, $refCol, $onDelete]) {
        if ($tableExists($table) && $tableExists($refTable) && !$fkExists($table, $name)) {
            try {
                $conn->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$refTable} ({$refCol}) ON DELETE {$onDelete}");
            } catch (Exception $e) {}
        }
    }

    // Ticket team assignment (#1566). SET NULL, never CASCADE: deleting a team
    // must not take its tickets with it. They return to "no team", which is
    // visible on screen and fixable; vanishing is neither.
    if ($tableExists('tickets') && $tableExists('teams')
        && !$fkExists('tickets', 'fk_tickets_team')) {
        try {
            $conn->exec("ALTER TABLE tickets ADD CONSTRAINT fk_tickets_team FOREIGN KEY (assigned_team_id) REFERENCES teams (id) ON DELETE SET NULL");
        } catch (Exception $e) {}
    }

    // Manually added applications (#1549). SET NULL: deleting the analyst who
    // typed an application in must not take the application with them.
    if ($tableExists('software_inventory_apps') && $tableExists('analysts')
        && !$fkExists('software_inventory_apps', 'fk_software_apps_created_by')) {
        try {
            $conn->exec("ALTER TABLE software_inventory_apps ADD CONSTRAINT fk_software_apps_created_by FOREIGN KEY (created_by) REFERENCES analysts (id) ON DELETE SET NULL");
        } catch (Exception $e) {}
    }

    // An asset type's icon (#1146). SET NULL, never CASCADE: retiring a glyph
    // from the library must not delete the asset type that was using it.
    if ($tableExists('asset_types') && $tableExists('cmdb_icons') && !$fkExists('asset_types', 'fk_asset_types_icon')) {
        try {
            $conn->exec("ALTER TABLE asset_types ADD CONSTRAINT fk_asset_types_icon FOREIGN KEY (icon_id) REFERENCES cmdb_icons (id) ON DELETE SET NULL");
        } catch (Exception $e) {}
    }

    // Physical disks (discussion #97). Matched to its siblings asset_disks and
    // asset_devices — a plain RESTRICT, no cascade — because that is what every
    // other agent-reported child table on this install already has, and a table
    // that deletes differently from the two beside it is a surprise waiting to
    // happen. The agent clears and reinserts its own rows on every report.
    if ($tableExists('asset_physical_disks') && $tableExists('assets')
        && !$fkExists('asset_physical_disks', 'fk_asset_physical_disks_asset')) {
        try {
            $conn->exec("ALTER TABLE asset_physical_disks ADD CONSTRAINT fk_asset_physical_disks_asset FOREIGN KEY (asset_id) REFERENCES assets (id)");
        } catch (Exception $e) {}
    }

    // ── A hand-added television is not a machine that stopped reporting ──────
    //
    // Until #1583, creating an asset by hand — the Add button, a CSV import, or
    // POST /assets — stamped BOTH first_seen and last_seen with the moment it
    // was typed in, as though something had reported it. That was invisible
    // while nothing displayed last_seen, and wrong the moment #1578 put it on
    // screen: a television reads "21 days ago" in amber as if its agent had
    // gone quiet, and it has been inflating the Watchtower "not seen" count all
    // along. Every install in the wild has these, not just the one you are
    // reading this on, and nobody out there knows to go looking.
    //
    // 🔑 THIS DESTROYS NO INFORMATION. The precondition is first_seen = last_seen,
    // so the timestamp survives in first_seen — all that is removed is a
    // duplicate of it that was masquerading as an agent report.
    //
    // 🔑 EVIDENCE, NOT A HEURISTIC. Two facts together, both recorded rather
    // than inferred:
    //   1. an `asset_created` row in asset_history — written by
    //      AssetsService::createAsset() and by nothing else, so a person or an
    //      import made this record;
    //   2. first_seen = last_seen — no agent has reported it since.
    // Guessing from "it has no CPU or BIOS recorded" would have been close, and
    // close is not the same: on the install this was developed against that
    // guess caught two extra rows whose dates were seeded deliberately.
    //
    // ⚠️ Naturally idempotent, so it needs no run-once flag: after #1583 a
    // manual asset has last_seen NULL, which fails `first_seen <=> last_seen`
    // and is excluded. A second verification finds nothing.
    //
    // And if it ever did fire on a machine that genuinely reports, the next
    // agent run puts last_seen straight back.
    if ($tableExists('assets') && $tableExists('asset_history')) {
        try {
            $cleared = $conn->exec(
                "UPDATE assets a
                    SET a.last_seen = NULL
                  WHERE a.last_seen IS NOT NULL
                    AND a.first_seen <=> a.last_seen
                    AND EXISTS (SELECT 1 FROM asset_history h
                                 WHERE h.asset_id = a.id AND h.field_name = 'asset_created')"
            );
            if ($cleared > 0) {
                $results[] = ['table' => 'assets', 'status' => 'updated', 'details' => [
                    "Cleared a last_seen on $cleared hand-added asset(s) that no inventory agent had ever reported — "
                    . "they were showing as machines that had stopped reporting. The date itself is unchanged in first_seen."
                ]];
            }
        } catch (Exception $e) {
            // A repair that cannot run must never fail a verification: the
            // schema work around it is what an upgrade actually needs.
        }
    }

    // Disk hide rules (#97). CASCADE, unlike its neighbours above: an
    // asset-scoped rule is ABOUT that asset and means nothing once it is gone,
    // where a disk row is a record of what was in the machine. A rule with a
    // NULL asset_id is estate-wide and no asset's deletion touches it.
    if ($tableExists('asset_disk_hide_rules') && $tableExists('assets')
        && !$fkExists('asset_disk_hide_rules', 'fk_adhr_asset')) {
        try {
            $conn->exec("ALTER TABLE asset_disk_hide_rules ADD CONSTRAINT fk_adhr_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE");
        } catch (Exception $e) {}
    }

    // Custom asset fields. Cascades everywhere EXCEPT asset_field_values.field_id,
    // which is deliberately RESTRICT: a field is retired by setting is_deleted,
    // never dropped, because dropping it would silently destroy every answer ever
    // recorded against it. The FK is what makes that a hard guarantee rather than
    // a convention. See docs/design/flexible-asset-fields.md §3.1.
    $assetFieldFks = [
        ['asset_fields',           'fk_asset_fields_tenant',       'tenants',           'tenant_id',             'id', 'CASCADE'],
        ['asset_field_options',    'fk_asset_field_options_field', 'asset_fields',      'field_id',              'id', 'CASCADE'],
        ['asset_field_sets',       'fk_asset_field_sets_tenant',   'tenants',           'tenant_id',             'id', 'CASCADE'],
        ['asset_field_set_fields', 'fk_afsf_set',                  'asset_field_sets',  'set_id',                'id', 'CASCADE'],
        ['asset_field_set_fields', 'fk_afsf_field',                'asset_fields',      'field_id',              'id', 'CASCADE'],
        ['asset_type_field_sets',  'fk_atfs_type',                 'asset_types',       'asset_type_id',         'id', 'CASCADE'],
        ['asset_type_field_sets',  'fk_atfs_set',                  'asset_field_sets',  'set_id',                'id', 'CASCADE'],
        ['asset_type_layout',      'fk_atl_type',                  'asset_types',       'asset_type_id',         'id', 'CASCADE'],
        ['asset_type_expected_fields', 'fk_ate_type',              'asset_types',       'asset_type_id',         'id', 'CASCADE'],   // GH #404
        ['asset_field_not_applicable', 'fk_afna_asset',            'assets',            'asset_id',              'id', 'CASCADE'],   // GH #404
        // Consumables (5.8.0). The ledger's keys are RESTRICT on purpose: an item or a store with
        // history is retired (is_active = 0), never deleted - deleting would take the ledger with it.
        ['consumable_items',        'fk_consumable_items_type',         'consumable_types',     'type_id',     'id', 'SET NULL'],
        ['consumable_stock',        'fk_consumable_stock_item',         'consumable_items',     'item_id',     'id', 'RESTRICT'],
        ['consumable_stock',        'fk_consumable_stock_store',        'consumable_stores',    'store_id',    'id', 'RESTRICT'],
        ['consumable_counts',       'fk_consumable_counts_store',       'consumable_stores',    'store_id',    'id', 'RESTRICT'],
        ['consumable_count_lines',  'fk_consumable_count_lines_count',  'consumable_counts',    'count_id',    'id', 'RESTRICT'],
        ['consumable_count_lines',  'fk_consumable_count_lines_item',   'consumable_items',     'item_id',     'id', 'RESTRICT'],
        ['consumable_movements',    'fk_consumable_movements_item',     'consumable_items',     'item_id',     'id', 'RESTRICT'],
        ['consumable_movements',    'fk_consumable_movements_store',    'consumable_stores',    'store_id',    'id', 'RESTRICT'],
        ['consumable_movements',    'fk_consumable_movements_reverses', 'consumable_movements', 'reverses_id', 'id', 'RESTRICT'],
        ['consumable_deliveries',   'fk_consumable_deliveries_store',   'consumable_stores',    'store_id',    'id', 'RESTRICT'],
        ['consumable_movements',    'fk_consumable_movements_delivery', 'consumable_deliveries','delivery_id', 'id', 'RESTRICT'],
        ['consumable_field_options','fk_consumable_field_options_field','consumable_fields',    'field_id',    'id', 'CASCADE'],
        ['consumable_field_values', 'fk_cfv_item',                      'consumable_items',     'item_id',     'id', 'CASCADE'],
        ['consumable_field_values', 'fk_consumable_fv_field',           'consumable_fields',    'field_id',    'id', 'RESTRICT'],
        // GH #200 parts C and D: a connection or a review case goes with either asset.
        ['asset_connections',      'fk_asset_connections_asset',   'assets',            'asset_id',              'id', 'CASCADE'],
        ['asset_connections',      'fk_asset_connections_other',   'assets',            'connected_asset_id',    'id', 'CASCADE'],
        ['asset_review_items',     'fk_asset_review_asset',        'assets',            'asset_id',              'id', 'CASCADE'],
        // GH #199: a connection's estate goes with it; a VM's disks, adapters and placements with the VM.
        ['virt_clusters',         'fk_virt_clusters_conn',     'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_storage_volumes',  'fk_virt_storage_conn',      'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_hosts',            'fk_virt_hosts_conn',        'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_cluster_roles',    'fk_virt_roles_conn',        'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_vms',              'fk_virt_vms_conn',          'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_reports',          'fk_virt_reports_conn',      'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_identity_reviews', 'fk_virt_reviews_conn',      'virt_connections', 'connection_id',         'id', 'CASCADE'],
        ['virt_vm_disks',         'fk_virt_vm_disks_vm',       'virt_vms',         'vm_id',                 'id', 'CASCADE'],
        ['virt_vm_networks',      'fk_virt_vm_networks_vm',    'virt_vms',         'vm_id',                 'id', 'CASCADE'],
        ['virt_placements',       'fk_virt_placements_vm',     'virt_vms',         'vm_id',                 'id', 'CASCADE'],
        // GH #201: the link history goes only if the asset itself does (a merge moves it first).
        ['asset_ci_links',         'fk_asset_ci_links_asset',      'assets',            'asset_id',              'id', 'CASCADE'],
        // #607: a VM's asset link goes with the asset (a merge moves it first).
        ['asset_vm_links',         'fk_asset_vm_links_asset',      'assets',            'asset_id',              'id', 'CASCADE'],
        ['asset_review_items',     'fk_asset_review_other',        'assets',            'other_asset_id',        'id', 'CASCADE'],
        ['asset_merges',           'fk_asset_merges_into',         'assets',            'into_asset_id',         'id', 'CASCADE'],
        ['asset_protected_fields', 'fk_asset_protected_asset',     'assets',            'asset_id',              'id', 'CASCADE'],
        ['user_protected_fields',  'fk_user_protected_user',       'users',             'user_id',               'id', 'CASCADE'],   // GH #658
        ['asset_field_set_assets', 'fk_afsa_asset',                'assets',            'asset_id',              'id', 'CASCADE'],
        ['asset_field_set_assets', 'fk_afsa_set',                  'asset_field_sets',  'set_id',                'id', 'CASCADE'],
        ['asset_field_set_assets', 'fk_afsa_analyst',              'analysts',          'created_by_analyst_id', 'id', 'SET NULL'],
        ['asset_field_values',     'fk_afv_asset',                 'assets',            'asset_id',              'id', 'CASCADE'],
        ['asset_field_values',     'fk_afv_field',                 'asset_fields',      'field_id',              'id', null],
    ];
    foreach ($assetFieldFks as [$table, $name, $refTable, $col, $refCol, $onDelete]) {
        if ($tableExists($table) && $tableExists($refTable) && !$fkExists($table, $name)) {
            $action = $onDelete ? " ON DELETE {$onDelete}" : '';
            try {
                $conn->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$refTable} ({$refCol}){$action}");
            } catch (Exception $e) {}
        }
    }

    // Asset import. A run OUTLIVES its profile (SET NULL): deleting the saved
    // mapping must not erase the history of what it did, or the holding area of
    // rows it could not import.
    $assetImportFks = [
        ['asset_import_profiles',    'fk_aip_tenant',      'tenants',               'tenant_id',             'id', 'CASCADE'],
        ['asset_import_profiles',    'fk_aip_type',        'asset_types',           'default_asset_type_id', 'id', 'SET NULL'],
        ['asset_import_profiles',    'fk_aip_status',      'asset_status_types',    'default_status_id',     'id', 'SET NULL'],
        ['asset_import_profiles',    'fk_aip_set',         'asset_field_sets',      'apply_field_set_id',    'id', 'SET NULL'],
        ['asset_import_mappings',    'fk_aim_profile',     'asset_import_profiles', 'profile_id',            'id', 'CASCADE'],
        ['asset_import_runs',        'fk_air_profile',     'asset_import_profiles', 'profile_id',            'id', 'SET NULL'],
        ['asset_import_run_entries', 'fk_aire_run',        'asset_import_runs',     'run_id',                'id', 'CASCADE'],
    ];
    foreach ($assetImportFks as [$table, $name, $refTable, $col, $refCol, $onDelete]) {
        if ($tableExists($table) && $tableExists($refTable) && !$fkExists($table, $name)) {
            $action = $onDelete ? " ON DELETE {$onDelete}" : '';
            try {
                $conn->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$refTable} ({$refCol}){$action}");
            } catch (Exception $e) {}
        }
    }

    // RBAC Layer 2. Cascades keep the join tables clean: deleting a role, an
    // analyst or a team removes the assignments that pointed at it.
    if ($tableExists('rbac_role_capabilities') && $tableExists('rbac_roles')) {
        if (!$fkExists('rbac_role_capabilities', 'fk_rrc_role')) {
            try { $conn->exec("ALTER TABLE rbac_role_capabilities ADD CONSTRAINT fk_rrc_role FOREIGN KEY (role_id) REFERENCES rbac_roles (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('rbac_analyst_roles') && $tableExists('rbac_roles') && $tableExists('analysts')) {
        if (!$fkExists('rbac_analyst_roles', 'fk_rar_analyst')) {
            try { $conn->exec("ALTER TABLE rbac_analyst_roles ADD CONSTRAINT fk_rar_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('rbac_analyst_roles', 'fk_rar_role')) {
            try { $conn->exec("ALTER TABLE rbac_analyst_roles ADD CONSTRAINT fk_rar_role FOREIGN KEY (role_id) REFERENCES rbac_roles (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // 3.5.0: SSO group -> team mappings and seen groups go with their provider / team.
    foreach ([['sso_group_teams', 'fk_sso_group_teams_provider', 'provider_id', 'auth_providers'],
              ['sso_group_teams', 'fk_sso_group_teams_team', 'team_id', 'teams'],
              ['sso_groups_seen', 'fk_sso_groups_seen_provider', 'provider_id', 'auth_providers'],
              // Entra directory groups go with their provider; memberships with the group and the person.
              ['directory_groups', 'fk_directory_groups_provider', 'provider_id', 'auth_providers'],
              ['directory_group_members', 'fk_dgm_group', 'group_id', 'directory_groups'],
              ['directory_group_members', 'fk_dgm_user', 'user_id', 'users']] as [$t, $fk, $col, $ref]) {
        if ($tableExists($t) && $tableExists($ref) && !$fkExists($t, $fk)) {
            try { $conn->exec("ALTER TABLE $t ADD CONSTRAINT $fk FOREIGN KEY ($col) REFERENCES $ref (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // 3.5.0 (PR #174): an API-managed role goes with the analyst it belongs to.
    if ($tableExists('rbac_roles') && $tableExists('analysts')) {
        if (!$fkExists('rbac_roles', 'fk_rbac_roles_managed_analyst')) {
            try { $conn->exec("ALTER TABLE rbac_roles ADD CONSTRAINT fk_rbac_roles_managed_analyst FOREIGN KEY (managed_for_analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // Search corpus. The cascade is the point, not tidiness: a corpus row holds a
    // COPY of ticket content that is searchable outside the ticket's own access
    // check, so a deleted ticket whose text is still findable would be a
    // data-protection problem rather than an untidy table.
    if ($tableExists('search_documents') && $tableExists('tickets')) {
        if (!$fkExists('search_documents', 'fk_search_docs_ticket')) {
            try { $conn->exec("ALTER TABLE search_documents ADD CONSTRAINT fk_search_docs_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('rbac_team_roles') && $tableExists('rbac_roles') && $tableExists('teams')) {
        if (!$fkExists('rbac_team_roles', 'fk_rtr_team')) {
            try { $conn->exec("ALTER TABLE rbac_team_roles ADD CONSTRAINT fk_rtr_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('rbac_team_roles', 'fk_rtr_role')) {
            try { $conn->exec("ALTER TABLE rbac_team_roles ADD CONSTRAINT fk_rtr_role FOREIGN KEY (role_id) REFERENCES rbac_roles (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }

    if ($tableExists('tenant_domains') && $tableExists('tenants')) {
        if (!$idxExists('tenant_domains', 'uq_tenant_domains_domain')) {
            try { $conn->exec("ALTER TABLE tenant_domains ADD UNIQUE KEY uq_tenant_domains_domain (domain)"); } catch (Exception $e) {}
        }
        if (!$fkExists('tenant_domains', 'fk_tenant_domains_tenant')) {
            try { $conn->exec("ALTER TABLE tenant_domains ADD CONSTRAINT fk_tenant_domains_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('tenant_sender_addresses') && $tableExists('tenants')) {
        if (!$idxExists('tenant_sender_addresses', 'uq_tenant_sender_email')) {
            try { $conn->exec("ALTER TABLE tenant_sender_addresses ADD UNIQUE KEY uq_tenant_sender_email (email)"); } catch (Exception $e) {}
        }
        if (!$fkExists('tenant_sender_addresses', 'fk_tenant_sender_tenant')) {
            try { $conn->exec("ALTER TABLE tenant_sender_addresses ADD CONSTRAINT fk_tenant_sender_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // GH #228: both ends of a support link go with their company. The unique pair
    // and the index come from db_verify_indexes.php.
    if ($tableExists('tenant_support_links') && $tableExists('tenants')) {
        foreach (['supporter', 'supported'] as $end) {
            if (!$fkExists('tenant_support_links', "fk_tenant_support_$end")) {
                try { $conn->exec("DELETE l FROM tenant_support_links l LEFT JOIN tenants t ON t.id = l.{$end}_tenant_id WHERE t.id IS NULL"); } catch (Exception $e) {}
                try { $conn->exec("ALTER TABLE tenant_support_links ADD CONSTRAINT fk_tenant_support_$end FOREIGN KEY ({$end}_tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
            }
        }
    }
    // Messaging channels (WhatsApp etc.): tenant index + FK (pinned company), and the
    // sender-phone → company map FK. Mirrors target_mailboxes / tenant_sender_addresses.
    if ($tableExists('messaging_channels') && $tableExists('tenants') && $colExists('messaging_channels', 'tenant_id')) {
        if (!$idxExists('messaging_channels', 'ix_messaging_channels_tenant_id')) {
            try { $conn->exec("ALTER TABLE messaging_channels ADD KEY ix_messaging_channels_tenant_id (tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('messaging_channels', 'fk_messaging_channels_tenant')) {
            try { $conn->exec("ALTER TABLE messaging_channels ADD CONSTRAINT fk_messaging_channels_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('tenant_channel_senders') && $tableExists('tenants')) {
        if (!$idxExists('tenant_channel_senders', 'uq_tenant_channel_sender_identifier')) {
            try { $conn->exec("ALTER TABLE tenant_channel_senders ADD UNIQUE KEY uq_tenant_channel_sender_identifier (identifier)"); } catch (Exception $e) {}
        }
        if (!$fkExists('tenant_channel_senders', 'fk_tenant_channel_sender_tenant')) {
            try { $conn->exec("ALTER TABLE tenant_channel_senders ADD CONSTRAINT fk_tenant_channel_sender_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('messaging_templates') && $tableExists('tenants') && $colExists('messaging_templates', 'tenant_id')) {
        if (!$idxExists('messaging_templates', 'ix_messaging_templates_tenant_id')) {
            try { $conn->exec("ALTER TABLE messaging_templates ADD KEY ix_messaging_templates_tenant_id (tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('messaging_templates', 'fk_messaging_templates_tenant')) {
            try { $conn->exec("ALTER TABLE messaging_templates ADD CONSTRAINT fk_messaging_templates_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // Telegram chat-identity links (PR #159). CASCADE both ways: deleting the
    // matched person, or the channel, drops the link rather than leaving it
    // dangling - a dangling link would resolve a chat to an id that is gone.
    // Proxmox servers: nodes and VMs belong to one server and go with it on delete.
    foreach (['proxmox_nodes', 'proxmox_vms'] as $pxTable) {
        $pxFk = 'fk_' . $pxTable . '_connection';
        if ($tableExists($pxTable) && $tableExists('proxmox_connections') && !$fkExists($pxTable, $pxFk)) {
            try { $conn->exec("ALTER TABLE {$pxTable} ADD CONSTRAINT {$pxFk} FOREIGN KEY (connection_id) REFERENCES proxmox_connections (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // vCloud Director servers: VMs and edge gateways belong to one server.
    foreach (['vcloud_vms', 'vcloud_edge_gateways'] as $vcTable) {
        $vcFk = 'fk_' . $vcTable . '_connection';
        if ($tableExists($vcTable) && $tableExists('vcloud_connections') && !$fkExists($vcTable, $vcFk)) {
            try { $conn->exec("ALTER TABLE {$vcTable} ADD CONSTRAINT {$vcFk} FOREIGN KEY (connection_id) REFERENCES vcloud_connections (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('messaging_identity_links') && $tableExists('users') && $colExists('messaging_identity_links', 'user_id')) {
        if (!$fkExists('messaging_identity_links', 'fk_messaging_identity_links_user')) {
            try { $conn->exec("ALTER TABLE messaging_identity_links ADD CONSTRAINT fk_messaging_identity_links_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('messaging_identity_links') && $tableExists('messaging_channels') && $colExists('messaging_identity_links', 'channel_id')) {
        if (!$fkExists('messaging_identity_links', 'fk_messaging_identity_links_channel')) {
            try { $conn->exec("ALTER TABLE messaging_identity_links ADD CONSTRAINT fk_messaging_identity_links_channel FOREIGN KEY (channel_id) REFERENCES messaging_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // Web chat widget → its messaging channel (1:1). CASCADE so deleting the channel
    // removes its widget config. The two UNIQUE keys are built from $uniqueIndexes below.
    if ($tableExists('webchat_widgets') && $tableExists('messaging_channels') && $colExists('webchat_widgets', 'channel_id')) {
        if (!$fkExists('webchat_widgets', 'fk_webchat_widget_channel')) {
            try { $conn->exec("ALTER TABLE webchat_widgets ADD CONSTRAINT fk_webchat_widget_channel FOREIGN KEY (channel_id) REFERENCES messaging_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // Web chat conversation → its channel. CASCADE so removing the widget/channel clears
    // its conversations. The token UNIQUE key is built from $uniqueIndexes below.
    if ($tableExists('webchat_conversations') && $tableExists('messaging_channels') && $colExists('webchat_conversations', 'channel_id')) {
        if (!$idxExists('webchat_conversations', 'ix_webchat_conversation_channel')) {
            try { $conn->exec("ALTER TABLE webchat_conversations ADD KEY ix_webchat_conversation_channel (channel_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('webchat_conversations', 'ix_webchat_conversation_ticket')) {
            try { $conn->exec("ALTER TABLE webchat_conversations ADD KEY ix_webchat_conversation_ticket (ticket_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('webchat_conversations', 'fk_webchat_conversation_channel')) {
            try { $conn->exec("ALTER TABLE webchat_conversations ADD CONSTRAINT fk_webchat_conversation_channel FOREIGN KEY (channel_id) REFERENCES messaging_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // Web chat pre-ticket transcript → its conversation. CASCADE with the conversation.
    if ($tableExists('webchat_messages') && $tableExists('webchat_conversations') && $colExists('webchat_messages', 'conversation_id')) {
        if (!$idxExists('webchat_messages', 'ix_webchat_messages_conversation')) {
            try { $conn->exec("ALTER TABLE webchat_messages ADD KEY ix_webchat_messages_conversation (conversation_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('webchat_messages', 'fk_webchat_messages_conversation')) {
            try { $conn->exec("ALTER TABLE webchat_messages ADD CONSTRAINT fk_webchat_messages_conversation FOREIGN KEY (conversation_id) REFERENCES webchat_conversations (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // ── War room ──────────────────────────────────────────────────────────────
    //
    // Channels. team_id and dm_key are each UNIQUE over a NULLABLE column, which
    // MySQL lets repeat NULLs — so "one channel per team" and "one DM per pair"
    // are enforced without constraining the other kinds. The DM one matters more
    // than it looks: without it, two people opening a DM with each other at the
    // same moment end up with one conversation each.
    if ($tableExists('warroom_channels')) {
        if ($tableExists('teams') && !$idxExists('warroom_channels', 'uq_warroom_channels_team')) {
            try { $conn->exec("ALTER TABLE warroom_channels ADD UNIQUE KEY uq_warroom_channels_team (team_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_channels', 'uq_warroom_channels_dm')) {
            try { $conn->exec("ALTER TABLE warroom_channels ADD UNIQUE KEY uq_warroom_channels_dm (dm_key)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_channels', 'ix_warroom_channels_kind')) {
            try { $conn->exec("ALTER TABLE warroom_channels ADD KEY ix_warroom_channels_kind (kind, archived_datetime)"); } catch (Exception $e) {}
        }
        // CASCADE: a team channel goes with its team, which is what keeps a team
        // channel from being orphaned or renamed into a lie.
        if ($tableExists('teams') && !$fkExists('warroom_channels', 'fk_warroom_channels_team')) {
            try { $conn->exec("ALTER TABLE warroom_channels ADD CONSTRAINT fk_warroom_channels_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        // SET NULL: a channel must outlive whoever opened it.
        if ($tableExists('analysts') && !$fkExists('warroom_channels', 'fk_warroom_channels_creator')) {
            try { $conn->exec("ALTER TABLE warroom_channels ADD CONSTRAINT fk_warroom_channels_creator FOREIGN KEY (created_by) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        // The all-hands room. Seeded here as well as in freeitsm.sql so an
        // installation grown by Database Verification gets one too.
        try {
            $conn->exec(
                "INSERT INTO warroom_channels (kind, created_datetime)
                 SELECT 'all', UTC_TIMESTAMP() FROM DUAL
                  WHERE NOT EXISTS (SELECT 1 FROM warroom_channels WHERE kind = 'all')"
            );
        } catch (Exception $e) {}
    }
    if ($tableExists('warroom_channel_members') && $tableExists('warroom_channels')) {
        if (!$idxExists('warroom_channel_members', 'uq_warroom_member')) {
            try { $conn->exec("ALTER TABLE warroom_channel_members ADD UNIQUE KEY uq_warroom_member (channel_id, analyst_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_channel_members', 'ix_warroom_member_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_channel_members ADD KEY ix_warroom_member_analyst (analyst_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_channel_members', 'fk_warroom_member_channel')) {
            try { $conn->exec("ALTER TABLE warroom_channel_members ADD CONSTRAINT fk_warroom_member_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_channel_members', 'fk_warroom_member_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_channel_members ADD CONSTRAINT fk_warroom_member_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // War room messages → their channel and their author.
    //
    // The two rules are deliberately different, and the difference is the point:
    //   channel_id CASCADE  — delete a channel and its conversation goes with it.
    //   analyst_id SET NULL — delete an analyst and the conversation SURVIVES.
    //                        These messages are the record of what was said during
    //                        an incident; losing half of it because somebody left
    //                        the company would be the wrong trade. Orphaned rows
    //                        render as "Former analyst".
    if ($tableExists('warroom_messages')) {
        // ONE-TIME MIGRATION. The first cut of the war room hung messages directly
        // off team_id, because a channel was a team and nothing else. Channels are
        // rows now, so every existing message needs pointing at one — and it must
        // happen BEFORE the FK below, or the constraint fails on rows with a NULL
        // channel_id and the whole table silently keeps the old shape.
        if ($colExists('warroom_messages', 'team_id') && $colExists('warroom_messages', 'channel_id')
            && $tableExists('warroom_channels')) {
            try {
                // Make sure a channel exists for every team that has messages,
                // then point the messages at it. All-hands (team_id IS NULL) goes
                // to the seeded 'all' row.
                $conn->exec(
                    "INSERT INTO warroom_channels (kind, team_id, created_datetime)
                     SELECT DISTINCT 'team', m.team_id, UTC_TIMESTAMP()
                       FROM warroom_messages m
                      WHERE m.team_id IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM warroom_channels c
                                         WHERE c.kind = 'team' AND c.team_id = m.team_id)"
                );
                $moved = (int) $conn->exec(
                    "UPDATE warroom_messages m
                       JOIN warroom_channels c
                         ON (m.team_id IS NULL AND c.kind = 'all')
                         OR (m.team_id IS NOT NULL AND c.kind = 'team' AND c.team_id = m.team_id)
                        SET m.channel_id = c.id
                      WHERE m.channel_id IS NULL"
                );
                if ($moved > 0) {
                    $results[] = ['table' => 'warroom_messages', 'status' => 'migrated', 'details' => ["Moved $moved war room message(s) onto the new channel records"]];
                }
                // Only once every row has a home. A leftover NULL means a team was
                // deleted between the two statements; leaving the column in place
                // is safer than dropping it with data still hanging off it.
                $orphans = (int) $conn->query("SELECT COUNT(*) FROM warroom_messages WHERE channel_id IS NULL")->fetchColumn();
                if ($orphans === 0) {
                    try { $conn->exec("ALTER TABLE warroom_messages DROP FOREIGN KEY fk_warroom_messages_team"); } catch (Exception $e) {}
                    try { $conn->exec("ALTER TABLE warroom_messages DROP INDEX ix_warroom_messages_team"); } catch (Exception $e) {}
                    try { $conn->exec("ALTER TABLE warroom_messages DROP COLUMN team_id"); } catch (Exception $e) {}
                }
            } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_messages', 'ix_warroom_messages_channel')) {
            // (channel_id, id) — every read is "this channel, newer than id N".
            try { $conn->exec("ALTER TABLE warroom_messages ADD KEY ix_warroom_messages_channel (channel_id, id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_messages', 'ix_warroom_messages_created')) {
            // Retention deletes by age across every channel at once.
            try { $conn->exec("ALTER TABLE warroom_messages ADD KEY ix_warroom_messages_created (created_datetime)"); } catch (Exception $e) {}
        }
        if ($colExists('warroom_messages', 'reply_to_id') && !$idxExists('warroom_messages', 'ix_warroom_messages_reply')) {
            // Warbot's reply points at the message it answers; the lookup is also
            // what stops a retried trigger posting the same answer twice.
            try { $conn->exec("ALTER TABLE warroom_messages ADD KEY ix_warroom_messages_reply (reply_to_id)"); } catch (Exception $e) {}
        }
        if ($tableExists('warroom_channels') && !$fkExists('warroom_messages', 'fk_warroom_messages_channel')) {
            try { $conn->exec("ALTER TABLE warroom_messages ADD CONSTRAINT fk_warroom_messages_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_messages', 'fk_warroom_messages_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_messages ADD CONSTRAINT fk_warroom_messages_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        // Who deleted a message. SET NULL, like the author: the tombstone must
        // outlive the person, or deleting a leaver would turn "deleted by Sarah"
        // back into an unexplained gap.
        if ($tableExists('analysts') && $colExists('warroom_messages', 'deleted_by')
            && !$fkExists('warroom_messages', 'fk_warroom_messages_deleter')) {
            try { $conn->exec("ALTER TABLE warroom_messages ADD CONSTRAINT fk_warroom_messages_deleter FOREIGN KEY (deleted_by) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('warroom_mentions') && $tableExists('warroom_messages')) {
        if (!$idxExists('warroom_mentions', 'uq_warroom_mention')) {
            // One row per (message, person), however many times their name appears.
            try { $conn->exec("ALTER TABLE warroom_mentions ADD UNIQUE KEY uq_warroom_mention (message_id, analyst_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_mentions', 'ix_warroom_mentions_analyst')) {
            // The notifications panel asks "mine, newest first".
            try { $conn->exec("ALTER TABLE warroom_mentions ADD KEY ix_warroom_mentions_analyst (analyst_id, id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_mentions', 'fk_warroom_mentions_message')) {
            try { $conn->exec("ALTER TABLE warroom_mentions ADD CONSTRAINT fk_warroom_mentions_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_mentions', 'fk_warroom_mentions_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_mentions ADD CONSTRAINT fk_warroom_mentions_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // 5.9.0: reactions. The indexes come from db_verify_indexes.php. quote_of_id has
    // NO foreign key on purpose - see freeitsm.sql.
    if ($tableExists('warroom_reactions') && $tableExists('warroom_messages')) {
        if (!$fkExists('warroom_reactions', 'fk_warroom_reactions_message')) {
            try { $conn->exec("ALTER TABLE warroom_reactions ADD CONSTRAINT fk_warroom_reactions_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_reactions', 'fk_warroom_reactions_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_reactions ADD CONSTRAINT fk_warroom_reactions_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // 5.9.0: Files cards go with their message.
    if ($tableExists('warroom_file_links') && $tableExists('warroom_messages')
        && !$fkExists('warroom_file_links', 'fk_warroom_file_links_message')) {
        try { $conn->exec("ALTER TABLE warroom_file_links ADD CONSTRAINT fk_warroom_file_links_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
    }
    // 5.9.0: Seen by - read marks go with their analyst and channel.
    if ($tableExists('warroom_read_marks')) {
        if ($tableExists('analysts') && !$fkExists('warroom_read_marks', 'fk_warroom_read_marks_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_read_marks ADD CONSTRAINT fk_warroom_read_marks_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('warroom_channels') && !$fkExists('warroom_read_marks', 'fk_warroom_read_marks_channel')) {
            try { $conn->exec("ALTER TABLE warroom_read_marks ADD CONSTRAINT fk_warroom_read_marks_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // 5.9.0: translations go with their message.
    if ($tableExists('warroom_translations') && $tableExists('warroom_messages')
        && !$fkExists('warroom_translations', 'fk_warroom_translations_message')) {
        try { $conn->exec("ALTER TABLE warroom_translations ADD CONSTRAINT fk_warroom_translations_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
    }
    // 5.9.0: pins and saved messages.
    if ($tableExists('warroom_pins') && $tableExists('warroom_messages')) {
        if ($tableExists('warroom_channels') && !$fkExists('warroom_pins', 'fk_warroom_pins_channel')) {
            try { $conn->exec("ALTER TABLE warroom_pins ADD CONSTRAINT fk_warroom_pins_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_pins', 'fk_warroom_pins_message')) {
            try { $conn->exec("ALTER TABLE warroom_pins ADD CONSTRAINT fk_warroom_pins_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_pins', 'fk_warroom_pins_by')) {
            try { $conn->exec("ALTER TABLE warroom_pins ADD CONSTRAINT fk_warroom_pins_by FOREIGN KEY (pinned_by) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('warroom_saved') && $tableExists('warroom_messages')) {
        if ($tableExists('analysts') && !$fkExists('warroom_saved', 'fk_warroom_saved_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_saved ADD CONSTRAINT fk_warroom_saved_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_saved', 'fk_warroom_saved_message')) {
            try { $conn->exec("ALTER TABLE warroom_saved ADD CONSTRAINT fk_warroom_saved_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('warroom_attachments') && $tableExists('warroom_messages')) {
        if (!$idxExists('warroom_attachments', 'ix_warroom_attachments_message')) {
            try { $conn->exec("ALTER TABLE warroom_attachments ADD KEY ix_warroom_attachments_message (message_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_attachments', 'ix_warroom_attachments_stored')) {
            // Retention looks a file up by its stored name before unlinking it.
            try { $conn->exec("ALTER TABLE warroom_attachments ADD KEY ix_warroom_attachments_stored (stored_name)"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_attachments', 'fk_warroom_attachments_message')) {
            try { $conn->exec("ALTER TABLE warroom_attachments ADD CONSTRAINT fk_warroom_attachments_message FOREIGN KEY (message_id) REFERENCES warroom_messages (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('warroom_reads') && $tableExists('warroom_channels')) {
        if (!$idxExists('warroom_reads', 'uq_warroom_read')) {
            // UNIQUE is what makes marking-as-read an upsert rather than a row per poll.
            try { $conn->exec("ALTER TABLE warroom_reads ADD UNIQUE KEY uq_warroom_read (analyst_id, channel_id)"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_reads', 'fk_warroom_reads_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_reads ADD CONSTRAINT fk_warroom_reads_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('warroom_reads', 'fk_warroom_reads_channel')) {
            try { $conn->exec("ALTER TABLE warroom_reads ADD CONSTRAINT fk_warroom_reads_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // War room presence. UNIQUE on analyst_id is what makes the heartbeat an
    // upsert — without it a long-running poll would add a row per request.
    // Presence is ephemeral, so both parents CASCADE/SET NULL freely.
    if ($tableExists('warroom_presence')) {
        // Same one-time move as messages: presence used to record which TEAM you
        // were in, and now records which CHANNEL. Presence is ephemeral, so there
        // is nothing worth migrating — the column is replaced, not backfilled.
        if ($colExists('warroom_presence', 'team_id') && $colExists('warroom_presence', 'channel_id')) {
            try { $conn->exec("ALTER TABLE warroom_presence DROP FOREIGN KEY fk_warroom_presence_team"); } catch (Exception $e) {}
            try { $conn->exec("ALTER TABLE warroom_presence DROP COLUMN team_id"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_presence', 'uq_warroom_presence')) {
            try { $conn->exec("ALTER TABLE warroom_presence ADD UNIQUE KEY uq_warroom_presence (analyst_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('warroom_presence', 'ix_warroom_presence_last_seen')) {
            try { $conn->exec("ALTER TABLE warroom_presence ADD KEY ix_warroom_presence_last_seen (last_seen)"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('warroom_presence', 'fk_warroom_presence_analyst')) {
            try { $conn->exec("ALTER TABLE warroom_presence ADD CONSTRAINT fk_warroom_presence_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('warroom_channels') && !$fkExists('warroom_presence', 'fk_warroom_presence_channel')) {
            try { $conn->exec("ALTER TABLE warroom_presence ADD CONSTRAINT fk_warroom_presence_channel FOREIGN KEY (channel_id) REFERENCES warroom_channels (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // Web chat widget → its optional business-hours calendar (SET NULL if the calendar goes).
    if ($tableExists('webchat_widgets') && $tableExists('sla_calendars') && $colExists('webchat_widgets', 'business_calendar_id')) {
        if (!$fkExists('webchat_widgets', 'fk_webchat_widget_calendar')) {
            try { $conn->exec("ALTER TABLE webchat_widgets ADD CONSTRAINT fk_webchat_widget_calendar FOREIGN KEY (business_calendar_id) REFERENCES sla_calendars (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // Seed the WhatsApp ticket origin (global default) if absent, so channel tickets
    // can be tagged by origin out of the box. Single-company installs see it like any
    // other origin; it can be hidden per-company via the add+hide model.
    if ($tableExists('ticket_origins')) {
        try {
            $chk = $conn->prepare("SELECT COUNT(*) FROM ticket_origins WHERE name = 'WhatsApp' AND tenant_id IS NULL");
            $chk->execute();
            if ((int) $chk->fetchColumn() === 0) {
                $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('WhatsApp', 'Messages received via WhatsApp', 50, 1, NULL)");
                $results[] = ['table' => 'ticket_origins', 'status' => 'updated', 'details' => ['Seeded the WhatsApp ticket origin']];
            }
        } catch (Exception $e) {}
        // Web chat origin — same treatment, for tickets raised from a website chat widget.
        try {
            $chk = $conn->prepare("SELECT COUNT(*) FROM ticket_origins WHERE name = 'Web chat' AND tenant_id IS NULL");
            $chk->execute();
            if ((int) $chk->fetchColumn() === 0) {
                $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('Web chat', 'Messages received via the website chat widget', 51, 1, NULL)");
                $results[] = ['table' => 'ticket_origins', 'status' => 'updated', 'details' => ['Seeded the Web chat ticket origin']];
            }
        } catch (Exception $e) {}
        // Slack origin — for tickets raised from a message in a Slack channel.
        // Without it getChannelOriginId() returns null and Slack tickets have no
        // origin at all, so they vanish from any report grouped by origin.
        try {
            $chk = $conn->prepare("SELECT COUNT(*) FROM ticket_origins WHERE name = 'Slack' AND tenant_id IS NULL");
            $chk->execute();
            if ((int) $chk->fetchColumn() === 0) {
                $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('Slack', 'Messages received via Slack', 52, 1, NULL)");
                $results[] = ['table' => 'ticket_origins', 'status' => 'updated', 'details' => ['Seeded the Slack ticket origin']];
            }
        } catch (Exception $e) {}
        // Telegram origin (PR #159 shipped without one). Same reason as Slack:
        // getChannelOriginId() looks the origin up BY NAME - ucfirst('telegram') -
        // and without this row every Telegram ticket has no origin at all.
        try {
            $chk = $conn->prepare("SELECT COUNT(*) FROM ticket_origins WHERE name = 'Telegram' AND tenant_id IS NULL");
            $chk->execute();
            if ((int) $chk->fetchColumn() === 0) {
                $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('Telegram', 'Messages received via a Telegram bot', 53, 1, NULL)");
                $results[] = ['table' => 'ticket_origins', 'status' => 'updated', 'details' => ['Seeded the Telegram ticket origin']];
            }
        } catch (Exception $e) {}
        // Discussion #568: portal tickets get an origin too. Point Tickets -> Settings ->
        // General at it ONLY when that setting has never been saved - a team that chose
        // None keeps None (includes/ticket_portal_origin.php).
        // TRAP: reuse the "Portal" origin the defaults above have always seeded (or one a
        // team made by hand as "Self-service portal") - never a second one beside it.
        try {
            $chk = $conn->prepare("SELECT id FROM ticket_origins WHERE tenant_id IS NULL AND name IN ('Portal', 'Self-service portal')
                                    ORDER BY (name = 'Portal') DESC, COALESCE(is_active, 1) DESC, id LIMIT 1");
            $chk->execute();
            $portalOrigin = (int) $chk->fetchColumn();
            if ($portalOrigin === 0) {
                $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('Portal', 'Raised via the self-service portal', 30, 1, NULL)");
                $portalOrigin = (int) $conn->lastInsertId();
                $results[] = ['table' => 'ticket_origins', 'status' => 'updated', 'details' => ['Seeded the Portal ticket origin']];
            }
            $set = $conn->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'tickets_portal_origin_id'");
            $set->execute();
            if ($portalOrigin > 0 && (int) $set->fetchColumn() === 0) {
                $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tickets_portal_origin_id', ?)")->execute([(string) $portalOrigin]);
                $results[] = ['table' => 'system_settings', 'status' => 'updated', 'details' => ['Portal tickets now get the Self-service portal origin']];
            }
        } catch (Exception $e) {}
    }
    // Per-company config: the generic "hide" layer + per-entity tenant_id columns.
    if ($tableExists('tenant_config_hidden') && $tableExists('tenants')) {
        if (!$idxExists('tenant_config_hidden', 'uq_tenant_config_hidden')) {
            try { $conn->exec("ALTER TABLE tenant_config_hidden ADD UNIQUE KEY uq_tenant_config_hidden (tenant_id, entity_type, entity_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('tenant_config_hidden', 'fk_tenant_config_hidden_tenant')) {
            try { $conn->exec("ALTER TABLE tenant_config_hidden ADD CONSTRAINT fk_tenant_config_hidden_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    foreach ([
        ['ticket_types',      'fk_ticket_types_tenant',      'uq_ticket_types_name',      'uq_ticket_types_tenant_name'],
        ['ticket_priorities', 'fk_ticket_priorities_tenant', 'uq_ticket_priorities_name', 'uq_ticket_priorities_tenant_name'],
        ['sla_calendars',     'fk_sla_calendars_tenant',     'uq_sla_calendars_name',     'uq_sla_calendars_tenant_name'],
    ] as [$tbl, $fk, $oldIdx, $newIdx]) {
        if ($tableExists($tbl) && $tableExists('tenants') && $colExists($tbl, 'tenant_id')) {
            if (!$fkExists($tbl, $fk)) {
                try { $conn->exec("ALTER TABLE $tbl ADD CONSTRAINT $fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
            }
            // Widen name-uniqueness from global to per-scope so a company can hold an
            // entry whose name matches a global default. (Global-name dedup is enforced
            // in the API — NULL tenant_id rows aren't de-duped by a unique key.)
            if ($idxExists($tbl, $oldIdx)) {
                try { $conn->exec("ALTER TABLE $tbl DROP INDEX $oldIdx"); } catch (Exception $e) {}
            }
            if (!$idxExists($tbl, $newIdx)) {
                try { $conn->exec("ALTER TABLE $tbl ADD UNIQUE KEY $newIdx (tenant_id, name)"); } catch (Exception $e) {}
            }
        }
    }

    // --- Asset Management multi-tenancy (mirrors ticket_types above) ----------
    // asset_types / asset_status_types are CONFIG LISTS: NULL tenant_id = global
    // default (shared by every company); set = a company's own. Widen their
    // name-uniqueness from global to per-scope so a company may hold an option
    // whose name matches a shared default (global-name dedup is enforced in the
    // API — NULL tenant_id rows aren't de-duped by a unique key).
    // asset_locations is NOT a config list — it is SCOPED DATA (a company's sites
    // are its own, never shared), so NULL means the Default company's rather than
    // "global" and it takes no name unique. Same CASCADE either way.
    foreach ([
        ['asset_types',        'fk_asset_types_tenant',        'uq_asset_types_name',        'uq_asset_types_tenant_name'],
        ['asset_status_types', 'fk_asset_status_types_tenant', 'uq_asset_status_types_name', 'uq_asset_status_types_tenant_name'],
        ['asset_locations',    'fk_asset_locations_tenant',    null,                         null],
    ] as [$tbl, $fk, $oldIdx, $newIdx]) {
        if ($tableExists($tbl) && $tableExists('tenants') && $colExists($tbl, 'tenant_id')) {
            if (!$fkExists($tbl, $fk)) {
                try { $conn->exec("ALTER TABLE $tbl ADD CONSTRAINT $fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
            }
            if ($oldIdx && $idxExists($tbl, $oldIdx)) {
                try { $conn->exec("ALTER TABLE $tbl DROP INDEX $oldIdx"); } catch (Exception $e) {}
            }
            if ($newIdx && !$idxExists($tbl, $newIdx)) {
                try { $conn->exec("ALTER TABLE $tbl ADD UNIQUE KEY $newIdx (tenant_id, name)"); } catch (Exception $e) {}
            }
        }
    }
    // assets.tenant_id (SCOPED DATA, not config): the company an asset belongs to.
    // FK reverts to Default (SET NULL) if a company is ever deleted — never
    // cascade-delete assets. Index backs the list scope filter.
    if ($tableExists('assets') && $tableExists('tenants') && $colExists('assets', 'tenant_id')) {
        if (!$fkExists('assets', 'fk_assets_tenant')) {
            try { $conn->exec("ALTER TABLE assets ADD CONSTRAINT fk_assets_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        if (!$idxExists('assets', 'idx_assets_tenant')) {
            try { $conn->exec("ALTER TABLE assets ADD INDEX idx_assets_tenant (tenant_id)"); } catch (Exception $e) {}
        }
    }
    // tasks.tenant_id (SCOPED DATA, not config): the company a task belongs to.
    // NULL = the Default company's, matching tickets and assets — a task is a work
    // item, so it takes the data convention, not the shared-intake one. SET NULL so
    // deleting a company reverts its tasks to Default rather than destroying work.
    if ($tableExists('tasks') && $tableExists('tenants') && $colExists('tasks', 'tenant_id')) {
        if (!$fkExists('tasks', 'fk_tasks_tenant')) {
            try { $conn->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        if (!$idxExists('tasks', 'idx_tasks_tenant')) {
            try { $conn->exec("ALTER TABLE tasks ADD INDEX idx_tasks_tenant (tenant_id)"); } catch (Exception $e) {}
        }
    }
    // Recurring tasks (#94). Both SET NULL rather than CASCADE, deliberately:
    // deleting the rule must stop the series repeating, and deleting the first
    // task must not take the work already done from later occurrences with it.
    // A task that has happened is a record of something, whatever produced it.
    if ($tableExists('tasks') && $tableExists('task_recurrences') && $colExists('tasks', 'recurrence_id')) {
        if (!$fkExists('tasks', 'fk_tasks_recurrence')) {
            try { $conn->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_recurrence FOREIGN KEY (recurrence_id) REFERENCES task_recurrences (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // Contractors (3.3.0): a task's supplier and contact go to NULL if either is deleted.
    if ($tableExists('tasks') && $colExists('tasks', 'assigned_supplier_id')) {
        if (!$fkExists('tasks', 'fk_tasks_supplier')) {
            try { $conn->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_supplier FOREIGN KEY (assigned_supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        if (!$fkExists('tasks', 'fk_tasks_contact')) {
            try { $conn->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_contact FOREIGN KEY (assigned_contact_id) REFERENCES contacts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('tasks') && $colExists('tasks', 'recurrence_master_id')) {
        if (!$fkExists('tasks', 'fk_tasks_recurrence_master')) {
            try { $conn->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_recurrence_master FOREIGN KEY (recurrence_master_id) REFERENCES tasks (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // apikeys.tenant_id: the company an ingest key pins its assets to (NULL =
    // Default). SET NULL so deleting a company reverts its keys to Default rather
    // than orphaning the agent.
    if ($tableExists('apikeys') && $tableExists('tenants') && $colExists('apikeys', 'tenant_id')) {
        if (!$fkExists('apikeys', 'fk_apikeys_tenant')) {
            try { $conn->exec("ALTER TABLE apikeys ADD CONSTRAINT fk_apikeys_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // cmdb_objects.tenant_id (SCOPED DATA): the company a configuration item
    // belongs to. SET NULL like assets — deleting a company reverts its CIs to
    // Default rather than destroying the estate record. Only cmdb_objects is
    // scoped; classes/properties/relationship types stay install-wide config, and
    // the child tables inherit through their object.
    // (The backing index ix_cmdb_objects_tenant_id comes from the generated index
    // list, which is parsed out of freeitsm.sql — no manual add needed here.)
    if ($tableExists('cmdb_objects') && $tableExists('tenants') && $colExists('cmdb_objects', 'tenant_id')) {
        if (!$fkExists('cmdb_objects', 'fk_cmdb_objects_tenant')) {
            try { $conn->exec("ALTER TABLE cmdb_objects ADD CONSTRAINT fk_cmdb_objects_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // ticket_origins had no name unique key historically; we don't add one (would
    // fail on pre-existing duplicate names) — dedup is enforced in the API.
    if ($tableExists('ticket_origins') && $tableExists('tenants') && $colExists('ticket_origins', 'tenant_id')) {
        if (!$fkExists('ticket_origins', 'fk_ticket_origins_tenant')) {
            try { $conn->exec("ALTER TABLE ticket_origins ADD CONSTRAINT fk_ticket_origins_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('analyst_tenant_access') && $tableExists('analysts') && $tableExists('tenants')) {
        if (!$idxExists('analyst_tenant_access', 'uq_analyst_tenant')) {
            try { $conn->exec("ALTER TABLE analyst_tenant_access ADD UNIQUE KEY uq_analyst_tenant (analyst_id, tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('analyst_tenant_access', 'fk_ata_analyst')) {
            try { $conn->exec("ALTER TABLE analyst_tenant_access ADD CONSTRAINT fk_ata_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('analyst_tenant_access', 'fk_ata_tenant')) {
            try { $conn->exec("ALTER TABLE analyst_tenant_access ADD CONSTRAINT fk_ata_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('team_tenant_access') && $tableExists('teams') && $tableExists('tenants')) {
        if (!$idxExists('team_tenant_access', 'uq_team_tenant')) {
            try { $conn->exec("ALTER TABLE team_tenant_access ADD UNIQUE KEY uq_team_tenant (team_id, tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('team_tenant_access', 'fk_tta_team')) {
            try { $conn->exec("ALTER TABLE team_tenant_access ADD CONSTRAINT fk_tta_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if (!$fkExists('team_tenant_access', 'fk_tta_tenant')) {
            try { $conn->exec("ALTER TABLE team_tenant_access ADD CONSTRAINT fk_tta_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    // contracts.tenant_id - the ONE-TIME filing of customer contracts under their
    // customer's company (see $contractsTenantColWasMissing). Only when the install
    // had the old setting at its default ('company'): an install that opened
    // customer contracts to everyone ('all') keeps them in Default, where everyone
    // with the Default company still sees them.
    if ($contractsTenantColWasMissing && $tableExists('contracts') && $colExists('contracts', 'tenant_id')
        && $colExists('contracts', 'party_type')) {
        try {
            $vis = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_customer_visibility'")->fetchColumn();
            if ($vis !== 'all') {
                $n = $conn->exec(
                    "UPDATE contracts c
                        SET c.tenant_id = COALESCE(c.customer_tenant_id, (SELECT u.tenant_id FROM users u WHERE u.id = c.customer_user_id))
                      WHERE c.party_type = 'customer' AND c.tenant_id IS NULL");
                // The Default company is stored as NULL, like every other scoped table.
                $def = (int)($conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
                if ($def > 0) $conn->exec("UPDATE contracts SET tenant_id = NULL WHERE tenant_id = $def");
                if ($n > 0) {
                    $results[] = ['table' => 'contracts', 'status' => 'updated', 'details' => ["Filed $n customer contract(s) under their customer's company (contracts now belong to a company)"]];
                }
            }
        } catch (Exception $e) {}
    }

    // contracts.cost_centre_id - the ONE-TIME link of the old free text (see
    // $contractsCcColWasMissing). Matched on code, in the contract's own company
    // (codes are unique per company, ignoring case - the column's collation).
    if ($contractsCcColWasMissing && $tableExists('cost_centres') && $colExists('contracts', 'cost_centre_id')) {
        try {
            $def = (int)($conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            $tenantExpr = $colExists('contracts', 'tenant_id') ? "COALESCE(c.tenant_id, $def)" : (string)$def;
            $n = $conn->exec(
                "UPDATE contracts c
                   JOIN cost_centres cc ON cc.tenant_id = $tenantExpr AND cc.code = TRIM(c.cost_centre)
                    SET c.cost_centre_id = cc.id, c.cost_centre = NULL
                  WHERE c.cost_centre IS NOT NULL AND TRIM(c.cost_centre) <> '' AND c.cost_centre_id IS NULL");
            if ($n > 0) {
                $results[] = ['table' => 'contracts', 'status' => 'updated', 'details' => ["Linked the typed-in cost centre of $n contract(s) to the matching cost centre"]];
            }
        } catch (Exception $e) {}
    }

    // domains.cost_centre_id (GH #188) - the ONE-TIME link of the old free text,
    // exactly as for contracts above: on the code, in the domain's own company.
    if ($domainsCcColWasMissing && $tableExists('cost_centres') && $colExists('domains', 'cost_centre_id')) {
        try {
            $def = (int)($conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            $n = $conn->exec(
                "UPDATE domains d
                   JOIN cost_centres cc ON cc.tenant_id = COALESCE(d.tenant_id, $def) AND cc.code = TRIM(d.cost_centre)
                    SET d.cost_centre_id = cc.id, d.cost_centre = NULL
                  WHERE d.cost_centre IS NOT NULL AND TRIM(d.cost_centre) <> '' AND d.cost_centre_id IS NULL");
            if ($n > 0) {
                $results[] = ['table' => 'domains', 'status' => 'updated', 'details' => ["Linked the typed-in cost centre of $n domain(s) to the matching cost centre"]];
            }
        } catch (Exception $e) {}
    }

    // users_assets.assigned_source (GH #335): where an assignment came from, which
    // decides the holders Intune may move. A row from before the column was told
    // apart by the note intuneAssignPrimaryUsers() writes and no analyst - so those
    // are filled in as 'intune'. Safe on every verify: a new row always has its
    // source, so this only ever finds rows from before. The rest stay NULL ("from
    // before the column"), which nothing ever moves.
    if ($tableExists('users_assets') && $colExists('users_assets', 'assigned_source')) {
        try {
            require_once __DIR__ . '/../../includes/asset_assignment_source.php';
            if (($n = assetAssignmentSourceBackfill($conn)) > 0) {
                $results[] = ['table' => 'users_assets', 'status' => 'updated',
                              'details' => ["assigned_source: $n assignment(s) made by Intune marked as such"]];
            }
        } catch (Exception $e) {
            // Non-fatal: such a row is still recognised by its note.
        }
    }

    // tickets.tenant_id — index + FK + a ONE-TIME backfill of existing tickets to
    // the Default company. Like target_mailboxes (and unlike a naive sweep), we
    // backfill ONLY when the column was just added ($ticketsTenantColWasMissing):
    // afterwards a NULL tenant_id marks an un-routed inbound email sitting in the
    // TRIAGE queue, so re-sweeping it to Default would empty that queue.
    if ($tableExists('tickets') && $tableExists('tenants') && $colExists('tickets', 'tenant_id')) {
        if (!$idxExists('tickets', 'ix_tickets_tenant_id')) {
            try { $conn->exec("ALTER TABLE tickets ADD KEY ix_tickets_tenant_id (tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('tickets', 'fk_tickets_tenant')) {
            try { $conn->exec("ALTER TABLE tickets ADD CONSTRAINT fk_tickets_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)"); } catch (Exception $e) {}
        }
        if ($ticketsTenantColWasMissing) {
            $defaultTenantId = (int) ($conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            if ($defaultTenantId > 0) {
                $backfilled = $conn->exec("UPDATE tickets SET tenant_id = $defaultTenantId WHERE tenant_id IS NULL");
                if ($backfilled > 0) {
                    $results[] = ['table' => 'tickets', 'status' => 'updated', 'details' => ["Backfilled tenant_id on $backfilled ticket(s) to the Default company (multi-tenancy migration)"]];
                }
            }
        }
    }
    // target_mailboxes.tenant_id — index + FK + a ONE-TIME backfill pinning every
    // existing mailbox to the Default company. This keeps existing inbound mail
    // flowing to Default exactly as before once a second company is added (a
    // pinned mailbox decides the tenant; the sender is ignored). NULL means
    // "shared intake" (route by sender domain) going forward, so — unlike tickets
    // — we backfill ONLY when the column was just added ($mailboxTenantColWasMissing),
    // never on later verifies, so an admin's deliberate shared-intake choice sticks.
    if ($tableExists('target_mailboxes') && $tableExists('tenants') && $colExists('target_mailboxes', 'tenant_id')) {
        if (!$idxExists('target_mailboxes', 'ix_target_mailboxes_tenant_id')) {
            try { $conn->exec("ALTER TABLE target_mailboxes ADD KEY ix_target_mailboxes_tenant_id (tenant_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('target_mailboxes', 'fk_target_mailboxes_tenant')) {
            try { $conn->exec("ALTER TABLE target_mailboxes ADD CONSTRAINT fk_target_mailboxes_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
        if ($mailboxTenantColWasMissing) {
            $defaultTenantId = (int) ($conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            if ($defaultTenantId > 0) {
                $pinned = $conn->exec("UPDATE target_mailboxes SET tenant_id = $defaultTenantId WHERE tenant_id IS NULL");
                if ($pinned > 0) {
                    $results[] = ['table' => 'target_mailboxes', 'status' => 'updated', 'details' => ["Pinned $pinned existing mailbox(es) to the Default company (multi-tenancy migration)"]];
                }
            }
        }
    }

    // ----------------------------------------------------------
    // SLA setup — see docs/sla.md
    // ----------------------------------------------------------

    // Unique key + FK constraints for the SLA hours/holidays tables (columns
    // alone aren't enough). Add idempotently.
    if ($tableExists('sla_calendar_hours') && $tableExists('sla_calendars')) {
        if (!$idxExists('sla_calendar_hours', 'uq_sla_calendar_hours')) {
            try { $conn->exec("ALTER TABLE sla_calendar_hours ADD UNIQUE KEY uq_sla_calendar_hours (calendar_id, weekday)"); } catch (Exception $e) {}
        }
        if (!$fkExists('sla_calendar_hours', 'fk_sla_hours_calendar')) {
            try { $conn->exec("ALTER TABLE sla_calendar_hours ADD CONSTRAINT fk_sla_hours_calendar FOREIGN KEY (calendar_id) REFERENCES sla_calendars (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('sla_calendar_holidays') && $tableExists('sla_calendars')) {
        if (!$idxExists('sla_calendar_holidays', 'uq_sla_holidays')) {
            try { $conn->exec("ALTER TABLE sla_calendar_holidays ADD UNIQUE KEY uq_sla_holidays (calendar_id, holiday_date)"); } catch (Exception $e) {}
        }
        if (!$fkExists('sla_calendar_holidays', 'fk_sla_holidays_calendar')) {
            try { $conn->exec("ALTER TABLE sla_calendar_holidays ADD CONSTRAINT fk_sla_holidays_calendar FOREIGN KEY (calendar_id) REFERENCES sla_calendars (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('ticket_priorities') && $tableExists('sla_calendars') && $colExists('ticket_priorities', 'sla_calendar_id')) {
        if (!$fkExists('ticket_priorities', 'fk_ticket_priorities_sla_calendar')) {
            try { $conn->exec("ALTER TABLE ticket_priorities ADD CONSTRAINT fk_ticket_priorities_sla_calendar FOREIGN KEY (sla_calendar_id) REFERENCES sla_calendars (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // FK + UNIQUE constraints for SLA breach notification rules + dedup log
    if ($tableExists('sla_notification_rules')) {
        if ($tableExists('departments') && !$fkExists('sla_notification_rules', 'fk_sla_notif_rule_dept')) {
            try { $conn->exec("ALTER TABLE sla_notification_rules ADD CONSTRAINT fk_sla_notif_rule_dept FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('sla_notification_rules', 'fk_sla_notif_rule_analyst')) {
            try { $conn->exec("ALTER TABLE sla_notification_rules ADD CONSTRAINT fk_sla_notif_rule_analyst FOREIGN KEY (notify_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('sla_notifications_sent')) {
        if (!$idxExists('sla_notifications_sent', 'uq_sla_notif_sent')) {
            try { $conn->exec("ALTER TABLE sla_notifications_sent ADD UNIQUE KEY uq_sla_notif_sent (ticket_id, target_type, trigger_type)"); } catch (Exception $e) {}
        }
        if ($tableExists('tickets') && !$fkExists('sla_notifications_sent', 'fk_sla_notif_sent_ticket')) {
            try { $conn->exec("ALTER TABLE sla_notifications_sent ADD CONSTRAINT fk_sla_notif_sent_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
    }
    if ($tableExists('sla_cron_runs')) {
        if (!$idxExists('sla_cron_runs', 'idx_sla_cron_started')) {
            try { $conn->exec("ALTER TABLE sla_cron_runs ADD INDEX idx_sla_cron_started (started_at)"); } catch (Exception $e) {}
        }
        if (!$idxExists('sla_cron_runs', 'idx_sla_cron_ip_started')) {
            try { $conn->exec("ALTER TABLE sla_cron_runs ADD INDEX idx_sla_cron_ip_started (client_ip, started_at)"); } catch (Exception $e) {}
        }
    }

    // ticket_recordings: ticket_id is nullable (pending uploads before ticket creation), CASCADE on ticket delete
    if ($tableExists('ticket_recordings')) {
        if (!$idxExists('ticket_recordings', 'ix_ticket_recordings_ticket_id')) {
            try { $conn->exec("ALTER TABLE ticket_recordings ADD INDEX ix_ticket_recordings_ticket_id (ticket_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('ticket_recordings', 'ix_ticket_recordings_pending')) {
            try { $conn->exec("ALTER TABLE ticket_recordings ADD INDEX ix_ticket_recordings_pending (ticket_id, created_at)"); } catch (Exception $e) {}
        }
        if ($tableExists('tickets') && !$fkExists('ticket_recordings', 'fk_ticket_recordings_ticket')) {
            try { $conn->exec("ALTER TABLE ticket_recordings ADD CONSTRAINT fk_ticket_recordings_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('users') && !$fkExists('ticket_recordings', 'fk_ticket_recordings_user')) {
            try { $conn->exec("ALTER TABLE ticket_recordings ADD CONSTRAINT fk_ticket_recordings_user FOREIGN KEY (recorded_by_user_id) REFERENCES users (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // ticket_csat_responses: token must be unique (it's the survey URL key), CASCADE on ticket delete
    if ($tableExists('ticket_csat_responses')) {
        if (!$idxExists('ticket_csat_responses', 'uq_ticket_csat_token')) {
            try { $conn->exec("ALTER TABLE ticket_csat_responses ADD UNIQUE KEY uq_ticket_csat_token (token)"); } catch (Exception $e) {}
        }
        if (!$idxExists('ticket_csat_responses', 'ix_ticket_csat_ticket_id')) {
            try { $conn->exec("ALTER TABLE ticket_csat_responses ADD INDEX ix_ticket_csat_ticket_id (ticket_id)"); } catch (Exception $e) {}
        }
        if (!$idxExists('ticket_csat_responses', 'ix_ticket_csat_responded')) {
            try { $conn->exec("ALTER TABLE ticket_csat_responses ADD INDEX ix_ticket_csat_responded (responded_datetime)"); } catch (Exception $e) {}
        }
        if ($tableExists('tickets') && !$fkExists('ticket_csat_responses', 'fk_ticket_csat_ticket')) {
            try { $conn->exec("ALTER TABLE ticket_csat_responses ADD CONSTRAINT fk_ticket_csat_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('ticket_csat_responses', 'fk_ticket_csat_analyst')) {
            try { $conn->exec("ALTER TABLE ticket_csat_responses ADD CONSTRAINT fk_ticket_csat_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // ticket_merges: the merge log. CASCADE on either ticket being hard-deleted (the
    // row describes a relationship between two tickets and means nothing without
    // them), SET NULL on the analyst so a merge record survives a leaver.
    if ($tableExists('ticket_merges')) {
        if ($tableExists('tickets') && !$fkExists('ticket_merges', 'fk_ticket_merges_source')) {
            try { $conn->exec("ALTER TABLE ticket_merges ADD CONSTRAINT fk_ticket_merges_source FOREIGN KEY (source_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('tickets') && !$fkExists('ticket_merges', 'fk_ticket_merges_target')) {
            try { $conn->exec("ALTER TABLE ticket_merges ADD CONSTRAINT fk_ticket_merges_target FOREIGN KEY (target_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('ticket_merges', 'fk_ticket_merges_analyst')) {
            try { $conn->exec("ALTER TABLE ticket_merges ADD CONSTRAINT fk_ticket_merges_analyst FOREIGN KEY (merged_by_id) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // ticket_splits: the mirror of ticket_merges, same FK reasoning.
    if ($tableExists('ticket_splits')) {
        if ($tableExists('tickets') && !$fkExists('ticket_splits', 'fk_ticket_splits_source')) {
            try { $conn->exec("ALTER TABLE ticket_splits ADD CONSTRAINT fk_ticket_splits_source FOREIGN KEY (source_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('tickets') && !$fkExists('ticket_splits', 'fk_ticket_splits_new')) {
            try { $conn->exec("ALTER TABLE ticket_splits ADD CONSTRAINT fk_ticket_splits_new FOREIGN KEY (new_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"); } catch (Exception $e) {}
        }
        if ($tableExists('analysts') && !$fkExists('ticket_splits', 'fk_ticket_splits_analyst')) {
            try { $conn->exec("ALTER TABLE ticket_splits ADD CONSTRAINT fk_ticket_splits_analyst FOREIGN KEY (split_by_id) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }

    // tickets.merged_into_id is a SELF-reference, and deliberately SET NULL rather
    // than CASCADE: hard-deleting a surviving ticket must never drag the tickets that
    // were merged into it out of the database along with it.
    if ($tableExists('tickets') && !$fkExists('tickets', 'fk_tickets_merged_into')) {
        try { $conn->exec("ALTER TABLE tickets ADD CONSTRAINT fk_tickets_merged_into FOREIGN KEY (merged_into_id) REFERENCES tickets (id) ON DELETE SET NULL"); } catch (Exception $e) {}
    }

    // Seed a default Mon-Fri 09:00-17:00 calendar in Europe/London if no
    // calendars exist yet. Detected installs that pre-date the SLA module
    // will pick this up on first verify; the freeitsm.sql seed handles fresh.
    if ($tableExists('sla_calendars')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM sla_calendars")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO sla_calendars (name, timezone, is_default) VALUES ('Default Business Hours', 'Europe/London', 1)");
            $newCalId = (int)$conn->lastInsertId();
            if ($newCalId && $tableExists('sla_calendar_hours')) {
                $stmt = $conn->prepare("INSERT INTO sla_calendar_hours (calendar_id, weekday, start_time, end_time) VALUES (?, ?, '09:00:00', '17:00:00')");
                foreach ([1, 2, 3, 4, 5] as $wd) { $stmt->execute([$newCalId, $wd]); }
            }
            $results[] = ['table' => 'sla_calendars', 'status' => 'seeded', 'details' => ['Inserted default Mon-Fri 09:00-17:00 calendar (Europe/London)']];
        }
    }

    // Seed default system_settings rows for the SLA toggles. INSERT IGNORE
    // so they only land on first run; existing values aren't overwritten.
    if ($tableExists('system_settings')) {
        $defaults = [
            'sla_enforce_from'                => null, // NULL = SLA enforcement disabled
            'sla_priority_change_behaviour'   => 'forward',
            'sla_reopen_behaviour'            => 'reset',
            'sla_warning_threshold_percent'   => '80',
            'sla_notify_assignee_at_warning'  => '1',
            'sla_notify_lead_at_breach'       => '1',
            'sla_first_response_definition'   => 'either',
            'sla_stop_at_restoration'         => '0',   // GH #653: off - the clock stops at closure, as always
            // Shared secret for HTTP-triggered cron worker; random per install
            'sla_cron_token'                  => bin2hex(random_bytes(16)),
            // Min seconds between successful cron runs — protects against
            // accidental double-scheduling, runaway loops, or token-leak abuse
            'sla_cron_min_interval_seconds'   => '30',
            // How many days to keep rows in sla_cron_runs before pruning
            'sla_cron_log_retention_days'     => '30',
            // Outbound-webhook delivery worker (cron/webhook_deliveries.php):
            // shared secret for HTTP invocation + min seconds between runs +
            // how long to keep delivered/dead rows before pruning.
            'webhook_cron_token'              => bin2hex(random_bytes(16)),
            'webhook_cron_min_interval_seconds' => '20',
            'webhook_delivery_retention_days' => '30',
            // Time-based workflow triggers (cron/workflow_scheduled.php): emits
            // contract.expiring / asset.warranty_expiring. Expiry windows move once
            // a day, so a 5-minute floor is generous — hourly scheduling is plenty.
            // (sla.warning / sla.breached come from the SLA cron instead.)
            'workflow_cron_token'             => bin2hex(random_bytes(16)),
            'workflow_cron_min_interval_seconds' => '300',
            // Domains (cron/domains.php, #154): registry lookups, checks, alerts.
            // Its own lock (GET_LOCK) stops overlapping runs, so no interval floor.
            'domain_cron_token'               => bin2hex(random_bytes(16)),
            // External issue trackers (cron/integration_poll.php): refreshes the
            // cached status of every linked issue. A 60s floor rather than the
            // webhook worker's 20s because this makes an outbound API call per
            // connection and trackers rate-limit — there is no benefit in being
            // more eager than the poll_interval_minutes set per connection.
            'integration_cron_token'          => bin2hex(random_bytes(16)),
            'integration_cron_min_interval_seconds' => '60',
            // LMS training reminders (cron/lms_reminders.php). Never seeded before
            // #182, so its web address could not be used on any install - the HTTP
            // door was shut because the secret did not exist.
            'lms_reminder_cron_token'         => bin2hex(random_bytes(16)),
            // Background job health (#182): when run recording began on this install.
            // #181's evidence report says "run history not available" for anything
            // earlier, rather than "no recorded run" - an absence of records from
            // before recording existed proves nothing about the scheduler.
            'job_runs_recording_since'        => gmdate('Y-m-d H:i:s'),
            'job_runs_retention_months'       => '13',
            // Watchtower: flag tickets stuck in a paused-SLA status longer than this
            // (wall-clock hours since last status change). Guardrail against analysts
            // parking tickets in On Hold to escape the SLA clock.
            'watchtower_paused_too_long_hours' => '24',
            // Tasks calendar: how multi-day tasks render — deadline | span | repeat
            'tasks_calendar_span_mode'        => 'deadline',
            // Repeating task evidence (#181), Tasks -> Settings -> Evidence. Each
            // defaults to the more forgiving choice so an upgrade changes nothing;
            // the record is kept either way. skip_status_id empty = the last closed
            // status in the admin's order, worked out when it is needed.
            'tasks_evidence_completed_checklist' => 'allow',      // allow | refuse
            'tasks_evidence_delete_occurrence'   => 'allow',      // allow | refuse
            'tasks_evidence_skip_status_id'      => '',
            // GH #495: the status "complete" sets; empty = the first closed status, as before.
            'tasks_complete_status_id'           => '',
            // GH #460: Hide done keeps the closed columns (#442) or drops them.
            'tasks_hide_done_columns'            => 'keep',       // keep | drop
            'tasks_evidence_report_access'       => 'anyone',     // anyone | permission
            // CSAT (customer satisfaction surveys on ticket closure)
            // mode: off | auto | manual
            //   off    — feature disabled, no survey ever sent
            //   auto   — survey email queued immediately on close (or after csat_delay_minutes)
            //   manual — analyst clicks 'Request feedback' from the ticket toolbar
            'csat_mode'                       => 'off',
            // Wait this many minutes after close before sending the survey email,
            // so the user has a chance to verify the fix actually held. 0 = send immediately.
            'csat_delay_minutes'              => '0',
            // GH #301: one optional reminder for an unanswered emailed survey - off by default.
            'csat_reminder'                   => '0',
            // GH #272: forms on tickets - off until an administrator switches it on.
            'tickets_forms_enabled'           => '0',
            'csat_reminder_hours'             => '48',
            // Render the survey UI as 5 stars (⭐⭐⭐⭐⭐) or 5 emojis (😡 🙁 😐 🙂 😀)
            // Same 1-5 data model either way, dashboards/averages work identically.
            'csat_scale'                      => 'stars',
            // If 1, a reopened-then-closed ticket only gets a new survey when the analyst
            // manually triggers it (stops survey-spamming a flaky ticket). If 0, every close fires.
            'csat_one_per_ticket'             => '1',
            // PR #166: ask chat customers in their chat. OFF on an upgrade - an
            // install that has emailed every survey for months must not start
            // messaging its chat customers the day it upgrades. freeitsm.sql
            // seeds '1' first on a new install, and INSERT IGNORE keeps it.
            'csat_in_channel'                 => '0',
            // Shared HMAC secret for tokenising survey URLs. Random per install — leaking it
            // would let anyone post ratings on behalf of users, so it stays in system_settings
            // rather than going to a public file or being printed in error pages.
            'csat_token_secret'                => bin2hex(random_bytes(32)),
            // What to do with an inbound attachment whose type we do not accept
            // (see includes/uploads.php). 'store' keeps it under a name of our own
            // with an inert .bin extension, download-only; 'drop' does not write it
            // at all. Either way the outcome is written onto the ticket, so a file
            // never disappears silently. Defaults to keeping, because losing
            // somebody's file is the worse surprise of the two.
            'attachment_rejected_behaviour'   => 'store',

            // Which attachment types are accepted. Seeded EMPTY on purpose: empty means
            // "the whole catalogue in includes/uploads.php", so an install picks up new
            // safe types when the product adds them instead of being frozen at whatever
            // the list happened to be on the day it was installed. An administrator who
            // wants to narrow it types the extensions they want; attachmentAllowedTypes()
            // intersects that with the catalogue, so it can only ever subtract.
            'attachment_allowed_extensions'   => '',

            // ── Brute-force protection ──────────────────────────────────────────
            // None of these were ever seeded, and both call sites read a missing
            // value as 0 and 0 as "off" — so every fresh install shipped with
            // account lockout and IP banning entirely disabled. Worse, System →
            // Security pre-filled "5" and "2" in the boxes from a hardcoded
            // fallback, so an administrator looking at the page reasonably concluded
            // the protection was on. It only became true if they happened to press
            // Save. Seeding the values the UI was already claiming makes the screen
            // honest and turns the protection on by default.
            //
            // The trade-off is real and deliberate: an attacker who knows a username
            // can lock that account for 30 minutes. That is preferable to unlimited
            // password guessing, and the IP ban below is what handles the broader
            // sweep across many usernames.
            'max_failed_logins'               => '5',
            'lockout_duration_minutes'        => '30',
            'max_ip_attempts'                 => '5',
            'min_ip_attempts'                 => '2',
            // Portal registration (5.12.0, includes/portal_registration.php). An address
            // from a domain nobody approved waits for an administrator - on an install
            // that already had registration switched on as much as on a new one, which
            // is the point: until now anybody at all could sign up.
            'self_service_registration_domains'         => '',
            'self_service_registration_company_domains' => '1',
            'self_service_registration_unapproved'      => 'pending',
            // 0 = passwords never expire. Left off on purpose: forced rotation on a
            // timer is no longer considered good practice (it drives predictable
            // increments), and unlike the settings above, turning it on silently at
            // upgrade would lock people out of their own service desk.
            'password_expiry_days'            => '0',
            'intune_company_id'                 => null,
            // OFF on upgrade (a new install's freeitsm.sql seeds '1' first, and
            // INSERT IGNORE keeps it): turning it on renames every asset whose
            // device has been renamed in Intune since it was linked (PR #164).
            'intune_sync_hostnames'             => '0',
            // OFF on upgrade and on a new install: it assigns assets to people,
            // with custody rows and asset.assigned workflows (intuneAssignPrimaryUsers()).
            'intune_assign_primary_user'        => '0',
            // GH #335: moving an asset when its device's primary user changes in
            // Intune - OFF on upgrade and on a new install, as assigning is.
            'intune_follow_primary_user'        => '0',
            // GH #336: kind of Intune device -> asset type, as JSON. Empty maps nothing.
            'intune_type_map'                   => '',
            'asset_reconciliation_ignored_serials' => "TO BE FILLED BY O.E.M.\nDEFAULT STRING\nNONE\nSYSTEM SERIAL NUMBER\nNOT SPECIFIED\n123456789",
            // Asset tags (PR #164): off until somebody switches them on.
            'asset_tag_autogen_enabled'          => '0',
            'asset_tag_format'                   => 'AST-{#####}',
            'asset_tag_start'                    => '1',
            'asset_tag_scope'                    => 'per_company',
        ];
        // Secrets are seeded already encrypted. The whole block is best-effort: an
        // install that has no encryption key yet must still be able to build its
        // schema, so a missing key downgrades to plaintext with a warning rather
        // than aborting the verify.
        $encryptionUsable = true;
        $stmt = $conn->prepare("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES (?, ?)");
        foreach ($defaults as $k => $v) {
            $toStore = $v;
            if ($v !== null && $v !== '' && isEncryptedSettingKey($k) && $encryptionUsable) {
                try {
                    $toStore = encryptValue($v);
                } catch (Exception $e) {
                    $encryptionUsable = false;
                    $results[] = ['table' => 'system_settings', 'status' => 'warning',
                                  'details' => ['Could not encrypt seeded secrets (' . $e->getMessage() . ') — stored as-is. Fix the encryption key and re-run.']];
                }
            }
            $stmt->execute([$k, $toStore]);
        }

        // Migrate secrets that were stored before isEncryptedSettingKey() covered
        // them. csat_token_secret and the four *_cron_token values were seeded in
        // plaintext by every release up to f7f1e9dd, and are never re-saved through
        // the settings UI, so without this they would stay in the clear forever.
        // Idempotent: anything already carrying the ENC: prefix is skipped.
        if ($encryptionUsable) {
            try {
                $reencrypted = [];
                $updSecret = $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?");
                foreach ($conn->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $k = $row['setting_key'];
                    $v = $row['setting_value'];
                    if ($v === null || $v === '') continue;
                    if (!isEncryptedSettingKey($k)) continue;
                    if (str_starts_with($v, ENCRYPTION_PREFIX)) continue;   // already ciphertext
                    $updSecret->execute([encryptValue($v), $k]);
                    $reencrypted[] = $k;
                }
                if ($reencrypted) {
                    $results[] = ['table' => 'system_settings', 'status' => 'migrated',
                                  'details' => ['Encrypted ' . count($reencrypted) . ' secret(s) that were stored in plaintext: ' . implode(', ', $reencrypted)]];
                }
            } catch (Exception $e) {
                $results[] = ['table' => 'system_settings', 'status' => 'warning',
                              'details' => ['Could not re-encrypt existing secrets: ' . $e->getMessage()]];
            }
        }
    }

    // Attachments written before the ingest paths were fixed still carry the
    // sender's own extension on disk — a real install had a .html sitting under
    // tickets/attachments/. The new directory rules deny those on Apache and IIS and
    // get_attachment.php forces a download, but nginx reads neither file, so the only
    // way to be sure is to take the dangerous extension away. The displayed filename
    // is a separate column and is untouched, so the attachment still downloads under
    // the name the sender gave it. Idempotent: .bin files no longer match.
    if ($tableExists('email_attachments') && $colExists('email_attachments', 'file_path')) {
        try {
            // ⚠️ This one sweep is a DENYLIST, unlike the ingest side, which is an
            // allow-list and stays that way. A denylist is only defensible here because
            // it is looking at names that already exist on disk rather than deciding what
            // may arrive — but it still has to be reasonably complete. .phar and .pht are
            // executed by common PHP configurations; .hta and .cer are executable on IIS;
            // .mhtml is a same-origin document; and .xml/.xsl/.xslt matter because a
            // legacy .xml served as text/xml can carry a self-referencing xml-stylesheet
            // processing instruction and run script in our own origin. All added after
            // Erlend Volden pointed out the gaps.
            $riskyExt = '[.](php|phtml|pht|php[0-9]|phps|phar|cgi|pl|py|jsp|asp|aspx|cer|sh|shtml|hta|htaccess|html|htm|mhtml|svg|svgz|xhtml|xml|xsl|xslt)$';
            $risky = $conn->query("SELECT id, file_path FROM email_attachments WHERE file_path REGEXP '$riskyExt'")->fetchAll(PDO::FETCH_ASSOC);
            $renamed = 0;
            $missing = 0;
            $attachRoot = dirname(dirname(__DIR__)) . '/tickets/attachments/';
            $updPath = $conn->prepare("UPDATE email_attachments SET file_path = ? WHERE id = ?");
            foreach ($risky as $att) {
                $rel = (string)$att['file_path'];
                $newRel = preg_replace('/\.[^.\/\\\\]+$/', '.' . ATTACHMENT_QUARANTINE_EXT, $rel);
                if ($newRel === null || $newRel === $rel) continue;

                $oldAbs = $attachRoot . $rel;
                $newAbs = $attachRoot . $newRel;
                if (!file_exists($oldAbs)) {
                    // Row points at a file that is already gone — still worth
                    // correcting the path so nothing re-derives an extension from it.
                    $updPath->execute([$newRel, $att['id']]);
                    $missing++;
                    continue;
                }

                // ⚠️ Two attachments on one email can collide here even though they never
                // collided on disk: report.htm and report.html both want report.bin, as do
                // index.html and index.php. rename() overwrites silently on POSIX, so one
                // file was destroyed and BOTH rows were then pointed at the survivor —
                // rare, and unrecoverable when it landed. Find a free name instead. The
                // displayed filename is a separate column, so the suffix is never seen by
                // anyone; it exists only to keep the two files apart.
                if (file_exists($newAbs)) {
                    $base = preg_replace('/\.[^.\/\\\\]+$/', '', $newRel);
                    $suffix = 1;
                    do {
                        $candidate = $base . '-' . $suffix . '.' . ATTACHMENT_QUARANTINE_EXT;
                        $suffix++;
                    } while ($suffix < 1000 && file_exists($attachRoot . $candidate));
                    if (file_exists($attachRoot . $candidate)) continue;   // gave up; leave it alone
                    $newRel = $candidate;
                    $newAbs = $attachRoot . $newRel;
                }

                if (@rename($oldAbs, $newAbs)) {
                    $updPath->execute([$newRel, $att['id']]);
                    $renamed++;
                }
            }
            if ($renamed > 0 || $missing > 0) {
                $detail = "Renamed $renamed existing attachment(s) with an executable or web extension to ." . ATTACHMENT_QUARANTINE_EXT;
                if ($missing > 0) $detail .= " ($missing row(s) had no file on disk)";
                $results[] = ['table' => 'email_attachments', 'status' => 'migrated', 'details' => [$detail]];
            }
        } catch (Exception $e) {
            $results[] = ['table' => 'email_attachments', 'status' => 'warning',
                          'details' => ['Could not rename legacy attachments: ' . $e->getMessage()]];
        }
    }

    // GH #115: every upload folder's .htaccess used to carry an unguarded
    // `php_flag engine off`. On Apache with PHP-FPM that is an unknown command,
    // and Apache answers every file in the folder with a 500 - the logo, the
    // portal logo and LMS courses never load. Updating FreeITSM fixes the files it
    // ships; this fixes the ones it WROTE (one per attachment folder, the portal
    // logo folder, per-form image folders). Idempotent: a repaired file is skipped.
    try {
        $htFixed = uploadRepairHtaccessTree(dirname(__DIR__, 2));
        if ($htFixed > 0) {
            $results[] = ['table' => 'upload folders', 'status' => 'migrated',
                          'details' => ["Repaired $htFixed .htaccess file(s) so they no longer break Apache with PHP-FPM"]];
        }
    } catch (Throwable $e) {
        $results[] = ['table' => 'upload folders', 'status' => 'warning',
                      'details' => ['Could not check the upload folders\' .htaccess files: ' . $e->getMessage()]];
    }

    // Same migration for target_mailboxes. token_data was absent from
    // ENCRYPTED_MAILBOX_COLUMNS, so on an existing install the azure_* columns are
    // ciphertext while the access + refresh tokens minted with them sit in the next
    // column in the clear. Writers encrypt from now on, but a mailbox only rewrites
    // token_data when its token refreshes — a dormant or app-only mailbox could stay
    // plaintext indefinitely, so bring the existing rows across here.
    // Covers every column in the list, not just token_data, so any future addition
    // migrates itself. Idempotent: ENC: values are skipped.
    if ($tableExists('target_mailboxes')) {
        try {
            $mbCols = array_values(array_filter(ENCRYPTED_MAILBOX_COLUMNS, fn($c) => $colExists('target_mailboxes', $c)));
            if ($mbCols) {
                $encryptedCount = 0;
                $touchedCols = [];
                $mbRows = $conn->query("SELECT id, `" . implode('`, `', $mbCols) . "` FROM target_mailboxes")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($mbRows as $mbRow) {
                    foreach ($mbCols as $col) {
                        $v = $mbRow[$col] ?? null;
                        if ($v === null || $v === '') continue;
                        if (str_starts_with($v, ENCRYPTION_PREFIX)) continue;   // already ciphertext
                        $conn->prepare("UPDATE target_mailboxes SET `$col` = ? WHERE id = ?")
                             ->execute([encryptValue($v), $mbRow['id']]);
                        $encryptedCount++;
                        $touchedCols[$col] = true;
                    }
                }
                if ($encryptedCount > 0) {
                    $results[] = ['table' => 'target_mailboxes', 'status' => 'migrated',
                                  'details' => ["Encrypted $encryptedCount mailbox value(s) previously stored in plaintext (" . implode(', ', array_keys($touchedCols)) . ')']];
                }
            }
        } catch (Exception $e) {
            $results[] = ['table' => 'target_mailboxes', 'status' => 'warning',
                          'details' => ['Could not re-encrypt mailbox credentials: ' . $e->getMessage()]];
        }
    }

    // Backfill tickets.status_id from legacy tickets.status
    if ($tableExists('tickets') && $colExists('tickets', 'status') && $colExists('tickets', 'status_id')) {
        // Insert any unknown status names into ticket_statuses so the FK can be set
        $conn->exec("INSERT IGNORE INTO ticket_statuses (name, display_order)
                     SELECT DISTINCT t.status, 999
                     FROM tickets t
                     LEFT JOIN ticket_statuses s ON LOWER(s.name) = LOWER(t.status)
                     WHERE t.status IS NOT NULL AND t.status <> '' AND s.id IS NULL");

        $upd = $conn->exec("UPDATE tickets t
                            JOIN ticket_statuses s ON LOWER(s.name) = LOWER(t.status)
                            SET t.status_id = s.id
                            WHERE t.status_id IS NULL AND t.status IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'migrated', 'details' => ["Backfilled status_id for $upd ticket(s)"]];
        }

        // Set status_id to default for any ticket still missing one
        $conn->exec("UPDATE tickets SET status_id = (SELECT id FROM ticket_statuses WHERE is_default = 1 LIMIT 1) WHERE status_id IS NULL");
    }

    // Backfill tickets.priority_id from legacy tickets.priority
    if ($tableExists('tickets') && $colExists('tickets', 'priority') && $colExists('tickets', 'priority_id')) {
        $conn->exec("INSERT IGNORE INTO ticket_priorities (name, display_order)
                     SELECT DISTINCT t.priority, 999
                     FROM tickets t
                     LEFT JOIN ticket_priorities p ON LOWER(p.name) = LOWER(t.priority)
                     WHERE t.priority IS NOT NULL AND t.priority <> '' AND p.id IS NULL");

        $upd = $conn->exec("UPDATE tickets t
                            JOIN ticket_priorities p ON LOWER(p.name) = LOWER(t.priority)
                            SET t.priority_id = p.id
                            WHERE t.priority_id IS NULL AND t.priority IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'migrated', 'details' => ["Backfilled priority_id for $upd ticket(s)"]];
        }

        $conn->exec("UPDATE tickets SET priority_id = (SELECT id FROM ticket_priorities WHERE is_default = 1 LIMIT 1) WHERE priority_id IS NULL");
    }

    // Repair tickets left with no status/priority at all. This deliberately sits
    // OUTSIDE the two legacy blocks above: those are gated on the old
    // tickets.status / tickets.priority columns, which a fresh install has never
    // had, so their identical repairs could never run on the installs that hit
    // #79 — intake paths inserted a NULL status_id whenever the default status
    // had been renamed (e.g. translated to 'Offen'). The row then showed no
    // status chip and an empty Status dropdown.
    if ($tableExists('tickets') && $colExists('tickets', 'status_id')) {
        $upd = $conn->exec("UPDATE tickets
                               SET status_id = (SELECT id FROM ticket_statuses WHERE is_active = 1 ORDER BY is_default DESC, display_order, id LIMIT 1)
                             WHERE status_id IS NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'migrated',
                          'details' => ["Set the default status on $upd ticket(s) that had none"]];
        }
    }
    if ($tableExists('tickets') && $colExists('tickets', 'priority_id')) {
        if ($colExists('ticket_priorities', 'tenant_id') && $colExists('tickets', 'tenant_id')) {
            // Each ticket gets its own company's default (GH #320): with a default per company,
            // the first is_default row could be another company's.
            require_once __DIR__ . '/../../includes/ticket_priorities.php';
            ticketPriorityTenancyReady($conn, true);   // the columns were added earlier in this run; re-check, never a cached "no"
            $upd = 0;
            $fill = $conn->prepare("UPDATE tickets SET priority_id = ? WHERE priority_id IS NULL AND tenant_id <=> ?");
            foreach ($conn->query("SELECT DISTINCT tenant_id FROM tickets WHERE priority_id IS NULL")->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                $tid = $tid === null ? null : (int)$tid;
                $defaultId = ticketPriorityDefaultId($conn, $tid);
                if ($defaultId !== null) {
                    $fill->execute([$defaultId, $tid]);
                    $upd += $fill->rowCount();
                }
            }
        } else {
            $upd = $conn->exec("UPDATE tickets
                                   SET priority_id = (SELECT id FROM ticket_priorities WHERE is_active = 1 ORDER BY is_default DESC, display_order, id LIMIT 1)
                                 WHERE priority_id IS NULL");
        }
        if ($upd > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'migrated',
                          'details' => ["Set the default priority on $upd ticket(s) that had none"]];
        }
    }

    // asset_history.field_name normalisation: legacy rows stored an English label
    // (e.g. "Purchase date"). New writes store a stable key so the history view can
    // localise it via t('asset-management.field.<key>'). Exact-match + idempotent.
    if ($tableExists('asset_history') && $colExists('asset_history', 'field_name')) {
        $assetHistoryLabelMap = [
            'Type' => 'type', 'Status' => 'status', 'Location' => 'location',
            'Purchase date' => 'purchase_date', 'Purchase cost' => 'purchase_cost',
            'Supplier' => 'supplier', 'Order number' => 'order_number',
            'Warranty expiry' => 'warranty_expiry', 'Assigned User' => 'assigned_user',
        ];
        $assetHistoryNormalised = 0;
        foreach ($assetHistoryLabelMap as $old => $new) {
            $u = $conn->prepare("UPDATE asset_history SET field_name = ? WHERE field_name = ?");
            $u->execute([$new, $old]);
            $assetHistoryNormalised += $u->rowCount();
        }
        if ($assetHistoryNormalised > 0) {
            $results[] = ['table' => 'asset_history', 'status' => 'migrated', 'details' => ["Normalised field_name to localisable keys on $assetHistoryNormalised row(s)"]];
        }
    }

    // Backfill tickets.user_id from legacy requester_email / requester_name
    if ($tableExists('tickets') && $tableExists('users') && $colExists('tickets', 'requester_email')) {
        // Match existing users by email
        $upd1 = $conn->exec("UPDATE tickets t
                             JOIN users u ON LOWER(u.email) = LOWER(t.requester_email)
                             SET t.user_id = u.id
                             WHERE t.user_id IS NULL AND t.requester_email IS NOT NULL AND t.requester_email <> ''");

        // Create users for any orphan emails
        $conn->exec("INSERT IGNORE INTO users (email, display_name, created_at)
                     SELECT t.requester_email, COALESCE(NULLIF(t.requester_name, ''), t.requester_email), UTC_TIMESTAMP()
                     FROM tickets t
                     LEFT JOIN users u ON LOWER(u.email) = LOWER(t.requester_email)
                     WHERE t.user_id IS NULL
                       AND t.requester_email IS NOT NULL AND t.requester_email <> ''
                       AND u.id IS NULL
                     GROUP BY t.requester_email");

        // Re-link any tickets that just had users created
        $upd2 = $conn->exec("UPDATE tickets t
                             JOIN users u ON LOWER(u.email) = LOWER(t.requester_email)
                             SET t.user_id = u.id
                             WHERE t.user_id IS NULL AND t.requester_email IS NOT NULL AND t.requester_email <> ''");

        $totalLinked = (int)$upd1 + (int)$upd2;
        if ($totalLinked > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'migrated', 'details' => ["Backfilled user_id for $totalLinked ticket(s) from requester_email/requester_name"]];
        }
    }

    // Add foreign keys + indexes for new ticket columns (only if missing)
    if ($tableExists('tickets')) {
        $alters = [
            ['ix_tickets_status_id',          "ALTER TABLE tickets ADD KEY ix_tickets_status_id (status_id)",                                       'index'],
            ['ix_tickets_priority_id',        "ALTER TABLE tickets ADD KEY ix_tickets_priority_id (priority_id)",                                   'index'],
            ['ix_tickets_assigned_analyst_id',"ALTER TABLE tickets ADD KEY ix_tickets_assigned_analyst_id (assigned_analyst_id)",                   'index'],
            ['ix_tickets_department_id',      "ALTER TABLE tickets ADD KEY ix_tickets_department_id (department_id)",                               'index'],
            ['ix_tickets_created_datetime',   "ALTER TABLE tickets ADD KEY ix_tickets_created_datetime (created_datetime)",                         'index'],
            ['fk_tickets_status',             "ALTER TABLE tickets ADD CONSTRAINT fk_tickets_status FOREIGN KEY (status_id) REFERENCES ticket_statuses (id)",     'fk'],
            ['fk_tickets_priority',           "ALTER TABLE tickets ADD CONSTRAINT fk_tickets_priority FOREIGN KEY (priority_id) REFERENCES ticket_priorities (id)", 'fk'],
        ];
        foreach ($alters as [$name, $sql, $kind]) {
            $present = $kind === 'fk' ? $fkExists('tickets', $name) : $idxExists('tickets', $name);
            if (!$present) {
                try { $conn->exec($sql); } catch (Exception $e) { /* may already exist under another name */ }
            }
        }
    }

    // Drop legacy ticket columns once backfill is complete (no NULLs remain)
    if ($tableExists('tickets')) {
        $orphanStatus    = $colExists('tickets', 'status')           ? (int) $conn->query("SELECT COUNT(*) FROM tickets WHERE status_id IS NULL")->fetchColumn() : 0;
        $orphanPriority  = $colExists('tickets', 'priority')         ? (int) $conn->query("SELECT COUNT(*) FROM tickets WHERE priority_id IS NULL")->fetchColumn() : 0;
        $orphanRequester = $colExists('tickets', 'requester_email')  ? (int) $conn->query("SELECT COUNT(*) FROM tickets WHERE user_id IS NULL AND requester_email IS NOT NULL AND requester_email <> ''")->fetchColumn() : 0;

        $dropped = [];
        if ($colExists('tickets', 'status') && $orphanStatus === 0) {
            try { $conn->exec("ALTER TABLE tickets DROP COLUMN `status`"); $dropped[] = 'status'; } catch (Exception $e) { $tableResult['details'][] = 'Drop status failed: '.$e->getMessage(); }
        }
        if ($colExists('tickets', 'priority') && $orphanPriority === 0) {
            try { $conn->exec("ALTER TABLE tickets DROP COLUMN `priority`"); $dropped[] = 'priority'; } catch (Exception $e) {}
        }
        if ($colExists('tickets', 'requester_email') && $orphanRequester === 0) {
            try { $conn->exec("ALTER TABLE tickets DROP COLUMN `requester_email`"); $dropped[] = 'requester_email'; } catch (Exception $e) {}
        }
        if ($colExists('tickets', 'requester_name')) {
            // requester_name is safe to drop whenever requester_email was (or never existed)
            $stillNeed = $colExists('tickets', 'requester_email') ? true : false;
            if (!$stillNeed) {
                try { $conn->exec("ALTER TABLE tickets DROP COLUMN `requester_name`"); $dropped[] = 'requester_name'; } catch (Exception $e) {}
            }
        }
        if (count($dropped) > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'updated', 'details' => ['Dropped legacy columns: '.implode(', ', $dropped)]];
        }
        $stillOrphan = [];
        if ($orphanStatus > 0)    $stillOrphan[] = "status ($orphanStatus rows)";
        if ($orphanPriority > 0)  $stillOrphan[] = "priority ($orphanPriority rows)";
        if ($orphanRequester > 0) $stillOrphan[] = "requester ($orphanRequester rows)";
        if (count($stillOrphan) > 0) {
            $results[] = ['table' => 'tickets', 'status' => 'pending', 'details' => ['Cannot drop legacy columns yet — orphans remain: '.implode(', ', $stillOrphan)]];
        }
    }

    // ----------------------------------------------------------------------
    // Rota locations: lookup table, backfill, drop legacy column
    // ----------------------------------------------------------------------

    // Seed default rota locations if table is empty
    if ($tableExists('rota_locations')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM rota_locations")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO rota_locations (name, colour, is_default, display_order) VALUES
                ('Office', '#1a73e8', 1, 10),
                ('WFH',    '#1e8e3e', 0, 20)");
            $results[] = ['table' => 'rota_locations', 'status' => 'seeded', 'details' => ['Inserted 2 default rota locations']];
        }
    }

    // Backfill ticket_rota_entries.location_id from legacy location string
    if ($tableExists('ticket_rota_entries') && $colExists('ticket_rota_entries', 'location') && $colExists('ticket_rota_entries', 'location_id')) {
        // Map legacy slugs to canonical names. Anything else gets inserted as a new location row.
        $conn->exec("INSERT IGNORE INTO rota_locations (name, display_order)
                     SELECT DISTINCT
                         CASE
                             WHEN LOWER(e.location) = 'office' THEN 'Office'
                             WHEN LOWER(e.location) = 'wfh'    THEN 'WFH'
                             ELSE e.location
                         END AS name,
                         999
                     FROM ticket_rota_entries e
                     LEFT JOIN rota_locations l ON LOWER(l.name) = LOWER(
                         CASE
                             WHEN LOWER(e.location) = 'office' THEN 'Office'
                             WHEN LOWER(e.location) = 'wfh'    THEN 'WFH'
                             ELSE e.location
                         END)
                     WHERE e.location IS NOT NULL AND e.location <> '' AND l.id IS NULL");

        $upd = $conn->exec("UPDATE ticket_rota_entries e
                            JOIN rota_locations l ON LOWER(l.name) = LOWER(
                                CASE
                                    WHEN LOWER(e.location) = 'office' THEN 'Office'
                                    WHEN LOWER(e.location) = 'wfh'    THEN 'WFH'
                                    ELSE e.location
                                END)
                            SET e.location_id = l.id
                            WHERE e.location_id IS NULL AND e.location IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'ticket_rota_entries', 'status' => 'migrated', 'details' => ["Backfilled location_id for $upd rota entry/entries"]];
        }

        // Default any still-null rows to the default location
        $conn->exec("UPDATE ticket_rota_entries SET location_id = (SELECT id FROM rota_locations WHERE is_default = 1 LIMIT 1) WHERE location_id IS NULL");
    }

    // Add FK + index for location_id if missing
    if ($tableExists('ticket_rota_entries') && $colExists('ticket_rota_entries', 'location_id')) {
        if (!$idxExists('ticket_rota_entries', 'ix_rota_entries_location_id')) {
            try { $conn->exec("ALTER TABLE ticket_rota_entries ADD KEY ix_rota_entries_location_id (location_id)"); } catch (Exception $e) {}
        }
        if (!$fkExists('ticket_rota_entries', 'fk_rota_location') && $tableExists('rota_locations')) {
            try { $conn->exec("ALTER TABLE ticket_rota_entries ADD CONSTRAINT fk_rota_location FOREIGN KEY (location_id) REFERENCES rota_locations (id)"); } catch (Exception $e) {}
        }
    }

    // Drop legacy location column once everything has a location_id
    if ($tableExists('ticket_rota_entries') && $colExists('ticket_rota_entries', 'location')) {
        $orphan = (int) $conn->query("SELECT COUNT(*) FROM ticket_rota_entries WHERE location_id IS NULL")->fetchColumn();
        if ($orphan === 0) {
            try {
                $conn->exec("ALTER TABLE ticket_rota_entries DROP COLUMN `location`");
                $results[] = ['table' => 'ticket_rota_entries', 'status' => 'updated', 'details' => ['Dropped legacy location column']];
            } catch (Exception $e) {}
        } else {
            $results[] = ['table' => 'ticket_rota_entries', 'status' => 'pending', 'details' => ["Cannot drop legacy location column yet — $orphan row(s) still missing location_id"]];
        }
    }

    // ----------------------------------------------------------------------
    // Change Management: lookups for type / status / priority / impact
    // ----------------------------------------------------------------------

    // Seed default change types
    if ($tableExists('change_types')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM change_types")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO change_types (name, colour, is_default, display_order) VALUES
                ('Standard',  '#16a34a', 0, 10),
                ('Normal',    '#2563eb', 1, 20),
                ('Emergency', '#dc2626', 0, 30)");
            $results[] = ['table' => 'change_types', 'status' => 'seeded', 'details' => ['Inserted 3 default change types']];
        }
    }

    // Seed default change statuses
    if ($tableExists('change_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM change_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO change_statuses (name, stage, is_closed, colour, is_default, display_order) VALUES
                ('Draft',            'draft',        0, '#9e9e9e', 1, 10),
                ('Submitted',        'draft',        0, '#2563eb', 0, 20),
                ('Pending Approval', 'awaiting',     0, '#e65100', 0, 30),
                ('Approved',         'approved',     0, '#2e7d32', 0, 40),
                ('Rejected',         'stopped',      1, '#c62828', 0, 50),
                ('Scheduled',        'implementing', 0, '#9333ea', 0, 60),
                ('In Progress',      'implementing', 0, '#1565c0', 0, 70),
                ('Completed',        'done',         1, '#1b5e20', 0, 80),
                ('Failed',           'done',         1, '#c62828', 0, 90),
                ('Cancelled',        'stopped',      1, '#bdbdbd', 0, 100)");
            $results[] = ['table' => 'change_statuses', 'status' => 'seeded', 'details' => ['Inserted 10 default change statuses']];
        }

        // Give every status that still carries a seeded name its stage. Idempotent and
        // never overrides a stage somebody chose; a renamed or custom status is left
        // without one, for an administrator to decide in Settings → Statuses.
        require_once __DIR__ . '/../../includes/changes/approvals.php';
        $classified = changeStagesBackfill($conn);
        if ($classified > 0) {
            $results[] = ['table' => 'change_statuses', 'status' => 'updated', 'details' => ['Gave ' . $classified . ' change status(es) their stage']];
        }

        // One-time: rounds for the changes that were past submission before approval
        // records existed (#180 §8 Legacy). Needs the stages above, so it runs after them.
        if ($changeApprovalsWasMissing && $tableExists('change_approvals') && $tableExists('change_approval_votes')) {
            [$legacyApproved, $legacyOpen] = changeApprovalBackfillLegacy($conn);
            if ($legacyApproved + $legacyOpen > 0) {
                $results[] = ['table' => 'change_approvals', 'status' => 'updated', 'details' => [
                    'Recorded ' . $legacyApproved . ' change(s) as approved before approval records were kept, and opened '
                    . $legacyOpen . ' round(s) for changes awaiting approval (one-time upgrade)'
                ]];
            }
        }
    }

    // Seed default change priorities
    if ($tableExists('change_priorities')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM change_priorities")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO change_priorities (name, colour, is_default, display_order) VALUES
                ('Low',      '#16a34a', 0, 10),
                ('Medium',   '#2563eb', 1, 20),
                ('High',     '#f59e0b', 0, 30),
                ('Critical', '#dc2626', 0, 40)");
            $results[] = ['table' => 'change_priorities', 'status' => 'seeded', 'details' => ['Inserted 4 default change priorities']];
        }
    }

    // Seed default problem statuses (the Problem Management lifecycle).
    if ($tableExists('problem_statuses')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM problem_statuses")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO problem_statuses (name, is_closed, colour, is_default, display_order) VALUES
                ('New',                   0, '#2563eb', 1, 10),
                ('Investigating',         0, '#1565c0', 0, 20),
                ('Root Cause Identified', 0, '#9333ea', 0, 30),
                ('Known Error',           0, '#e65100', 0, 40),
                ('Resolved',              1, '#1b5e20', 0, 50),
                ('Closed',                1, '#607d8b', 0, 60)");
            $results[] = ['table' => 'problem_statuses', 'status' => 'seeded', 'details' => ['Inserted 6 default problem statuses']];
        }
    }

    // Seed default problem priorities.
    if ($tableExists('problem_priorities')) {
        if ((int) $conn->query("SELECT COUNT(*) FROM problem_priorities")->fetchColumn() === 0) {
            $conn->exec("INSERT INTO problem_priorities (name, colour, is_default, display_order) VALUES
                ('Low',      '#16a34a', 0, 10),
                ('Medium',   '#2563eb', 1, 20),
                ('High',     '#f59e0b', 0, 30),
                ('Critical', '#dc2626', 0, 40)");
            $results[] = ['table' => 'problem_priorities', 'status' => 'seeded', 'details' => ['Inserted 4 default problem priorities']];
        }
    }

    // Seed default morning check statuses. Matches the three hardcoded
    // statuses (Green / Amber / Red) that the dashboard used before the
    // statuses became configurable, so existing historical results
    // continue to render with the right colour and the dashboard keeps
    // working out of the box.
    if ($tableExists('morningChecks_Statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM morningChecks_Statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO morningChecks_Statuses (Label, Colour, RequiresNotes, SortOrder, IsActive) VALUES
                ('Green', '#28a745', 0, 10, 1),
                ('Amber', '#ffc107', 1, 20, 1),
                ('Red',   '#dc3545', 1, 30, 1)");
            $results[] = ['table' => 'morningChecks_Statuses', 'status' => 'seeded', 'details' => ['Inserted 3 default morning-check statuses (Green / Amber / Red)']];
        }
    }

    // Normalise morningChecks_Results — switch from label-string-only to a
    // proper StatusID FK while keeping the Status column as a label
    // snapshot for orphans. Idempotent: each step is guarded so re-runs
    // are no-ops.
    if ($tableExists('morningChecks_Results') && $tableExists('morningChecks_Statuses')) {
        // Step 1: relax morningChecks_Results.Status to NULL (was
        // VARCHAR(50) NOT NULL). New normalised writes set Status = NULL.
        try {
            $col = $conn->prepare(
                "SELECT IS_NULLABLE FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'morningChecks_Results' AND column_name = 'Status'"
            );
            $col->execute([$dbName]);
            $row = $col->fetch(PDO::FETCH_ASSOC);
            if ($row && strtoupper($row['IS_NULLABLE']) === 'NO') {
                $conn->exec("ALTER TABLE `morningChecks_Results` MODIFY `Status` VARCHAR(50) NULL");
                $results[] = ['table' => 'morningChecks_Results', 'status' => 'updated', 'details' => ['Status: NOT NULL → NULL (StatusID is now the source of truth)']];
            }
        } catch (Exception $e) { /* shrug */ }

        // Step 2: backfill StatusID from the Status label where it
        // matches a row in morningChecks_Statuses. Targets rows where
        // StatusID is NULL — newly migrated rows OR newly added column
        // (the schema loop above just created it).
        try {
            $stmt = $conn->exec(
                "UPDATE morningChecks_Results r
                 JOIN morningChecks_Statuses s ON s.Label = r.Status
                 SET r.StatusID = s.StatusID
                 WHERE r.StatusID IS NULL"
            );
            if ($stmt > 0) {
                $results[] = ['table' => 'morningChecks_Results', 'status' => 'migrated', 'details' => ["Backfilled StatusID for $stmt result row(s) from existing label strings"]];
            }
        } catch (Exception $e) { /* shrug */ }

        // Step 3: add the FK. ON DELETE SET NULL preserves the result
        // row (and its label snapshot in Status) when a status is
        // deleted — the dashboard banner + normalisation tool then
        // surfaces the orphan to the admin.
        $hasFk = $conn->prepare(
            "SELECT COUNT(*) FROM information_schema.table_constraints
             WHERE table_schema = ? AND table_name = 'morningChecks_Results'
               AND constraint_name = 'fk_results_status' AND constraint_type = 'FOREIGN KEY'"
        );
        $hasFk->execute([$dbName]);
        if ((int)$hasFk->fetchColumn() === 0) {
            try {
                $conn->exec(
                    "ALTER TABLE morningChecks_Results
                     ADD CONSTRAINT fk_results_status
                     FOREIGN KEY (StatusID) REFERENCES morningChecks_Statuses (StatusID)
                     ON DELETE SET NULL"
                );
                $results[] = ['table' => 'morningChecks_Results', 'status' => 'updated', 'details' => ['Added fk_results_status (StatusID → morningChecks_Statuses.StatusID, ON DELETE SET NULL)']];
            } catch (Exception $e) { /* shrug — possibly mismatched engine */ }
        }

        // Step 4: the check FK (fk_results_checks in freeitsm.sql) was never
        // backfilled here, so installs grown via Database Verification could
        // hold results pointing at deleted checks. Remove any such orphans
        // (a result without its check is meaningless — the UI deletes a
        // check's results with the check), then add the constraint.
        $hasCheckFk = $conn->prepare(
            "SELECT COUNT(*) FROM information_schema.table_constraints
             WHERE table_schema = ? AND table_name = 'morningChecks_Results'
               AND constraint_name = 'fk_results_checks' AND constraint_type = 'FOREIGN KEY'"
        );
        $hasCheckFk->execute([$dbName]);
        if ((int)$hasCheckFk->fetchColumn() === 0 && $tableExists('morningChecks_Checks')) {
            try {
                $orphans = $conn->exec(
                    "DELETE r FROM morningChecks_Results r
                     LEFT JOIN morningChecks_Checks c ON c.CheckID = r.CheckID
                     WHERE c.CheckID IS NULL"
                );
                $conn->exec(
                    "ALTER TABLE morningChecks_Results
                     ADD CONSTRAINT fk_results_checks
                     FOREIGN KEY (CheckID) REFERENCES morningChecks_Checks (CheckID)"
                );
                $details = ['Added fk_results_checks (CheckID → morningChecks_Checks.CheckID)'];
                if ($orphans > 0) {
                    $details[] = "Removed $orphans orphaned result row(s) whose check no longer exists";
                }
                $results[] = ['table' => 'morningChecks_Results', 'status' => 'updated', 'details' => $details];
            } catch (Exception $e) { /* shrug — possibly mismatched engine */ }
        }
    }

    // Seed default change impacts
    if ($tableExists('change_impacts')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM change_impacts")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO change_impacts (name, colour, is_default, display_order) VALUES
                ('Low',    '#16a34a', 0, 10),
                ('Medium', '#2563eb', 1, 20),
                ('High',   '#f59e0b', 0, 30)");
            $results[] = ['table' => 'change_impacts', 'status' => 'seeded', 'details' => ['Inserted 3 default change impacts']];
        }
    }

    // Seed default change form sections + per-field layout.
    // The sections + initial field-to-section assignment mirror what was
    // previously hardcoded in change-management/settings/index.php's
    // FIELD_SECTIONS const. Field visibility is migrated from the old
    // system_settings.field_visibility JSON blob if present (so admins
    // who had toggled fields off don't lose their setting).
    if ($tableExists('change_field_sections') && $tableExists('change_field_layout')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM change_field_sections")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO change_field_sections (id, name, display_order) VALUES
                (1, 'General information', 10),
                (2, 'People',              20),
                (3, 'Schedule',            30),
                (4, 'Details',             40),
                (5, 'Attachments',         50)");
            // Field catalogue mirrors api/change-management/get_field_layout.php
            // — single source of truth lives there. We seed in this order.
            $defaultLayout = [
                // section_id, field_key, display_order
                [1, 'title',        10],
                [1, 'change_type',  20],
                [1, 'status',       30],
                [1, 'priority',     40],
                [1, 'impact',       50],
                [1, 'category',     60],
                [2, 'requester',    10],
                [2, 'assigned_to',  20],
                [2, 'approver',     30],
                [2, 'cab',          40],
                [3, 'work_start',   10],
                [3, 'work_end',     20],
                [3, 'outage_start', 30],
                [3, 'outage_end',   40],
                [4, 'description',  10],
                [4, 'reason',       20],
                [4, 'risk',         30],
                [4, 'testplan',     40],
                [4, 'rollback',     50],
                [4, 'pir',          60],
                [5, 'attachments',  10],
            ];
            // Pull any pre-existing visibility from system_settings so we keep
            // the admin's earlier toggles. Best-effort — silent fallback if
            // the row / column doesn't exist on this install.
            $visMap = [];
            try {
                $stmt = $conn->query("SELECT settings_json FROM system_settings WHERE id = 1");
                $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
                if ($row && !empty($row['settings_json'])) {
                    $decoded = json_decode($row['settings_json'], true);
                    if (is_array($decoded) && isset($decoded['field_visibility']) && is_array($decoded['field_visibility'])) {
                        $visMap = $decoded['field_visibility'];
                    }
                }
            } catch (Exception $e) {
                // Fine — no previous layout to migrate
            }
            $insertStmt = $conn->prepare(
                "INSERT INTO change_field_layout (field_key, section_id, display_order, is_visible) VALUES (?, ?, ?, ?)"
            );
            foreach ($defaultLayout as [$sectionId, $fieldKey, $order]) {
                $isVisible = array_key_exists($fieldKey, $visMap) ? ($visMap[$fieldKey] ? 1 : 0) : 1;
                $insertStmt->execute([$fieldKey, $sectionId, $order, $isVisible]);
            }
            $results[] = [
                'table' => 'change_field_sections',
                'status' => 'seeded',
                'details' => ['Inserted 5 default sections + ' . count($defaultLayout) . ' field placements (visibility migrated from system_settings.field_visibility where present)']
            ];
        }
    }

    // Backfill changes.{change_type_id, status_id, priority_id, impact_id} and change_templates equivalents
    $changeBackfills = [
        ['changes',           'change_type', 'change_type_id', 'change_types'],
        ['changes',           'status',      'status_id',      'change_statuses'],
        ['changes',           'priority',    'priority_id',    'change_priorities'],
        ['changes',           'impact',      'impact_id',      'change_impacts'],
        ['change_templates',  'change_type', 'change_type_id', 'change_types'],
        ['change_templates',  'priority',    'priority_id',    'change_priorities'],
        ['change_templates',  'impact',      'impact_id',      'change_impacts'],
    ];
    foreach ($changeBackfills as [$tbl, $oldCol, $newCol, $lkTbl]) {
        if (!$tableExists($tbl) || !$colExists($tbl, $oldCol) || !$colExists($tbl, $newCol) || !$tableExists($lkTbl)) continue;

        // Insert any unrecognised values into the lookup so the FK can be satisfied
        $conn->exec("INSERT IGNORE INTO `$lkTbl` (name, display_order)
                     SELECT DISTINCT t.`$oldCol`, 999
                     FROM `$tbl` t
                     LEFT JOIN `$lkTbl` l ON LOWER(l.name) = LOWER(t.`$oldCol`)
                     WHERE t.`$oldCol` IS NOT NULL AND t.`$oldCol` <> '' AND l.id IS NULL");

        $upd = $conn->exec("UPDATE `$tbl` t
                            JOIN `$lkTbl` l ON LOWER(l.name) = LOWER(t.`$oldCol`)
                            SET t.`$newCol` = l.id
                            WHERE t.`$newCol` IS NULL AND t.`$oldCol` IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => $tbl, 'status' => 'migrated', 'details' => ["Backfilled $newCol for $upd row(s) from legacy $oldCol"]];
        }

        // Default any still-null rows to the configured default lookup row
        $conn->exec("UPDATE `$tbl` SET `$newCol` = (SELECT id FROM `$lkTbl` WHERE is_default = 1 LIMIT 1) WHERE `$newCol` IS NULL");
    }

    // Add FKs + indexes for new change columns if missing
    $changeFks = [
        ['changes',          'fk_changes_status',      "ALTER TABLE changes ADD CONSTRAINT fk_changes_status FOREIGN KEY (status_id) REFERENCES change_statuses (id)"],
        ['changes',          'fk_changes_priority',    "ALTER TABLE changes ADD CONSTRAINT fk_changes_priority FOREIGN KEY (priority_id) REFERENCES change_priorities (id)"],
        ['changes',          'fk_changes_change_type', "ALTER TABLE changes ADD CONSTRAINT fk_changes_change_type FOREIGN KEY (change_type_id) REFERENCES change_types (id)"],
        ['changes',          'fk_changes_impact',      "ALTER TABLE changes ADD CONSTRAINT fk_changes_impact FOREIGN KEY (impact_id) REFERENCES change_impacts (id)"],
        ['changes',          'fk_changes_tenant',      "ALTER TABLE changes ADD CONSTRAINT fk_changes_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['change_templates', 'fk_template_change_type',"ALTER TABLE change_templates ADD CONSTRAINT fk_template_change_type FOREIGN KEY (change_type_id) REFERENCES change_types (id)"],
        ['change_templates', 'fk_template_priority',   "ALTER TABLE change_templates ADD CONSTRAINT fk_template_priority FOREIGN KEY (priority_id) REFERENCES change_priorities (id)"],
        ['change_templates', 'fk_template_impact',     "ALTER TABLE change_templates ADD CONSTRAINT fk_template_impact FOREIGN KEY (impact_id) REFERENCES change_impacts (id)"],
        ['change_field_layout', 'fk_cfl_section',      "ALTER TABLE change_field_layout ADD CONSTRAINT fk_cfl_section FOREIGN KEY (section_id) REFERENCES change_field_sections (id) ON DELETE CASCADE"],
    ];
    foreach ($changeFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }
    $changeIndexes = [
        ['changes', 'ix_changes_status_id',      'status_id'],
        ['changes', 'ix_changes_priority_id',    'priority_id'],
        ['changes', 'ix_changes_change_type_id', 'change_type_id'],
        ['changes', 'ix_changes_impact_id',      'impact_id'],
        ['changes', 'ix_changes_tenant_id',      'tenant_id'],
    ];
    foreach ($changeIndexes as [$tbl, $name, $col]) {
        if (!$tableExists($tbl) || $idxExists($tbl, $name)) continue;
        try { $conn->exec("ALTER TABLE `$tbl` ADD KEY `$name` (`$col`)"); } catch (Exception $e) {}
    }

    // Problem Management foreign keys + indexes.
    $problemFks = [
        ['problems',        'fk_problems_status',   "ALTER TABLE problems ADD CONSTRAINT fk_problems_status FOREIGN KEY (status_id) REFERENCES problem_statuses (id)"],
        ['problems',        'fk_problems_priority', "ALTER TABLE problems ADD CONSTRAINT fk_problems_priority FOREIGN KEY (priority_id) REFERENCES problem_priorities (id)"],
        ['problems',        'fk_problems_tenant',   "ALTER TABLE problems ADD CONSTRAINT fk_problems_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['problem_tickets', 'fk_ptickets_problem',  "ALTER TABLE problem_tickets ADD CONSTRAINT fk_ptickets_problem FOREIGN KEY (problem_id) REFERENCES problems (id) ON DELETE CASCADE"],
        ['problem_tickets', 'fk_ptickets_ticket',   "ALTER TABLE problem_tickets ADD CONSTRAINT fk_ptickets_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['change_tickets',  'fk_ctickets_change',   "ALTER TABLE change_tickets ADD CONSTRAINT fk_ctickets_change FOREIGN KEY (change_id) REFERENCES changes (id) ON DELETE CASCADE"],
        ['change_tickets',  'fk_ctickets_ticket',   "ALTER TABLE change_tickets ADD CONSTRAINT fk_ctickets_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['ticket_links',    'fk_ticket_links_source', "ALTER TABLE ticket_links ADD CONSTRAINT fk_ticket_links_source FOREIGN KEY (source_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['ticket_links',    'fk_ticket_links_target', "ALTER TABLE ticket_links ADD CONSTRAINT fk_ticket_links_target FOREIGN KEY (target_ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['problem_audit',   'fk_paudit_problem',    "ALTER TABLE problem_audit ADD CONSTRAINT fk_paudit_problem FOREIGN KEY (problem_id) REFERENCES problems (id) ON DELETE CASCADE"],
        ['problem_notes',   'fk_pnotes_problem',    "ALTER TABLE problem_notes ADD CONSTRAINT fk_pnotes_problem FOREIGN KEY (problem_id) REFERENCES problems (id) ON DELETE CASCADE"],
    ];
    foreach ($problemFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }
    $problemIndexes = [
        ['problems', 'ix_problems_status_id',  'status_id'],
        ['problems', 'ix_problems_tenant_id',  'tenant_id'],
        ['problem_tickets', 'ix_ptickets_ticket', 'ticket_id'],
        ['change_tickets',  'ix_ctickets_ticket', 'ticket_id'],
        ['ticket_links',    'ix_ticket_links_target', 'target_ticket_id'],
        ['problem_notes', 'ix_pnotes_problem', 'problem_id'],
    ];
    foreach ($problemIndexes as [$tbl, $name, $col]) {
        if (!$tableExists($tbl) || $idxExists($tbl, $name)) continue;
        try { $conn->exec("ALTER TABLE `$tbl` ADD KEY `$name` (`$col`)"); } catch (Exception $e) {}
    }

    // SSO / OIDC foreign keys (db_verify $schema only builds columns + PK; FKs added here)
    $ssoFks = [
        ['analyst_sso_identities', 'fk_sso_identity_analyst',  "ALTER TABLE analyst_sso_identities ADD CONSTRAINT fk_sso_identity_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],
        ['analyst_sso_identities', 'fk_sso_identity_provider', "ALTER TABLE analyst_sso_identities ADD CONSTRAINT fk_sso_identity_provider FOREIGN KEY (provider_id) REFERENCES auth_providers (id) ON DELETE CASCADE"],
        ['analysts',               'fk_analysts_auth_provider', "ALTER TABLE analysts ADD CONSTRAINT fk_analysts_auth_provider FOREIGN KEY (auth_provider_id) REFERENCES auth_providers (id) ON DELETE SET NULL"],
        // Self-service requester SSO (mirror of the analyst tables, one layer down).
        ['user_sso_identities',    'fk_user_sso_identity_user',     "ALTER TABLE user_sso_identities ADD CONSTRAINT fk_user_sso_identity_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['user_sso_identities',    'fk_user_sso_identity_provider', "ALTER TABLE user_sso_identities ADD CONSTRAINT fk_user_sso_identity_provider FOREIGN KEY (provider_id) REFERENCES auth_providers (id) ON DELETE CASCADE"],
        ['users',                  'fk_users_auth_provider',        "ALTER TABLE users ADD CONSTRAINT fk_users_auth_provider FOREIGN KEY (auth_provider_id) REFERENCES auth_providers (id) ON DELETE SET NULL"],
        // Multi-tenant portal SSO: a provider can be owned by a client company.
        ['auth_providers',         'fk_auth_providers_tenant',      "ALTER TABLE auth_providers ADD CONSTRAINT fk_auth_providers_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
    ];
    foreach ($ssoFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Knowledge foreign keys (db_verify $schema only builds columns + PK; a
    // grown install was missing all of these, which orphaned tag links on
    // hard delete). Names + delete rules match freeitsm.sql. The article-tags
    // FKs won't add while orphaned junction rows exist (MySQL refuses); the
    // endpoints now clean children explicitly, so orphans stop accumulating.
    $knowledgeFks = [
        ['knowledge_articles',         'fk_knowledge_articles_author',      "ALTER TABLE knowledge_articles ADD CONSTRAINT fk_knowledge_articles_author FOREIGN KEY (author_id) REFERENCES analysts (id)"],
        ['knowledge_articles',         'fk_knowledge_articles_owner',       "ALTER TABLE knowledge_articles ADD CONSTRAINT fk_knowledge_articles_owner FOREIGN KEY (owner_id) REFERENCES analysts (id)"],
        ['knowledge_articles',         'fk_knowledge_articles_archived_by', "ALTER TABLE knowledge_articles ADD CONSTRAINT fk_knowledge_articles_archived_by FOREIGN KEY (archived_by_id) REFERENCES analysts (id)"],
        // Deliberately NOT "ON DELETE SET NULL" (which fk_assets_tenant uses): for
        // knowledge, NULL means "shared with every company", so SET NULL would turn a
        // deleted company's private articles into everyone's. Restrict instead.
        ['knowledge_articles',         'fk_knowledge_articles_tenant',      "ALTER TABLE knowledge_articles ADD CONSTRAINT fk_knowledge_articles_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)"],
        ['knowledge_article_versions', 'fk_kav_article',                    "ALTER TABLE knowledge_article_versions ADD CONSTRAINT fk_kav_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id)"],
        ['knowledge_article_versions', 'fk_kav_saved_by',                   "ALTER TABLE knowledge_article_versions ADD CONSTRAINT fk_kav_saved_by FOREIGN KEY (saved_by_id) REFERENCES analysts (id)"],
        ['knowledge_article_tags',     'fk_article_tags_article',           "ALTER TABLE knowledge_article_tags ADD CONSTRAINT fk_article_tags_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE CASCADE"],
        ['knowledge_article_tags',     'fk_article_tags_tag',               "ALTER TABLE knowledge_article_tags ADD CONSTRAINT fk_article_tags_tag FOREIGN KEY (tag_id) REFERENCES knowledge_tags (id) ON DELETE CASCADE"],
        // GH #639: a link goes with either end.
        ['knowledge_cmdb_objects',     'fk_kco_article',                    "ALTER TABLE knowledge_cmdb_objects ADD CONSTRAINT fk_kco_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE CASCADE"],
        ['knowledge_cmdb_objects',     'fk_kco_ci',                         "ALTER TABLE knowledge_cmdb_objects ADD CONSTRAINT fk_kco_ci FOREIGN KEY (cmdb_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['knowledge_cmdb_objects',     'fk_kco_analyst',                    "ALTER TABLE knowledge_cmdb_objects ADD CONSTRAINT fk_kco_analyst FOREIGN KEY (linked_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
    ];
    foreach ($knowledgeFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // CMDB foreign keys (db_verify $schema only builds columns + PK; grown
    // installs had NONE of these, so the module's cascade-delete design
    // silently didn't apply there). Names + delete rules match freeitsm.sql.
    $cmdbFks = [
        ['cmdb_classes',                'fk_cmdb_classes_icon',    "ALTER TABLE cmdb_classes ADD CONSTRAINT fk_cmdb_classes_icon FOREIGN KEY (icon_id) REFERENCES cmdb_icons (id) ON DELETE SET NULL"],
        ['cmdb_class_properties',       'fk_cmdb_cp_class',        "ALTER TABLE cmdb_class_properties ADD CONSTRAINT fk_cmdb_cp_class FOREIGN KEY (class_id) REFERENCES cmdb_classes (id) ON DELETE CASCADE"],
        ['cmdb_class_properties',       'fk_cmdb_cp_target_class', "ALTER TABLE cmdb_class_properties ADD CONSTRAINT fk_cmdb_cp_target_class FOREIGN KEY (target_class_id) REFERENCES cmdb_classes (id)"],
        ['cmdb_class_property_options', 'fk_cmdb_cpo_property',    "ALTER TABLE cmdb_class_property_options ADD CONSTRAINT fk_cmdb_cpo_property FOREIGN KEY (property_id) REFERENCES cmdb_class_properties (id) ON DELETE CASCADE"],
        ['cmdb_objects',                'fk_cmdb_objects_class',   "ALTER TABLE cmdb_objects ADD CONSTRAINT fk_cmdb_objects_class FOREIGN KEY (class_id) REFERENCES cmdb_classes (id)"],
        ['cmdb_objects',                'fk_cmdb_objects_parent',  "ALTER TABLE cmdb_objects ADD CONSTRAINT fk_cmdb_objects_parent FOREIGN KEY (parent_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['cmdb_object_properties',      'fk_cmdb_op_object',       "ALTER TABLE cmdb_object_properties ADD CONSTRAINT fk_cmdb_op_object FOREIGN KEY (object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['cmdb_object_properties',      'fk_cmdb_op_property',     "ALTER TABLE cmdb_object_properties ADD CONSTRAINT fk_cmdb_op_property FOREIGN KEY (property_id) REFERENCES cmdb_class_properties (id) ON DELETE CASCADE"],
        ['cmdb_object_properties',      'fk_cmdb_op_value_object', "ALTER TABLE cmdb_object_properties ADD CONSTRAINT fk_cmdb_op_value_object FOREIGN KEY (value_object_id) REFERENCES cmdb_objects (id) ON DELETE SET NULL"],
        ['cmdb_object_relationships',   'fk_cmdb_or_from',         "ALTER TABLE cmdb_object_relationships ADD CONSTRAINT fk_cmdb_or_from FOREIGN KEY (from_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['cmdb_object_relationships',   'fk_cmdb_or_to',           "ALTER TABLE cmdb_object_relationships ADD CONSTRAINT fk_cmdb_or_to FOREIGN KEY (to_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['cmdb_object_relationships',   'fk_cmdb_or_type',         "ALTER TABLE cmdb_object_relationships ADD CONSTRAINT fk_cmdb_or_type FOREIGN KEY (relationship_type_id) REFERENCES cmdb_relationship_types (id)"],
        ['ticket_cmdb_objects',         'fk_tco_ticket',           "ALTER TABLE ticket_cmdb_objects ADD CONSTRAINT fk_tco_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['ticket_cmdb_objects',         'fk_tco_cmdb_object',      "ALTER TABLE ticket_cmdb_objects ADD CONSTRAINT fk_tco_cmdb_object FOREIGN KEY (cmdb_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['ticket_cmdb_objects',         'fk_tco_analyst',          "ALTER TABLE ticket_cmdb_objects ADD CONSTRAINT fk_tco_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        // Attachment text (#53). CASCADE: the extracted text is meaningless once
        // the attachment it came from has gone.
        ['attachment_text',             'fk_attachment_text_attachment', "ALTER TABLE attachment_text ADD CONSTRAINT fk_attachment_text_attachment FOREIGN KEY (attachment_id) REFERENCES email_attachments (id) ON DELETE CASCADE"],
        // Tickets ↔ assets (#57)
        ['table_views',                 'fk_tv_owner',             "ALTER TABLE table_views ADD CONSTRAINT fk_tv_owner FOREIGN KEY (owner_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['table_views',                 'fk_tv_team',              "ALTER TABLE table_views ADD CONSTRAINT fk_tv_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE SET NULL"],
        // Report Packs
        ['report_packs',                'fk_rp_owner',             "ALTER TABLE report_packs ADD CONSTRAINT fk_rp_owner FOREIGN KEY (owner_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['report_packs',                'fk_rp_updater',           "ALTER TABLE report_packs ADD CONSTRAINT fk_rp_updater FOREIGN KEY (updated_by) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['report_pack_shares',          'fk_rps_pack',             "ALTER TABLE report_pack_shares ADD CONSTRAINT fk_rps_pack FOREIGN KEY (pack_id) REFERENCES report_packs (id) ON DELETE CASCADE"],
        ['contract_assets',             'fk_ca_contract',          "ALTER TABLE contract_assets ADD CONSTRAINT fk_ca_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE CASCADE"],
        ['contract_assets',             'fk_ca_asset',             "ALTER TABLE contract_assets ADD CONSTRAINT fk_ca_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE"],
        ['contract_assets',             'fk_ca_analyst',           "ALTER TABLE contract_assets ADD CONSTRAINT fk_ca_analyst FOREIGN KEY (linked_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['ticket_assets',               'fk_ta_ticket',            "ALTER TABLE ticket_assets ADD CONSTRAINT fk_ta_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['ticket_assets',               'fk_ta_asset',             "ALTER TABLE ticket_assets ADD CONSTRAINT fk_ta_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE"],
        ['ticket_assets',               'fk_ta_analyst',           "ALTER TABLE ticket_assets ADD CONSTRAINT fk_ta_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['ticket_assets',               'fk_ta_user',              "ALTER TABLE ticket_assets ADD CONSTRAINT fk_ta_user FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL"],
    ];
    foreach ($cmdbFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Software-module foreign keys (db_verify $schema only builds columns +
    // PK). Names + rules match freeitsm.sql; note the RESTRICT (no rule) FKs
    // deliberately block deleting an app while installs/licences reference it.
    $softwareFks = [
        ['software_inventory_detail',        'fk_software_detail_app',      "ALTER TABLE software_inventory_detail ADD CONSTRAINT fk_software_detail_app FOREIGN KEY (app_id) REFERENCES software_inventory_apps (id)"],
        ['software_licences',                'fk_software_licences_app',    "ALTER TABLE software_licences ADD CONSTRAINT fk_software_licences_app FOREIGN KEY (app_id) REFERENCES software_inventory_apps (id)"],
        ['software_licences',                'fk_software_licences_analyst', "ALTER TABLE software_licences ADD CONSTRAINT fk_software_licences_analyst FOREIGN KEY (created_by) REFERENCES analysts (id)"],
        // GH #437: a licence's seats go with it.
        // GH #430: a task's description revisions go with it.
        ['task_description_revisions',       'fk_task_desc_rev_task',       "ALTER TABLE task_description_revisions ADD CONSTRAINT fk_task_desc_rev_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['software_licence_assignments',     'fk_sla_licence',              "ALTER TABLE software_licence_assignments ADD CONSTRAINT fk_sla_licence FOREIGN KEY (licence_id) REFERENCES software_licences (id) ON DELETE CASCADE"],
        ['software_dashboard_widgets',       'fk_sdw_app',                  "ALTER TABLE software_dashboard_widgets ADD CONSTRAINT fk_sdw_app FOREIGN KEY (app_id) REFERENCES software_inventory_apps (id) ON DELETE SET NULL"],
        ['analyst_software_dashboard_widgets', 'fk_asdw_analyst',           "ALTER TABLE analyst_software_dashboard_widgets ADD CONSTRAINT fk_asdw_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id)"],
        ['analyst_software_dashboard_widgets', 'fk_asdw_widget',            "ALTER TABLE analyst_software_dashboard_widgets ADD CONSTRAINT fk_asdw_widget FOREIGN KEY (widget_id) REFERENCES software_dashboard_widgets (id)"],
    ];
    foreach ($softwareFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Calendar foreign keys (db_verify $schema only builds columns + PK) —
    // names + rules match freeitsm.sql. The category FK has no delete rule
    // (RESTRICT), backstopping delete_category.php's in-use guard.
    $calendarFks = [
        ['calendar_events', 'fk_calendar_events_category', "ALTER TABLE calendar_events ADD CONSTRAINT fk_calendar_events_category FOREIGN KEY (category_id) REFERENCES calendar_categories (id)"],
        ['calendar_events', 'fk_calendar_events_contract', "ALTER TABLE calendar_events ADD CONSTRAINT fk_calendar_events_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE SET NULL"],
    ];
    foreach ($calendarFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Contracts-domain foreign keys (db_verify $schema only builds columns +
    // PK; this domain historically had NO FKs anywhere — not even in
    // freeitsm.sql — so contract deletes orphaned term values). Names + rules
    // match the constraints now in freeitsm.sql. Lookups use SET NULL to
    // preserve the existing delete-freely settings behaviour.
    $contractFks = [
        ['suppliers',            'fk_suppliers_type',             "ALTER TABLE suppliers ADD CONSTRAINT fk_suppliers_type FOREIGN KEY (supplier_type_id) REFERENCES supplier_types (id) ON DELETE SET NULL"],
        ['suppliers',            'fk_suppliers_status',           "ALTER TABLE suppliers ADD CONSTRAINT fk_suppliers_status FOREIGN KEY (supplier_status_id) REFERENCES supplier_statuses (id) ON DELETE SET NULL"],
        ['contacts',             'fk_contacts_supplier',          "ALTER TABLE contacts ADD CONSTRAINT fk_contacts_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_supplier',         "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_owner',            "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_owner FOREIGN KEY (contract_owner_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_status',           "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_status FOREIGN KEY (contract_status_id) REFERENCES contract_statuses (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_customer_tenant',  "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_customer_tenant FOREIGN KEY (customer_tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_tenant',           "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['rfps',                 'fk_rfps_tenant',                "ALTER TABLE rfps ADD CONSTRAINT fk_rfps_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        // GH #160 stage 2: what a cost centre is charged with. SET NULL as a backstop -
        // CostCentresService refuses to delete one that is still in use.
        ['contracts',            'fk_contracts_cost_centre',      "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        ['assets',               'fk_assets_cost_centre',         "ALTER TABLE assets ADD CONSTRAINT fk_assets_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        ['users',                'fk_users_cost_centre',          "ALTER TABLE users ADD CONSTRAINT fk_users_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        // Leases (3.5.0). Scoped data: a removed company or supplier leaves the lease.
        ['leases',               'fk_leases_tenant',              "ALTER TABLE leases ADD CONSTRAINT fk_leases_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['leases',               'fk_leases_supplier',            "ALTER TABLE leases ADD CONSTRAINT fk_leases_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['leases',               'fk_leases_cost_centre',         "ALTER TABLE leases ADD CONSTRAINT fk_leases_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        ['leases',               'fk_leases_contract',            "ALTER TABLE leases ADD CONSTRAINT fk_leases_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE SET NULL"],
        ['lease_schedules',      'fk_lease_schedules_lease',      "ALTER TABLE lease_schedules ADD CONSTRAINT fk_lease_schedules_lease FOREIGN KEY (lease_id) REFERENCES leases (id) ON DELETE CASCADE"],
        ['lease_assets',         'fk_lease_assets_schedule',      "ALTER TABLE lease_assets ADD CONSTRAINT fk_lease_assets_schedule FOREIGN KEY (schedule_id) REFERENCES lease_schedules (id) ON DELETE CASCADE"],
        ['lease_assets',         'fk_lease_assets_asset',         "ALTER TABLE lease_assets ADD CONSTRAINT fk_lease_assets_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE"],
        ['lease_assets',         'fk_lease_assets_outcome',       "ALTER TABLE lease_assets ADD CONSTRAINT fk_lease_assets_outcome FOREIGN KEY (outcome_id) REFERENCES lease_outcomes (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_customer_user',    "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_customer_user FOREIGN KEY (customer_user_id) REFERENCES users (id) ON DELETE SET NULL"],
        ['contracts',            'fk_contracts_payment_schedule', "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_payment_schedule FOREIGN KEY (payment_schedule_id) REFERENCES payment_schedules (id) ON DELETE SET NULL"],
        ['contract_term_values', 'fk_ctv_contract',               "ALTER TABLE contract_term_values ADD CONSTRAINT fk_ctv_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE CASCADE"],
        ['contract_term_values', 'fk_ctv_term_tab',               "ALTER TABLE contract_term_values ADD CONSTRAINT fk_ctv_term_tab FOREIGN KEY (term_tab_id) REFERENCES contract_term_tabs (id) ON DELETE CASCADE"],
    ];
    foreach ($contractFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Domains-module foreign keys (#154). Names + rules match freeitsm.sql. Every
    // reference out of `domains` is SET NULL — removing a supplier, an analyst or a
    // company must never take a domain record with it — and the child tables
    // cascade, although DomainsService::deleteDomain() also deletes them by hand
    // because an install whose FKs failed to add has no cascade to rely on.
    $domainFks = [
        ['domain_registrar_accounts', 'fk_dra_tenant',              "ALTER TABLE domain_registrar_accounts ADD CONSTRAINT fk_dra_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['domain_registrar_accounts', 'fk_dra_supplier',            "ALTER TABLE domain_registrar_accounts ADD CONSTRAINT fk_dra_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['domain_registrar_accounts', 'fk_dra_owner',               "ALTER TABLE domain_registrar_accounts ADD CONSTRAINT fk_dra_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_tenant',          "ALTER TABLE domains ADD CONSTRAINT fk_domains_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_status',          "ALTER TABLE domains ADD CONSTRAINT fk_domains_status FOREIGN KEY (status_id) REFERENCES domain_statuses (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_registrar',       "ALTER TABLE domains ADD CONSTRAINT fk_domains_registrar FOREIGN KEY (registrar_supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_account',         "ALTER TABLE domains ADD CONSTRAINT fk_domains_account FOREIGN KEY (registrar_account_id) REFERENCES domain_registrar_accounts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_owner',           "ALTER TABLE domains ADD CONSTRAINT fk_domains_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_tech_contact',    "ALTER TABLE domains ADD CONSTRAINT fk_domains_tech_contact FOREIGN KEY (tech_contact_id) REFERENCES contacts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_customer_user',   "ALTER TABLE domains ADD CONSTRAINT fk_domains_customer_user FOREIGN KEY (customer_user_id) REFERENCES users (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_customer_supplier', "ALTER TABLE domains ADD CONSTRAINT fk_domains_customer_supplier FOREIGN KEY (customer_supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_customer_contact', "ALTER TABLE domains ADD CONSTRAINT fk_domains_customer_contact FOREIGN KEY (customer_contact_id) REFERENCES contacts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_tech_analyst',    "ALTER TABLE domains ADD CONSTRAINT fk_domains_tech_analyst FOREIGN KEY (tech_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_contract',        "ALTER TABLE domains ADD CONSTRAINT fk_domains_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE SET NULL"],
        ['domains',                   'fk_domains_cost_centre',     "ALTER TABLE domains ADD CONSTRAINT fk_domains_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],   // GH #188
        ['domain_audit',              'fk_domain_audit_domain',     "ALTER TABLE domain_audit ADD CONSTRAINT fk_domain_audit_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        // Purchase orders (7.0.0, discussion #559)
        ['purchase_orders',              'fk_purchase_orders_status', "ALTER TABLE purchase_orders ADD CONSTRAINT fk_purchase_orders_status FOREIGN KEY (status_id) REFERENCES purchase_order_statuses (id) ON DELETE SET NULL"],
        ['purchase_order_lines',         'fk_po_lines_po',            "ALTER TABLE purchase_order_lines ADD CONSTRAINT fk_po_lines_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        ['purchase_order_audit',         'fk_po_audit_po',            "ALTER TABLE purchase_order_audit ADD CONSTRAINT fk_po_audit_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        ['purchase_order_links',         'fk_po_links_po',            "ALTER TABLE purchase_order_links ADD CONSTRAINT fk_po_links_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        // Discussion #603: a company's own statuses go with the company; the other organisations
        // on a PO go with the PO; a contact, role or supplier removed just leaves the row without it.
        ['purchase_order_statuses',      'fk_po_statuses_tenant',     "ALTER TABLE purchase_order_statuses ADD CONSTRAINT fk_po_statuses_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        ['purchase_orders',              'fk_purchase_orders_main_contact', "ALTER TABLE purchase_orders ADD CONSTRAINT fk_purchase_orders_main_contact FOREIGN KEY (main_contact_id) REFERENCES contacts (id) ON DELETE SET NULL"],
        ['purchase_order_parties',       'fk_po_parties_po',          "ALTER TABLE purchase_order_parties ADD CONSTRAINT fk_po_parties_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        ['purchase_order_parties',       'fk_po_parties_role',        "ALTER TABLE purchase_order_parties ADD CONSTRAINT fk_po_parties_role FOREIGN KEY (role_id) REFERENCES purchase_order_org_roles (id) ON DELETE SET NULL"],
        ['purchase_order_parties',       'fk_po_parties_supplier',    "ALTER TABLE purchase_order_parties ADD CONSTRAINT fk_po_parties_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['purchase_order_parties',       'fk_po_parties_contact',     "ALTER TABLE purchase_order_parties ADD CONSTRAINT fk_po_parties_contact FOREIGN KEY (contact_id) REFERENCES contacts (id) ON DELETE SET NULL"],
        ['contact_role_links',           'fk_contact_role_links_contact', "ALTER TABLE contact_role_links ADD CONSTRAINT fk_contact_role_links_contact FOREIGN KEY (contact_id) REFERENCES contacts (id) ON DELETE CASCADE"],
        ['contact_role_links',           'fk_contact_role_links_role', "ALTER TABLE contact_role_links ADD CONSTRAINT fk_contact_role_links_role FOREIGN KEY (role_id) REFERENCES contact_roles (id) ON DELETE CASCADE"],
        // Approvals (7.0.0, PO stage 2): sign-offs and history go with their approval.
        ['approval_signoffs',            'fk_approval_signoffs_approval', "ALTER TABLE approval_signoffs ADD CONSTRAINT fk_approval_signoffs_approval FOREIGN KEY (approval_id) REFERENCES approvals (id) ON DELETE CASCADE"],
        ['approval_events',              'fk_approval_events_approval',   "ALTER TABLE approval_events ADD CONSTRAINT fk_approval_events_approval FOREIGN KEY (approval_id) REFERENCES approvals (id) ON DELETE CASCADE"],
        ['purchase_order_number_list_values', 'fk_ponlv_list',        "ALTER TABLE purchase_order_number_list_values ADD CONSTRAINT fk_ponlv_list FOREIGN KEY (list_id) REFERENCES purchase_order_number_lists (id) ON DELETE CASCADE"],
        ['purchase_order_number_values', 'fk_ponv_po',                "ALTER TABLE purchase_order_number_values ADD CONSTRAINT fk_ponv_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        ['purchase_order_number_values', 'fk_ponv_list',              "ALTER TABLE purchase_order_number_values ADD CONSTRAINT fk_ponv_list FOREIGN KEY (list_id) REFERENCES purchase_order_number_lists (id) ON DELETE CASCADE"],
        ['purchase_order_number_values', 'fk_ponv_value',             "ALTER TABLE purchase_order_number_values ADD CONSTRAINT fk_ponv_value FOREIGN KEY (value_id) REFERENCES purchase_order_number_list_values (id)"],
        // 7.0.0 stage 3: a tax rate's companies
        ['purchase_order_tax_rate_companies', 'fk_potrc_rate', "ALTER TABLE purchase_order_tax_rate_companies ADD CONSTRAINT fk_potrc_rate FOREIGN KEY (rate_id) REFERENCES purchase_order_tax_rates (id) ON DELETE CASCADE"],
        // 7.0.0 stage 3: PO budget ids
        ['purchase_order_budget_number_list_values', 'fk_pobnlv_list', "ALTER TABLE purchase_order_budget_number_list_values ADD CONSTRAINT fk_pobnlv_list FOREIGN KEY (list_id) REFERENCES purchase_order_budget_number_lists (id) ON DELETE CASCADE"],
        ['purchase_order_budget_number_values', 'fk_pobnv_budget',     "ALTER TABLE purchase_order_budget_number_values ADD CONSTRAINT fk_pobnv_budget FOREIGN KEY (budget_id) REFERENCES purchase_order_budgets (id) ON DELETE CASCADE"],
        ['purchase_order_budget_number_values', 'fk_pobnv_list',       "ALTER TABLE purchase_order_budget_number_values ADD CONSTRAINT fk_pobnv_list FOREIGN KEY (list_id) REFERENCES purchase_order_budget_number_lists (id) ON DELETE CASCADE"],
        ['purchase_order_budget_number_values', 'fk_pobnv_value',      "ALTER TABLE purchase_order_budget_number_values ADD CONSTRAINT fk_pobnv_value FOREIGN KEY (value_id) REFERENCES purchase_order_budget_number_list_values (id)"],
        // 7.0.0 stage 4: the PO assistant's conversations
        ['purchase_order_ai_threads',  'fk_poait_po',      "ALTER TABLE purchase_order_ai_threads ADD CONSTRAINT fk_poait_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders (id) ON DELETE CASCADE"],
        ['purchase_order_ai_threads',  'fk_poait_analyst', "ALTER TABLE purchase_order_ai_threads ADD CONSTRAINT fk_poait_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],
        ['purchase_order_ai_messages', 'fk_poaim_thread',  "ALTER TABLE purchase_order_ai_messages ADD CONSTRAINT fk_poaim_thread FOREIGN KEY (thread_id) REFERENCES purchase_order_ai_threads (id) ON DELETE CASCADE"],
        ['purchase_order_ai_messages', 'fk_poaim_analyst', "ALTER TABLE purchase_order_ai_messages ADD CONSTRAINT fk_poaim_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domain_alerts_sent',        'fk_domain_alerts_domain',    "ALTER TABLE domain_alerts_sent ADD CONSTRAINT fk_domain_alerts_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_lookalikes',         'fk_domain_lookalikes_domain', "ALTER TABLE domain_lookalikes ADD CONSTRAINT fk_domain_lookalikes_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_certificates',       'fk_domain_certificates_domain', "ALTER TABLE domain_certificates ADD CONSTRAINT fk_domain_certificates_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        // Domains joined to the rest of FreeITSM (3.0.0). Every link goes with
        // either side; the analyst who made it can leave without taking it.
        ['domain_cmdb_objects',       'fk_dco_domain',      "ALTER TABLE domain_cmdb_objects ADD CONSTRAINT fk_dco_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_cmdb_objects',       'fk_dco_cmdb_object', "ALTER TABLE domain_cmdb_objects ADD CONSTRAINT fk_dco_cmdb_object FOREIGN KEY (cmdb_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['domain_cmdb_objects',       'fk_dco_analyst',     "ALTER TABLE domain_cmdb_objects ADD CONSTRAINT fk_dco_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domain_status_services',    'fk_dss_domain',      "ALTER TABLE domain_status_services ADD CONSTRAINT fk_dss_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_status_services',    'fk_dss_service',     "ALTER TABLE domain_status_services ADD CONSTRAINT fk_dss_service FOREIGN KEY (service_id) REFERENCES status_services (id) ON DELETE CASCADE"],
        ['domain_status_services',    'fk_dss_analyst',     "ALTER TABLE domain_status_services ADD CONSTRAINT fk_dss_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['ticket_domains',            'fk_td_ticket',       "ALTER TABLE ticket_domains ADD CONSTRAINT fk_td_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['ticket_domains',            'fk_td_domain',       "ALTER TABLE ticket_domains ADD CONSTRAINT fk_td_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['ticket_domains',            'fk_td_analyst',      "ALTER TABLE ticket_domains ADD CONSTRAINT fk_td_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domain_knowledge_articles', 'fk_dka_domain',      "ALTER TABLE domain_knowledge_articles ADD CONSTRAINT fk_dka_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_knowledge_articles', 'fk_dka_article',     "ALTER TABLE domain_knowledge_articles ADD CONSTRAINT fk_dka_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE CASCADE"],
        ['domain_knowledge_articles', 'fk_dka_analyst',     "ALTER TABLE domain_knowledge_articles ADD CONSTRAINT fk_dka_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['domain_status_incidents',   'fk_dsi_domain',      "ALTER TABLE domain_status_incidents ADD CONSTRAINT fk_dsi_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['domain_status_incidents',   'fk_dsi_incident',    "ALTER TABLE domain_status_incidents ADD CONSTRAINT fk_dsi_incident FOREIGN KEY (incident_id) REFERENCES status_incidents (id) ON DELETE CASCADE"],
    ];
    foreach ($domainFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Projects foreign keys (3.2.0). Names + rules match freeitsm.sql. A task keeps
    // its work when its project or stage goes (SET NULL, never CASCADE); a project's
    // own stages and history go with it.
    $projectFks = [
        ['projects',       'fk_projects_tenant',        "ALTER TABLE projects ADD CONSTRAINT fk_projects_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['projects',       'fk_projects_owner',         "ALTER TABLE projects ADD CONSTRAINT fk_projects_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['projects',       'fk_projects_created_by',    "ALTER TABLE projects ADD CONSTRAINT fk_projects_created_by FOREIGN KEY (created_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['projects',       'fk_projects_approval_by',   "ALTER TABLE projects ADD CONSTRAINT fk_projects_approval_by FOREIGN KEY (approval_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['projects',       'fk_projects_submission',    "ALTER TABLE projects ADD CONSTRAINT fk_projects_submission FOREIGN KEY (form_submission_id) REFERENCES form_submissions (id) ON DELETE SET NULL"],
        ['project_stages', 'fk_project_stages_project', "ALTER TABLE project_stages ADD CONSTRAINT fk_project_stages_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_audit',  'fk_project_audit_project',  "ALTER TABLE project_audit ADD CONSTRAINT fk_project_audit_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['tasks',          'fk_tasks_project',          "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL"],
        ['tasks',          'fk_tasks_project_stage',    "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_project_stage FOREIGN KEY (project_stage_id) REFERENCES project_stages (id) ON DELETE SET NULL"],
        // Phase 2.
        // 6.4.0 project numbering.
        ['project_number_list_values', 'fk_pnlv_list', "ALTER TABLE project_number_list_values ADD CONSTRAINT fk_pnlv_list FOREIGN KEY (list_id) REFERENCES project_number_lists (id) ON DELETE CASCADE"],
        ['project_number_values', 'fk_pnv_project', "ALTER TABLE project_number_values ADD CONSTRAINT fk_pnv_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_number_values', 'fk_pnv_list', "ALTER TABLE project_number_values ADD CONSTRAINT fk_pnv_list FOREIGN KEY (list_id) REFERENCES project_number_lists (id) ON DELETE CASCADE"],
        ['project_number_values', 'fk_pnv_value', "ALTER TABLE project_number_values ADD CONSTRAINT fk_pnv_value FOREIGN KEY (value_id) REFERENCES project_number_list_values (id)"],
        ['project_members', 'fk_pmem_project', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_members', 'fk_pmem_analyst', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],
        ['project_members', 'fk_pmem_team', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE"],
        ['project_members', 'fk_pmem_user', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['project_members', 'fk_pmem_role', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_role FOREIGN KEY (role_id) REFERENCES project_roles (id) ON DELETE SET NULL"],
        ['project_members', 'fk_pmem_created_by', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_created_by FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_items', 'fk_pitem_project', "ALTER TABLE project_items ADD CONSTRAINT fk_pitem_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_items', 'fk_pitem_parent', "ALTER TABLE project_items ADD CONSTRAINT fk_pitem_parent FOREIGN KEY (parent_id) REFERENCES project_items (id) ON DELETE SET NULL"],
        ['project_items', 'fk_pitem_stage', "ALTER TABLE project_items ADD CONSTRAINT fk_pitem_stage FOREIGN KEY (stage_id) REFERENCES project_stages (id) ON DELETE SET NULL"],
        ['project_raci', 'fk_praci_project', "ALTER TABLE project_raci ADD CONSTRAINT fk_praci_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_raci', 'fk_praci_item', "ALTER TABLE project_raci ADD CONSTRAINT fk_praci_item FOREIGN KEY (item_id) REFERENCES project_items (id) ON DELETE CASCADE"],
        ['project_raci', 'fk_praci_member', "ALTER TABLE project_raci ADD CONSTRAINT fk_praci_member FOREIGN KEY (member_id) REFERENCES project_members (id) ON DELETE CASCADE"],
        ['project_raid', 'fk_praid_project', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_raid', 'fk_praid_owner', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_raid', 'fk_praid_ticket', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE SET NULL"],
        ['project_raid', 'fk_praid_raised_by', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_raised_by FOREIGN KEY (raised_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_raid', 'fk_praid_article', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_article FOREIGN KEY (knowledge_article_id) REFERENCES knowledge_articles (id) ON DELETE SET NULL"],
        ['project_raid', 'fk_praid_escalated_by', "ALTER TABLE project_raid ADD CONSTRAINT fk_praid_escalated_by FOREIGN KEY (escalated_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['change_checklists', 'fk_change_checklists_change', "ALTER TABLE change_checklists ADD CONSTRAINT fk_change_checklists_change FOREIGN KEY (change_id) REFERENCES changes (id) ON DELETE CASCADE"],   // GH #558
        ['catalogue_item_audiences', 'fk_catalogue_item_aud_item', "ALTER TABLE catalogue_item_audiences ADD CONSTRAINT fk_catalogue_item_aud_item FOREIGN KEY (item_id) REFERENCES catalogue_items (id) ON DELETE CASCADE"],   // #598
        ['logistics_shipment_assets', 'fk_logistics_shipment_assets_shipment', "ALTER TABLE logistics_shipment_assets ADD CONSTRAINT fk_logistics_shipment_assets_shipment FOREIGN KEY (shipment_id) REFERENCES logistics_shipments(id) ON DELETE CASCADE"],   // #554
        ['logistics_shipment_links', 'fk_logistics_links_shipment', "ALTER TABLE logistics_shipment_links ADD CONSTRAINT fk_logistics_links_shipment FOREIGN KEY (shipment_id) REFERENCES logistics_shipments(id) ON DELETE CASCADE"],   // #554
        ['ticket_message_translations', 'fk_ticket_msg_tr_email', "ALTER TABLE ticket_message_translations ADD CONSTRAINT fk_ticket_msg_tr_email FOREIGN KEY (email_id) REFERENCES emails (id) ON DELETE CASCADE"],   // translate a message
        ['ai_activity_text', 'fk_ai_activity_text_log', "ALTER TABLE ai_activity_text ADD CONSTRAINT fk_ai_activity_text_log FOREIGN KEY (log_id) REFERENCES ai_activity_log (id) ON DELETE CASCADE"],   // AI activity log
        ['contract_transfers', 'fk_contract_transfers_contract', "ALTER TABLE contract_transfers ADD CONSTRAINT fk_contract_transfers_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE CASCADE"],
        ['news_blocks', 'fk_news_blocks_story', "ALTER TABLE news_blocks ADD CONSTRAINT fk_news_blocks_story FOREIGN KEY (story_id) REFERENCES news_stories (id) ON DELETE CASCADE"],   // News
        ['news_audiences', 'fk_news_audiences_story', "ALTER TABLE news_audiences ADD CONSTRAINT fk_news_audiences_story FOREIGN KEY (story_id) REFERENCES news_stories (id) ON DELETE CASCADE"],
        ['news_reads', 'fk_news_reads_story', "ALTER TABLE news_reads ADD CONSTRAINT fk_news_reads_story FOREIGN KEY (story_id) REFERENCES news_stories (id) ON DELETE CASCADE"],
        ['major_incidents', 'fk_major_incidents_ticket', "ALTER TABLE major_incidents ADD CONSTRAINT fk_major_incidents_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['major_incident_criteria_met', 'fk_major_incident_criteria_met_mi', "ALTER TABLE major_incident_criteria_met ADD CONSTRAINT fk_major_incident_criteria_met_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['major_incident_role_holders', 'fk_major_incident_role_holders_mi', "ALTER TABLE major_incident_role_holders ADD CONSTRAINT fk_major_incident_role_holders_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['major_incident_events', 'fk_major_incident_events_mi', "ALTER TABLE major_incident_events ADD CONSTRAINT fk_major_incident_events_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['major_incident_comms', 'fk_major_incident_comms_mi', "ALTER TABLE major_incident_comms ADD CONSTRAINT fk_major_incident_comms_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['major_incident_reviews', 'fk_major_incident_reviews_mi', "ALTER TABLE major_incident_reviews ADD CONSTRAINT fk_major_incident_reviews_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['major_incident_review_answers', 'fk_major_incident_review_answers_review', "ALTER TABLE major_incident_review_answers ADD CONSTRAINT fk_major_incident_review_answers_review FOREIGN KEY (review_id) REFERENCES major_incident_reviews (id) ON DELETE CASCADE"],
        ['major_incident_review_actions', 'fk_major_incident_review_actions_review', "ALTER TABLE major_incident_review_actions ADD CONSTRAINT fk_major_incident_review_actions_review FOREIGN KEY (review_id) REFERENCES major_incident_reviews (id) ON DELETE CASCADE"],
        ['major_incident_playbook_stages', 'fk_major_incident_playbook_stages_pb', "ALTER TABLE major_incident_playbook_stages ADD CONSTRAINT fk_major_incident_playbook_stages_pb FOREIGN KEY (playbook_id) REFERENCES major_incident_playbooks (id) ON DELETE CASCADE"],
        ['major_incident_stage_items', 'fk_major_incident_stage_items_stage', "ALTER TABLE major_incident_stage_items ADD CONSTRAINT fk_major_incident_stage_items_stage FOREIGN KEY (stage_id) REFERENCES major_incident_playbook_stages (id) ON DELETE CASCADE"],
        ['major_incident_stage_checks', 'fk_major_incident_stage_checks_mi', "ALTER TABLE major_incident_stage_checks ADD CONSTRAINT fk_major_incident_stage_checks_mi FOREIGN KEY (major_incident_id) REFERENCES major_incidents (id) ON DELETE CASCADE"],
        ['portal_design_sections', 'fk_portal_design_sections_design', "ALTER TABLE portal_design_sections ADD CONSTRAINT fk_portal_design_sections_design FOREIGN KEY (design_id) REFERENCES portal_designs (id) ON DELETE CASCADE"],
        ['portal_design_widgets', 'fk_portal_design_widgets_section', "ALTER TABLE portal_design_widgets ADD CONSTRAINT fk_portal_design_widgets_section FOREIGN KEY (section_id) REFERENCES portal_design_sections (id) ON DELETE CASCADE"],
        ['contract_notice_cycles', 'fk_contract_notice_cycles_contract', "ALTER TABLE contract_notice_cycles ADD CONSTRAINT fk_contract_notice_cycles_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE CASCADE"],   // GH #570
        ['domain_finding_acceptances', 'fk_dom_accept_domain', "ALTER TABLE domain_finding_acceptances ADD CONSTRAINT fk_dom_accept_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE"],
        ['change_checklist_steps', 'fk_change_chk_steps_chk', "ALTER TABLE change_checklist_steps ADD CONSTRAINT fk_change_chk_steps_chk FOREIGN KEY (change_checklist_id) REFERENCES change_checklists (id) ON DELETE CASCADE"],
        ['cost_centre_observers', 'fk_cco_cc', "ALTER TABLE cost_centre_observers ADD CONSTRAINT fk_cco_cc FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE CASCADE"],   // 7.1
        ['cost_centre_observers', 'fk_cco_group', "ALTER TABLE cost_centre_observers ADD CONSTRAINT fk_cco_group FOREIGN KEY (group_id) REFERENCES knowledge_user_groups (id) ON DELETE CASCADE"],
        ['app_link_roles', 'fk_alr_link', "ALTER TABLE app_link_roles ADD CONSTRAINT fk_alr_link FOREIGN KEY (link_id) REFERENCES app_links (id) ON DELETE CASCADE"],   // GH #591
        ['app_link_roles', 'fk_alr_role', "ALTER TABLE app_link_roles ADD CONSTRAINT fk_alr_role FOREIGN KEY (role_id) REFERENCES rbac_roles (id) ON DELETE CASCADE"],
        ['app_link_targets', 'fk_alt_link', "ALTER TABLE app_link_targets ADD CONSTRAINT fk_alt_link FOREIGN KEY (link_id) REFERENCES app_links (id) ON DELETE CASCADE"],   // discussion #599
        ['app_link_personal', 'fk_alp_analyst', "ALTER TABLE app_link_personal ADD CONSTRAINT fk_alp_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],   // discussion #599 stage 2
        ['app_link_personal', 'fk_alp_user', "ALTER TABLE app_link_personal ADD CONSTRAINT fk_alp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['app_link_group_editors', 'fk_alge_group', "ALTER TABLE app_link_group_editors ADD CONSTRAINT fk_alge_group FOREIGN KEY (group_id) REFERENCES app_link_groups (id) ON DELETE CASCADE"],
        ['app_link_group_editors', 'fk_alge_analyst', "ALTER TABLE app_link_group_editors ADD CONSTRAINT fk_alge_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],
        ['project_item_contributions', 'fk_pic_item', "ALTER TABLE project_item_contributions ADD CONSTRAINT fk_pic_item FOREIGN KEY (item_id) REFERENCES project_items (id) ON DELETE CASCADE"],   // GH #592
        ['project_item_contributions', 'fk_pic_objective', "ALTER TABLE project_item_contributions ADD CONSTRAINT fk_pic_objective FOREIGN KEY (objective_item_id) REFERENCES project_items (id) ON DELETE CASCADE"],
        ['project_raid_tasks', 'fk_prt_raid', "ALTER TABLE project_raid_tasks ADD CONSTRAINT fk_prt_raid FOREIGN KEY (raid_id) REFERENCES project_raid (id) ON DELETE CASCADE"],
        ['project_raid_tasks', 'fk_prt_task', "ALTER TABLE project_raid_tasks ADD CONSTRAINT fk_prt_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['project_tolerances', 'fk_ptol_project', "ALTER TABLE project_tolerances ADD CONSTRAINT fk_ptol_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_tolerances', 'fk_ptol_stage', "ALTER TABLE project_tolerances ADD CONSTRAINT fk_ptol_stage FOREIGN KEY (stage_id) REFERENCES project_stages (id) ON DELETE CASCADE"],
        ['project_asset_targets', 'fk_patg_project', "ALTER TABLE project_asset_targets ADD CONSTRAINT fk_patg_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_asset_targets', 'fk_patg_type', "ALTER TABLE project_asset_targets ADD CONSTRAINT fk_patg_type FOREIGN KEY (scope_type_id) REFERENCES asset_types (id) ON DELETE SET NULL"],
        ['project_asset_targets', 'fk_patg_created_by', "ALTER TABLE project_asset_targets ADD CONSTRAINT fk_patg_created_by FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_asset_target_snapshots', 'fk_patgs_target', "ALTER TABLE project_asset_target_snapshots ADD CONSTRAINT fk_patgs_target FOREIGN KEY (target_id) REFERENCES project_asset_targets (id) ON DELETE CASCADE"],
        ['project_templates', 'fk_ptpl_created_by', "ALTER TABLE project_templates ADD CONSTRAINT fk_ptpl_created_by FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_milestones', 'fk_pms_project', "ALTER TABLE project_milestones ADD CONSTRAINT fk_pms_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_milestones', 'fk_pms_stage', "ALTER TABLE project_milestones ADD CONSTRAINT fk_pms_stage FOREIGN KEY (stage_id) REFERENCES project_stages (id) ON DELETE SET NULL"],
        ['project_milestones', 'fk_pms_done_by', "ALTER TABLE project_milestones ADD CONSTRAINT fk_pms_done_by FOREIGN KEY (done_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_milestones', 'fk_pms_created_by', "ALTER TABLE project_milestones ADD CONSTRAINT fk_pms_created_by FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        // Change control (3.3.0)
        ['project_baselines', 'fk_pbase_project', "ALTER TABLE project_baselines ADD CONSTRAINT fk_pbase_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_baselines', 'fk_pbase_stage', "ALTER TABLE project_baselines ADD CONSTRAINT fk_pbase_stage FOREIGN KEY (stage_id) REFERENCES project_stages (id) ON DELETE SET NULL"],
        ['project_baselines', 'fk_pbase_created_by', "ALTER TABLE project_baselines ADD CONSTRAINT fk_pbase_created_by FOREIGN KEY (created_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_change_requests', 'fk_pcr_project', "ALTER TABLE project_change_requests ADD CONSTRAINT fk_pcr_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_change_requests', 'fk_pcr_raised_by', "ALTER TABLE project_change_requests ADD CONSTRAINT fk_pcr_raised_by FOREIGN KEY (raised_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_change_requests', 'fk_pcr_decided_by', "ALTER TABLE project_change_requests ADD CONSTRAINT fk_pcr_decided_by FOREIGN KEY (decided_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        // Task flow (3.3.0)
        ['project_task_flow', 'fk_ptf_project', "ALTER TABLE project_task_flow ADD CONSTRAINT fk_ptf_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        // Task dependencies (3.3.0)
        ['task_dependencies', 'fk_tdep_task', "ALTER TABLE task_dependencies ADD CONSTRAINT fk_tdep_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['task_dependencies', 'fk_tdep_on', "ALTER TABLE task_dependencies ADD CONSTRAINT fk_tdep_on FOREIGN KEY (depends_on_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        // Gate checklists (3.3.0)
        ['project_gate_items', 'fk_pgi_project', "ALTER TABLE project_gate_items ADD CONSTRAINT fk_pgi_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_gate_items', 'fk_pgi_stage', "ALTER TABLE project_gate_items ADD CONSTRAINT fk_pgi_stage FOREIGN KEY (stage_id) REFERENCES project_stages (id) ON DELETE CASCADE"],
        ['project_gate_items', 'fk_pgi_analyst', "ALTER TABLE project_gate_items ADD CONSTRAINT fk_pgi_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_gate_items', 'fk_pgi_done_by', "ALTER TABLE project_gate_items ADD CONSTRAINT fk_pgi_done_by FOREIGN KEY (done_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        // Benefits (3.3.0)
        ['project_benefits', 'fk_pben_project', "ALTER TABLE project_benefits ADD CONSTRAINT fk_pben_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_benefits', 'fk_pben_owner', "ALTER TABLE project_benefits ADD CONSTRAINT fk_pben_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_benefit_measures', 'fk_pbm_benefit', "ALTER TABLE project_benefit_measures ADD CONSTRAINT fk_pbm_benefit FOREIGN KEY (benefit_id) REFERENCES project_benefits (id) ON DELETE CASCADE"],
        ['project_benefit_measures', 'fk_pbm_recorded_by', "ALTER TABLE project_benefit_measures ADD CONSTRAINT fk_pbm_recorded_by FOREIGN KEY (recorded_by_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_change_requests', 'fk_pcr_baseline', "ALTER TABLE project_change_requests ADD CONSTRAINT fk_pcr_baseline FOREIGN KEY (baseline_id) REFERENCES project_baselines (id) ON DELETE SET NULL"],
        // Connections - every link goes with either side.
        ['project_assets', 'fk_pas_project', "ALTER TABLE project_assets ADD CONSTRAINT fk_pas_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_assets', 'fk_pas_target', "ALTER TABLE project_assets ADD CONSTRAINT fk_pas_target FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE"],
        ['project_assets', 'fk_pas_analyst', "ALTER TABLE project_assets ADD CONSTRAINT fk_pas_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_changes', 'fk_pch_project', "ALTER TABLE project_changes ADD CONSTRAINT fk_pch_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_changes', 'fk_pch_target', "ALTER TABLE project_changes ADD CONSTRAINT fk_pch_target FOREIGN KEY (change_id) REFERENCES changes (id) ON DELETE CASCADE"],
        ['project_changes', 'fk_pch_analyst', "ALTER TABLE project_changes ADD CONSTRAINT fk_pch_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_tickets', 'fk_ptk_project', "ALTER TABLE project_tickets ADD CONSTRAINT fk_ptk_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_tickets', 'fk_ptk_target', "ALTER TABLE project_tickets ADD CONSTRAINT fk_ptk_target FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
        ['project_tickets', 'fk_ptk_analyst', "ALTER TABLE project_tickets ADD CONSTRAINT fk_ptk_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_contracts', 'fk_pco_project', "ALTER TABLE project_contracts ADD CONSTRAINT fk_pco_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_contracts', 'fk_pco_target', "ALTER TABLE project_contracts ADD CONSTRAINT fk_pco_target FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE CASCADE"],
        ['project_contracts', 'fk_pco_analyst', "ALTER TABLE project_contracts ADD CONSTRAINT fk_pco_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_cmdb_objects', 'fk_pcm_project', "ALTER TABLE project_cmdb_objects ADD CONSTRAINT fk_pcm_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_cmdb_objects', 'fk_pcm_target', "ALTER TABLE project_cmdb_objects ADD CONSTRAINT fk_pcm_target FOREIGN KEY (cmdb_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['project_cmdb_objects', 'fk_pcm_analyst', "ALTER TABLE project_cmdb_objects ADD CONSTRAINT fk_pcm_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_knowledge_articles', 'fk_pka_project', "ALTER TABLE project_knowledge_articles ADD CONSTRAINT fk_pka_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_knowledge_articles', 'fk_pka_target', "ALTER TABLE project_knowledge_articles ADD CONSTRAINT fk_pka_target FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE CASCADE"],
        ['project_knowledge_articles', 'fk_pka_analyst', "ALTER TABLE project_knowledge_articles ADD CONSTRAINT fk_pka_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['project_problems', 'fk_ppr_project', "ALTER TABLE project_problems ADD CONSTRAINT fk_ppr_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_problems', 'fk_ppr_target', "ALTER TABLE project_problems ADD CONSTRAINT fk_ppr_target FOREIGN KEY (problem_id) REFERENCES problems (id) ON DELETE CASCADE"],
        // 3.3.0: in freeitsm.sql since 3.2.0 but never listed here, so an upgraded install had none of them.
        ['project_budget_lines', 'fk_pbl_project', "ALTER TABLE project_budget_lines ADD CONSTRAINT fk_pbl_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_budget_lines', 'fk_pbl_contract', "ALTER TABLE project_budget_lines ADD CONSTRAINT fk_pbl_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE SET NULL"],
        ['project_budget_lines', 'fk_pbl_cost_centre', "ALTER TABLE project_budget_lines ADD CONSTRAINT fk_pbl_cost_centre FOREIGN KEY (cost_centre_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        // A cost on a task: deleting the task keeps the money in the budget, as a cost of the whole project.
        ['project_budget_lines', 'fk_pbl_task', "ALTER TABLE project_budget_lines ADD CONSTRAINT fk_pbl_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL"],
        // #282 slice 2: a line's accounts go with the line; an account in use cannot go (AccountsService refuses first).
        ['project_budget_line_accounts', 'fk_pbla_line', "ALTER TABLE project_budget_line_accounts ADD CONSTRAINT fk_pbla_line FOREIGN KEY (line_id) REFERENCES project_budget_lines (id) ON DELETE CASCADE"],
        ['project_budget_line_accounts', 'fk_pbla_account', "ALTER TABLE project_budget_line_accounts ADD CONSTRAINT fk_pbla_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT"],
        // GH #315: a mailbox's department; deleting the department returns the mailbox to the default.
        ['target_mailboxes', 'fk_target_mailboxes_department', "ALTER TABLE target_mailboxes ADD CONSTRAINT fk_target_mailboxes_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL"],
        ['projects', 'fk_projects_labour_account', "ALTER TABLE projects ADD CONSTRAINT fk_projects_labour_account FOREIGN KEY (labour_account_id) REFERENCES accounts (id) ON DELETE SET NULL"],
        // #282 slice 4: income lines go with their project; an account in use cannot go.
        ['project_income_lines', 'fk_pil_project', "ALTER TABLE project_income_lines ADD CONSTRAINT fk_pil_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_income_lines', 'fk_pil_account', "ALTER TABLE project_income_lines ADD CONSTRAINT fk_pil_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT"],
        // #282 slice 3: a task's account versions go with the task, their shares with the version.
        ['task_account_versions', 'fk_tav_task', "ALTER TABLE task_account_versions ADD CONSTRAINT fk_tav_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['task_account_shares', 'fk_tas_version', "ALTER TABLE task_account_shares ADD CONSTRAINT fk_tas_version FOREIGN KEY (version_id) REFERENCES task_account_versions (id) ON DELETE CASCADE"],
        ['task_account_shares', 'fk_tas_account', "ALTER TABLE task_account_shares ADD CONSTRAINT fk_tas_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT"],
        ['projects', 'fk_projects_other_account', "ALTER TABLE projects ADD CONSTRAINT fk_projects_other_account FOREIGN KEY (other_account_id) REFERENCES accounts (id) ON DELETE SET NULL"],
        // A contractor on a project team (3.3.0): the member goes with its supplier or contact.
        ['project_members', 'fk_pmem_supplier', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE CASCADE"],
        ['project_members', 'fk_pmem_contact', "ALTER TABLE project_members ADD CONSTRAINT fk_pmem_contact FOREIGN KEY (contact_id) REFERENCES contacts (id) ON DELETE CASCADE"],
        // The AI project assistant (3.3.0).
        ['project_ai_threads', 'fk_pait_project', "ALTER TABLE project_ai_threads ADD CONSTRAINT fk_pait_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_ai_threads', 'fk_pait_analyst', "ALTER TABLE project_ai_threads ADD CONSTRAINT fk_pait_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"],
        ['project_ai_messages', 'fk_paim_thread', "ALTER TABLE project_ai_messages ADD CONSTRAINT fk_paim_thread FOREIGN KEY (thread_id) REFERENCES project_ai_threads (id) ON DELETE CASCADE"],
        ['project_ai_messages', 'fk_paim_analyst', "ALTER TABLE project_ai_messages ADD CONSTRAINT fk_paim_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['status_planned', 'fk_sp_project', "ALTER TABLE status_planned ADD CONSTRAINT fk_sp_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL"],
        // The same for a change's announcement: it stays on Service Status if the change goes.
        ['status_planned', 'fk_sp_change', "ALTER TABLE status_planned ADD CONSTRAINT fk_sp_change FOREIGN KEY (change_id) REFERENCES changes (id) ON DELETE SET NULL"],
        ['project_reports', 'fk_prep_project',"ALTER TABLE project_reports ADD CONSTRAINT fk_prep_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE"],
        ['project_problems', 'fk_ppr_analyst', "ALTER TABLE project_problems ADD CONSTRAINT fk_ppr_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
    ];
    foreach ($projectFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        if ($tbl === 'tasks' && !$tableExists('projects')) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Starters & leavers (4.6.0). Names and rules match freeitsm.sql.
    $jmlFks = [
        ['jml_templates',      'fk_jml_templates_tenant',  "ALTER TABLE jml_templates ADD CONSTRAINT fk_jml_templates_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        ['jml_template_steps', 'fk_jml_steps_template',    "ALTER TABLE jml_template_steps ADD CONSTRAINT fk_jml_steps_template FOREIGN KEY (template_id) REFERENCES jml_templates (id) ON DELETE CASCADE"],
        ['jml_template_steps', 'fk_jml_steps_team',        "ALTER TABLE jml_template_steps ADD CONSTRAINT fk_jml_steps_team FOREIGN KEY (assigned_team_id) REFERENCES teams (id) ON DELETE SET NULL"],
        ['jml_template_steps', 'fk_jml_steps_analyst',     "ALTER TABLE jml_template_steps ADD CONSTRAINT fk_jml_steps_analyst FOREIGN KEY (assigned_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['jml_template_steps', 'fk_jml_steps_checklist',   "ALTER TABLE jml_template_steps ADD CONSTRAINT fk_jml_steps_checklist FOREIGN KEY (checklist_template_id) REFERENCES checklist_templates (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_tenant',      "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_user',        "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_manager',     "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_manager FOREIGN KEY (manager_user_id) REFERENCES users (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_template',    "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_template FOREIGN KEY (template_id) REFERENCES jml_templates (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_task',        "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_task FOREIGN KEY (parent_task_id) REFERENCES tasks (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_owner',       "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_owner FOREIGN KEY (owner_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_created_by',  "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_created_by FOREIGN KEY (created_by) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['jml_templates',      'fk_jml_templates_form',    "ALTER TABLE jml_templates ADD CONSTRAINT fk_jml_templates_form FOREIGN KEY (form_id) REFERENCES forms (id) ON DELETE SET NULL"],
        ['jml_cases',          'fk_jml_cases_submission',  "ALTER TABLE jml_cases ADD CONSTRAINT fk_jml_cases_submission FOREIGN KEY (form_submission_id) REFERENCES form_submissions (id) ON DELETE SET NULL"],
        ['jml_audit',          'fk_jml_audit_case',        "ALTER TABLE jml_audit ADD CONSTRAINT fk_jml_audit_case FOREIGN KEY (case_id) REFERENCES jml_cases (id) ON DELETE CASCADE"],
        // GH #316
        ['jml_templates',      'fk_jml_templates_ticket_type', "ALTER TABLE jml_templates ADD CONSTRAINT fk_jml_templates_ticket_type FOREIGN KEY (ticket_type_id) REFERENCES ticket_types (id) ON DELETE SET NULL"],
        ['jml_case_tickets',   'fk_jml_ct_case',           "ALTER TABLE jml_case_tickets ADD CONSTRAINT fk_jml_ct_case FOREIGN KEY (case_id) REFERENCES jml_cases (id) ON DELETE CASCADE"],
        ['jml_case_tickets',   'fk_jml_ct_ticket',         "ALTER TABLE jml_case_tickets ADD CONSTRAINT fk_jml_ct_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
    ];
    foreach ($jmlFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // GH #308: a person's other addresses, portal claims and history go with the person.
    foreach ([
        ['user_email_addresses', 'fk_uea_user',           "ALTER TABLE user_email_addresses ADD CONSTRAINT fk_uea_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['user_email_addresses', 'fk_uea_analyst',        "ALTER TABLE user_email_addresses ADD CONSTRAINT fk_uea_analyst FOREIGN KEY (added_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['user_email_claims',    'fk_uec_user',           "ALTER TABLE user_email_claims ADD CONSTRAINT fk_uec_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['user_audit',           'fk_user_audit_user',    "ALTER TABLE user_audit ADD CONSTRAINT fk_user_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        // Custom fields on companies and people (GH #279): values and history go with their company / person.
        ['company_field_options', 'fk_company_field_options_field', "ALTER TABLE company_field_options ADD CONSTRAINT fk_company_field_options_field FOREIGN KEY (field_id) REFERENCES company_fields (id) ON DELETE CASCADE"],
        ['company_field_values',  'fk_cfv_tenant',          "ALTER TABLE company_field_values ADD CONSTRAINT fk_cfv_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        ['company_field_values',  'fk_cfv_field',           "ALTER TABLE company_field_values ADD CONSTRAINT fk_cfv_field FOREIGN KEY (field_id) REFERENCES company_fields (id)"],
        ['company_audit',         'fk_company_audit_tenant', "ALTER TABLE company_audit ADD CONSTRAINT fk_company_audit_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        ['person_field_options',  'fk_person_field_options_field', "ALTER TABLE person_field_options ADD CONSTRAINT fk_person_field_options_field FOREIGN KEY (field_id) REFERENCES person_fields (id) ON DELETE CASCADE"],
        ['person_field_values',   'fk_pfv_user',            "ALTER TABLE person_field_values ADD CONSTRAINT fk_pfv_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE"],
        ['person_field_values',   'fk_pfv_field',           "ALTER TABLE person_field_values ADD CONSTRAINT fk_pfv_field FOREIGN KEY (field_id) REFERENCES person_fields (id)"],
        ['user_audit',           'fk_user_audit_analyst', "ALTER TABLE user_audit ADD CONSTRAINT fk_user_audit_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
    ] as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // The help assistant's vectors go with their section (wiki Help-Assistant-Design).
    if ($tableExists('help_section_vectors') && !$fkExists('help_section_vectors', 'fk_help_section_vectors_section')) {
        try { $conn->exec("ALTER TABLE help_section_vectors ADD CONSTRAINT fk_help_section_vectors_section FOREIGN KEY (section_id) REFERENCES help_sections (id) ON DELETE CASCADE"); } catch (Exception $e) {}
    }
    // help_sections briefly had five columns for vectors on dev installs, never in a
    // release - vectors moved to help_section_vectors (one per model). The table is
    // only a cache, so dropping them loses nothing.
    if ($tableExists('help_sections')) {
        foreach (['embedding', 'embedding_hash', 'embedding_model', 'source', 'source_version'] as $gone) {
            try {
                if ($conn->query("SHOW COLUMNS FROM help_sections LIKE '$gone'")->fetch()) $conn->exec("ALTER TABLE help_sections DROP COLUMN `$gone`");
            } catch (Exception $e) {}
        }
    }
    // An unanswered question outlives its asker and whoever dealt with it - only the names go.
    foreach (['fk_help_assistant_unanswered_analyst' => 'analyst_id', 'fk_help_assistant_unanswered_dealt_by' => 'dealt_by'] as $fk => $col) {
        if ($tableExists('help_assistant_unanswered') && !$fkExists('help_assistant_unanswered', $fk)) {
            try { $conn->exec("ALTER TABLE help_assistant_unanswered ADD CONSTRAINT $fk FOREIGN KEY ($col) REFERENCES analysts (id) ON DELETE SET NULL"); } catch (Exception $e) {}
        }
    }
    // help_assistant_unanswered.kind was VARCHAR(10) on dev installs - one short of
    // 'not_covered' (step 5), which it truncated to 'not_covere'. Probe, then widen; a
    // no-op once done. (Never in a release.)
    if ($tableExists('help_assistant_unanswered')) {
        try {
            $k = $conn->prepare("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'help_assistant_unanswered' AND column_name = 'kind'");
            $k->execute();
            if ((int)$k->fetchColumn() < 20) {
                $conn->exec("ALTER TABLE help_assistant_unanswered MODIFY `kind` VARCHAR(20) NOT NULL");
                $conn->exec("UPDATE help_assistant_unanswered SET kind = 'not_covered' WHERE kind = 'not_covere'");
            }
        } catch (Exception $e) {}
    }
    // The help assistant's conversation goes with its analyst (wiki Help-Assistant-Design).
    if ($tableExists('help_assistant_messages') && !$fkExists('help_assistant_messages', 'fk_help_assistant_messages_analyst')) {
        try { $conn->exec("ALTER TABLE help_assistant_messages ADD CONSTRAINT fk_help_assistant_messages_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
    }

    // Files. Names + rules match freeitsm.sql. files_audit has none on purpose:
    // the trail must outlive the folders, files and people it names.
    $filesFks = [
        ['files_folders', 'fk_files_folders_parent', "ALTER TABLE files_folders ADD CONSTRAINT fk_files_folders_parent FOREIGN KEY (parent_id) REFERENCES files_folders (id) ON DELETE CASCADE"],
        ['files_items', 'fk_files_items_folder', "ALTER TABLE files_items ADD CONSTRAINT fk_files_items_folder FOREIGN KEY (folder_id) REFERENCES files_folders (id) ON DELETE CASCADE"],
        ['files_versions', 'fk_files_versions_item', "ALTER TABLE files_versions ADD CONSTRAINT fk_files_versions_item FOREIGN KEY (item_id) REFERENCES files_items (id) ON DELETE CASCADE"],
        ['files_shortcuts', 'fk_files_shortcuts_folder', "ALTER TABLE files_shortcuts ADD CONSTRAINT fk_files_shortcuts_folder FOREIGN KEY (folder_id) REFERENCES files_folders (id) ON DELETE CASCADE"],
        ['files_permissions', 'fk_files_permissions_folder', "ALTER TABLE files_permissions ADD CONSTRAINT fk_files_permissions_folder FOREIGN KEY (folder_id) REFERENCES files_folders (id) ON DELETE CASCADE"],
    ];
    foreach ($filesFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Cost centres (GH #160). Names + rules match freeitsm.sql: a company takes
    // its cost centres with it; a parent going leaves its children at the top
    // level (CostCentresService refuses to delete a parent first anyway).
    $costCentreFks = [
        ['cost_centres', 'fk_cost_centres_parent', "ALTER TABLE cost_centres ADD CONSTRAINT fk_cost_centres_parent FOREIGN KEY (parent_id) REFERENCES cost_centres (id) ON DELETE SET NULL"],
        ['cost_centres', 'fk_cost_centres_tenant', "ALTER TABLE cost_centres ADD CONSTRAINT fk_cost_centres_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        // Chart of accounts (GH #282) - the same rules as cost centres.
        ['accounts', 'fk_accounts_parent', "ALTER TABLE accounts ADD CONSTRAINT fk_accounts_parent FOREIGN KEY (parent_id) REFERENCES accounts (id) ON DELETE SET NULL"],
        ['accounts', 'fk_accounts_tenant', "ALTER TABLE accounts ADD CONSTRAINT fk_accounts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        // 6.4.0: the second account catalogue - one company's, gone with it.
        ['catalogue_accounts', 'fk_catalogue_accounts_tenant', "ALTER TABLE catalogue_accounts ADD CONSTRAINT fk_catalogue_accounts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
    ];
    foreach ($costCentreFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Photo Album: an analyst's pictures go with them.
    if ($tableExists('photo_album') && !$fkExists('photo_album', 'fk_photo_album_analyst')) {
        try { $conn->exec("ALTER TABLE photo_album ADD CONSTRAINT fk_photo_album_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id) ON DELETE CASCADE"); } catch (Exception $e) {}
    }

    // Forms-module foreign keys (db_verify $schema only builds columns + PK;
    // grown installs had NONE of the four freeitsm.sql constraints, and
    // parent_form_id — the #442 version chain — never had one anywhere).
    // Orphans are cleaned first so the constraints can attach: fields /
    // submissions / data of deleted parents go, dangling version-chain
    // pointers become chain roots (SET NULL).
    if ($tableExists('forms')) {
        try {
            if ($tableExists('form_fields')) {
                $conn->exec("DELETE ff FROM form_fields ff LEFT JOIN forms f ON f.id = ff.form_id WHERE f.id IS NULL");
            }
            if ($tableExists('form_submission_data')) {
                $conn->exec("DELETE sd FROM form_submission_data sd LEFT JOIN form_submissions s ON s.id = sd.submission_id WHERE s.id IS NULL");
                $conn->exec("DELETE sd FROM form_submission_data sd LEFT JOIN form_fields ff ON ff.id = sd.field_id WHERE ff.id IS NULL");
            }
            if ($tableExists('form_submissions')) {
                $conn->exec("DELETE s FROM form_submissions s LEFT JOIN forms f ON f.id = s.form_id WHERE f.id IS NULL");
            }
            $conn->exec("UPDATE forms c LEFT JOIN forms p ON p.id = c.parent_form_id SET c.parent_form_id = NULL WHERE c.parent_form_id IS NOT NULL AND p.id IS NULL");
        } catch (Exception $e) { /* shrug */ }
    }
    $formsFks = [
        ['forms',                'fk_forms_parent',              "ALTER TABLE forms ADD CONSTRAINT fk_forms_parent FOREIGN KEY (parent_form_id) REFERENCES forms (id)"],
        ['form_fields',          'fk_form_fields_form',          "ALTER TABLE form_fields ADD CONSTRAINT fk_form_fields_form FOREIGN KEY (form_id) REFERENCES forms (id) ON DELETE CASCADE"],
        ['form_submissions',     'fk_form_submissions_form',     "ALTER TABLE form_submissions ADD CONSTRAINT fk_form_submissions_form FOREIGN KEY (form_id) REFERENCES forms (id)"],
        ['form_submission_data', 'fk_submission_data_submission', "ALTER TABLE form_submission_data ADD CONSTRAINT fk_submission_data_submission FOREIGN KEY (submission_id) REFERENCES form_submissions (id) ON DELETE CASCADE"],
        ['form_submission_data', 'fk_submission_data_field',     "ALTER TABLE form_submission_data ADD CONSTRAINT fk_submission_data_field FOREIGN KEY (field_id) REFERENCES form_fields (id)"],
        ['forms',                'fk_forms_collection',          "ALTER TABLE forms ADD CONSTRAINT fk_forms_collection FOREIGN KEY (collection_id) REFERENCES form_collections (id) ON DELETE SET NULL"],
        ['form_submissions',     'fk_form_submissions_collection', "ALTER TABLE form_submissions ADD CONSTRAINT fk_form_submissions_collection FOREIGN KEY (collection_id) REFERENCES form_collections (id)"],
    ];
    foreach ($formsFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Workflow-module foreign keys (db_verify $schema only builds columns +
    // PK; these tables historically had NO FKs anywhere — deliberately, so
    // execution rows survive workflow deletion as an audit trail). The intent
    // is kept but made referentially sound: workflow_id becomes nullable with
    // ON DELETE SET NULL, and the workflow_name snapshot (backfilled from
    // still-live parents, stamped by the engine on every new run) keeps
    // orphaned runs attributable. Existing dangling workflow_ids are detached
    // (no rows deleted).
    if ($tableExists('workflow_executions')) {
        try {
            if ($tableExists('workflows')) {
                $conn->exec("UPDATE workflow_executions we JOIN workflows w ON w.id = we.workflow_id
                             SET we.workflow_name = w.name WHERE we.workflow_name IS NULL");
                $conn->exec("UPDATE workflow_executions we LEFT JOIN workflows w ON w.id = we.workflow_id
                             SET we.workflow_id = NULL WHERE we.workflow_id IS NOT NULL AND w.id IS NULL");
            }
            // Grown installs created workflow_id as NOT NULL — the SET NULL
            // FK can't attach until it's nullable ($schema only adds columns).
            $conn->exec("ALTER TABLE workflow_executions MODIFY workflow_id INT NULL");
        } catch (Exception $e) { /* shrug */ }
    }
    if ($tableExists('workflows') && $tableExists('analysts')) {
        try {
            $conn->exec("UPDATE workflows w LEFT JOIN analysts a ON a.id = w.created_by
                         SET w.created_by = NULL WHERE w.created_by IS NOT NULL AND a.id IS NULL");
        } catch (Exception $e) { /* shrug */ }
    }
    // webhook_deliveries.workflow_id can dangle if a workflow is deleted while a
    // delivery is queued; detach (SET NULL) before attaching the FK.
    if ($tableExists('webhook_deliveries') && $tableExists('workflows')) {
        try {
            $conn->exec("UPDATE webhook_deliveries wd LEFT JOIN workflows w ON w.id = wd.workflow_id
                         SET wd.workflow_id = NULL WHERE wd.workflow_id IS NOT NULL AND w.id IS NULL");
        } catch (Exception $e) { /* shrug */ }
    }
    // response_snippet was originally TEXT (64KB). We now store the full endpoint
    // response for the Webhooks queue log, so widen it to MEDIUMTEXT (matching
    // request_body). MODIFY is a no-op if it's already MEDIUMTEXT.
    if ($tableExists('webhook_deliveries')) {
        try {
            $col = $conn->query("SHOW COLUMNS FROM webhook_deliveries LIKE 'response_snippet'")->fetch(PDO::FETCH_ASSOC);
            if ($col && stripos($col['Type'], 'mediumtext') === false) {
                $conn->exec("ALTER TABLE webhook_deliveries MODIFY `response_snippet` MEDIUMTEXT NULL");
            }
        } catch (Exception $e) { /* shrug */ }
    }
    // Seed the built-in webhook message formats (Slack / Teams / Discord).
    // INSERT IGNORE on the unique format_key, so this is idempotent and never
    // clobbers an install's own rows. The engine carries the same three as a
    // hardcoded fallback, so webhooks work even before this runs.
    if ($tableExists('webhook_message_formats')) {
        try {
            require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
            $ins = $conn->prepare(
                "INSERT IGNORE INTO webhook_message_formats
                 (format_key, label, body_template, url_pattern, markdown_hint, is_builtin, display_order)
                 VALUES (?, ?, ?, ?, ?, 1, ?)"
            );
            $order = 10;
            $seeded = 0;
            foreach (WorkflowEngine::BUILTIN_WEBHOOK_FORMATS as $key => $f) {
                $ins->execute([$key, $f['label'], $f['body_template'], $f['url_pattern'], $f['markdown_hint'], $order]);
                $seeded += $ins->rowCount();
                $order += 10;
            }
            if ($seeded > 0) {
                $results[] = ['table' => 'webhook_message_formats', 'status' => 'seeded',
                              'details' => ["Inserted $seeded built-in webhook message format(s)"]];
            }
        } catch (Exception $e) { /* shrug — engine falls back to its built-ins */ }
    }

    // url was VARCHAR(1000). It is now ENCRYPTED at rest, and AES-256-GCM +
    // base64 inflates a string by ~1/3 + 28 bytes — so a max-length 1000-char
    // URL becomes ~1377 chars. At VARCHAR(1000) MySQL would silently TRUNCATE
    // the ciphertext, and a truncated ciphertext can never be decrypted again.
    // This widen MUST happen before anything is encrypted. No-op once widened.
    if ($tableExists('webhook_deliveries')) {
        try {
            $col = $conn->query("SHOW COLUMNS FROM webhook_deliveries LIKE 'url'")->fetch(PDO::FETCH_ASSOC);
            if ($col && !preg_match('/varchar\((\d+)\)/i', $col['Type'], $m0)) {
                // not a varchar at all — leave it alone
            } elseif ($col && isset($m0[1]) && (int)$m0[1] < 2000) {
                $conn->exec("ALTER TABLE webhook_deliveries MODIFY `url` VARCHAR(2000) NOT NULL");
                $results[] = ['table' => 'webhook_deliveries', 'status' => 'altered',
                              'details' => ['Widened url to VARCHAR(2000) — required headroom for encryption at rest']];
            }
        } catch (Exception $e) { /* shrug */ }
    }
    $workflowFks = [
        ['workflows',           'fk_workflows_created_by', "ALTER TABLE workflows ADD CONSTRAINT fk_workflows_created_by FOREIGN KEY (created_by) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['workflow_executions', 'fk_we_workflow',          "ALTER TABLE workflow_executions ADD CONSTRAINT fk_we_workflow FOREIGN KEY (workflow_id) REFERENCES workflows (id) ON DELETE SET NULL"],
        ['webhook_deliveries',  'fk_wd_workflow',          "ALTER TABLE webhook_deliveries ADD CONSTRAINT fk_wd_workflow FOREIGN KEY (workflow_id) REFERENCES workflows (id) ON DELETE SET NULL"],
        // GH #209. CASCADE on workflows: SET NULL would turn a deleted company's
        // workflows into SHARED ones that run for every company. SET NULL on runs
        // is safe - a run with no company is shown only to every-company viewers.
        ['workflows',           'fk_workflows_tenant',     "ALTER TABLE workflows ADD CONSTRAINT fk_workflows_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE"],
        ['workflow_executions', 'fk_we_tenant',            "ALTER TABLE workflow_executions ADD CONSTRAINT fk_we_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL"],
    ];
    foreach ($workflowFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Network Mapper foreign keys (db_verify $schema only builds columns + PK;
    // freeitsm.sql has had 7 of these 8 since the module shipped but grown
    // installs got NONE — so delete_diagram.php's reliance on CASCADE orphaned
    // nodes/connectors there, and deleting a CMDB object left its diagram
    // nodes dangling). Orphans are cleaned first so the constraints attach:
    // nodes of dead diagrams/objects go (CASCADE semantics, matching fresh
    // installs), connectors of dead diagrams/nodes go, dangling provenance /
    // parent / author pointers become NULL (SET NULL semantics).
    if ($tableExists('network_diagrams')) {
        try {
            if ($tableExists('network_diagram_nodes')) {
                $conn->exec("DELETE n FROM network_diagram_nodes n LEFT JOIN network_diagrams d ON d.id = n.diagram_id WHERE d.id IS NULL");
                if ($tableExists('cmdb_objects')) {
                    $conn->exec("DELETE n FROM network_diagram_nodes n LEFT JOIN cmdb_objects o ON o.id = n.cmdb_object_id WHERE o.id IS NULL");
                }
            }
            if ($tableExists('network_diagram_shapes')) {
                // GH #433: shapes of a diagram that no longer exists (CASCADE semantics).
                $conn->exec("DELETE s FROM network_diagram_shapes s LEFT JOIN network_diagrams d ON d.id = s.diagram_id WHERE d.id IS NULL");
                if ($tableExists('network_icon_library_icons')) {
                    // ...and an icon that is gone becomes no icon (SET NULL semantics).
                    $conn->exec("UPDATE network_diagram_shapes s LEFT JOIN network_icon_library_icons i ON i.id = s.icon_id
                                 SET s.icon_id = NULL WHERE s.icon_id IS NOT NULL AND i.id IS NULL");
                }
            }
            // GH #433: an article that is gone stops being linked (SET NULL / CASCADE semantics).
            if ($tableExists('knowledge_articles')) {
                foreach (['network_diagram_nodes', 'network_diagram_shapes'] as $nt) {
                    if ($tableExists($nt) && $colExists($nt, 'article_id')) {
                        $conn->exec("UPDATE $nt x LEFT JOIN knowledge_articles a ON a.id = x.article_id SET x.article_id = NULL WHERE x.article_id IS NOT NULL AND a.id IS NULL");
                    }
                }
                if ($tableExists('network_diagram_articles')) {
                    $conn->exec("DELETE x FROM network_diagram_articles x LEFT JOIN knowledge_articles a ON a.id = x.article_id WHERE a.id IS NULL");
                    $conn->exec("DELETE x FROM network_diagram_articles x LEFT JOIN network_diagrams d ON d.id = x.diagram_id WHERE d.id IS NULL");
                    $conn->exec("UPDATE network_diagram_articles x LEFT JOIN analysts an ON an.id = x.created_by_analyst_id SET x.created_by_analyst_id = NULL WHERE x.created_by_analyst_id IS NOT NULL AND an.id IS NULL");
                }
            }
            foreach (['network_diagram_pages', 'network_diagram_layers'] as $pl) {   // GH #433
                if ($tableExists($pl)) {
                    $conn->exec("DELETE p FROM $pl p LEFT JOIN network_diagrams d ON d.id = p.diagram_id WHERE d.id IS NULL");
                }
            }
            if ($tableExists('network_icon_library_icons') && $tableExists('network_icon_libraries')) {
                $conn->exec("DELETE i FROM network_icon_library_icons i LEFT JOIN network_icon_libraries l ON l.id = i.library_id WHERE l.id IS NULL");
            }
            if ($tableExists('network_diagram_connectors')) {
                $conn->exec("DELETE c FROM network_diagram_connectors c LEFT JOIN network_diagrams d ON d.id = c.diagram_id WHERE d.id IS NULL");
                $conn->exec("DELETE c FROM network_diagram_connectors c LEFT JOIN network_diagram_nodes n ON n.id = c.from_node_id WHERE c.from_node_id IS NOT NULL AND n.id IS NULL");   // TRAP: a shape end has a NULL node id - not an orphan
                $conn->exec("DELETE c FROM network_diagram_connectors c LEFT JOIN network_diagram_nodes n ON n.id = c.to_node_id WHERE c.to_node_id IS NOT NULL AND n.id IS NULL");
                if ($tableExists('cmdb_object_relationships')) {
                    $conn->exec("UPDATE network_diagram_connectors c LEFT JOIN cmdb_object_relationships r ON r.id = c.cmdb_relationship_id
                                 SET c.cmdb_relationship_id = NULL WHERE c.cmdb_relationship_id IS NOT NULL AND r.id IS NULL");
                }
            }
            $conn->exec("UPDATE network_diagrams d LEFT JOIN network_diagrams p ON p.id = d.parent_diagram_id
                         SET d.parent_diagram_id = NULL WHERE d.parent_diagram_id IS NOT NULL AND p.id IS NULL");
            $conn->exec("UPDATE network_diagrams d LEFT JOIN analysts a ON a.id = d.created_by_analyst_id
                         SET d.created_by_analyst_id = NULL WHERE d.created_by_analyst_id IS NOT NULL AND a.id IS NULL");
        } catch (Exception $e) { /* shrug */ }
    }
    // GH #433: a connector end can now be a shape, so its node columns may be NULL. Relaxing a
    // NOT NULL cannot invalidate an existing row (every one has both nodes), and the foreign keys
    // still hold - a NULL has nothing to check.
    if ($tableExists('network_diagram_connectors')) {
        try {
            $cc = $conn->prepare("SELECT column_name, is_nullable FROM information_schema.columns
                                   WHERE table_schema = ? AND table_name = 'network_diagram_connectors' AND column_name IN ('from_node_id', 'to_node_id')");
            $cc->execute([$dbName]);
            foreach ($cc->fetchAll(PDO::FETCH_NUM) as [$col, $nullable]) {
                if (strtoupper($nullable) === 'NO') {
                    $conn->exec("ALTER TABLE `network_diagram_connectors` MODIFY `$col` INT NULL");
                    $results[] = ['table' => 'network_diagram_connectors', 'status' => 'updated', 'module' => 'network-mapper',
                                  'details' => ["$col: NOT NULL -> NULL (a connector can end on a shape)"]];
                }
            }
        } catch (Exception $e) { /* reported by the column check */ }
    }
    $networkFks = [
        ['network_diagrams',           'fk_net_diag_parent', "ALTER TABLE network_diagrams ADD CONSTRAINT fk_net_diag_parent FOREIGN KEY (parent_diagram_id) REFERENCES network_diagrams (id) ON DELETE SET NULL"],
        ['network_diagrams',           'fk_net_diag_author', "ALTER TABLE network_diagrams ADD CONSTRAINT fk_net_diag_author FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['network_diagram_nodes',      'fk_net_node_diag',   "ALTER TABLE network_diagram_nodes ADD CONSTRAINT fk_net_node_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_nodes',      'fk_net_node_cmdb',   "ALTER TABLE network_diagram_nodes ADD CONSTRAINT fk_net_node_cmdb FOREIGN KEY (cmdb_object_id) REFERENCES cmdb_objects (id) ON DELETE CASCADE"],
        ['network_diagram_connectors', 'fk_net_conn_diag',   "ALTER TABLE network_diagram_connectors ADD CONSTRAINT fk_net_conn_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_connectors', 'fk_net_conn_from',   "ALTER TABLE network_diagram_connectors ADD CONSTRAINT fk_net_conn_from FOREIGN KEY (from_node_id) REFERENCES network_diagram_nodes (id) ON DELETE CASCADE"],
        ['network_diagram_connectors', 'fk_net_conn_to',     "ALTER TABLE network_diagram_connectors ADD CONSTRAINT fk_net_conn_to FOREIGN KEY (to_node_id) REFERENCES network_diagram_nodes (id) ON DELETE CASCADE"],
        ['network_diagram_shapes',     'fk_net_shape_diag',  "ALTER TABLE network_diagram_shapes ADD CONSTRAINT fk_net_shape_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_shapes',     'fk_net_shape_icon',  "ALTER TABLE network_diagram_shapes ADD CONSTRAINT fk_net_shape_icon FOREIGN KEY (icon_id) REFERENCES network_icon_library_icons (id) ON DELETE SET NULL"],
        ['network_diagram_pages',      'fk_net_page_diag',   "ALTER TABLE network_diagram_pages ADD CONSTRAINT fk_net_page_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_layers',     'fk_net_layer_diag',  "ALTER TABLE network_diagram_layers ADD CONSTRAINT fk_net_layer_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_nodes',      'fk_net_node_article', "ALTER TABLE network_diagram_nodes ADD CONSTRAINT fk_net_node_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE SET NULL"],
        ['network_diagram_shapes',     'fk_net_shape_article', "ALTER TABLE network_diagram_shapes ADD CONSTRAINT fk_net_shape_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE SET NULL"],
        ['network_diagram_articles',   'fk_net_da_diag',     "ALTER TABLE network_diagram_articles ADD CONSTRAINT fk_net_da_diag FOREIGN KEY (diagram_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_articles',   'fk_net_da_article',  "ALTER TABLE network_diagram_articles ADD CONSTRAINT fk_net_da_article FOREIGN KEY (article_id) REFERENCES knowledge_articles (id) ON DELETE CASCADE"],
        ['network_diagram_articles',   'fk_net_da_analyst',  "ALTER TABLE network_diagram_articles ADD CONSTRAINT fk_net_da_analyst FOREIGN KEY (created_by_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['network_icon_library_icons', 'fk_net_icon_lib',    "ALTER TABLE network_icon_library_icons ADD CONSTRAINT fk_net_icon_lib FOREIGN KEY (library_id) REFERENCES network_icon_libraries (id) ON DELETE CASCADE"],
        // Discussion #503: maps on the self-service portal
        ['network_diagram_portal_views',     'fk_net_portal_view_map',      "ALTER TABLE network_diagram_portal_views ADD CONSTRAINT fk_net_portal_view_map FOREIGN KEY (map_id) REFERENCES network_diagrams (id) ON DELETE CASCADE"],
        ['network_diagram_portal_audiences', 'fk_net_portal_audience_view', "ALTER TABLE network_diagram_portal_audiences ADD CONSTRAINT fk_net_portal_audience_view FOREIGN KEY (view_id) REFERENCES network_diagram_portal_views (id) ON DELETE CASCADE"],
        ['network_diagram_connectors', 'fk_net_conn_rel',    "ALTER TABLE network_diagram_connectors ADD CONSTRAINT fk_net_conn_rel FOREIGN KEY (cmdb_relationship_id) REFERENCES cmdb_object_relationships (id) ON DELETE SET NULL"],
    ];
    foreach ($networkFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // REST API v1 key foreign keys (db_verify $schema only builds columns + PK)
    $apiKeyFks = [
        ['api_keys',            'fk_api_keys_analyst',        "ALTER TABLE api_keys ADD CONSTRAINT fk_api_keys_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id)"],
        ['api_keys',            'fk_api_keys_created_by',     "ALTER TABLE api_keys ADD CONSTRAINT fk_api_keys_created_by FOREIGN KEY (created_by) REFERENCES analysts (id) ON DELETE SET NULL"],
        // GH #287: the security log outlives a deleted key (the history is the point).
        ['api_key_events', 'fk_api_key_events_key', "ALTER TABLE api_key_events ADD CONSTRAINT fk_api_key_events_key FOREIGN KEY (api_key_id) REFERENCES api_keys (id) ON DELETE SET NULL"],
        ['api_key_rate_limits', 'fk_api_key_rate_limits_key', "ALTER TABLE api_key_rate_limits ADD CONSTRAINT fk_api_key_rate_limits_key FOREIGN KEY (api_key_id) REFERENCES api_keys (id) ON DELETE CASCADE"],
        ['api_uploads', 'fk_api_uploads_key', "ALTER TABLE api_uploads ADD CONSTRAINT fk_api_uploads_key FOREIGN KEY (api_key_id) REFERENCES api_keys (id) ON DELETE CASCADE"],
    ];
    foreach ($apiKeyFks as [$tbl, $name, $sql]) {
        if (!$tableExists($tbl) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
    }

    // Portal registrations (5.12.0): the record outlives a deleted person - it is the
    // trail of who tried - so the link to them is cleared, never cascaded.
    if ($tableExists('portal_registration_attempts') && !$fkExists('portal_registration_attempts', 'fk_portal_reg_user')) {
        try { $conn->exec("ALTER TABLE portal_registration_attempts ADD CONSTRAINT fk_portal_reg_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL"); } catch (Exception $e) {}
    }

    // GH #449: the existing article vectors, stamped once (see $kbEmbedModelColWasMissing).
    if ($kbEmbedModelColWasMissing && $colExists('knowledge_articles', 'embedding_model')) {
        try {
            $stamped = $conn->exec("UPDATE knowledge_articles SET embedding_model = 'openai:text-embedding-3-small'
                                     WHERE embedding IS NOT NULL AND LENGTH(embedding) > 0 AND embedding_model IS NULL");
            if ($stamped) {
                $results[] = ['table' => 'knowledge_articles', 'status' => 'migrated', 'details' => ["Recorded the model of $stamped existing article embedding(s): OpenAI text-embedding-3-small"]];
            }
        } catch (Exception $e) {}
    }

    // Satisfaction survey links hashed once (includes/csat.php): the link in the email is the
    // only copy from then on. token_is_hash marks the done rows, so this is safe to run again.
    if ($tableExists('ticket_csat_responses')) {
        try {
            require_once __DIR__ . '/../../includes/csat.php';
            $hashed = csatHashExistingTokens($conn);
            if ($hashed) {
                $results[] = ['table' => 'ticket_csat_responses', 'status' => 'migrated', 'details' => ["Stored $hashed satisfaction survey link(s) as a hash - links already sent keep working"]];
            }
        } catch (Exception $e) {}
    }

    // Inventory agent keys hashed once (includes/agent_keys.php): the SHA-256 into apikey_hash, and
    // apikey cut to its first 8 characters. MariaDB's SHA2() gives the same lowercase hex as PHP's
    // hash('sha256'). Only keys longer than 8 characters and not yet hashed - safe to run again.
    if ($tableExists('apikeys')) {
        try {
            require_once __DIR__ . '/../../includes/agent_keys.php';
            $hashed = agentKeysHashExisting($conn);
            if ($hashed) {
                $results[] = ['table' => 'apikeys', 'status' => 'migrated', 'details' => ["Stored $hashed inventory agent key(s) as a hash - they keep working; the full key can no longer be shown"]];
            }
        } catch (Exception $e) {}
    }

    // The sign-in's IP ban, carried into rate_guard once (see $rateGuardWasMissing).
    if ($rateGuardWasMissing && $tableExists('rate_guard') && $tableExists('ip_login_bans')) {
        try {
            $moved = $conn->exec("INSERT IGNORE INTO rate_guard (scope, subject, attempt_count, block_count, blocked_until, last_attempt)
                                  SELECT 'login', LOWER(ip_address), attempt_count, ban_count, banned_until, last_attempt FROM ip_login_bans");
            if ($moved) {
                $results[] = ['table' => 'rate_guard', 'status' => 'migrated', 'details' => ["Carried $moved sign-in IP record(s) across from ip_login_bans"]];
            }
        } catch (Exception $e) {}
    }

    // Ticket child foreign keys (db_verify $schema only builds columns + PK; FKs
    // added here so installs grown via db_verify match a fresh freeitsm.sql).
    // These have NO cascade, so delete_ticket.php removes the children explicitly.
    // NON-DESTRUCTIVE: db_verify never deletes rows. MySQL refuses to add a FK
    // while orphaned child rows exist (e.g. attachments left behind when a
    // pre-fix delete removed an email but not its email_attachments); when that
    // happens we leave the data untouched and report it as 'pending' so the
    // admin can clear the orphans deliberately, then re-run.
    // [child table, constraint name, child FK column, parent table, ADD sql]
    $ticketChildFks = [
        ['email_attachments',   'fk_email_attachments_email', 'email_id',  'emails',  "ALTER TABLE email_attachments ADD CONSTRAINT fk_email_attachments_email FOREIGN KEY (email_id) REFERENCES emails (id)"],
        ['ticket_notes',        'fk_notes_tickets',           'ticket_id', 'tickets', "ALTER TABLE ticket_notes ADD CONSTRAINT fk_notes_tickets FOREIGN KEY (ticket_id) REFERENCES tickets (id)"],
        ['ticket_audit',        'fk_ticket_audit_ticket',     'ticket_id', 'tickets', "ALTER TABLE ticket_audit ADD CONSTRAINT fk_ticket_audit_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id)"],
        ['ticket_time_entries', 'fk_time_entries_tickets',    'ticket_id', 'tickets', "ALTER TABLE ticket_time_entries ADD CONSTRAINT fk_time_entries_tickets FOREIGN KEY (ticket_id) REFERENCES tickets (id)"],
        ['ticket_ai_summaries', 'fk_ticket_ai_summaries_ticket', 'ticket_id', 'tickets', "ALTER TABLE ticket_ai_summaries ADD CONSTRAINT fk_ticket_ai_summaries_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE"],
    ];
    // Plain-English description of what an orphan in each table actually is.
    $orphanLabel = [
        'email_attachments'   => 'email attachment(s) whose email has been deleted but the attachment rows were left behind',
        'ticket_notes'        => 'note(s) whose ticket no longer exists',
        'ticket_audit'        => 'audit record(s) whose ticket no longer exists',
        'ticket_time_entries' => 'time entry/entries whose ticket no longer exists',
        'ticket_ai_summaries' => 'AI summary/summaries whose ticket no longer exists',
    ];
    foreach ($ticketChildFks as [$tbl, $name, $col, $parent, $sql]) {
        if (!$tableExists($tbl) || !$tableExists($parent) || $fkExists($tbl, $name)) continue;
        try { $conn->exec($sql); } catch (Exception $e) {}
        // Still missing? Orphaned rows are blocking it — report (never delete) and
        // attach 'fix' metadata so the UI can offer a one-click cleanup button.
        if (!$fkExists($tbl, $name)) {
            try {
                $n = (int)$conn->query("SELECT COUNT(*) FROM `$tbl` c LEFT JOIN `$parent` p ON p.id = c.`$col` WHERE p.id IS NULL")->fetchColumn();
                if ($n > 0) {
                    $what = $orphanLabel[$tbl] ?? "orphaned row(s) referencing a missing $parent";
                    $results[] = [
                        'table'   => $tbl,
                        'status'  => 'pending',
                        'details' => ["Found $n $what. The foreign key can't be added until these are removed. Click Fix to delete them and re-check."],
                        'fix'     => ['type' => 'delete_orphans', 'table' => $tbl, 'count' => $n],
                    ];
                }
            } catch (Exception $e) {}
        }
    }

    // Drop legacy change columns once each tablet's rows are fully backfilled
    foreach ([['changes', 'change_type', 'change_type_id'],
              ['changes', 'status',      'status_id'],
              ['changes', 'priority',    'priority_id'],
              ['changes', 'impact',      'impact_id'],
              ['change_templates', 'change_type', 'change_type_id'],
              ['change_templates', 'priority',    'priority_id'],
              ['change_templates', 'impact',      'impact_id']] as [$tbl, $oldCol, $newCol]) {
        if (!$tableExists($tbl) || !$colExists($tbl, $oldCol)) continue;
        $orphan = (int) $conn->query("SELECT COUNT(*) FROM `$tbl` WHERE `$newCol` IS NULL")->fetchColumn();
        if ($orphan === 0) {
            try {
                $conn->exec("ALTER TABLE `$tbl` DROP COLUMN `$oldCol`");
                $results[] = ['table' => $tbl, 'status' => 'updated', 'details' => ["Dropped legacy $oldCol column"]];
            } catch (Exception $e) {}
        } else {
            $results[] = ['table' => $tbl, 'status' => 'pending', 'details' => ["Cannot drop $oldCol yet — $orphan row(s) still missing $newCol"]];
        }
    }

    // ----------------------------------------------------------------------
    // Tasks: lookups for status / priority
    // ----------------------------------------------------------------------

    if ($tableExists('task_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM task_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO task_statuses (name, is_closed, colour, is_default, display_order) VALUES
                ('To Do',       0, '#6b7280', 1, 10),
                ('In Progress', 0, '#9333ea', 0, 20),
                ('Blocked',     0, '#f59e0b', 0, 30),
                ('Done',        1, '#16a34a', 0, 40),
                ('Cancelled',   1, '#bdbdbd', 0, 50)");
            $results[] = ['table' => 'task_statuses', 'status' => 'seeded', 'details' => ['Inserted 5 default task statuses']];
        }
    }

    if ($tableExists('task_priorities')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM task_priorities")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO task_priorities (name, colour, is_default, display_order) VALUES
                ('Low',    '#16a34a', 0, 10),
                ('Medium', '#2563eb', 1, 20),
                ('High',   '#f59e0b', 0, 30),
                ('Urgent', '#dc2626', 0, 40)");
            $results[] = ['table' => 'task_priorities', 'status' => 'seeded', 'details' => ['Inserted 4 default task priorities']];
        }
    }

    if ($tableExists('task_tags')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM task_tags")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO task_tags (name, colour, display_order) VALUES
                ('Security',    '#dc2626', 10),
                ('ISO',         '#2563eb', 20),
                ('Environment', '#16a34a', 30)");
            $results[] = ['table' => 'task_tags', 'status' => 'seeded', 'details' => ['Inserted 3 default task tags']];
        }
    }

    // Resolution codes (#1540). Seeded on an EMPTY table only, so an install that
    // has curated its own list never has these pushed back in.
    //
    // ⚠️ ticket_categories is deliberately NOT seeded alongside this. A resolution
    // code list is near enough universal across service desks; a CATEGORY tree is
    // the one thing every organisation has to own, and a pre-seeded taxonomy is
    // just someone else's wrong answer that has to be deleted first.
    if ($tableExists('ticket_resolution_codes')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM ticket_resolution_codes")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO ticket_resolution_codes (name, description, display_order) VALUES
                ('Fixed remotely',       'Resolved without visiting the user',              10),
                ('Fixed on site',        'Resolved in person',                              20),
                ('Hardware replaced',    'The faulty item was swapped out',                 30),
                ('Configuration change', 'Settings changed on a system, device or account', 40),
                ('Training given',       'Nothing was broken - the user was shown how',     50),
                ('Access granted',       'A permission, licence or account was provided',   60),
                ('No fault found',       'Investigated and working as expected',            70),
                ('Duplicate',            'Already covered by another ticket',               80),
                ('Withdrawn',            'The requester no longer needs it',                90),
                ('Referred to supplier', 'Passed to a third party to resolve',             100)");
            $results[] = ['table' => 'ticket_resolution_codes', 'status' => 'seeded', 'details' => ['Inserted 10 default resolution codes']];
        }
    }

    // SOP checklist roles (PR #141). Seeded here for the same reason resolution
    // codes are: "who normally does this step" is near enough universal across
    // service desks, and an empty dropdown on first use teaches nobody anything.
    //
    // ⚠️ checklist_categories is deliberately NOT seeded alongside it, on exactly
    // the reasoning given for ticket_categories above: a category tree is the one
    // thing an organisation has to own. The contributed module seeded five
    // (Network, HR & IT, Infrastructure, Security, General) from inside a page;
    // the table now fills itself as templates are saved, which gets there without
    // anybody having to delete somebody else's taxonomy first.
    if ($tableExists('checklist_roles')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM checklist_roles")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO checklist_roles (name) VALUES
                ('Tier 1 Support'),
                ('Tier 2 Support'),
                ('Network Admin'),
                ('Systems Administrator'),
                ('Security Team'),
                ('Database Admin'),
                ('DevOps / Cloud'),
                ('HR & IT')");
            $results[] = ['table' => 'checklist_roles', 'status' => 'seeded', 'details' => ['Inserted 8 default checklist roles']];
        }
    }

    if ($tableExists('process_step_types')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM process_step_types")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO process_step_types (name, slug, shape, color, display_order, is_active, is_builtin) VALUES
                ('Process',  'process',  'rounded',  '#0078d4', 10, 1, 1),
                ('Decision', 'decision', 'diamond',  '#f59e0b', 20, 1, 1),
                ('Terminal', 'start',    'pill',     '#10b981', 30, 1, 1),
                ('Document', 'document', 'document', '#8764b8', 40, 1, 1)");
            $results[] = ['table' => 'process_step_types', 'status' => 'seeded', 'details' => ['Inserted 4 default step types']];
        }
    }

    foreach ([['tasks', 'status',   'status_id',   'task_statuses'],
              ['tasks', 'priority', 'priority_id', 'task_priorities']] as [$tbl, $oldCol, $newCol, $lkTbl]) {
        if (!$tableExists($tbl) || !$colExists($tbl, $oldCol) || !$colExists($tbl, $newCol) || !$tableExists($lkTbl)) continue;

        $conn->exec("INSERT IGNORE INTO `$lkTbl` (name, display_order)
                     SELECT DISTINCT t.`$oldCol`, 999
                     FROM `$tbl` t
                     LEFT JOIN `$lkTbl` l ON LOWER(l.name) = LOWER(t.`$oldCol`)
                     WHERE t.`$oldCol` IS NOT NULL AND t.`$oldCol` <> '' AND l.id IS NULL");

        $upd = $conn->exec("UPDATE `$tbl` t
                            JOIN `$lkTbl` l ON LOWER(l.name) = LOWER(t.`$oldCol`)
                            SET t.`$newCol` = l.id
                            WHERE t.`$newCol` IS NULL AND t.`$oldCol` IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => $tbl, 'status' => 'migrated', 'details' => ["Backfilled $newCol for $upd row(s)"]];
        }

        $conn->exec("UPDATE `$tbl` SET `$newCol` = (SELECT id FROM `$lkTbl` WHERE is_default = 1 LIMIT 1) WHERE `$newCol` IS NULL");
    }

    // FK + index for the asset location tree (self-referencing parent) and the
    // assets -> location link.
    foreach ([
        ['asset_locations', 'fk_asset_locations_parent', "ALTER TABLE asset_locations ADD CONSTRAINT fk_asset_locations_parent FOREIGN KEY (parent_id) REFERENCES asset_locations (id)"],
        ['assets', 'fk_assets_location', "ALTER TABLE assets ADD CONSTRAINT fk_assets_location FOREIGN KEY (location_id) REFERENCES asset_locations (id) ON DELETE SET NULL"],
        // GH #311: a location on people, tickets, contracts and projects. SET NULL is only the
        // backstop - deleting a location in use is refused (api/assets/delete_asset_location.php).
        ['users',     'fk_users_location',     "ALTER TABLE users ADD CONSTRAINT fk_users_location FOREIGN KEY (location_id) REFERENCES asset_locations (id) ON DELETE SET NULL"],
        ['tickets',   'fk_tickets_location',   "ALTER TABLE tickets ADD CONSTRAINT fk_tickets_location FOREIGN KEY (location_id) REFERENCES asset_locations (id) ON DELETE SET NULL"],
        ['contracts', 'fk_contracts_location', "ALTER TABLE contracts ADD CONSTRAINT fk_contracts_location FOREIGN KEY (location_id) REFERENCES asset_locations (id) ON DELETE SET NULL"],
        ['projects',  'fk_projects_location',  "ALTER TABLE projects ADD CONSTRAINT fk_projects_location FOREIGN KEY (location_id) REFERENCES asset_locations (id) ON DELETE SET NULL"],
        ['assets', 'fk_assets_supplier', "ALTER TABLE assets ADD CONSTRAINT fk_assets_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL"],
        ['asset_checkout_log', 'fk_acl_asset', "ALTER TABLE asset_checkout_log ADD CONSTRAINT fk_acl_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE"],
    ] as [$tbl, $name, $sql]) {
        if ($tableExists($tbl) && !$fkExists($tbl, $name)) {
            try { $conn->exec($sql); } catch (Exception $e) {}
        }
    }
    foreach ([
        ['asset_locations', 'idx_asset_locations_parent', 'parent_id'],
        ['assets', 'idx_assets_location', 'location_id'],
        ['assets', 'idx_assets_supplier', 'supplier_id'],
        ['asset_checkout_log', 'idx_acl_asset', 'asset_id'],
    ] as [$tbl, $name, $col]) {
        if ($tableExists($tbl) && !$idxExists($tbl, $name)) {
            try { $conn->exec("ALTER TABLE `$tbl` ADD KEY `$name` (`$col`)"); } catch (Exception $e) {}
        }
    }

    // Migrate legacy free-text assets.supplier -> normalised supplier_id (FK to
    // the shared suppliers registry), then drop the old column. Each distinct
    // free-text value becomes (or matches) a suppliers row flagged supplies_assets.
    if ($tableExists('assets') && $colExists('assets', 'supplier') && $colExists('assets', 'supplier_id') && $tableExists('suppliers')) {
        try {
            $names = $conn->query("SELECT DISTINCT supplier FROM assets WHERE supplier IS NOT NULL AND supplier <> ''")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($names as $nm) {
                $sel = $conn->prepare("SELECT id FROM suppliers WHERE legal_name = ? LIMIT 1");
                $sel->execute([$nm]);
                $sid = $sel->fetchColumn();
                if (!$sid) {
                    $ins = $conn->prepare("INSERT INTO suppliers (legal_name, supplies_assets, is_active) VALUES (?, 1, 1)");
                    $ins->execute([$nm]);
                    $sid = (int)$conn->lastInsertId();
                } else {
                    $conn->prepare("UPDATE suppliers SET supplies_assets = 1 WHERE id = ?")->execute([$sid]);
                }
                $conn->prepare("UPDATE assets SET supplier_id = ? WHERE supplier = ? AND supplier_id IS NULL")->execute([$sid, $nm]);
            }
            $conn->exec("ALTER TABLE assets DROP COLUMN supplier");
        } catch (Exception $e) { /* leave the legacy column in place if migration fails */ }
    }

    // FKs and indexes for tasks (full set matching freeitsm.sql — grown
    // installs were missing the parent/comments cascades, which orphaned
    // subtasks and comments on delete)
    foreach ([
        ['tasks', 'fk_tasks_status',   "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_status FOREIGN KEY (status_id) REFERENCES task_statuses (id)"],
        ['tasks', 'fk_tasks_priority', "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_priority FOREIGN KEY (priority_id) REFERENCES task_priorities (id)"],
        ['tasks', 'fk_tasks_analyst',  "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_analyst FOREIGN KEY (assigned_analyst_id) REFERENCES analysts (id) ON DELETE SET NULL"],
        ['tasks', 'fk_tasks_team',     "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_team FOREIGN KEY (assigned_team_id) REFERENCES teams (id) ON DELETE SET NULL"],
        ['tasks', 'fk_tasks_parent',   "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_parent FOREIGN KEY (parent_task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['tasks', 'fk_tasks_ticket',   "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE SET NULL"],
        ['tasks', 'fk_tasks_change',   "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_change FOREIGN KEY (change_id) REFERENCES changes (id) ON DELETE SET NULL"],
        ['tasks', 'fk_tasks_created_by', "ALTER TABLE tasks ADD CONSTRAINT fk_tasks_created_by FOREIGN KEY (created_by_id) REFERENCES analysts (id)"],
        ['task_comments', 'fk_task_comments_task',    "ALTER TABLE task_comments ADD CONSTRAINT fk_task_comments_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['task_comments', 'fk_task_comments_analyst', "ALTER TABLE task_comments ADD CONSTRAINT fk_task_comments_analyst FOREIGN KEY (analyst_id) REFERENCES analysts (id)"],
        ['task_tag_map', 'fk_task_tag_map_task', "ALTER TABLE task_tag_map ADD CONSTRAINT fk_task_tag_map_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE"],
        ['task_tag_map', 'fk_task_tag_map_tag',  "ALTER TABLE task_tag_map ADD CONSTRAINT fk_task_tag_map_tag FOREIGN KEY (tag_id) REFERENCES task_tags (id) ON DELETE CASCADE"],
    ] as [$tbl, $name, $sql]) {
        if ($tableExists($tbl) && !$fkExists($tbl, $name)) {
            try { $conn->exec($sql); } catch (Exception $e) {}
        }
    }
    foreach ([
        ['tasks', 'ix_tasks_status_id',   'status_id'],
        ['tasks', 'ix_tasks_priority_id', 'priority_id'],
    ] as [$tbl, $name, $col]) {
        if ($tableExists($tbl) && !$idxExists($tbl, $name)) {
            try { $conn->exec("ALTER TABLE `$tbl` ADD KEY `$name` (`$col`)"); } catch (Exception $e) {}
        }
    }

    // Drop legacy task columns
    foreach ([['tasks', 'status',   'status_id'],
              ['tasks', 'priority', 'priority_id']] as [$tbl, $oldCol, $newCol]) {
        if (!$tableExists($tbl) || !$colExists($tbl, $oldCol)) continue;
        $orphan = (int) $conn->query("SELECT COUNT(*) FROM `$tbl` WHERE `$newCol` IS NULL")->fetchColumn();
        if ($orphan === 0) {
            try {
                $conn->exec("ALTER TABLE `$tbl` DROP COLUMN `$oldCol`");
                $results[] = ['table' => $tbl, 'status' => 'updated', 'details' => ["Dropped legacy $oldCol column"]];
            } catch (Exception $e) {}
        } else {
            $results[] = ['table' => $tbl, 'status' => 'pending', 'details' => ["Cannot drop $oldCol yet — $orphan row(s) still missing $newCol"]];
        }
    }

    // ----------------------------------------------------------------------
    // Service Status: incident-status and impact-level lookups
    // ----------------------------------------------------------------------

    if ($tableExists('service_incident_statuses')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM service_incident_statuses")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO service_incident_statuses (name, is_resolved, colour, is_default, display_order) VALUES
                ('Investigating', 0, '#dc2626', 1, 10),
                ('Identified',    0, '#f59e0b', 0, 20),
                ('Monitoring',    0, '#0891b2', 0, 30),
                ('3rd Party',     0, '#9333ea', 0, 40),
                ('Resolved',      1, '#16a34a', 0, 50)");
            $results[] = ['table' => 'service_incident_statuses', 'status' => 'seeded', 'details' => ['Inserted 5 default incident statuses']];
        }
    }

    if ($tableExists('service_impact_levels')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM service_impact_levels")->fetchColumn();
        if ($cnt === 0) {
            $conn->exec("INSERT INTO service_impact_levels (name, colour, is_default, severity_order, display_order, counts_as_downtime) VALUES
                ('Major Outage',   '#dc2626', 0, 1, 10, 1),
                ('Partial Outage', '#f59e0b', 0, 2, 20, 1),
                ('Degraded',       '#eab308', 0, 3, 30, 1),
                ('Maintenance',    '#0891b2', 0, 4, 40, 0),
                ('Operational',    '#16a34a', 1, 5, 50, 0),
                ('No Disruption',  '#9ca3af', 0, 6, 60, 0)");
            $results[] = ['table' => 'service_impact_levels', 'status' => 'seeded', 'details' => ['Inserted 6 default impact levels']];
        }
    }

    // Uptime (discussion #59): the new counts_as_downtime column defaults to 1, which
    // is the conservative answer for a level nobody has ruled on. For the three SHIPPED
    // levels where it is plainly wrong it is cleared once, on the upgrade path only.
    //
    // ⚠️ Guarded by a marker row rather than by "is it still 1?", because an
    // administrator who deliberately decides that maintenance DOES count for them must
    // not have that choice reverted on the next verification. Running once is the
    // difference between a migration and a policy.
    if ($tableExists('service_impact_levels') && $colExists('service_impact_levels', 'counts_as_downtime')) {
        $already = (int) $conn->query(
            "SELECT COUNT(*) FROM system_settings WHERE setting_key = 'status_downtime_defaults_applied'"
        )->fetchColumn();
        if ($already === 0) {
            $n = $conn->exec(
                "UPDATE service_impact_levels SET counts_as_downtime = 0
                  WHERE name IN ('Maintenance', 'Operational', 'No Disruption')"
            );
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('status_downtime_defaults_applied', '1')")
                 ->execute();
            $results[] = ['table' => 'service_impact_levels', 'status' => 'updated',
                          'details' => ["Excluded {$n} level(s) from downtime (Maintenance / Operational / No Disruption)"]];
        }
    }

    // Backfill status_incidents.status_id from legacy status string
    if ($tableExists('status_incidents') && $colExists('status_incidents', 'status') && $colExists('status_incidents', 'status_id') && $tableExists('service_incident_statuses')) {
        $conn->exec("INSERT IGNORE INTO service_incident_statuses (name, display_order)
                     SELECT DISTINCT i.status, 999
                     FROM status_incidents i
                     LEFT JOIN service_incident_statuses s ON LOWER(s.name) = LOWER(i.status)
                     WHERE i.status IS NOT NULL AND i.status <> '' AND s.id IS NULL");

        $upd = $conn->exec("UPDATE status_incidents i
                            JOIN service_incident_statuses s ON LOWER(s.name) = LOWER(i.status)
                            SET i.status_id = s.id
                            WHERE i.status_id IS NULL AND i.status IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'status_incidents', 'status' => 'migrated', 'details' => ["Backfilled status_id for $upd incident(s)"]];
        }
        $conn->exec("UPDATE status_incidents SET status_id = (SELECT id FROM service_incident_statuses WHERE is_default = 1 LIMIT 1) WHERE status_id IS NULL");
    }

    // Backfill status_incident_services.impact_level_id from legacy impact_level string
    if ($tableExists('status_incident_services') && $colExists('status_incident_services', 'impact_level') && $colExists('status_incident_services', 'impact_level_id') && $tableExists('service_impact_levels')) {
        $conn->exec("INSERT IGNORE INTO service_impact_levels (name, severity_order, display_order)
                     SELECT DISTINCT sis.impact_level, 99, 999
                     FROM status_incident_services sis
                     LEFT JOIN service_impact_levels l ON LOWER(l.name) = LOWER(sis.impact_level)
                     WHERE sis.impact_level IS NOT NULL AND sis.impact_level <> '' AND l.id IS NULL");

        $upd = $conn->exec("UPDATE status_incident_services sis
                            JOIN service_impact_levels l ON LOWER(l.name) = LOWER(sis.impact_level)
                            SET sis.impact_level_id = l.id
                            WHERE sis.impact_level_id IS NULL AND sis.impact_level IS NOT NULL");
        if ($upd > 0) {
            $results[] = ['table' => 'status_incident_services', 'status' => 'migrated', 'details' => ["Backfilled impact_level_id for $upd row(s)"]];
        }
        $conn->exec("UPDATE status_incident_services SET impact_level_id = (SELECT id FROM service_impact_levels WHERE is_default = 1 LIMIT 1) WHERE impact_level_id IS NULL");
    }

    // FKs and indexes
    foreach ([
        ['status_incidents',          'fk_status_incidents_status', "ALTER TABLE status_incidents ADD CONSTRAINT fk_status_incidents_status FOREIGN KEY (status_id) REFERENCES service_incident_statuses (id)"],
        ['status_incident_services',  'fk_sis_impact_level',        "ALTER TABLE status_incident_services ADD CONSTRAINT fk_sis_impact_level FOREIGN KEY (impact_level_id) REFERENCES service_impact_levels (id)"],
    ] as [$tbl, $name, $sql]) {
        if ($tableExists($tbl) && !$fkExists($tbl, $name)) {
            try { $conn->exec($sql); } catch (Exception $e) {}
        }
    }
    foreach ([
        ['status_incidents',          'ix_status_incidents_status_id', 'status_id'],
        ['status_incident_services',  'ix_sis_impact_level_id',         'impact_level_id'],
    ] as [$tbl, $name, $col]) {
        if ($tableExists($tbl) && !$idxExists($tbl, $name)) {
            try { $conn->exec("ALTER TABLE `$tbl` ADD KEY `$name` (`$col`)"); } catch (Exception $e) {}
        }
    }

    // Drop legacy columns once everything's backfilled
    foreach ([
        ['status_incidents',         'status',       'status_id'],
        ['status_incident_services', 'impact_level', 'impact_level_id'],
    ] as [$tbl, $oldCol, $newCol]) {
        if (!$tableExists($tbl) || !$colExists($tbl, $oldCol)) continue;
        $orphan = (int) $conn->query("SELECT COUNT(*) FROM `$tbl` WHERE `$newCol` IS NULL")->fetchColumn();
        if ($orphan === 0) {
            try {
                $conn->exec("ALTER TABLE `$tbl` DROP COLUMN `$oldCol`");
                $results[] = ['table' => $tbl, 'status' => 'updated', 'details' => ["Dropped legacy $oldCol column"]];
            } catch (Exception $e) {}
        } else {
            $results[] = ['table' => $tbl, 'status' => 'pending', 'details' => ["Cannot drop $oldCol yet — $orphan row(s) still missing $newCol"]];
        }
    }

    // Seed / top-up the curated CMDB icon library so the class form has a
    // picker source. Used to fire only when the table was empty; now uses
    // INSERT IGNORE per row so existing installs pick up library expansions
    // (e.g. the Network Mapper per-node icon override set) on next verify.
    // The uq_cmdb_icons_key unique index (asserted further down) makes the
    // IGNORE safe — duplicates are skipped, existing rows untouched.
    if ($tableExists('cmdb_icons')) {
        $icons = [
            // Original 20 (chunk A foundation)
            ['server',         'Server',            10],
            ['database',       'Database',          20],
            ['application',    'Application',       30],
            ['service',        'Service',           40],
            ['website',        'Website',           50],
            ['api',            'API',               60],
            ['vm',             'Virtual Machine',   70],
            ['container',      'Container',         80],
            ['cloud',          'Cloud Resource',    90],
            ['network',        'Network Device',   100],
            ['firewall',       'Firewall',         110],
            ['router',         'Router',           120],
            ['switch',         'Switch',           130],
            ['storage',        'Storage',          140],
            ['workstation',    'Workstation',      150],
            ['printer',        'Printer',          160],
            // Peripherals & displays (#1146) — added so ASSET TYPES have
            // something to pick. ⚠️ 'display' is the screen; 'monitor' below is
            // the monitoring GAUGE, which is why it is labelled that way.
            ['display',        'Display / screen', 170],
            ['television',     'Television',       171],
            ['projector',      'Projector',        172],
            ['webcam',         'Webcam',           173],
            ['headset',        'Headset',          174],
            ['keyboard',       'Keyboard',         175],
            ['mouse',          'Mouse',            176],
            ['speaker',        'Speaker',          177],
            ['dock',           'Docking station',  178],
            ['scanner',        'Scanner',          179],
            ['camera',         'Camera',           180],
            ['desk-phone',     'Desk phone',       181],
            ['ups',            'UPS',              182],
            ['person',         'Person',           170],
            ['team',           'Team',             180],
            ['document',       'Document',         190],
            ['box',            'Generic',          200],
            // Extended set (Network Mapper per-node icon override). Display
            // orders interleaved so related variants group together.
            ['server-rack',    'Server (rack)',     11],
            ['server-blade',   'Server (blade)',    12],
            ['server-tower',   'Server (tower)',    13],
            ['mainframe',      'Mainframe',         14],
            ['function',       'Function',          71],
            ['database-cluster', 'Database cluster', 21],
            ['database-cache', 'Database (cache)',  22],
            ['storage-san',    'SAN',              141],
            ['storage-tape',   'Tape backup',      142],
            ['backup',         'Backup',           143],
            ['load-balancer',  'Load balancer',    111],
            ['proxy',          'Proxy',            112],
            ['vpn',            'VPN',              113],
            ['gateway',        'Gateway',          114],
            ['wireless-ap',    'Wireless AP',      131],
            ['modem',          'Modem',            132],
            ['cdn',            'CDN',              115],
            ['dns',            'DNS',              116],
            ['shield',         'Shield',           117],
            ['lock',           'Lock',             118],
            ['key',            'Key',              119],
            ['ids',            'IDS / IPS',        121],
            ['siem',           'SIEM',             122],
            ['cloud-private',  'Private cloud',     91],
            ['cloud-public',   'Public cloud',      92],
            ['cloud-hybrid',   'Hybrid cloud',      93],
            ['region',         'Region',            94],
            ['container-pod',  'Pod',               81],
            ['kubernetes',     'Kubernetes',        82],
            ['registry',       'Registry',          83],
            ['microservice',   'Microservice',      31],
            ['queue',          'Message queue',     32],
            ['cache',          'Cache',             33],
            ['dashboard',      'Dashboard',         34],
            ['laptop',         'Laptop',           151],
            ['mobile',         'Mobile',           152],
            ['tablet',         'Tablet',           153],
            ['iot',            'IoT device',       154],
            ['monitor',        'Monitor / gauge',  161],
            ['alert',          'Alert',            162],
            ['log',            'Log',              163],
            ['org',            'Org',              181],
            ['folder',         'Folder',           191],
            ['globe',          'Globe',            192],
            ['mail',           'Mail',             193],
            ['calendar',       'Calendar',         194],
        ];
        $before = (int) $conn->query("SELECT COUNT(*) FROM cmdb_icons")->fetchColumn();
        $ins = $conn->prepare("INSERT IGNORE INTO cmdb_icons (icon_key, label, display_order) VALUES (?, ?, ?)");
        foreach ($icons as $row) { $ins->execute($row); }
        $after = (int) $conn->query("SELECT COUNT(*) FROM cmdb_icons")->fetchColumn();
        $added = $after - $before;
        if ($before === 0) {
            $results[] = ['table' => 'cmdb_icons', 'status' => 'seeded', 'details' => ["Inserted $after default CMDB icons"]];
        } elseif ($added > 0) {
            $results[] = ['table' => 'cmdb_icons', 'status' => 'updated', 'details' => ["Topped up icon library — added $added new icons"]];
        }
    }

    // Seed default CMDB relationship types so the module has something usable on first run
    if ($tableExists('cmdb_relationship_types')) {
        $cnt = (int) $conn->query("SELECT COUNT(*) FROM cmdb_relationship_types")->fetchColumn();
        if ($cnt === 0) {
            // Only 'depends on' carries impact by default — see freeitsm.sql.
            $conn->exec("INSERT INTO cmdb_relationship_types (verb, inverse_verb, description, impact_direction, display_order) VALUES
                ('depends on',  'is depended on by', 'A needs B in order to function',     'to_from', 10),
                ('connects to', 'is connected from', 'A has a network or data link to B',  'none',    20),
                ('managed by',  'manages',           'A is administered by B',             'none',    30)");
            $results[] = ['table' => 'cmdb_relationship_types', 'status' => 'seeded', 'details' => ['Inserted 3 default CMDB relationship types']];
        }
    }

    // Ensure unique indexes exist on LMS tables (db_verify only creates columns, not indexes)
    $uniqueIndexes = [
        ['webhook_message_formats', 'uq_wmf_key', '(`format_key`)'],
        // THE fire-once guarantee for time-based triggers. Without this UNIQUE key
        // the INSERT IGNORE is meaningless and a breached SLA would re-escalate on
        // every cron run, forever. It is not an optimisation — it is the feature.
        ['workflow_scheduled_emissions', 'uq_wse_once', '(`trigger_event`, `entity_key`, `fingerprint`)'],
        ['lms_cmi_data', 'uq_lcd_progress_element', '(`progress_id`, `element`)'],
        // ⚠️ lms_progress / lms_course_assignments are DELIBERATELY ABSENT from
        // this list now. Their unique keys moved when a learner stopped having to
        // be an analyst — (learner_type, learner_id, course_id) and
        // (course_id, target_type, group_id) — and both new keys are in the
        // generated backfill further down. Re-adding the old ones here would put
        // back the two keys the repair block below exists to remove, and on a run
        // where this loop happened to come after it, permanently.
        ['rbac_role_capabilities', 'uq_rrc_role_capability', '(`role_id`, `capability_key`)'],
        ['rbac_analyst_roles', 'uq_rar_analyst_role', '(`analyst_id`, `role_id`)'],
        ['rbac_team_roles', 'uq_rtr_team_role', '(`team_id`, `role_id`)'],
        ['lms_learning_group_members', 'uq_lgm_group_analyst', '(`group_id`, `analyst_id`)'],
        ['intune_devices', 'uq_intune_devices_intune_id', '(`intune_id`)'],
        ['rfp_departments', 'uq_rfp_departments_name', '(`name`)'],
        ['rfp_consolidated_sources', 'uq_rfp_consolidated_sources', '(`consolidated_id`, `extracted_id`)'],
        ['rfp_invited_suppliers', 'uq_rfp_invited_suppliers', '(`rfp_id`, `supplier_id`)'],
        ['rfp_scores', 'uq_rfp_scores', '(`rfp_id`, `supplier_id`, `analyst_id`, `consolidated_id`)'],
        ['user_preferences', 'uq_user_pref', '(`analyst_id`, `preference_key`)'],
        ['cmdb_icons', 'uq_cmdb_icons_key', '(`icon_key`)'],
        ['cmdb_classes', 'uq_cmdb_classes_key', '(`class_key`)'],
        ['cmdb_class_properties', 'uq_cmdb_class_property_key', '(`class_id`, `property_key`)'],
        ['cmdb_object_properties', 'uq_cmdb_op_obj_prop', '(`object_id`, `property_id`)'],
        ['cmdb_relationship_types', 'uq_cmdb_rel_type_verb', '(`verb`)'],
        ['cmdb_object_relationships', 'uq_cmdb_or_triple', '(`from_object_id`, `to_object_id`, `relationship_type_id`)'],
        ['ticket_cmdb_objects', 'uq_ticket_cmdb_obj', '(`ticket_id`, `cmdb_object_id`)'],
        ['process_step_types', 'uq_process_step_types_slug', '(`slug`)'],
        ['change_field_layout', 'uq_cfl_field_key', '(`field_key`)'],
        ['analyst_sso_identities', 'uq_sso_provider_subject', '(`provider_id`, `subject`)'],
        ['analyst_sso_identities', 'uq_sso_provider_analyst', '(`provider_id`, `analyst_id`)'],
        ['user_sso_identities', 'uq_user_sso_provider_subject', '(`provider_id`, `subject`)'],
        ['user_sso_identities', 'uq_user_sso_provider_user', '(`provider_id`, `user_id`)'],
        ['freemail_domains', 'uq_freemail_domains_domain', '(`domain`)'],
        ['tenant_channel_senders', 'uq_tenant_channel_sender_identifier', '(`identifier`)'],
        ['webchat_widgets', 'uq_webchat_widget_key', '(`widget_key`)'],
        ['webchat_widgets', 'uq_webchat_widget_channel', '(`channel_id`)'],
        ['webchat_conversations', 'uq_webchat_conversation_token', '(`token`)'],
        ['problem_tickets', 'uq_problem_ticket', '(`problem_id`, `ticket_id`)'],
        ['change_tickets',  'uq_change_ticket',  '(`change_id`, `ticket_id`)'],
        ['ticket_links',    'uq_ticket_link',    '(`source_ticket_id`, `target_ticket_id`, `relation_type`)'],
        ['api_keys', 'uq_api_keys_hash', '(`key_hash`)'],
        ['api_key_rate_limits', 'uq_api_key_window', '(`api_key_id`, `window_start`)'],
        ['contract_term_values', 'uq_ctv_contract_tab', '(`contract_id`, `term_tab_id`)'],
        ['morningChecks_Results', 'uq_check_date', '(`CheckID`, `CheckDate`)'],
        // 🔴 CALENDAR SYNC — these are not tidiness, they ARE the upsert.
        // Both tables are written with INSERT ... ON DUPLICATE KEY UPDATE, which
        // without the UNIQUE key never matches: every save appends another row and
        // every read takes the first one, so nothing an analyst or an admin
        // changes appears to stick. A fresh install gets these from freeitsm.sql;
        // only an upgrade needs them here, which is exactly the install that would
        // have been silently broken.
        ['calendar_enrolments',  'uniq_calendar_enrolment_analyst',  '(`analyst_id`)'],
        ['calendar_sync_events', 'uniq_calendar_sync_ticket_analyst', '(`ticket_id`, `analyst_id`)'],
    ];

    foreach ($uniqueIndexes as [$tbl, $idxName, $cols]) {
        try {
            // Check if table exists
            $tblCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = ?");
            $tblCheck->execute([DB_NAME, $tbl]);
            if ((int)$tblCheck->fetch(PDO::FETCH_ASSOC)['cnt'] === 0) continue;

            // Check if index exists
            $idxCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ?");
            $idxCheck->execute([DB_NAME, $tbl, $idxName]);
            if ((int)$idxCheck->fetch(PDO::FETCH_ASSOC)['cnt'] > 0) continue;

            // Calendar sync: anyone who ran the build where the UNIQUE key was
            // missing has a pile of duplicate rows, and ADD UNIQUE KEY refuses
            // outright while they exist. Keep the NEWEST per analyst / per
            // ticket-and-analyst — that is the one carrying whatever they last
            // chose, and the older rows are failed writes, not history.
            if ($tbl === 'calendar_enrolments') {
                $conn->exec("DELETE e1 FROM calendar_enrolments e1
                             INNER JOIN calendar_enrolments e2
                             ON e1.analyst_id = e2.analyst_id AND e1.id < e2.id");
            }
            if ($tbl === 'calendar_sync_events') {
                $conn->exec("DELETE s1 FROM calendar_sync_events s1
                             INNER JOIN calendar_sync_events s2
                             ON s1.ticket_id = s2.ticket_id AND s1.analyst_id = s2.analyst_id AND s1.id < s2.id");
            }
            // For lms_cmi_data: clean up duplicates before adding unique key
            if ($tbl === 'lms_cmi_data') {
                $conn->exec("DELETE d1 FROM lms_cmi_data d1
                             INNER JOIN lms_cmi_data d2
                             ON d1.progress_id = d2.progress_id AND d1.element = d2.element AND d1.id < d2.id");
            }
            // For process_step_types: drop duplicate slugs (keep lowest id) before the unique key
            if ($tbl === 'process_step_types') {
                $conn->exec("DELETE t1 FROM process_step_types t1
                             INNER JOIN process_step_types t2
                             ON t1.slug = t2.slug AND t1.id > t2.id");
            }
            // For contract_term_values: the old select-then-insert upsert could
            // double-insert under concurrency — keep the newest row per
            // (contract, tab) before adding the unique key
            if ($tbl === 'contract_term_values') {
                $conn->exec("DELETE t1 FROM contract_term_values t1
                             INNER JOIN contract_term_values t2
                             ON t1.contract_id = t2.contract_id AND t1.term_tab_id = t2.term_tab_id AND t1.id < t2.id");
            }
            // For morningChecks_Results: same select-then-insert upsert shape —
            // keep the newest row per (check, date) before adding the unique key
            if ($tbl === 'morningChecks_Results') {
                $conn->exec("DELETE t1 FROM morningChecks_Results t1
                             INNER JOIN morningChecks_Results t2
                             ON t1.CheckID = t2.CheckID AND t1.CheckDate = t2.CheckDate AND t1.ResultID < t2.ResultID");
            }

            $conn->exec("ALTER TABLE `$tbl` ADD UNIQUE KEY `$idxName` $cols");
            $results[] = ['table' => $tbl, 'status' => 'updated', 'details' => ["Added unique index $idxName"]];
        } catch (Exception $e) {
            // Index may already exist under a different name — ignore
        }
    }

    // One-off: bump user_preferences.preference_value from VARCHAR(500) to TEXT.
    // Larger config blobs (e.g. the asset-management table view's column /
    // sort prefs in #383) can otherwise overflow the original 500-char cap.
    // Idempotent — only fires if the column is still varchar.
    try {
        $col = $conn->prepare(
            "SELECT DATA_TYPE FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'user_preferences' AND column_name = 'preference_value'"
        );
        $col->execute([DB_NAME]);
        $row = $col->fetch(PDO::FETCH_ASSOC);
        if ($row && strtolower($row['DATA_TYPE']) === 'varchar') {
            $conn->exec("ALTER TABLE `user_preferences` MODIFY `preference_value` TEXT NULL");
            $results[] = [
                'table' => 'user_preferences',
                'status' => 'updated',
                'details' => ['preference_value: VARCHAR(500) → TEXT (allow larger config blobs)']
            ];
        }
    } catch (Exception $e) {
        // Non-fatal — fall through with verification result
    }

    // ---- LMS: a learner may now be a portal user, not only an analyst -------
    //
    // Courses can be assigned to the shared people groups (and to every portal
    // user at once), so lms_progress is keyed on (learner_type, learner_id)
    // rather than analyst_id. See the comments on both tables in freeitsm.sql.
    //
    // 🔴 THIS BLOCK MUST STAY ABOVE THE INDEX BACKFILL BELOW. That pass adds
    // uq_lp_learner_course (learner_type, learner_id, course_id). On a grown
    // install every existing row is an analyst's and its learner_id is still the
    // column default of 0 — so they ALL collide on ('analyst', 0, course_id) and
    // the unique key cannot be created until the backfill here has run. Move this
    // below and the key is silently reported as un-addable on every install that
    // has ever recorded a course. Ordering, not tidiness.
    if ($tableExists('lms_progress') && $colExists('lms_progress', 'learner_id')) {
        try {
            $conn->exec("UPDATE lms_progress
                            SET learner_id = analyst_id, learner_type = 'analyst'
                          WHERE learner_id = 0 AND analyst_id IS NOT NULL");
        } catch (Exception $e) { /* reported by the index pass if it mattered */ }

        // analyst_id is legacy from here on and has to accept NULL, because a
        // portal learner has no analyst record to point at. Probe-then-MODIFY,
        // the same shape as the five precedents earlier in this file; relaxing
        // NOT NULL cannot invalidate an existing row.
        try {
            $col = $conn->query("SHOW COLUMNS FROM `lms_progress` LIKE 'analyst_id'")->fetch(PDO::FETCH_ASSOC);
            if ($col && strtoupper((string)($col['Null'] ?? '')) === 'NO') {
                $conn->exec("ALTER TABLE `lms_progress` MODIFY `analyst_id` INT NULL");
            }
        } catch (Exception $e) { /* non-fatal */ }

        // The old key has to go, not just be superseded: with analyst_id nullable
        // it constrains nothing for portal learners (MySQL allows any number of
        // NULLs in a unique index) while still looking like it does.
        if ($idxExists('lms_progress', 'uq_lp_analyst_course')) {
            try { $conn->exec("ALTER TABLE lms_progress DROP INDEX uq_lp_analyst_course"); } catch (Exception $e) {}
        }
    }

    if ($tableExists('lms_course_assignments') && $colExists('lms_course_assignments', 'target_type')) {
        // 🔴 (course_id, group_id) cannot tell an analyst learning group from a
        // people group. Left in place, assigning a course to people-group 2 when
        // learning-group 2 already has it is refused as a duplicate of something
        // unrelated — and the message would name the wrong group entirely.
        if ($idxExists('lms_course_assignments', 'uq_lca_course_group')) {
            try { $conn->exec("ALTER TABLE lms_course_assignments DROP INDEX uq_lca_course_group"); } catch (Exception $e) {}
        }
    }

    // ---- Repeating task evidence (#181): baselines ----------------------------
    //
    // A series that existed before rule versions were recorded gets ONE version,
    // marked 'baseline', holding the rule as found now. The evidence report works
    // out missing occurrences only from the first recorded version onwards and
    // says "not recorded" before it - so the baseline is honest about being a
    // starting point, not a history. Likewise each checklist template gets version 1.
    // Idempotent: only rows with no version yet are touched.
    if ($tableExists('task_recurrence_versions') && $tableExists('task_recurrences')) {
        try {
            $series = $conn->query(
                "SELECT r.* FROM task_recurrences r
                  WHERE NOT EXISTS (SELECT 1 FROM task_recurrence_versions v WHERE v.recurrence_id = r.id)"
            )->fetchAll(PDO::FETCH_ASSOC);
            if ($series) {
                require_once '../../includes/services/task_history.php';
                foreach ($series as $r) TaskHistory::recordRuleVersion($conn, (int)$r['id'], 'baseline', null, $r);
                $results[] = ['table' => 'task_recurrence_versions', 'status' => 'updated',
                              'details' => ['Recorded the current rule of ' . count($series) . ' repeating series as their first version (#181)']];
            }
        } catch (Exception $e) { /* non-fatal: the report says "not recorded" without it */ }
    }
    if ($tableExists('checklist_template_versions') && $colExists('checklist_templates', 'version_no')) {
        try {
            $tpls = $conn->query("SELECT id FROM checklist_templates WHERE version_no = 0")->fetchAll(PDO::FETCH_COLUMN);
            if ($tpls) {
                require_once '../../includes/services/checklists.php';
                foreach ($tpls as $tid) ChecklistsService::recordTemplateVersion($conn, (int)$tid, null);
                $results[] = ['table' => 'checklist_template_versions', 'status' => 'updated',
                              'details' => ['Recorded ' . count($tpls) . ' checklist template(s) as version 1 (#181)']];
            }
        } catch (Exception $e) { /* non-fatal */ }
    }

    // ---- Comprehensive named-index backfill --------------------------------
    // freeitsm.sql creates every secondary index at CREATE TABLE time, but a
    // GROWN install only ever received the indexes db_verify was explicitly told
    // to add — so an index that was dropped, or never existed on an older
    // install, stays missing, and for a UNIQUE key that silently permits
    // duplicate data (e.g. two users sharing one email). This pass is the
    // backstop: it restores EVERY named index in freeitsm.sql, idempotently —
    // present -> skip, missing -> add. It runs LAST, after the feature-specific
    // FK/index groups above, so anything they added is simply skipped here.
    //
    // A UNIQUE key that can't be added because duplicate rows already exist is
    // REPORTED, never forced: unlike orphaned FK child rows (which have a Fix
    // button), we can't know which duplicate the admin wants to keep — so they
    // resolve it and re-run. The list is generated from freeitsm.sql by
    // scripts/gen_db_verify_indexes.php.
    // Drift guard: the backfill list is a GENERATED mirror of freeitsm.sql, and
    // the failure mode is someone adding an index to freeitsm.sql but forgetting
    // to regenerate — so the mirror silently omits it and grown installs miss it
    // again. Re-parse freeitsm.sql and compare; if they've drifted, say so loudly
    // right here (this page is the ritual after a schema change). Mirrors
    // capSelfCheck().
    //
    // ⚠️ This used to say the check "only ever fires for a developer mid-change,
    // because both files ship from one commit". That was wrong, and it was
    // reported by a user (GH #113): the two files ship from one commit, but
    // nothing checked they AGREED in that commit, so a shipped release carried
    // 16 indexes present in freeitsm.sql and missing from the list. Every
    // administrator who ran Verification saw a developer instruction they could
    // do nothing with, after every update.
    // The check is right; what was missing was running it before shipping —
    // `php scripts/gen_db_verify_indexes.php --check` now does that, and exits
    // non-zero.
    //
    // ⚠️ AND IT SHIPPED AGAIN, in 1.6 and again in 1.9, reported by three
    // people. `--check` was the right tool and nothing was obliged to run it,
    // so it caught nothing; .github/workflows/schema-drift.yml now runs it on
    // every push, which is the part that was actually missing. The lesson is
    // not "remember harder" - a guard a human has to remember is not a guard.
    //
    // 🔑 The wording below is for the person READING it, who is an
    // administrator with no repository and nothing to commit. Telling them to
    // run a developer script, in red, on the screen that tells them whether
    // their database is healthy, reads as "your data is broken". It is not:
    // this is a fault in the release, their rows are untouched, and the only
    // useful thing they can do is say so. Hence 'warning', not 'error' - the
    // loud alarm belongs in CI, where somebody can act on it.
    require_once '../../includes/db_verify_index_parse.php';
    $indexListDrift = dbVerifyIndexListSelfCheck();
    if (!empty($indexListDrift)) {
        $results[] = [
            'table'   => 'index backfill list',
            'status'  => 'warning',
            'details' => array_merge(
                ['Your database is fine and your data is unaffected - this is a fault in the FreeITSM release itself.',
                 'The list FreeITSM uses to restore missing database indexes does not match the schema it ships with, '
                 . 'which means this installation may be missing an index. Nothing here is lost or at risk, and there is '
                 . 'nothing for you to do beyond reporting it: please open an issue at '
                 . 'https://github.com/edmozley/freeitsm/issues and paste the lines below. It is a one-file fix.'],
                array_slice($indexListDrift, 0, 12)
            ),
        ];
    }

    // The same idea for COLUMNS. Indexes are the easy case — their list is
    // GENERATED, so drift only means "you forgot to regenerate". freeitsm.sql and
    // includes/db_verify_schema.php are BOTH hand-maintained, so they can
    // disagree in either direction, and each direction breaks a different
    // install: a column only in Verification leaves a FRESH install missing it
    // (this shipped once — asset_locations.tenant_id), while a column only in
    // freeitsm.sql means an EXISTING install never gains it. Silent when in sync.
    require_once '../../includes/db_verify_column_parse.php';
    // Same audience, same reasoning as the index list above: an administrator
    // cannot fix a disagreement between two files inside the release. The
    // consequence for them is real but narrow (a fresh install missing a
    // column, or an existing one never gaining it), so say that plainly rather
    // than in the vocabulary of whoever has to repair it.
    $columnDrift = dbVerifyColumnSelfCheck();
    if (!empty($columnDrift)) {
        $results[] = [
            'table'   => 'schema column drift',
            'status'  => 'warning',
            'details' => array_merge(
                ['Your database is fine and your data is unaffected - this is a fault in the FreeITSM release itself.',
                 'The two descriptions of the schema that ship with FreeITSM disagree about which columns exist, '
                 . 'so a column listed below may be missing here. Please open an issue at '
                 . 'https://github.com/edmozley/freeitsm/issues and paste the lines below.'],
                array_slice($columnDrift, 0, 12)
            ),
        ];
    }

    // #194: preserve existing observations while allowing per-source coexistence.
    require_once '../../includes/db_verify_inventory.php';
    try {
        $inventoryChanges=dbVerifyInventoryUpgrade($conn);
        if ($inventoryChanges) $results[]=['table'=>'software_inventory_detail','status'=>'updated','details'=>$inventoryChanges];
    } catch (Throwable $e) {
        $results[]=['table'=>'software_inventory_detail','status'=>'error','details'=>['Inventory schema upgrade failed: ' . $e->getMessage()]];
    }
    $allNamedIndexes = require '../../includes/db_verify_indexes.php';
    $resultPosByTable = [];
    foreach ($results as $ri => $rr) {
        if (isset($rr['table']) && !isset($resultPosByTable[$rr['table']])) {
            $resultPosByTable[$rr['table']] = $ri;
        }
    }
    foreach ($allNamedIndexes as [$idxTable, $idxName, $idxType, $idxCols]) {
        if (!$tableExists($idxTable) || $idxExists($idxTable, $idxName)) continue;
        // The third element carried a boolean before 2026-08 and a type string
        // after it. dbVerifyIndexTypeOf reads both — guessing here would be worse
        // than an error, because the string 'key' is truthy and a naive ternary
        // would build a UNIQUE index over columns that are not unique.
        $idxType = dbVerifyIndexTypeOf($idxType);
        $keyword = ['unique' => 'UNIQUE KEY', 'fulltext' => 'FULLTEXT KEY'][$idxType] ?? 'KEY';
        $pos = $resultPosByTable[$idxTable] ?? null;
        try {
            // ⚠️ The FIRST full-text index on an InnoDB table rebuilds that table,
            // so it is slow on a populated one. In practice this is fine: db_verify
            // creates a missing table from $schema moments earlier and then indexes
            // it while empty. The slow path only exists if someone drops a full-text
            // index from a table that already holds rows.
            $conn->exec("ALTER TABLE `$idxTable` ADD $keyword `$idxName` $idxCols");
            if ($pos !== null) {
                $results[$pos]['details'][] = 'Restored missing index ' . $idxName;
                if (($results[$pos]['status'] ?? '') === 'ok') $results[$pos]['status'] = 'updated';
            }
        } catch (Exception $e) {
            if ($pos !== null) {
                if ($idxType === 'unique') {
                    $detail = 'Could not add unique index ' . $idxName . ' — duplicate rows exist; resolve them, then re-run';
                } elseif ($idxType === 'fulltext') {
                    // Nearly always the column type: InnoDB full-text indexes only
                    // accept CHAR, VARCHAR and TEXT.
                    $detail = 'Could not add full-text index ' . $idxName
                            . ' — full-text indexes only work on CHAR, VARCHAR or TEXT columns. ' . $e->getMessage();
                } else {
                    $detail = 'Could not add index ' . $idxName . ': ' . $e->getMessage();
                }
                $results[$pos]['details'][] = $detail;
                $results[$pos]['status'] = 'error';
            }
        }
    }

    // Reporting views (AR-17, includes/reporting_views.php): read-only views for Excel,
    // Power BI and SQL tools. LAST, because they read the tables and columns made above.
    // Recreated only when their SQL changed or one is missing. A failure is a WARNING,
    // not an error: many hosts do not give the database user CREATE VIEW, and that must
    // not block the run or leave the "run Database Verification" reminder up for ever.
    require_once '../../includes/reporting_views.php';
    $rv = reportingViewsApply($conn);
    if ($rv['status'] !== 'ok') {
        $results[] = ['table' => 'reporting views', 'status' => $rv['status'], 'details' => $rv['details']];
    }

    // GH #369: record the version the database is now up to, so every page can tell
    // an administrator when an upgrade has not been followed by this. Only after a
    // run with no errors - a failed run leaves the reminder showing.
    require_once '../../includes/db_verify_status.php';
    if (!array_filter($results, fn($r) => ($r['status'] ?? '') === 'error')) {
        try { dbVerifyRecordRun($conn); } catch (Throwable $notRecorded) { /* the run itself succeeded; the reminder just stays */ }
    }

    // Tag each result with its module for the card grid's colour + filter. This
    // is presentation only (a label on a table name); it reads no schema truth
    // and cannot affect verification. Derived from table-name prefixes — see
    // includes/db_verify_modules.php.
    require_once '../../includes/db_verify_modules.php';
    foreach ($results as &$r) {
        $r['module'] = dbVerifyModuleForTable($r['table'] ?? '');
    }
    unset($r);

    echo json_encode([
        'success' => true,
        'results' => $results,
        'total_tables' => count($schema),
        'modules' => dbVerifyModuleMeta()
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

?>
