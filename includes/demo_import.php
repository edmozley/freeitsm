<?php
/**
 * The demo data importer: puts one module's sample data (database/demo-data/{module}.json)
 * into the database. Used by the Import buttons on System -> Demo Data
 * (api/system/import_demo_data.php) and by the command line (scripts/demo_data_cli.php),
 * so both always produce exactly the same data.
 *
 * Moved here from the endpoint in 6.9.0 so a deploy script can import demo data without a
 * browser session. Nothing in the import itself changed.
 *
 * How a demo file works (see the Demo-Data-Developer-Guide wiki page):
 *   - tier1..tier5, inserted in that order, so a row can point at rows from earlier tiers;
 *   - "_ref" names a row; "@table.ref" in a later row is replaced by its new id;
 *   - "_skip_insert" + "_match_by"/"_match_value" finds an existing row instead of creating one
 *     ("_match_demo": true - only a row stamped is_demo, so a real row is never picked);
 *   - "_optional" leaves a row out when what it points at is not there;
 *   - "_optional_fields" keeps the row but leaves those fields empty;
 *   - tokens: __NOW__, __GENERATE__ (ticket number), __UNIQUE__, __BCRYPT:pw__,
 *     __RELATIVE_DATE:-3d__ (+ optional hours), __RELATIVE_DATEONLY:7d__.
 *
 * Every row it creates is stamped is_demo = 1, and a re-import removes those rows and
 * nothing else - see the 🔴 note in demoImportModule().
 *
 * @wiki Demo-Data-Developer-Guide
 */

require_once __DIR__ . '/demo_data.php';   // DEMO_MODULES, demoTablesWithInserts(), demoBeforeImport() ...

/**
 * The primary key column of a table demo rows go into (most are `id`).
 *
 * @param string $tableName  the table a demo record goes into
 * @return ?string the column, or null for a table without a single-column key
 */
function demoPrimaryKeyColumn(string $tableName): ?string {
    $special = [
        'morningChecks_Checks' => 'CheckID',
        'morningChecks_Results' => 'ResultID',
        'knowledge_article_tags' => null
    ];
    return array_key_exists($tableName, $special) ? $special[$tableName] : 'id';
}

/**
 * Replaces "@table.ref" values with the ids of the rows inserted earlier.
 *
 * @param array $record  one demo record, column => value
 * @param array $idMap  the ids inserted so far, keyed 'table.ref'
 */
function demoResolveReferences(array $record, array $idMap): array {
    foreach ($record as $key => $value) {
        if (is_string($value) && str_starts_with($value, '@')) {
            $refKey = substr($value, 1);
            if (!isset($idMap[$refKey])) {
                throw new Exception("Unresolved reference: $value (field: $key)");
            }
            $record[$key] = $idMap[$refKey];
        }
    }
    return $record;
}

/**
 * Replaces the special tokens (__NOW__, __RELATIVE_DATE:-3d__ and so on) with real values.
 *
 * @param array $record  one demo record, column => value
 */
function demoResolveTokens(array $record, PDO $conn): array {
    foreach ($record as $key => $value) {
        if (!is_string($value)) continue;

        if ($value === '__GENERATE__') {
            $record[$key] = demoGenerateTicketNumber($conn);
        } elseif ($value === '__NOW__') {
            $record[$key] = gmdate('Y-m-d H:i:s');
        } elseif (str_contains($value, '__UNIQUE__')) {
            $record[$key] = str_replace('__UNIQUE__', uniqid(), $value);
        } elseif (preg_match('/^__BCRYPT:(.+)__$/', $value, $m)) {
            $record[$key] = password_hash($m[1], PASSWORD_DEFAULT);
        } elseif (preg_match('/^__RELATIVE_DATE:([+-]?\d+)d(?:([+-]\d+)h)?__$/', $value, $m)) {
            $dt = new DateTime('now', new DateTimeZone('UTC'));
            $dt->modify((int)$m[1] . ' days');
            if (!empty($m[2])) {
                $dt->modify((int)$m[2] . ' hours');
            }
            $record[$key] = $dt->format('Y-m-d H:i:s');
        } elseif (preg_match('/^__RELATIVE_DATEONLY:([+-]?\d+)d__$/', $value, $m)) {
            $dt = new DateTime('now', new DateTimeZone('UTC'));
            $dt->modify((int)$m[1] . ' days');
            $record[$key] = $dt->format('Y-m-d');
        }
    }
    return $record;
}

/**
 * The canvas size a process-mapper step type gets when the JSON does not set one.
 *
 * @param string $type  the process step type, e.g. 'decision', 'start' or 'document'
 * @return array [width, height]
 */
function demoProcessStepSize(string $type): array {
    switch ($type) {
        case 'decision': return [140, 140];
        case 'start':    return [160, 50];
        case 'document': return [160, 80];
        default:         return [160, 80];
    }
}

/**
 * Auto-layout for the process-mapper demo: writes x/y/width/height onto each step in
 * $demoData['tier2']['process_steps'] using a left-to-right layered placement, so the JSON
 * can leave coordinates out. Each process is laid out on its own. Connectors that point
 * "backwards" in JSON authoring order close a cycle and are ignored for ranking.
 *
 * @param array $demoData  the whole demo data set, by reference
 */
function demoAutoLayoutProcessMapper(array &$demoData): void {
    if (empty($demoData['tier2']['process_steps'])) return;
    $allSteps = &$demoData['tier2']['process_steps'];
    $conns    = $demoData['tier3']['process_connectors'] ?? [];

    // Group step indexes by their process_id ref string (e.g. "@processes.p_incident")
    $byProcess = [];
    foreach ($allSteps as $i => $step) {
        $proc = $step['process_id'] ?? '';
        if ($proc === '') continue;
        $byProcess[$proc][] = $i;
    }

    // Group connectors the same way
    $connsByProcess = [];
    foreach ($conns as $c) {
        $proc = $c['process_id'] ?? '';
        if ($proc === '') continue;
        $connsByProcess[$proc][] = $c;
    }

    // Layout constants
    $LEFT_PAD   = 60;
    $BASELINE_Y = 320;
    $COL_W      = 220;
    $ROW_H      = 160;
    $SLOT_W     = 160; // canvas process-step width - narrower types are centred within

    foreach ($byProcess as $procRef => $stepIdxs) {
        // Build ref -> array index map and capture JSON authoring order
        $refToIdx  = [];
        $jsonOrder = [];
        $orderN = 0;
        foreach ($stepIdxs as $idx) {
            $ref = $allSteps[$idx]['_ref'] ?? null;
            if ($ref === null) continue;
            $refToIdx[$ref]  = $idx;
            $jsonOrder[$ref] = $orderN++;
        }
        if (empty($refToIdx)) continue;

        // Forward adjacency, dropping back-edges (where the target appears earlier in JSON)
        $adj = [];
        foreach ($connsByProcess[$procRef] ?? [] as $c) {
            $fromRef = '';
            $toRef   = '';
            if (preg_match('/^@process_steps\.(.+)$/', $c['from_step_id'] ?? '', $m)) $fromRef = $m[1];
            if (preg_match('/^@process_steps\.(.+)$/', $c['to_step_id']   ?? '', $m)) $toRef   = $m[1];
            if (!isset($refToIdx[$fromRef]) || !isset($refToIdx[$toRef])) continue;
            if ($jsonOrder[$toRef] <= $jsonOrder[$fromRef]) continue; // back-edge: skip for ranking
            $adj[$fromRef][] = $toRef;
        }

        // Longest-path relaxation along forward edges (a DAG by construction, so it ends)
        $rank = array_fill_keys(array_keys($refToIdx), 0);
        $iter = 0;
        $maxIter = count($refToIdx) + 2;
        do {
            $changed = false;
            foreach ($adj as $u => $vs) {
                foreach ($vs as $v) {
                    if ($rank[$u] + 1 > $rank[$v]) {
                        $rank[$v] = $rank[$u] + 1;
                        $changed = true;
                    }
                }
            }
        } while ($changed && ++$iter < $maxIter);

        // Group refs by rank in JSON authoring order (stable top-to-bottom slotting)
        $byRank = [];
        foreach ($refToIdx as $ref => $_) $byRank[$rank[$ref]][] = $ref;
        ksort($byRank);

        // Place each step: x by rank column, y stacked and centred around BASELINE_Y
        foreach ($byRank as $r => $refs) {
            $n = count($refs);
            $slot = 0;
            foreach ($refs as $ref) {
                $idx = $refToIdx[$ref];
                $type = $allSteps[$idx]['type'] ?? 'process';
                if (!isset($allSteps[$idx]['width']) || !isset($allSteps[$idx]['height'])) {
                    [$dw, $dh] = demoProcessStepSize($type);
                    if (!isset($allSteps[$idx]['width']))  $allSteps[$idx]['width']  = $dw;
                    if (!isset($allSteps[$idx]['height'])) $allSteps[$idx]['height'] = $dh;
                }
                $w = (int)$allSteps[$idx]['width'];
                $h = (int)$allSteps[$idx]['height'];
                $allSteps[$idx]['x'] = $LEFT_PAD + $r * $COL_W + (int)(($SLOT_W - $w) / 2);
                $allSteps[$idx]['y'] = $BASELINE_Y + (int)(($slot - ($n - 1) / 2) * $ROW_H) - (int)($h / 2);
                $slot++;
            }
        }
    }
}

/** A ticket number no other ticket has yet, in the demo's AAA-000-00000 shape. */
function demoGenerateTicketNumber(PDO $conn): string {
    for ($i = 0; $i < 20; $i++) {
        $letters = chr(rand(65, 90)) . chr(rand(65, 90)) . chr(rand(65, 90));
        $num1 = str_pad((string)rand(0, 999), 3, '0', STR_PAD_LEFT);
        $num2 = str_pad((string)rand(0, 99999), 5, '0', STR_PAD_LEFT);
        $ticketNumber = "$letters-$num1-$num2";
        $stmt = $conn->prepare("SELECT COUNT(*) FROM tickets WHERE ticket_number = ?");
        $stmt->execute([$ticketNumber]);
        if (!$stmt->fetchColumn()) return $ticketNumber;
    }
    throw new Exception('Failed to generate unique ticket number');
}

/**
 * Deletes a module's demo rows - the rows stamped is_demo = 1 in the tables its JSON inserts
 * into, and nothing else - children first. Shared by Import (which clears the last import
 * before adding a fresh one) and Remove, so the two can never clear differently. The caller
 * holds the transaction.
 *
 * TRAP: foreign key checks stay ON. When another pack's demo rows still point at these, the
 * delete fails and this says which pack, by name - the whole operation then rolls back.
 *
 * @param array $tables  the tables the module inserts into, in insert order (demoTablesWithInserts)
 * @param string $doing  'replaced' or 'removed', for the message
 * @return int the rows deleted (not counting rows a cascade took with them)
 */
function demoClearModule(PDO $conn, string $module, array $tables, string $doing): int {
    demoBeforeImport($conn, $module);   // rows a module's after-import step made (files, consumables)
    $n = 0;
    foreach (array_reverse($tables) as $tableName) {
        try {
            $n += (int)$conn->exec("DELETE FROM `$tableName` WHERE is_demo = 1");
        } catch (PDOException $e) {
            $blocking = demoBlockingModules($conn, $tableName, $module);
            $labels = array_map('demoModuleLabel', $blocking);   // "Problems, Forms and Tasks and Projects"
            $names = count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)) . ' and ' . end($labels) : implode('', $labels);
            throw new Exception($blocking
                ? "The $names demo data still refers to the " . demoModuleLabel($module) . " demo data, so it cannot be $doing while that is in place. "
                  . ($doing === 'removed' ? "Remove $names first." : "Remove $names first (re-importing it puts the links back).") . " Nothing has been changed."
                : demoRealRowsMessage($conn, $tableName, $module, $e)
            );
        }
    }
    return $n;
}

/**
 * The message when NO pack's demo data is in the way, but rows that are not demo data are: time
 * logged on a demo ticket, a real ticket linked to a demo one. Names the tables and counts, so the
 * administrator knows what to delete or move - the database's own error was the only clue before.
 *
 * @param string $table  the table whose demo rows could not be deleted
 */
function demoRealRowsMessage(PDO $conn, string $table, string $module, Throwable $e): string {
    $found = [];
    try {
        $st = $conn->prepare("SELECT k.TABLE_NAME, k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND r.DELETE_RULE IN ('RESTRICT', 'NO ACTION')");
        $st->execute([$table]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $fk) {
            $child = $fk['TABLE_NAME']; $col = $fk['COLUMN_NAME'];   // names from information_schema, not from a request
            $own = $conn->query("SHOW COLUMNS FROM `$child` LIKE 'is_demo'")->fetch() ? ' AND is_demo = 0' : '';   // "your own" = not marked demo
            $n = (int)$conn->query("SELECT COUNT(*) FROM `$child` WHERE `$col` IN (SELECT id FROM `$table` WHERE is_demo = 1)$own")->fetchColumn();
            if ($n) $found[] = "$n in `$child`";
        }
    } catch (Throwable $x) { /* fall through to the database's own words */ }
    if ($found) {
        return 'Some of your own records point at the ' . demoModuleLabel($module) . ' demo data (' . implode(', ', $found)
            . ' - for example time logged on a demo ticket), so it cannot be cleared. Delete or move those first. Nothing has been changed.';
    }
    return "Could not clear the previous demo data from `$table`: " . $e->getMessage() . ' - something still refers to it. Nothing has been changed.';
}

/**
 * A pack's name as the Demo data page shows it ('tasks' -> 'Tasks and Projects').
 *
 * @param string $module  a DEMO_MODULES key
 */
function demoModuleLabel(string $module): string {
    $names = ['tasks' => 'Tasks and Projects', 'starters' => 'Starters & leavers', 'cmdb' => 'CMDB', 'lms' => 'Learning',
              'checks' => 'Morning checks', 'workflow' => 'Workflows', 'major-incidents' => 'Major incidents',
              'purchase-orders' => 'Purchase orders', 'war-room' => 'War Room', 'process-mapper' => 'Process mapper',
              'network-mapper' => 'Network mapper', 'cost-centres' => 'Cost centres', 'software-assets' => 'Software assets'];
    return $names[$module] ?? ucfirst(str_replace('-', ' ', $module));
}

/**
 * Removes one module's demo data (System -> Demo data -> Remove): its demo rows and nothing
 * else, refused - naming the pack - while another pack's demo data still points at it. This is
 * how a pack others depend on is refreshed: remove the dependants, re-import it, re-import them
 * (before this, Tickets could not be re-imported once Starters & leavers was in - Starters
 * points at Tasks, Tasks at Tickets, and re-importing Starters puts its links straight back).
 * Core cannot be removed here: every other pack hangs off it.
 *
 * @param string $module  a DEMO_MODULES key (checked here)
 * @return array{removed: int} rows deleted
 * @throws Exception with a message fit to show an administrator; nothing has changed
 */
function demoRemoveModule(PDO $conn, string $module): array {
    if (!in_array($module, DEMO_MODULES, true) || $module === 'core') {
        throw new Exception('This demo data cannot be removed here: ' . $module);
    }
    $demoData = json_decode((string)@file_get_contents(demoDataPath($module)), true);
    if (!$demoData) throw new Exception("Demo data file not found or unreadable: database/demo-data/{$module}.json");
    $conn->beginTransaction();
    try {
        $n = demoClearModule($conn, $module, demoTablesWithInserts($demoData), 'removed');
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return ['removed' => $n];
}

/**
 * Imports one module's demo data, replacing that module's earlier demo rows. All or
 * nothing: one transaction, rolled back on any failure.
 *
 * @param string $module  a DEMO_MODULES key, e.g. 'tickets' (checked here - never trust a caller)
 * @return array{imported: array<string,int>, total: int} rows inserted per table, and in all
 * @throws Exception with a message fit to show an administrator; nothing has changed
 */
function demoImportModule(PDO $conn, string $module): array {
    if (!in_array($module, DEMO_MODULES, true)) {
        throw new Exception('Invalid module: ' . $module);
    }
    $jsonPath = demoDataPath($module);
    if (!file_exists($jsonPath)) {
        throw new Exception("Demo data file not found: database/demo-data/{$module}.json");
    }
    $demoData = json_decode(file_get_contents($jsonPath), true);
    if (!$demoData) {
        throw new Exception('Failed to parse demo data JSON: ' . json_last_error_msg());
    }

    // Module-specific preprocessing: process-mapper lays its steps out left to right so
    // the JSON can omit x/y coordinates.
    if ($module === 'process-mapper') {
        demoAutoLayoutProcessMapper($demoData);
    }

    $conn->beginTransaction();
    try {
        // Which tables this module inserts into - shared with the demo data page so the
        // two cannot drift apart (includes/demo_data.php).
        $tiers = ['tier1', 'tier2', 'tier3', 'tier4', 'tier5'];
        $tablesToClean = demoTablesWithInserts($demoData);

        // Delete the PREVIOUS demo import's rows, and nothing else (reverse order, so
        // children go before the rows they point at).
        //
        // 🔴 This used to be `DELETE FROM <table>` - the whole table. Importing Core
        // emptied `analysts` (bar the one row core.json exempts by username) and ALL of
        // `users`, along with departments, teams, RBAC roles and their capability rows.
        // On an installation with real people in it that is straightforward data loss, and
        // it happened to a real user: he imported the demo data on a live system and lost
        // his own account. Every row this importer creates is now stamped is_demo = 1, and
        // only those come back out.
        //
        // Foreign key checks stay ON. Turning them off skipped the ON DELETE CASCADE on both
        // SSO identity tables, so deleted accounts left their sign-in links behind and that
        // orphan locked the same user out of SSO permanently (#1296). With checks on, a
        // delete that would strand a real row fails loudly and the whole import rolls back.
        demoClearModule($conn, $module, $tablesToClean, 'replaced');

        // Legacy string -> lookup id translations for normalised tables. Demo JSON still
        // uses readable names ("Open", "High"); each entry: [string column, id column, lookup table].
        $lookupTranslations = [
            'tickets' => [
                ['status',      'status_id',      'ticket_statuses'],
                ['priority',    'priority_id',    'ticket_priorities'],
            ],
            'changes' => [
                ['change_type', 'change_type_id', 'change_types'],
                ['status',      'status_id',      'change_statuses'],
                ['priority',    'priority_id',    'change_priorities'],
                ['impact',      'impact_id',      'change_impacts'],
            ],
            'tasks' => [
                ['status',      'status_id',      'task_statuses'],
                ['priority',    'priority_id',    'task_priorities'],
            ],
            // Projects (3.3.0): the cumulative flow history, by status name.
            'project_task_flow' => [
                ['status',      'status_id',      'task_statuses'],
            ],
            'status_incidents' => [
                ['status',      'status_id',      'service_incident_statuses'],
            ],
            'status_incident_services' => [
                ['impact_level','impact_level_id','service_impact_levels'],
            ],
            'problems' => [
                ['status',      'status_id',      'problem_statuses'],
                ['priority',    'priority_id',    'problem_priorities'],
            ],
            'purchase_orders' => [
                ['status',      'status_id',      'purchase_order_statuses'],
            ],
            // Logistics (#554): the seeded state and purpose names.
            'logistics_shipments' => [
                ['state',       'state_id',       'logistics_states'],
                ['purpose',     'purpose_id',     'logistics_purposes'],
            ],
        ];

        $idMap = [];
        $counts = [];

        foreach ($tiers as $tierKey) {
            if (!isset($demoData[$tierKey])) continue;

            foreach ($demoData[$tierKey] as $tableName => $records) {
                if (!isset($counts[$tableName])) $counts[$tableName] = 0;

                foreach ($records as $record) {
                    $ref = $record['_ref'] ?? null;

                    // Existing records: skip the insert, just map the id
                    if (!empty($record['_skip_insert'])) {
                        $matchBy = $record['_match_by'];
                        // "_match_demo": only another module's DEMO row will do (major incidents, 24 Dec
                        // 2026). TRAP: without it a match on a subject can land on a real ticket that
                        // happens to share it, and the demo would then hang its rows off real data.
                        $demoOnly = !empty($record['_match_demo']) ? ' AND is_demo = 1' : '';
                        $stmt = $conn->prepare("SELECT * FROM `$tableName` WHERE `$matchBy` = ?$demoOnly LIMIT 1");
                        $stmt->execute([$record['_match_value']]);
                        $row = $stmt->fetch(PDO::FETCH_ASSOC);
                        // A demo row this pack cannot do without is missing: say which, in words, instead
                        // of the "Unresolved reference: @tickets.x" a later row would fail with. Typical
                        // cause: that pack was imported before demo rows were marked (is_demo = 0), so its
                        // rows now count as real - importing it again adds marked ones.
                        if (!$row && $demoOnly !== '' && empty($record['_optional'])) {
                            throw new Exception('This needs the ' . str_replace('_', ' ', $tableName) . ' from another module\'s demo data, and "'
                                . $record['_match_value'] . '" is not there as demo data. Import that module\'s demo data first'
                                . ' (again, if it was imported before demo rows were marked as demo).');
                        }
                        if ($row && $ref) {
                            $pkCol = demoPrimaryKeyColumn($tableName);
                            if ($pkCol) {
                                $idMap["$tableName.$ref"] = $row[$pkCol];
                            }
                        }
                        continue;
                    }

                    // An "_optional" record (3.3.0) points at another module's demo rows and
                    // is left out when that module's demo data is not there.
                    if (!empty($record['_optional'])) {
                        try { $record = demoResolveReferences($record, $idMap); }
                        catch (Exception $e) { continue; }
                        unset($record['_optional']);
                    }
                    // "_optional_fields" (3.3.0): keep the record, leave these fields empty
                    // when what they point at is not there.
                    foreach ((array)($record['_optional_fields'] ?? []) as $f) {
                        $v = $record[$f] ?? null;
                        if (is_string($v) && str_starts_with($v, '@') && !isset($idMap[substr($v, 1)])) unset($record[$f]);
                    }
                    unset($record['_optional_fields']);
                    $record = demoResolveReferences($record, $idMap);
                    $record = demoResolveTokens($record, $conn);

                    // Remove meta fields
                    unset($record['_ref'], $record['_match_by'], $record['_match_value'], $record['_skip_insert']);

                    if (isset($lookupTranslations[$tableName])) {
                        foreach ($lookupTranslations[$tableName] as [$strCol, $idCol, $lkTbl]) {
                            if (!array_key_exists($strCol, $record)) continue;
                            if ($record[$strCol] !== null && $record[$strCol] !== '') {
                                $lk = $conn->prepare("SELECT id FROM `$lkTbl` WHERE name = ? LIMIT 1");
                                $lk->execute([$record[$strCol]]);
                                $id = $lk->fetchColumn();
                                if (!$id) {
                                    throw new Exception("Demo $tableName has unknown $strCol: " . $record[$strCol]);
                                }
                                $record[$idCol] = (int)$id;
                            }
                            unset($record[$strCol]);
                        }
                    }

                    // morningChecks_Results uses StatusID and looks up by Label (a different
                    // naming convention). StatusID is the source of truth; Status is nulled.
                    if ($tableName === 'morningChecks_Results' && array_key_exists('Status', $record)) {
                        if ($record['Status'] !== null && $record['Status'] !== '') {
                            $lk = $conn->prepare("SELECT StatusID FROM morningChecks_Statuses WHERE Label = ? LIMIT 1");
                            $lk->execute([$record['Status']]);
                            $sid = $lk->fetchColumn();
                            if (!$sid) {
                                throw new Exception("Demo morningChecks_Results has unknown Status: " . $record['Status']);
                            }
                            $record['StatusID'] = (int)$sid;
                            $record['Status'] = null;
                        }
                    }

                    // Tickets: drop legacy requester_email/requester_name (now from users via user_id).
                    if ($tableName === 'tickets') {
                        unset($record['requester_email'], $record['requester_name']);
                    }

                    // Stamp the row as demo data. This is the ONLY thing that tells a later
                    // import which rows are safe to remove. Set here rather than in the JSON
                    // so it cannot be forgotten on a new demo file.
                    $record['is_demo'] = 1;

                    $columns = array_keys($record);
                    $placeholders = array_fill(0, count($columns), '?');
                    $sql = "INSERT INTO `$tableName` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $placeholders) . ")";
                    $stmt = $conn->prepare($sql);
                    try {
                        $stmt->execute(array_values($record));
                    } catch (PDOException $e) {
                        // A unique-key collision here almost always means untagged demo data
                        // from before #1297 - say so instead of quoting MySQL at someone.
                        if ($e->getCode() === '23000') {
                            throw new Exception(demoDuplicateExplanation($conn, $module, $tableName, $e->getMessage()));
                        }
                        throw $e;
                    }

                    if ($ref) {
                        $pkCol = demoPrimaryKeyColumn($tableName);
                        if ($pkCol) {
                            $idMap["$tableName.$ref"] = $conn->lastInsertId();
                        }
                    }

                    $counts[$tableName]++;
                }
            }
        }

        // Anything a module's rows need that cannot be written in JSON - ids only known
        // once inserted (includes/demo_data.php).
        demoAfterImport($conn, $module);

        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }

    return ['imported' => $counts, 'total' => array_sum($counts)];
}
