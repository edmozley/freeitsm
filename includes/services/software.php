<?php
/**
 * SoftwareService — the single home for the software module's write rules.
 *
 * Only the LICENCE writes are duplicated between the UI (api/software/
 * save_licence.php, delete_licence.php) and the REST API (api/v1/resources/
 * software.php); the inventory is agent-owned/read-only and the dashboard-widget
 * + legacy-apikey endpoints are UI-only with no API twin, so they keep their own
 * code (nothing to de-duplicate there). This service therefore covers licences.
 *
 * Each caller passes an ActorContext + canonical input; this layer validates,
 * writes, and returns the affected id (plus a created flag for the save adapter)
 * or throws ServiceError. It never emits HTTP.
 *
 * Canonical behaviour = the API resource's (see docs/design/service-layer.md):
 * the target app must exist (422, not a raw FK 500), quantity/cost/dates are
 * validated (422, not silently coerced), empty optional strings normalise to
 * null, and missing currency/status fall back to GBP/Active. created_by is
 * stamped on insert and never touched on update. created_at/updated_at keep the
 * table defaults on insert; updated_at is stamped UTC on update.
 *
 * Input keys are canonical snake_case (app_id, licence_type, licence_term, licence_key,
 * quantity, renewal_date, notice_period_days, portal_url, cost, currency,
 * purchase_date, vendor_contact, notes, status). The UI already sends these.
 *
 * Two questions about a licence, kept apart (5.11.0):
 *   licence_type  how it is COUNTED - Per User, Per Device, Site, Concurrent, Other
 *   licence_term  how long it LASTS - subscription, perpetual, perpetual_maintenance
 * A Microsoft volume licence is per device AND perpetual, which one list could not say.
 * Before 5.11.0 "Subscription" was one of the types; sent that way it is still taken as
 * the term (legacyTerm()), and migrateLegacyTerms() moves stored rows across.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../money.php';   // GH #189: currencies are checked against the registry
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
require_once __DIR__ . '/../software_licence_calendar.php';   // renewals -> the calendar (#1551)

class SoftwareService
{
    /** licence_term values. perpetual_maintenance = owned, with support / upgrades (e.g. Software Assurance) renewing. */
    public const TERMS = ['subscription', 'perpetual', 'perpetual_maintenance'];

    /** Whether software_licences.licence_term exists yet (Database Verification adds it). Cached per process. */
    public static function termReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { $conn->query("SELECT licence_term FROM software_licences LIMIT 0"); $ready = true; }
            catch (PDOException $e) { $ready = false; }
        }
        return $ready;
    }

    /**
     * The term a pre-5.11.0 licence TYPE meant, or null. "Subscription" was one of the
     * types; "Perpetual" was typed in by hand on some installs (and in the demo data).
     *
     * @param string $type  a licence_type as stored or sent
     */
    public static function legacyTerm(string $type): ?string
    {
        $t = strtolower(trim($type));
        return $t === 'subscription' ? 'subscription' : ($t === 'perpetual' ? 'perpetual' : null);
    }

    /**
     * One-time move of the old types into licence_term (Database Verification runs it;
     * safe to run again - it only touches rows with no term yet). The counted-by is not
     * known for these, so it is left empty and the licence screen shows "Not set" until
     * somebody picks one. A "Perpetual" with a renewal date was paying for maintenance.
     * Returns the number of licences moved.
     */
    public static function migrateLegacyTerms(PDO $conn): int
    {
        try { $conn->query("SELECT licence_term FROM software_licences LIMIT 0"); }   // not cached: the column may have just been added
        catch (PDOException $e) { return 0; }
        return (int)$conn->exec(
            "UPDATE software_licences
                SET licence_term = CASE WHEN LOWER(TRIM(licence_type)) = 'subscription' THEN 'subscription'
                                        WHEN renewal_date IS NULL THEN 'perpetual'
                                        ELSE 'perpetual_maintenance' END,
                    licence_type = ''
              WHERE licence_term IS NULL AND LOWER(TRIM(licence_type)) IN ('subscription', 'perpetual')"
        );
    }

    /**
     * Create (no id) or update (id present) a licence.
     * Returns ['id' => int, 'created' => bool].
     *
     * @param array $in  id (a licence to change; absent creates one), app_id, licence_type, licence_key, quantity, renewal_date,
     *     notice_period_days, portal_url, cost, currency, purchase_date, vendor_contact, notes, status
     */
    public static function saveLicence(PDO $conn, ActorContext $ctx, array $in): array
    {
        if (!empty($in['id'])) {
            $id      = (int)$in['id'];
            $current = self::loadLicenceRow($conn, $id);            // 404 if gone (before empty-body, as the API did)
            if (!array_diff_key($in, ['id' => true])) {
                throw new ServiceError('validation', 'missing_field', 'No fields to update.');
            }
            $f = self::collectFields($conn, $in, $current);
            $termSet = self::termReady($conn) ? ', licence_term=?' : '';
            // GH #577: the contract, only when sent (left out = keep), and only one the saver can see.
            $contractSet = '';
            $contractArg = [];
            if (array_key_exists('contract_id', $in) && self::contractLinkReady($conn)) {
                $contractSet = ', contract_id=?';
                $contractArg = [self::checkContract($conn, $ctx, $in['contract_id'])];
            }
            // created_by is never touched on update — save_licence.php parity.
            $conn->prepare(
                "UPDATE software_licences SET app_id=?, licence_type=?, licence_key=?, quantity=?,
                    renewal_date=?, notice_period_days=?, portal_url=?, cost=?, currency=?,
                    purchase_date=?, vendor_contact=?, notes=?, status=?{$termSet}{$contractSet}, updated_at=UTC_TIMESTAMP()
                 WHERE id=?"
            )->execute(array_merge([
                $f['app_id'], $f['licence_type'], $f['licence_key'], $f['quantity'], $f['renewal_date'],
                $f['notice_period_days'], $f['portal_url'], $f['cost'], $f['currency'], $f['purchase_date'],
                $f['vendor_contact'], $f['notes'], $f['status'],
            ], $termSet ? [$f['licence_term']] : [], $contractArg, [$id]));
            WorkflowEngine::emitCrud('software_licence', 'updated', $id, $f['licence_type']);
            self::resyncRenewalCalendar($conn);
            return ['id' => $id, 'created' => false];
        }

        $f = self::collectFields($conn, $in);
        $termOn = self::termReady($conn);
        $contractOn = self::contractLinkReady($conn);   // GH #577
        $contractId = $contractOn ? self::checkContract($conn, $ctx, $in['contract_id'] ?? null) : null;
        $conn->prepare(
            "INSERT INTO software_licences
                (app_id, licence_type, licence_key, quantity, renewal_date,
                 notice_period_days, portal_url, cost, currency, purchase_date,
                 vendor_contact, notes, status, created_by" . ($termOn ? ', licence_term' : '') . ($contractOn ? ', contract_id' : '') . ")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($termOn ? ', ?' : '') . ($contractOn ? ', ?' : '') . ")"
        )->execute(array_merge([
            $f['app_id'], $f['licence_type'], $f['licence_key'], $f['quantity'], $f['renewal_date'],
            $f['notice_period_days'], $f['portal_url'], $f['cost'], $f['currency'], $f['purchase_date'],
            $f['vendor_contact'], $f['notes'], $f['status'], $ctx->actorId,
        ], $termOn ? [$f['licence_term']] : [], $contractOn ? [$contractId] : []));
        $newId = (int)$conn->lastInsertId();
        WorkflowEngine::emitCrud('software_licence', 'created', $newId, $f['licence_type']);
        self::resyncRenewalCalendar($conn);
        return ['id' => $newId, 'created' => true];
    }

    /**
     * Delete a licence (leaf table). Returns the id. 404 if it does not exist.
     *
     * @param int $id  the licence (software_licences.id) to delete
     */
    public static function deleteLicence(PDO $conn, ActorContext $ctx, int $id): int
    {
        $row = self::loadLicenceRow($conn, $id);
        $conn->prepare("DELETE FROM software_licences WHERE id = ?")->execute([$id]);
        WorkflowEngine::emitCrud('software_licence', 'deleted', $id, $row['licence_type'] ?? null);
        self::resyncRenewalCalendar($conn);
        return $id;
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Push renewal dates back into the calendar after any licence write (#1551).
     *
     * ⚠️ NEVER ALLOWED TO FAIL THE WRITE. The licence is the record; its calendar
     * entries are a convenience derived from it. A calendar table that is missing,
     * mid-migration or momentarily locked must not turn "save this licence" into
     * an error — the licence is already committed by the time this runs, so
     * throwing here would report a failure for something that succeeded.
     *
     * A cheap full resync, exactly as the asset warranty generator does it:
     * licence edits are rare and the event set is small, and regenerating the lot
     * is the only version with no drift in it.
     */
    private static function resyncRenewalCalendar(PDO $conn): void
    {
        try {
            if (function_exists('syncSoftwareLicenceCalendar')) {
                syncSoftwareLicenceCalendar($conn);
            }
        } catch (Throwable $e) {
            error_log('Software renewal calendar sync failed: ' . $e->getMessage());
        }
    }

    /**
     * Load a licence row for update/delete, or throw 404.
     *
     * @param int $id  the licence (software_licences.id) to load
     */
    private static function loadLicenceRow(PDO $conn, int $id): array
    {
        $stmt = $conn->prepare("SELECT * FROM software_licences WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Licence not found.');
        }
        return $row;
    }

    /**
     * Collect + validate the writable licence fields (mirrors the API resource's
     * apiSoftwareLicenceFields coercions). On update, absent keys fall back to
     * the current row; on create they fall back to the column default.
     *
     * @param array $in  the licence fields as sent (see saveLicence())
     * @param array $current  the stored row when updating, so absent keys keep their value; empty when creating
     */
    private static function collectFields(PDO $conn, array $in, array $current = []): array
    {
        $get = function (string $key, $default = null) use ($in, $current) {
            return array_key_exists($key, $in) ? $in[$key] : ($current[$key] ?? $default);
        };

        $f = [];
        $f['app_id'] = (int)($get('app_id') ?? 0);
        if ($f['app_id'] <= 0) {
            throw new ServiceError('validation', 'missing_field', "'app_id' is required.");
        }
        $appCheck = $conn->prepare("SELECT id FROM software_inventory_apps WHERE id = ?");
        $appCheck->execute([$f['app_id']]);
        if (!$appCheck->fetchColumn()) {
            throw new ServiceError('validation', 'invalid_field', "Unknown app id: {$f['app_id']}");
        }
        $f['licence_type'] = trim((string)($get('licence_type') ?? ''));
        $term = $get('licence_term');
        $term = $term === null ? '' : strtolower(trim((string)$term));
        if ($term !== '' && !in_array($term, self::TERMS, true)) {
            throw new ServiceError('validation', 'invalid_field', "'licence_term' must be one of: " . implode(', ', self::TERMS) . '.');
        }
        // Before 5.11.0 "Subscription" was a type. Sent that way it is the term, and the
        // counted-by is unknown - unless a term was sent as well, which wins.
        if (($legacy = self::legacyTerm($f['licence_type'])) !== null) {
            if ($term === '') $term = $legacy;
            $f['licence_type'] = '';
        }
        if ($f['licence_type'] === '' && $term === '') {
            throw new ServiceError('validation', 'missing_field', "'licence_type' (how it is counted) or 'licence_term' is required.");
        }
        $f['licence_term'] = $term !== '' ? $term : null;

        $f['licence_key'] = ($v = trim((string)($get('licence_key') ?? ''))) !== '' ? $v : null;
        $f['quantity'] = null;
        if ($get('quantity') !== null && $get('quantity') !== '') {
            if (!is_numeric($get('quantity')) || (int)$get('quantity') < 0) {
                throw new ServiceError('validation', 'invalid_field', "'quantity' must be a non-negative integer.");
            }
            $f['quantity'] = (int)$get('quantity');
        }
        $f['renewal_date']  = self::parseDateOnly($get('renewal_date'), 'renewal_date');
        $f['purchase_date'] = self::parseDateOnly($get('purchase_date'), 'purchase_date');
        $f['notice_period_days'] = null;
        if ($get('notice_period_days') !== null && $get('notice_period_days') !== '') {
            $f['notice_period_days'] = max(0, (int)$get('notice_period_days'));
        }
        // A perpetual licence never renews, so it has no renewal date or notice period to
        // warn about (Watchtower, the calendar). With maintenance, the date is the
        // maintenance renewal. A legacy "Perpetual" type sent with a date meant that.
        if ($f['licence_term'] === 'perpetual' && $f['renewal_date'] !== null && self::legacyTerm((string)($in['licence_type'] ?? '')) === 'perpetual'
            && !array_key_exists('licence_term', $in)) {
            $f['licence_term'] = 'perpetual_maintenance';
        }
        if ($f['licence_term'] === 'perpetual') {
            $f['renewal_date'] = null;
            $f['notice_period_days'] = null;
        }
        $f['portal_url'] = ($v = trim((string)($get('portal_url') ?? ''))) !== '' ? $v : null;
        $f['cost'] = null;
        if ($get('cost') !== null && $get('cost') !== '') {
            if (!is_numeric($get('cost'))) {
                throw new ServiceError('validation', 'invalid_field', "'cost' must be a number.");
            }
            $f['cost'] = (string)round((float)$get('cost'), 2);
        }
        // A recognised currency (GH #189); blank means the install's default (System -> Currencies).
        $f['currency'] = moneyServiceCurrency($get('currency')) ?? Money::defaultCurrency();
        $f['vendor_contact'] = ($v = trim((string)($get('vendor_contact') ?? ''))) !== '' ? $v : null;
        $f['notes']  = ($v = trim((string)($get('notes') ?? ''))) !== '' ? $v : null;
        $f['status'] = trim((string)($get('status') ?? '')) ?: 'Active';

        return $f;
    }

    /** GH #577: has Database Verification added software_licences.contract_id yet? */
    public static function contractLinkReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { $conn->query("SELECT contract_id FROM software_licences LIMIT 0"); return $ok = true; }
        catch (Throwable $e) { return $ok = false; }
    }

    /**
     * GH #577: the contract a licence is linked to - null for none, otherwise one the person
     * saving can see. Software has no company of its own, so the contract's visibility to
     * the saver is the rule (as Domains does for its contract, without the company match).
     *
     * @param mixed $value  the contract id as sent; null, '' or 0 clears the link
     */
    private static function checkContract(PDO $conn, ActorContext $ctx, $value): ?int
    {
        if ($value === null || $value === '' || (int)$value <= 0) return null;
        $id = (int)$value;
        require_once __DIR__ . '/../contract_party.php';
        [$vis, $args] = contractVisibilitySqlForScope($conn, $ctx->companyScope, 'k');
        $st = $conn->prepare("SELECT 1 FROM contracts k WHERE k.id = ?$vis");
        $st->execute(array_merge([$id], $args));
        if (!$st->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Unknown contract id: ' . $id);
        return $id;
    }

    /**
     * Validate an optional YYYY-MM-DD date (throwing version of apiParseDateOnly).
     *
     * @param mixed $value  the date as sent (YYYY-MM-DD); null or '' gives null
     * @param string $field  the field name, used in the error message
     */
    private static function parseDateOnly($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('Y-m-d', (string)$value);
        if (!$d || $d->format('Y-m-d') !== (string)$value) {
            throw new ServiceError('validation', 'invalid_field', "'{$field}' must be a date in YYYY-MM-DD format.");
        }
        return (string)$value;
    }
}
