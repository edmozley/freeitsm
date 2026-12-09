<?php
/**
 * Projects - numbering (6.4.0): project codes in an organisation's own format.
 *
 * Off by default: every project is PRJ-0042, as it always was. Switched on in
 * Projects -> Settings -> Numbering, a project gets a number such as
 * CNSS-POA-DTIC-2027-0001, built from:
 *
 *   - FIXED TEXT the administrator types (the organisation, "CNSS");
 *   - LISTS the administrator defines - Department (DTIC, SERV, OPER), Plan
 *     (POA, PEI) - each project choosing one value from each list;
 *   - THE YEAR (the day the number is issued, or the project's start date);
 *   - THE COUNTER, padded to a number of digits.
 *
 * The parts are joined by one separator. The format is stored as JSON parts
 * (project_number_format), never as a typed template - see "No typed config".
 *
 * THE RULES, and why (agreed 30 Nov 2026 - wiki Project-Numbering-Nesting-Accounts-Design):
 *
 *  - ISSUED ONCE, NEVER CHANGED. A number is written when every value the format
 *    needs is there, and never rewritten - not when a list value, the format or
 *    the project's dates change later. People quote these numbers on paper.
 *  - UNTIL THEN, PRJ-0042. A project waiting for its values shows its PRJ- code,
 *    and the PRJ- code keeps working everywhere a project is looked up, for ever.
 *  - ONE COUNTER PER SCOPE AND YEAR. The counter counts within the lists ticked as
 *    its scope (default: every list in the format), so DTIC-2027-0001 and
 *    SERV-2027-0001 can both exist. A yearly reset is part of the counter's KEY,
 *    not a stored date: next year is simply another counter, so nothing has to
 *    run at midnight on 31 December (the ticket numbering design, GH #71).
 *
 * TRAP: the counter is claimed with ONE statement (INSERT ... ON DUPLICATE KEY
 *   UPDATE next_value = LAST_INSERT_ID(next_value + 1)), which takes the row lock
 *   and moves the counter in the same breath. A SELECT then an UPDATE would let
 *   two projects saved in the same second take the same number. rowCount() === 1
 *   means the row was just created - the first number, which lastInsertId()
 *   cannot give (the table has no AUTO_INCREMENT).
 * TRAP: a yearly reset needs the year IN the number, or DTIC-0001 would be issued
 *   again next January. projectNumberingValidate() refuses that combination, and
 *   the unique index on projects.number is the last line of defence: a clash
 *   winds the counter on and tries again.
 *
 * @wiki Project-Numbering-Developer-Guide
 */

require_once __DIR__ . '/../tenancy.php';   // allAccessibleTenantsFilter()
require_once __DIR__ . '/read.php';         // projectCodeRemember(), projectPrjCode()

if (!defined('PROJECT_NUMBERING_LOADED')) {
    define('PROJECT_NUMBERING_LOADED', true);

    /** The separators offered between parts - a dropdown, never typed. */
    define('PROJECT_NUMBER_SEPARATORS', ['-' => 'hyphen', '/' => 'slash', '.' => 'dot', '' => 'none']);

    /** The setting keys and their defaults. Written only by api/projects/numbering.php. */
    function projectNumberingDefaults(): array
    {
        return [
            'project_number_enabled'   => '0',
            'project_number_format'    => '',        // JSON parts; '' = not designed yet
            'project_number_separator' => '-',
            'project_number_scope'     => 'all',     // 'all' or a JSON array of list ids
            'project_number_reset'     => 'yearly',  // yearly | never
            'project_number_year'      => 'issued',  // issued | start
        ];
    }

    /** True once Database Verification has added the numbering tables and projects.number. */
    function projectNumberingReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT number FROM projects LIMIT 0");
            $conn->query("SELECT 1 FROM project_number_values LIMIT 0");
            $conn->query("SELECT 1 FROM project_number_counters LIMIT 0");
            return $ready = true;
        } catch (Throwable) {
            return $ready = false;
        }
    }

    /**
     * The numbering settings, decoded: enabled (bool), parts (array), separator,
     * scope ('all' or int[]), reset, year. Cached per request; $fresh after a save.
     */
    function projectNumberingConfig(PDO $conn, bool $fresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$fresh) return $cache;
        $raw = projectNumberingDefaults();
        try {
            $keys = array_keys($raw);
            $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) if ($v !== null) $raw[$k] = (string)$v;
        } catch (Throwable) { /* before Database Verification: the defaults */ }
        $parts = json_decode($raw['project_number_format'], true);
        $scope = $raw['project_number_scope'] === 'all' ? 'all' : array_values(array_map('intval', (array)json_decode($raw['project_number_scope'], true)));
        return $cache = [
            'enabled'   => $raw['project_number_enabled'] === '1' && is_array($parts) && $parts,
            'parts'     => is_array($parts) ? $parts : [],
            'separator' => array_key_exists($raw['project_number_separator'], PROJECT_NUMBER_SEPARATORS) ? $raw['project_number_separator'] : '-',
            'scope'     => $scope,
            'reset'     => $raw['project_number_reset'] === 'never' ? 'never' : 'yearly',
            'year'      => $raw['project_number_year'] === 'start' ? 'start' : 'issued',
        ];
    }

    /** The list ids the format uses, in format order. */
    function projectNumberFormatLists(array $parts): array
    {
        $out = [];
        foreach ($parts as $p) if (($p['t'] ?? '') === 'list') $out[] = (int)$p['id'];
        return $out;
    }

    /** The list ids the counter counts within: the scope setting, kept to lists the format uses. */
    function projectNumberScopeLists(array $cfg): array
    {
        $inFormat = projectNumberFormatLists($cfg['parts']);
        if ($cfg['scope'] === 'all') return $inFormat;
        return array_values(array_filter($inFormat, fn($id) => in_array($id, $cfg['scope'], true)));
    }

    /**
     * Checks a format before it is saved. Returns the cleaned parts; throws
     * InvalidArgumentException with words for the person.
     *
     * @param mixed $parts  untrusted: [{t:'text',v}, {t:'list',id}, {t:'year'}, {t:'seq',digits}]
     * @param string $reset  yearly | never - a yearly reset needs the year in the number
     */
    function projectNumberingValidate(PDO $conn, $parts, string $reset): array
    {
        if (!is_array($parts) || !$parts) throw new InvalidArgumentException('Add the parts of the number.');
        if (count($parts) > 12) throw new InvalidArgumentException('A number can have at most 12 parts.');
        $lists = array_map('intval', $conn->query("SELECT id FROM project_number_lists")->fetchAll(PDO::FETCH_COLUMN));
        $clean = []; $seq = 0; $year = 0; $used = [];
        foreach ($parts as $p) {
            $t = is_array($p) ? (string)($p['t'] ?? '') : '';
            if ($t === 'text') {
                $v = trim((string)($p['v'] ?? ''));
                if ($v === '' || mb_strlen($v) > 20 || !preg_match('/^[\p{L}\p{N} _.\/-]+$/u', $v)) {
                    throw new InvalidArgumentException('Fixed text is 1 to 20 letters, numbers, spaces, dots, slashes, hyphens or underscores.');
                }
                $clean[] = ['t' => 'text', 'v' => $v];
            } elseif ($t === 'list') {
                $id = (int)($p['id'] ?? 0);
                if (!in_array($id, $lists, true)) throw new InvalidArgumentException('One of the lists in the format no longer exists.');
                if (in_array($id, $used, true)) throw new InvalidArgumentException('Each list can be in the number once.');
                $used[] = $id;
                $clean[] = ['t' => 'list', 'id' => $id];
            } elseif ($t === 'year') {
                $year++;
                $clean[] = ['t' => 'year'];
            } elseif ($t === 'seq') {
                $seq++;
                $d = (int)($p['digits'] ?? 4);
                if ($d < 1 || $d > 8) throw new InvalidArgumentException('The counter has 1 to 8 digits.');
                $clean[] = ['t' => 'seq', 'digits' => $d];
            } else {
                throw new InvalidArgumentException('Unknown part in the number.');
            }
        }
        if ($seq !== 1) throw new InvalidArgumentException('The number needs the counter, once.');
        if ($year > 1) throw new InvalidArgumentException('The year can be in the number once.');
        if ($reset === 'yearly' && $year === 0) {
            throw new InvalidArgumentException('A counter that restarts every year needs the year in the number - otherwise next year would issue the same numbers again. Add the year, or restart never.');
        }
        return $clean;
    }

    /**
     * Every list with its values, in order - for the settings screen and the project form.
     *
     * @param bool $activeOnly  leave out switched-off values (the project form), keep them (settings)
     */
    function projectNumberLists(PDO $conn, bool $activeOnly = false): array
    {
        try {
            $lists = $conn->query("SELECT id, name, display_order FROM project_number_lists ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
            $vals = $conn->query("SELECT v.id, v.list_id, v.code, v.label, v.display_order, v.is_active,
                                         (SELECT COUNT(*) FROM project_number_values pv WHERE pv.value_id = v.id) AS in_use
                                    FROM project_number_list_values v ORDER BY v.display_order, v.code")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
        $by = [];
        foreach ($vals as $v) {
            if ($activeOnly && !(int)$v['is_active']) continue;
            $by[(int)$v['list_id']][] = ['id' => (int)$v['id'], 'code' => $v['code'], 'label' => $v['label'],
                                          'is_active' => (bool)$v['is_active'], 'in_use' => (int)$v['in_use']];
        }
        return array_map(fn($l) => ['id' => (int)$l['id'], 'name' => $l['name'], 'values' => $by[(int)$l['id']] ?? []], $lists);
    }

    /** A project's chosen value per list: [list_id => value_id]. */
    function projectNumberValuesFor(PDO $conn, int $projectId): array
    {
        if (!projectNumberingReady($conn)) return [];
        $st = $conn->prepare("SELECT list_id, value_id FROM project_number_values WHERE project_id = ?");
        $st->execute([$projectId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Sets a project's list values (the dropdowns on its form). Only values of lists that
     * exist, each belonging to its list; null or '' clears one. Once the project HAS a
     * number its values are fixed - they are part of a number people have quoted.
     *
     * @param array $values  [list_id => value_id|null], untrusted
     * @return bool  true when something changed
     */
    function projectNumberSetValues(PDO $conn, int $projectId, array $values): bool
    {
        if (!projectNumberingReady($conn) || !$values) return false;
        $st = $conn->prepare("SELECT number FROM projects WHERE id = ?");
        $st->execute([$projectId]);
        if ((string)$st->fetchColumn() !== '') {
            throw new ServiceError('validation', 'invalid_field', 'This project already has its number, so its numbering values cannot change.');
        }
        $check = $conn->prepare("SELECT list_id FROM project_number_list_values WHERE id = ?");
        $current = projectNumberValuesFor($conn, $projectId);
        $changed = false;
        foreach ($values as $listId => $valueId) {
            $listId = (int)$listId;
            if ($valueId === null || $valueId === '' || (int)$valueId === 0) {
                if (isset($current[$listId])) {
                    $conn->prepare("DELETE FROM project_number_values WHERE project_id = ? AND list_id = ?")->execute([$projectId, $listId]);
                    $changed = true;
                }
                continue;
            }
            $check->execute([(int)$valueId]);
            if ((int)$check->fetchColumn() !== $listId) throw new ServiceError('validation', 'invalid_field', 'That value does not belong to its list.');
            if (($current[$listId] ?? 0) === (int)$valueId) continue;
            $conn->prepare("INSERT INTO project_number_values (project_id, list_id, value_id) VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE value_id = VALUES(value_id)")->execute([$projectId, $listId, (int)$valueId]);
            $changed = true;
        }
        return $changed;
    }

    /**
     * Issues the project's number if numbering is on, it has none yet, and every value
     * the format needs is there. Returns the number issued, or null.
     *
     * Safe to call after any save - it does nothing when there is nothing to do.
     */
    function projectNumberIssueIfReady(PDO $conn, int $projectId): ?string
    {
        if (!projectNumberingReady($conn)) return null;
        $cfg = projectNumberingConfig($conn);
        if (!$cfg['enabled']) return null;
        $st = $conn->prepare("SELECT id, number, start_date FROM projects WHERE id = ?");
        $st->execute([$projectId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p || (string)$p['number'] !== '') return null;

        $vals = projectNumberValuesFor($conn, $projectId);
        foreach (projectNumberFormatLists($cfg['parts']) as $listId) if (empty($vals[$listId])) return null;
        $hasYear = (bool)array_filter($cfg['parts'], fn($x) => ($x['t'] ?? '') === 'year');
        if ($cfg['year'] === 'start' && ($hasYear || $cfg['reset'] === 'yearly') && empty($p['start_date'])) return null;
        $year = $cfg['year'] === 'start' && !empty($p['start_date'])
            ? (int)substr((string)$p['start_date'], 0, 4)
            : (int)(new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('Y');

        $codes = [];
        if ($vals) {
            $in = implode(',', array_map('intval', $vals));
            foreach ($conn->query("SELECT id, code FROM project_number_list_values WHERE id IN ($in)")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $code) $codes[(int)$id] = $code;
        }
        $key = projectNumberCounterKey($cfg, $vals, $year);

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $n = projectNumberClaim($conn, $key);
            $number = projectNumberBuild($cfg, $vals, $codes, $year, $n);
            try {
                $upd = $conn->prepare("UPDATE projects SET number = ?, number_issued_datetime = UTC_TIMESTAMP() WHERE id = ? AND number IS NULL");
                $upd->execute([$number, $projectId]);
                if ($upd->rowCount() !== 1) return null;   // another save issued it first
                projectCodeRemember($projectId, $number);
                return $number;
            } catch (PDOException $e) {
                // 23000: the unique index - this number exists already (a format changed
                // back, a counter wound back by hand). Take the next one.
                if ((string)$e->getCode() !== '23000') throw $e;
            }
        }
        throw new ServiceError('conflict', 'conflict', 'Could not find a free project number. Check Projects -> Settings -> Numbering.');
    }

    /**
     * Which counter a project draws from: its values in the scope lists, and the
     * year when the counter restarts yearly. "y2027|1=5|2=9".
     *
     * @param array $vals  [list_id => value_id]
     */
    function projectNumberCounterKey(array $cfg, array $vals, int $year): string
    {
        $bits = [$cfg['reset'] === 'yearly' ? 'y' . $year : 'all'];
        $scope = projectNumberScopeLists($cfg);
        sort($scope);
        foreach ($scope as $listId) $bits[] = $listId . '=' . (int)($vals[$listId] ?? 0);
        return substr(implode('|', $bits), 0, 190);
    }

    /** Takes the next value of a counter - see the TRAP at the top of the file. */
    function projectNumberClaim(PDO $conn, string $key): int
    {
        $st = $conn->prepare("INSERT INTO project_number_counters (counter_key, next_value) VALUES (?, 1)
                              ON DUPLICATE KEY UPDATE next_value = LAST_INSERT_ID(next_value + 1)");
        $st->execute([$key]);
        return $st->rowCount() === 1 ? 1 : (int)$conn->lastInsertId();
    }

    /**
     * The number from its parts. The counter's digits are a floor, never a cut: an
     * install that outgrows 9999 just gets 10000.
     *
     * @param array $codes  [value_id => code]
     */
    function projectNumberBuild(array $cfg, array $vals, array $codes, int $year, int $n): string
    {
        $out = [];
        foreach ($cfg['parts'] as $p) {
            switch ($p['t'] ?? '') {
                case 'text': $out[] = (string)$p['v']; break;
                case 'list': $out[] = (string)($codes[(int)($vals[(int)$p['id']] ?? 0)] ?? ''); break;
                case 'year': $out[] = (string)$year; break;
                case 'seq':  $out[] = str_pad((string)$n, (int)$p['digits'], '0', STR_PAD_LEFT); break;
            }
        }
        return implode($cfg['separator'], $out);
    }

    /** An example of the format, for the settings screen: the first value of each list, this year, 1. */
    function projectNumberExample(PDO $conn, array $cfg): string
    {
        if (!$cfg['parts']) return '';
        $vals = []; $codes = [];
        foreach (projectNumberLists($conn, true) as $l) {
            if (!$l['values']) continue;
            $vals[$l['id']] = $l['values'][0]['id'];
            $codes[$l['values'][0]['id']] = $l['values'][0]['code'];
        }
        return projectNumberBuild($cfg, $vals, $codes, (int)date('Y'), 1);
    }

    /**
     * The projects that have no number yet, sorted into those that can be numbered now
     * and those still waiting for a value - for "Number existing projects" (Ed, 9 Dec 2026).
     *
     * Counts cover every project. The NAMES of the waiting ones are only those $analystId
     * may see (their companies, members-only rules): the settings page must not become a
     * way to read another company's project names.
     *
     * @param ?int $analystId  whose view the list of waiting names follows; null = no names
     * @return array  unnumbered, eligible (ids, oldest first), waiting (count), waiting_list
     *                [{id, name, code, missing: [list names / 'start_date']}], waiting_hidden
     */
    function projectNumberingBacklog(PDO $conn, ?int $analystId = null, int $limit = 50): array
    {
        $out = ['unnumbered' => 0, 'eligible' => [], 'waiting' => 0, 'waiting_list' => [], 'waiting_hidden' => 0];
        if (!projectNumberingReady($conn)) return $out;
        $cfg = projectNumberingConfig($conn);
        if (!$cfg['parts']) return $out;
        $rows = $conn->query("SELECT id, name, start_date, tenant_id FROM projects WHERE number IS NULL ORDER BY created_datetime, id")->fetchAll(PDO::FETCH_ASSOC);
        $out['unnumbered'] = count($rows);
        if (!$rows) return $out;
        $vals = [];
        foreach ($conn->query("SELECT v.project_id, v.list_id FROM project_number_values v JOIN projects p ON p.id = v.project_id WHERE p.number IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $vals[(int)$v['project_id']][(int)$v['list_id']] = true;
        }
        $names = [];
        foreach (projectNumberLists($conn) as $l) $names[$l['id']] = $l['name'];
        $needStart = $cfg['year'] === 'start'
            && ((bool)array_filter($cfg['parts'], fn($x) => ($x['t'] ?? '') === 'year') || $cfg['reset'] === 'yearly');
        $visible = null;
        if ($analystId !== null) {
            require_once __DIR__ . '/visibility.php';
            [$tSql, $tArgs] = allAccessibleTenantsFilter($conn, $analystId, 'p.tenant_id');
            [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p');
            $st = $conn->prepare("SELECT p.id FROM projects p WHERE p.number IS NULL" . $tSql . $vSql);
            $st->execute(array_merge($tArgs, $vArgs));
            $visible = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $missing = [];
            foreach (projectNumberFormatLists($cfg['parts']) as $lid) if (empty($vals[$id][$lid])) $missing[] = $names[$lid] ?? ('#' . $lid);
            if ($needStart && empty($r['start_date'])) $missing[] = 'start_date';
            if (!$missing) { $out['eligible'][] = $id; continue; }
            $out['waiting']++;
            if ($visible !== null && isset($visible[$id]) && count($out['waiting_list']) < $limit) {
                $out['waiting_list'][] = ['id' => $id, 'name' => $r['name'], 'code' => projectPrjCode($id), 'missing' => $missing];
            } else {
                $out['waiting_hidden']++;
            }
        }
        return $out;
    }

    /**
     * "Number existing projects" (Ed, 9 Dec 2026): gives a number, once, to every project
     * that has none yet and has every value the format needs - oldest first (created, then
     * id), each through the same locked counter claim as a new project. Projects still
     * waiting for a value are skipped and counted. A project that has a number is never
     * touched, so pressing it again numbers only the newly eligible ones.
     *
     * @return array  numbered: [id => number], waiting: count still waiting
     */
    function projectNumberExisting(PDO $conn): array
    {
        $cfg = projectNumberingConfig($conn);
        if (!$cfg['enabled']) throw new ServiceError('validation', 'invalid_field', 'Switch numbering on and save it first.');
        $backlog = projectNumberingBacklog($conn);
        $done = [];
        foreach ($backlog['eligible'] as $id) {
            $n = projectNumberIssueIfReady($conn, $id);   // null if another save numbered it meanwhile
            if ($n !== null) $done[$id] = $n;
        }
        return ['numbered' => $done, 'waiting' => $backlog['waiting']];
    }

    /**
     * Finds a project id from what a person typed: its id, its PRJ- code (always), or
     * its issued number (case-insensitive). Null when nothing matches. No scope check:
     * the caller still asks whether this person may see it.
     */
    function projectIdFromRef(PDO $conn, string $ref): ?int
    {
        $ref = trim($ref);
        if ($ref === '') return null;
        if (preg_match('/^(?:PRJ-?)?0*(\d+)$/i', $ref, $m)) return (int)$m[1];
        if (!projectNumberingReady($conn)) return null;
        $st = $conn->prepare("SELECT id FROM projects WHERE number = ?");
        $st->execute([$ref]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }
}
