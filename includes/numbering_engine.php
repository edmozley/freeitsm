<?php
/**
 * Numbering in an organisation's own format - the shared engine (7.0.0).
 *
 * Built for Projects in 6.4.0 (a supporter's request: ORG-AP-IT-2027-0001) and made
 * shared for Purchase orders (discussion #559: PO-ISS-IT-2026-0042), so both modules
 * number the same way and the rules below live in one place. Each module describes
 * itself with a PROFILE (its tables, its settings, its record table) and keeps its own
 * data: nothing moved when this was extracted, and Projects behaves exactly as before
 * (tests/project-numbering.php holds that line).
 *
 * A number is built from PARTS, joined by one separator:
 *   - FIXED TEXT the administrator types ("ORG", "PO");
 *   - LISTS the administrator defines - Department (IT, HR, OPS) - each record
 *     choosing one value from each list;
 *   - THE YEAR (the day the number is issued, or a date on the record);
 *   - THE COUNTER, padded to a number of digits;
 *   - a module's own EXTRA parts (Purchase orders: the direction, received or issued).
 * The format is stored as JSON parts, never as a typed template ("No typed config").
 *
 * THE RULES, and why (agreed 30 Nov 2026 - wiki Project-Numbering-Nesting-Accounts-Design):
 *  - ISSUED ONCE, NEVER CHANGED. A number is written when every value the format needs
 *    is there, and never rewritten - people quote these numbers on paper.
 *  - ONE COUNTER PER SCOPE AND YEAR. The counter counts within the lists ticked as its
 *    scope, so IT-2027-0001 and HR-2027-0001 can both exist. A yearly reset is part of
 *    the counter's KEY, not a stored date: next year is simply another counter, so
 *    nothing has to run at midnight on 31 December.
 *
 * TRAP: the counter is claimed with ONE statement (INSERT ... ON DUPLICATE KEY UPDATE
 *   next_value = LAST_INSERT_ID(next_value + 1)), which takes the row lock and moves the
 *   counter in the same breath. A SELECT then an UPDATE would let two records saved in the
 *   same second take the same number. rowCount() === 1 means the row was just created -
 *   the first number, which lastInsertId() cannot give (the table has no AUTO_INCREMENT).
 * TRAP: a yearly reset needs the year IN the number, or IT-0001 would be issued again next
 *   January. validate() refuses that combination, and a unique index on the record's
 *   number column is the last line of defence: a clash winds the counter on and retries.
 * TRAP: every table and column name in a profile is a constant written in code, never
 *   anything a person typed - they are put straight into SQL.
 *
 * A profile (see projectNumberingProfile() in includes/projects/numbering.php):
 *   settings     => [enabled, format, separator, scope, reset, year => setting key]
 *   defaults     => [setting key => default value]
 *   lists        => the lists table (id, name, display_order)
 *   values       => the list values table (id, list_id, code, label, display_order, is_active)
 *   chosen       => the record's chosen values table (<record_col>, list_id, value_id)
 *   record_col   => that table's record id column ('project_id')
 *   counters     => the counters table (counter_key PK, next_value)
 *   records      => the record table ('projects'), with number_col and issued_col
 *   date_col     => the record's date for "the year of ..." (null = only the issue date)
 *   extra        => [part type => ['label' => ..., 'code' => fn(PDO, array $recordRow): string]]
 *   select_extra => extra record columns the extra parts read ('direction')
 *   noun         => 'project' - for messages
 *   counter_optional => true lets the format leave the counter out (7.0.0 stage 3, PO
 *                   budgets only: BDGT-2026-SW_LIC). Then nothing is claimed, the number is
 *                   the parts alone, and one that already exists is REFUSED (a conflict),
 *                   never renumbered. Every other profile still needs its counter.
 *
 * @wiki Project-Numbering-Developer-Guide
 */

final class NumberingEngine
{
    /** The separators offered between parts - a dropdown, never typed. */
    public const SEPARATORS = ['-' => 'hyphen', '/' => 'slash', '.' => 'dot', '' => 'none'];

    private static array $ready = [];
    private static array $config = [];

    /** True once Database Verification has added the profile's tables and number column. */
    public static function ready(PDO $conn, array $pf): bool
    {
        $k = $pf['records'];
        if (isset(self::$ready[$k])) return self::$ready[$k];
        try {
            $conn->query("SELECT {$pf['number_col']} FROM {$pf['records']} LIMIT 0");
            $conn->query("SELECT 1 FROM {$pf['chosen']} LIMIT 0");
            $conn->query("SELECT 1 FROM {$pf['counters']} LIMIT 0");
            return self::$ready[$k] = true;
        } catch (Throwable $e) {
            return self::$ready[$k] = false;
        }
    }

    /**
     * The numbering settings, decoded: enabled (bool), parts (array), separator, scope
     * ('all' or int[]), reset, year. Cached per request; $fresh after a save.
     */
    public static function config(PDO $conn, array $pf, bool $fresh = false): array
    {
        $k = $pf['records'];
        if (isset(self::$config[$k]) && !$fresh) return self::$config[$k];
        $raw = $pf['defaults'];
        try {
            $keys = array_keys($raw);
            $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $v) if ($v !== null) $raw[$key] = (string)$v;
        } catch (Throwable $e) { /* before Database Verification: the defaults */ }
        $s = $pf['settings'];
        $parts = json_decode($raw[$s['format']], true);
        $scope = $raw[$s['scope']] === 'all' ? 'all' : array_values(array_map('intval', (array)json_decode($raw[$s['scope']], true)));
        return self::$config[$k] = [
            'enabled'   => $raw[$s['enabled']] === '1' && is_array($parts) && $parts,
            'parts'     => is_array($parts) ? $parts : [],
            'separator' => array_key_exists($raw[$s['separator']], self::SEPARATORS) ? $raw[$s['separator']] : '-',
            'scope'     => $scope,
            'reset'     => $raw[$s['reset']] === 'never' ? 'never' : 'yearly',
            'year'      => $raw[$s['year']] === 'start' ? 'start' : 'issued',
        ];
    }

    /** The list ids the format uses, in format order. */
    public static function formatLists(array $parts): array
    {
        $out = [];
        foreach ($parts as $p) if (($p['t'] ?? '') === 'list') $out[] = (int)$p['id'];
        return $out;
    }

    /** The list ids the counter counts within: the scope setting, kept to lists the format uses. */
    public static function scopeLists(array $cfg): array
    {
        $inFormat = self::formatLists($cfg['parts']);
        if ($cfg['scope'] === 'all') return $inFormat;
        return array_values(array_filter($inFormat, function ($id) use ($cfg) { return in_array($id, $cfg['scope'], true); }));
    }

    /**
     * Checks a format before it is saved. Returns the cleaned parts; throws
     * InvalidArgumentException with words for the person.
     *
     * @param mixed $parts  untrusted: [{t:'text',v}, {t:'list',id}, {t:'year'}, {t:'seq',digits}, {t:<extra>}]
     * @param string $reset  yearly | never - a yearly reset needs the year in the number
     */
    public static function validate(PDO $conn, array $pf, $parts, string $reset): array
    {
        if (!is_array($parts) || !$parts) throw new InvalidArgumentException('Add the parts of the number.');
        if (count($parts) > 12) throw new InvalidArgumentException('A number can have at most 12 parts.');
        $lists = array_map('intval', $conn->query("SELECT id FROM {$pf['lists']}")->fetchAll(PDO::FETCH_COLUMN));
        $extra = $pf['extra'] ?? [];
        $clean = []; $seq = 0; $year = 0; $used = []; $extraUsed = [];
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
            } elseif (isset($extra[$t])) {
                if (isset($extraUsed[$t])) throw new InvalidArgumentException('Each part can be in the number once.');
                $extraUsed[$t] = true;
                $clean[] = ['t' => $t];
            } else {
                throw new InvalidArgumentException('Unknown part in the number.');
            }
        }
        // TRAP (7.0.0 stage 3): only a profile marked counter_optional (PO budgets) may leave
        // the counter out - Projects and PO numbers must keep it, or two records would build
        // the same number.
        if ($seq > 1 || ($seq === 0 && empty($pf['counter_optional']))) throw new InvalidArgumentException('The number needs the counter, once.');
        if ($year > 1) throw new InvalidArgumentException('The year can be in the number once.');
        if ($seq === 1 && $reset === 'yearly' && $year === 0) {
            throw new InvalidArgumentException('A counter that restarts every year needs the year in the number - otherwise next year would issue the same numbers again. Add the year, or restart never.');
        }
        return $clean;
    }

    /**
     * Every list with its values, in order - for the settings screen and the record's form.
     *
     * @param bool $activeOnly  leave out switched-off values (the form), keep them (settings)
     */
    public static function lists(PDO $conn, array $pf, bool $activeOnly = false): array
    {
        try {
            $lists = $conn->query("SELECT id, name, display_order FROM {$pf['lists']} ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
            $vals = $conn->query("SELECT v.id, v.list_id, v.code, v.label, v.display_order, v.is_active,
                                         (SELECT COUNT(*) FROM {$pf['chosen']} pv WHERE pv.value_id = v.id) AS in_use
                                    FROM {$pf['values']} v ORDER BY v.display_order, v.code")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        $by = [];
        foreach ($vals as $v) {
            if ($activeOnly && !(int)$v['is_active']) continue;
            $by[(int)$v['list_id']][] = ['id' => (int)$v['id'], 'code' => $v['code'], 'label' => $v['label'],
                                          'is_active' => (bool)$v['is_active'], 'in_use' => (int)$v['in_use']];
        }
        return array_map(function ($l) use ($by) {
            return ['id' => (int)$l['id'], 'name' => $l['name'], 'values' => $by[(int)$l['id']] ?? []];
        }, $lists);
    }

    /** A record's chosen value per list: [list_id => value_id]. */
    public static function valuesFor(PDO $conn, array $pf, int $recordId): array
    {
        if (!self::ready($conn, $pf)) return [];
        $st = $conn->prepare("SELECT list_id, value_id FROM {$pf['chosen']} WHERE {$pf['record_col']} = ?");
        $st->execute([$recordId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Sets a record's list values (the dropdowns on its form). Only values of lists that
     * exist, each belonging to its list; null or '' clears one. Once the record HAS a
     * number its values are fixed - they are part of a number people have quoted.
     *
     * @param array $values  [list_id => value_id|null], untrusted
     * @return bool  true when something changed
     */
    public static function setValues(PDO $conn, array $pf, int $recordId, array $values): bool
    {
        if (!self::ready($conn, $pf) || !$values) return false;
        $st = $conn->prepare("SELECT {$pf['number_col']} FROM {$pf['records']} WHERE id = ?");
        $st->execute([$recordId]);
        if ((string)$st->fetchColumn() !== '') {
            throw new ServiceError('validation', 'invalid_field', 'This ' . $pf['noun'] . ' already has its number, so its numbering values cannot change.');
        }
        $check = $conn->prepare("SELECT list_id FROM {$pf['values']} WHERE id = ?");
        $current = self::valuesFor($conn, $pf, $recordId);
        $changed = false;
        foreach ($values as $listId => $valueId) {
            $listId = (int)$listId;
            if ($valueId === null || $valueId === '' || (int)$valueId === 0) {
                if (isset($current[$listId])) {
                    $conn->prepare("DELETE FROM {$pf['chosen']} WHERE {$pf['record_col']} = ? AND list_id = ?")->execute([$recordId, $listId]);
                    $changed = true;
                }
                continue;
            }
            $check->execute([(int)$valueId]);
            if ((int)$check->fetchColumn() !== $listId) throw new ServiceError('validation', 'invalid_field', 'That value does not belong to its list.');
            if (($current[$listId] ?? 0) === (int)$valueId) continue;
            $conn->prepare("INSERT INTO {$pf['chosen']} ({$pf['record_col']}, list_id, value_id) VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE value_id = VALUES(value_id)")->execute([$recordId, $listId, (int)$valueId]);
            $changed = true;
        }
        return $changed;
    }

    /**
     * Issues the record's number if numbering is on, it has none yet, and every value the
     * format needs is there. Returns the number issued, or null. Safe to call after any
     * save - it does nothing when there is nothing to do.
     *
     * @param ?callable $onIssued  fn(int $recordId, string $number) - e.g. a request cache
     */
    public static function issueIfReady(PDO $conn, array $pf, int $recordId, ?callable $onIssued = null): ?string
    {
        if (!self::ready($conn, $pf)) return null;
        $cfg = self::config($conn, $pf);
        if (!$cfg['enabled']) return null;
        $cols = ['id', $pf['number_col']];
        if (!empty($pf['date_col'])) $cols[] = $pf['date_col'];
        foreach ($pf['select_extra'] ?? [] as $c) $cols[] = $c;
        $st = $conn->prepare("SELECT " . implode(', ', $cols) . " FROM {$pf['records']} WHERE id = ?");
        $st->execute([$recordId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row[$pf['number_col']] !== '') return null;

        $vals = self::valuesFor($conn, $pf, $recordId);
        foreach (self::formatLists($cfg['parts']) as $listId) if (empty($vals[$listId])) return null;
        $date = !empty($pf['date_col']) ? ($row[$pf['date_col']] ?? null) : null;
        $hasYear = (bool)array_filter($cfg['parts'], function ($x) { return ($x['t'] ?? '') === 'year'; });
        if ($cfg['year'] === 'start' && ($hasYear || $cfg['reset'] === 'yearly') && empty($date)) return null;
        $year = $cfg['year'] === 'start' && !empty($date)
            ? (int)substr((string)$date, 0, 4)
            : (int)(new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('Y');

        $codes = [];
        if ($vals) {
            $in = implode(',', array_map('intval', $vals));
            foreach ($conn->query("SELECT id, code FROM {$pf['values']} WHERE id IN ($in)")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $code) $codes[(int)$id] = $code;
        }
        $extraCodes = [];
        foreach ($pf['extra'] ?? [] as $type => $def) $extraCodes[$type] = (string)($def['code'])($conn, $row);
        $key = self::counterKey($cfg, $vals, $year, $extraCodes, $pf);

        // No counter in the format (counter_optional profiles only): the parts alone, once.
        // A clash cannot be wound on - it is refused, and the record keeps no number.
        if (!array_filter($cfg['parts'], function ($x) { return ($x['t'] ?? '') === 'seq'; })) {
            $number = self::build($cfg, $vals, $codes, $year, 0, $extraCodes);
            try {
                $upd = $conn->prepare("UPDATE {$pf['records']} SET {$pf['number_col']} = ?, {$pf['issued_col']} = UTC_TIMESTAMP() WHERE id = ? AND {$pf['number_col']} IS NULL");
                $upd->execute([$number, $recordId]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '23000') throw $e;
                throw new ServiceError('conflict', 'duplicate_number', 'There is already a ' . $pf['noun'] . ' numbered ' . $number . '. Choose different values, or add the counter to the format.');
            }
            if ($upd->rowCount() !== 1) return null;
            if ($onIssued) $onIssued($recordId, $number);
            return $number;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $n = self::claim($conn, $pf, $key);
            $number = self::build($cfg, $vals, $codes, $year, $n, $extraCodes);
            try {
                $upd = $conn->prepare("UPDATE {$pf['records']} SET {$pf['number_col']} = ?, {$pf['issued_col']} = UTC_TIMESTAMP() WHERE id = ? AND {$pf['number_col']} IS NULL");
                $upd->execute([$number, $recordId]);
                if ($upd->rowCount() !== 1) return null;   // another save issued it first
                if ($onIssued) $onIssued($recordId, $number);
                return $number;
            } catch (PDOException $e) {
                // 23000: the unique index - this number exists already (a format changed
                // back, a counter wound back by hand). Take the next one.
                if ((string)$e->getCode() !== '23000') throw $e;
            }
        }
        throw new ServiceError('conflict', 'conflict', 'Could not find a free ' . $pf['noun'] . ' number. Check the numbering settings.');
    }

    /**
     * Which counter a record draws from: its values in the scope lists, its extra parts
     * when the profile counts within them, and the year when the counter restarts yearly.
     * "y2027|1=5|2=9" (Projects keeps exactly this shape, so its counters carry on).
     *
     * @param array $vals  [list_id => value_id]
     * @param array $extraCodes  [part type => code] - in the key only for extra parts the
     *                           format uses and the profile marks 'scoped'
     */
    public static function counterKey(array $cfg, array $vals, int $year, array $extraCodes = [], array $pf = []): string
    {
        $bits = [$cfg['reset'] === 'yearly' ? 'y' . $year : 'all'];
        $scope = self::scopeLists($cfg);
        sort($scope);
        foreach ($scope as $listId) $bits[] = $listId . '=' . (int)($vals[$listId] ?? 0);
        foreach ($cfg['parts'] as $p) {
            $t = $p['t'] ?? '';
            if (isset($extraCodes[$t]) && !empty($pf['extra'][$t]['scoped'])) $bits[] = $t . '=' . $extraCodes[$t];
        }
        return substr(implode('|', $bits), 0, 190);
    }

    /** Takes the next value of a counter - see the TRAP at the top of the file. */
    public static function claim(PDO $conn, array $pf, string $key): int
    {
        $st = $conn->prepare("INSERT INTO {$pf['counters']} (counter_key, next_value) VALUES (?, 1)
                              ON DUPLICATE KEY UPDATE next_value = LAST_INSERT_ID(next_value + 1)");
        $st->execute([$key]);
        return $st->rowCount() === 1 ? 1 : (int)$conn->lastInsertId();
    }

    /**
     * The number from its parts. The counter's digits are a floor, never a cut: an
     * install that outgrows 9999 just gets 10000.
     *
     * @param array $codes  [value_id => code]
     * @param array $extraCodes  [part type => code]
     */
    public static function build(array $cfg, array $vals, array $codes, int $year, int $n, array $extraCodes = []): string
    {
        $out = [];
        foreach ($cfg['parts'] as $p) {
            $t = $p['t'] ?? '';
            switch ($t) {
                case 'text': $out[] = (string)$p['v']; break;
                case 'list': $out[] = (string)($codes[(int)($vals[(int)$p['id']] ?? 0)] ?? ''); break;
                case 'year': $out[] = (string)$year; break;
                case 'seq':  $out[] = str_pad((string)$n, (int)$p['digits'], '0', STR_PAD_LEFT); break;
                default:     if (isset($extraCodes[$t])) $out[] = (string)$extraCodes[$t];
            }
        }
        return implode($cfg['separator'], $out);
    }

    /**
     * An example of the format, for the settings screen: the first value of each list,
     * this year, 1, and each extra part's example code.
     */
    public static function example(PDO $conn, array $pf, array $cfg): string
    {
        if (!$cfg['parts']) return '';
        $vals = []; $codes = [];
        foreach (self::lists($conn, $pf, true) as $l) {
            if (!$l['values']) continue;
            $vals[$l['id']] = $l['values'][0]['id'];
            $codes[$l['values'][0]['id']] = $l['values'][0]['code'];
        }
        $extraCodes = [];
        foreach ($pf['extra'] ?? [] as $type => $def) $extraCodes[$type] = (string)($def['example'] ?? '');
        return self::build($cfg, $vals, $codes, (int)date('Y'), 1, $extraCodes);
    }
}
