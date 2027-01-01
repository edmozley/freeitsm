<?php
/**
 * CalendarService — the single home for the calendar module's write rules
 * (events, shared by the UI + REST API; plus the UI-only categories).
 *
 * Shared by the UI endpoints (api/calendar/*.php) and the REST API
 * (api/v1/resources/calendar.php). Each caller passes an ActorContext and
 * canonical input; this layer validates + writes and returns the affected id
 * (plus a created flag) or throws ServiceError. It never emits HTTP.
 *
 * ⚠️ Datetime semantics — DELIBERATELY naive server-local (unlike the rest of
 * the app, which stores UTC). The calendar stores exactly what the browser
 * sends, and the ICS feed reads it in the server timezone. So this service
 * does NOT stamp/convert UTC — it validates "YYYY-MM-DD HH:MM:SS" naive values
 * and REJECTS Z/offset designators, keeping the UI and API on one model.
 *
 * 🛡️ Generated events (source = 'asset_warranty' etc.) belong to their sync;
 * updates/deletes on them are refused (409) and the write is further guarded
 * with `WHERE source IS NULL`.
 *
 * Canonical event input keys are the API's: title, description, category_id,
 * start_at, end_at, all_day, location, contract_id. The UI adapters map their
 * start_datetime/end_datetime to start_at/end_at.
 */

require_once __DIR__ . '/../service_context.php';
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';

class CalendarService
{
    /**
     * " AND ..." keeping calendar events (alias $e) whose contract the reader may see - an
     * event with no contract always shows. EVERY reader of calendar_events uses this: the
     * Calendar page (get_events / get_event), the subscription feed, the REST API, the AI.
     *
     * TRAP: a contract's events carry its name, dates and notes. Only the AI's reader had
     * this rule; the page, the feed and the REST API showed every contract's events to
     * anybody with Calendar, whatever company the contract belongs to.
     *
     * @param array $reader ['analyst_id' => int, 'company_scope' => ?int[]] (a REST key's scope)
     */
    public static function contractClause(PDO $conn, array $reader, string $e = 'e'): array
    {
        require_once __DIR__ . '/contracts.php';
        // Contracts -> Settings -> "Only people with Contracts see contract events on the
        // calendar" (contracts_calendar_contracts_only, off = anyone with Calendar, as before).
        // The system actor (0 - workflows) is not a person and keeps seeing them.
        $aid = (int)($reader['analyst_id'] ?? 0);
        if ($aid > 0 && self::contractEventsForContractsOnly($conn) && !analystCanAccessModule($conn, $aid, 'contracts')) {
            return [" AND $e.contract_id IS NULL", []];
        }
        [$kSql, $kArgs] = ContractsService::readerScopeSql($conn, $reader, 'kc');
        return [" AND ($e.contract_id IS NULL OR EXISTS (SELECT 1 FROM contracts kc WHERE kc.id = $e.contract_id$kSql))", $kArgs];
    }

    /** Contracts -> Settings: contract events only for people with the Contracts module? (default no) */
    public static function contractEventsForContractsOnly(PDO $conn): bool
    {
        try {
            $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_calendar_contracts_only'");
            $st->execute();
            return $st->fetchColumn() === '1';
        } catch (Throwable $e) { return false; }
    }

    /** Not found, as for a missing event, when the event's contract is not the caller's to see. */
    private static function guardReadable(PDO $conn, ActorContext $ctx, int $id): void
    {
        [$kSql, $kArgs] = self::contractClause($conn, ['analyst_id' => $ctx->actorId, 'company_scope' => $ctx->companyScope]);
        $st = $conn->prepare("SELECT 1 FROM calendar_events e WHERE e.id = ?" . $kSql);
        $st->execute(array_merge([$id], $kArgs));
        if (!$st->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Calendar event not found.');
    }

    // ======================================================================
    //  Events (UI + API)
    // ======================================================================

    /**
     * Create (no id) or update (id present) an event. Returns ['id','created'].
     *
     * @param array $in  id (absent = new), title, description, category_id, start_at, end_at, all_day, location, contract_id
     */
    public static function saveEvent(PDO $conn, ActorContext $ctx, array $in): array
    {
        if (!empty($in['id'])) {
            $id      = (int)$in['id'];
            $current = self::loadEventRow($conn, $id);       // 404 if gone
            self::guardReadable($conn, $ctx, $id);           // 404 if its contract is not the caller's to see
            self::guardGenerated($current);                  // 409 on generated rows
            if (!array_diff_key($in, ['id' => true])) {
                throw new ServiceError('validation', 'missing_field', 'No fields to update.');
            }
            $f = self::collectEventFields($conn, $in, $current, $ctx);
            if ($f['title'] === '') {
                throw new ServiceError('validation', 'invalid_field', "'title' cannot be empty.");
            }
            if ($f['start'] === null) {
                throw new ServiceError('validation', 'invalid_field', "'start_at' cannot be cleared.");
            }
            if (!array_key_exists('all_day', $in)) {
                $f['all_day'] = (int)$current['all_day'];
            }
            // WHERE source IS NULL: belt-and-braces against a sync racing us.
            $conn->prepare(
                "UPDATE calendar_events SET title=?, description=?, category_id=?, start_datetime=?,
                    end_datetime=?, all_day=?, location=?, contract_id=?, updated_at=UTC_TIMESTAMP()
                 WHERE id=? AND source IS NULL"
            )->execute([
                $f['title'], $f['description'], $f['category_id'], $f['start'],
                $f['end'] ?? $f['start'], $f['all_day'], $f['location'], $f['contract_id'],
                $id,
            ]);
            WorkflowEngine::dispatch('calendar_event.updated', ['calendar_event' => ['id' => $id, 'title' => $f['title'], 'category_id' => $f['category_id']]]);
            return ['id' => $id, 'created' => false];
        }

        $f = self::collectEventFields($conn, $in, [], $ctx);
        if ($f['title'] === '') {
            throw new ServiceError('validation', 'missing_field', "'title' is required.");
        }
        if ($f['start'] === null) {
            throw new ServiceError('validation', 'missing_field', "'start_at' is required.");
        }
        // Consumers can never set source — new events are always manual.
        $conn->prepare(
            "INSERT INTO calendar_events (title, description, category_id, start_datetime,
                end_datetime, all_day, location, contract_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $f['title'], $f['description'], $f['category_id'], $f['start'],
            $f['end'] ?? $f['start'], $f['all_day'], $f['location'], $f['contract_id'],
            $ctx->actorId,
        ]);
        $newId = (int)$conn->lastInsertId();
        WorkflowEngine::dispatch('calendar_event.created', ['calendar_event' => ['id' => $newId, 'title' => $f['title'], 'category_id' => $f['category_id']]]);
        return ['id' => $newId, 'created' => true];
    }

    /**
     * Delete an event. 404 if missing, 409 if generated. Returns the id.
     *
     * @param int $id  the calendar_events row to delete
     */
    public static function deleteEvent(PDO $conn, ActorContext $ctx, int $id): int
    {
        $current = self::loadEventRow($conn, $id);
        self::guardReadable($conn, $ctx, $id);
        self::guardGenerated($current);
        $conn->prepare("DELETE FROM calendar_events WHERE id = ? AND source IS NULL")->execute([$id]);
        WorkflowEngine::dispatch('calendar_event.deleted', ['calendar_event' => ['id' => $id, 'title' => $current['title'] ?? null, 'category_id' => isset($current['category_id']) ? (int)$current['category_id'] : null]]);
        return $id;
    }

    // ======================================================================
    //  Categories (UI-only — no API twin; behaviour preserved verbatim)
    // ======================================================================

    /**
     * Create (no id) or update (id present) a category. Returns ['id','created'].
     *
     * @param array $in  id (absent = new), name, color (#rrggbb, default #ef6c00), description, is_active
     */
    public static function saveCategory(PDO $conn, ActorContext $ctx, array $in): array
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new ServiceError('validation', 'missing_field', 'Category name is required');
        }
        $color = trim((string)($in['color'] ?? '#ef6c00'));
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            throw new ServiceError('validation', 'invalid_field', 'Invalid color format');
        }
        $description = trim((string)($in['description'] ?? ''));
        $isActive = isset($in['is_active']) ? (int)(bool)$in['is_active'] : 1;

        if (!empty($in['id'])) {
            $id = (int)$in['id'];
            $conn->prepare(
                "UPDATE calendar_categories SET name = ?, color = ?, description = ?, is_active = ?, updated_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            )->execute([$name, $color, $description, $isActive, $id]);
            WorkflowEngine::emitCrud('calendar_category', 'updated', $id, $name);
            return ['id' => $id, 'created' => false];
        }
        $conn->prepare(
            "INSERT INTO calendar_categories (name, color, description, is_active) VALUES (?, ?, ?, ?)"
        )->execute([$name, $color, $description, $isActive]);
        $newId = (int)$conn->lastInsertId();
        WorkflowEngine::emitCrud('calendar_category', 'created', $newId, $name);
        return ['id' => $newId, 'created' => true];
    }

    /**
     * Delete a category — refused (409) while events still use it. Returns the id.
     *
     * @param int $id  the calendar_categories row to delete
     */
    public static function deleteCategory(PDO $conn, ActorContext $ctx, int $id): int
    {
        if ($id <= 0) {
            throw new ServiceError('validation', 'missing_field', 'Category ID is required');
        }
        $chk = $conn->prepare("SELECT COUNT(*) FROM calendar_events WHERE category_id = ?");
        $chk->execute([$id]);
        $count = (int)$chk->fetchColumn();
        if ($count > 0) {
            throw new ServiceError('conflict', 'conflict', "Cannot delete category: {$count} event(s) are using it. Please reassign or delete those events first.");
        }
        $name = $conn->query("SELECT name FROM calendar_categories WHERE id = " . (int)$id)->fetchColumn() ?: null;
        $del = $conn->prepare("DELETE FROM calendar_categories WHERE id = ?");
        $del->execute([$id]);
        if ($del->rowCount() === 0) {
            throw new ServiceError('not_found', 'not_found', 'Category not found');
        }
        WorkflowEngine::emitCrud('calendar_category', 'deleted', $id, $name);
        return $id;
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Loads one calendar event; throws not found when it does not exist.
     *
     * @param int $id  the calendar_events row to load
     */
    private static function loadEventRow(PDO $conn, int $id): array
    {
        $stmt = $conn->prepare("SELECT * FROM calendar_events WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Event not found.');
        }
        return $row;
    }

    /**
     * Generated rows belong to their sync — never edited/deleted through here.
     *
     * @param array $event  the calendar_events row; a non-empty source means a sync made it
     */
    private static function guardGenerated(array $event): void
    {
        if ($event['source'] !== null && $event['source'] !== '') {
            throw new ServiceError('conflict', 'conflict', "This event is generated by the '{$event['source']}' sync and is read-only — it would be recreated on the next sync anyway.");
        }
    }

    /**
     * Collect + validate the writable event fields (mirrors the API resource's
     * apiCalendarEventFields). On update, absent keys fall back to the current
     * row. Datetimes are naive server-local (Z/offset rejected).
     *
     * @param array $in  the request fields; only keys present are taken from here
     * @param array $current  the stored event row on update, for absent keys; [] on create
     */
    private static function collectEventFields(PDO $conn, array $in, array $current = [], ?ActorContext $ctx = null): array
    {
        $get = function (string $key, $default = null) use ($in, $current) {
            return array_key_exists($key, $in) ? $in[$key] : ($current[$key] ?? $default);
        };
        $f = [];
        $f['title']       = trim((string)$get('title', ''));
        $f['description'] = ($v = trim((string)($get('description') ?? ''))) !== '' ? $v : null;
        $f['location']    = ($v = trim((string)($get('location') ?? ''))) !== '' ? $v : null;
        $f['all_day']     = $get('all_day', 0) ? 1 : 0;

        $f['start'] = array_key_exists('start_at', $in)
            ? self::parseNaiveDatetime($in['start_at'], 'start_at')
            : ($current['start_datetime'] ?? null);
        $f['end'] = array_key_exists('end_at', $in)
            ? self::parseNaiveDatetime($in['end_at'], 'end_at')
            : ($current['end_datetime'] ?? null);
        if ($f['start'] !== null && $f['end'] !== null && $f['end'] < $f['start']) {
            throw new ServiceError('validation', 'invalid_field', "'end_at' cannot be before 'start_at'.");
        }

        // Friendly validation the raw UI left to FK errors.
        $f['category_id'] = null;
        $catRaw = $get('category_id');
        if ($catRaw !== null && $catRaw !== '') {
            $f['category_id'] = (int)$catRaw;
            $c = $conn->prepare("SELECT id FROM calendar_categories WHERE id = ?");
            $c->execute([$f['category_id']]);
            if (!$c->fetchColumn()) {
                throw new ServiceError('validation', 'invalid_field', "Unknown category id: {$f['category_id']}");
            }
        }
        $f['contract_id'] = null;
        $conRaw = $get('contract_id');
        if ($conRaw !== null && $conRaw !== '') {
            $f['contract_id'] = (int)$conRaw;
            try {
                require_once __DIR__ . '/../contract_party.php';
                [$kVis, $kArgs] = contractVisibilitySqlForScope($conn, $ctx ? $ctx->companyScope : null, 'k');   // #153
                $c = $conn->prepare("SELECT k.id FROM contracts k WHERE k.id = ?$kVis");
                $c->execute(array_merge([$f['contract_id']], $kArgs));
                if (!$c->fetchColumn()) {
                    throw new ServiceError('validation', 'invalid_field', "Unknown contract id: {$f['contract_id']}");
                }
            } catch (PDOException) {
                throw new ServiceError('validation', 'invalid_field', 'Contract links are not available on this install.');
            }
        }
        return $f;
    }

    /**
     * Parse a NAIVE local datetime ("YYYY-MM-DD HH:MM[:SS]", T separator OK,
     * date-only OK). Throws on timezone designators — naive-local by design.
     * (Throwing twin of the resource's apiParseNaiveDatetime.)
     *
     * @param mixed $value  the date or date-time from the request, server-local with no zone; null or '' gives null
     * @param string $field  the request field name, used in the error message
     */
    private static function parseNaiveDatetime($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = trim((string)$value);
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $v)) {
            throw new ServiceError('validation', 'invalid_field', "'{$field}' must be a naive local datetime (no Z/offset) — the calendar stores server-local times, matching the UI.");
        }
        $v = str_replace('T', ' ', $v);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $v .= ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v)) {
            $v .= ':00';
        }
        $dt = DateTime::createFromFormat('Y-m-d H:i:s', $v);
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $v) {
            throw new ServiceError('validation', 'invalid_field', "'{$field}' must be 'YYYY-MM-DD HH:MM:SS' (naive local time).");
        }
        return $v;
    }

    // ------------------------------------------------------------------
    //  Reads for the AI tools (MCP expansion Wave 2 - whats_on).
    // ------------------------------------------------------------------

    /**
     * Events on the days [$from, $from + $days), as the Calendar page draws them, soonest first.
     * The calendar is install-wide, with one exception: an event linked to a contract the
     * reader may not see is left out (contract_party.php's rule, through
     * ContractsService::readerScopeSql()) - its title usually names the contract.
     *
     * TRAP: an all-day event with no end date is ONE day (as on the Calendar page and
     * Watchtower), not "still going" - read as open-ended, a one-off from March shows every day.
     * Times are stored naive (as the browser entered them), so $from is the PHP-local date.
     *
     * @param array  $reader ['analyst_id' => int, 'company_scope' => ?int[]]
     * @param string $from   'YYYY-MM-DD'
     * @param int    $days   1-31
     * @return array rows: id, title, start_datetime, end_datetime, all_day (bool), location, category
     */
    public static function eventsFor(PDO $conn, array $reader, string $from, int $days = 1): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d');
        $days = max(1, min(31, $days));
        $to = date('Y-m-d', strtotime("$from +$days days"));
        [$kSql, $kArgs] = self::contractClause($conn, $reader, 'e');
        $st = $conn->prepare("SELECT e.id, e.title, e.start_datetime, e.end_datetime, e.all_day, e.location, c.name AS category
                                FROM calendar_events e LEFT JOIN calendar_categories c ON c.id = e.category_id
                               WHERE e.start_datetime < ?
                                 AND ((e.all_day = 1 AND DATE(COALESCE(e.end_datetime, e.start_datetime)) >= ?)
                                   OR (e.all_day = 0 AND COALESCE(e.end_datetime, e.start_datetime) >= ?))
                                 $kSql
                            ORDER BY DATE(e.start_datetime), e.all_day DESC, e.start_datetime, e.id LIMIT 100");
        $st->execute(array_merge([$to . ' 00:00:00', $from, $from . ' 00:00:00'], $kArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['all_day'] = (bool)$r['all_day'];
        return $rows;
    }
}
