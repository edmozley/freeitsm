<?php
/**
 * AssetTagsService — the ONE place an asset tag is generated, checked or
 * changed (PR #164, built on Sandy's original).
 *
 * An asset tag is the human number printed on a label: "AST-00042". It is not
 * the asset's identity — the opaque QR token is (see includes/asset_labels.php
 * and the QR labels developer guide) — so a tag may be edited, with history,
 * and a printed label still scans to the right asset.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE SHAPE IS TICKET NUMBERING'S, ON PURPOSE
 *
 * A tag is described by ONE format string with tokens, exactly as a ticket
 * number is (includes/ticket_numbering.php): `AST-{#####}`, `{COMPANY}-LT-{####}`,
 * `IT{YY}-{######}`. The renderer IS TicketNumbering::render(), so the tokens,
 * the "{###} is a minimum width, never a limit" rule and {COMPANY}'s code all
 * behave identically in both places, and an administrator who has set up one
 * recognises the other.
 *
 * The counter is claimed the same way too — one atomic upsert, LAST_INSERT_ID,
 * no read-then-write — and a counter that has fallen behind the tags already in
 * use is jumped forward with a doubling stride rather than crawled one number at
 * a time. Called inside the asset's own transaction, the claim rolls back with a
 * failed asset, so a failed create never burns a number (Sandy's requirement,
 * kept).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * ONE LOCK FOR EVERY WRITE OF A TAG
 *
 * Uniqueness is per company and checked in code, because a UNIQUE
 * (tenant_id, asset_tag) index cannot hold for the Default company (MySQL treats
 * NULLs as distinct — see assetTagAvailable()). A check-then-write needs
 * serialising, so every path that writes a tag — typed in on create, generated,
 * or changed later on the asset page — runs inside withLock(), a MySQL named
 * lock per company. Two paths with two different locks would let a typed
 * AST-00005 and a generated AST-00005 both through.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../tenant_settings.php';
require_once __DIR__ . '/../asset_labels.php';
require_once __DIR__ . '/../ticket_numbering.php';

class AssetTagsService
{
    /**
     * Every setting, with the default that reproduces today's behaviour: off,
     * so an upgrade changes nothing until somebody switches it on. Enabled,
     * format and start may be set per company; scope is install-wide.
     */
    const DEFAULTS = [
        'asset_tag_autogen_enabled' => '0',
        'asset_tag_format'          => 'AST-{#####}',
        'asset_tag_start'           => '1',
        // per_company: each company counts on its own (tags are unique per
        // company anyway). global: one run of numbers across the install.
        // per_type (discussion #521): each asset type CODE counts on its own, per
        // company - so PC00001 and SVR00001 can both exist, and two types sharing a
        // code (Laptop and Desktop both "PC") share one run of numbers.
        'asset_tag_scope'           => 'per_company',
        // never (today's) | yearly - a yearly restart is simply a different counter
        // each year (the year is part of the counter's key, as ticket numbering does).
        'asset_tag_reset'           => 'never',
    ];

    /** Tokens a tag format may use. {TYPE} is the asset type's tag code (discussion #521). */
    const TOKENS = ['{#}', '{YYYY}', '{YY}', '{MM}', '{DD}', '{COMPANY}', '{TYPE}'];

    /** @var array|null test / preview override, bypassing the stored settings */
    private static $override = null;

    /**
     * Run with a specific configuration — used by the tests.
     *
     * @param ?array $settings  setting keys (as DEFAULTS) to use instead of the stored ones; null goes back to the stored ones
     */
    public static function withSettings(?array $settings): void
    {
        self::$override = $settings;
    }

    /** Drop the override and the settings cache. */
    public static function forget(): void
    {
        self::$override = null;
        tenantSettingForget();
    }

    // ====================================================================
    //  Settings
    // ====================================================================

    /**
     * The effective configuration for one company (null = Default).
     *
     * TRAP: null is looked up as the Default company's id, never passed on as null (GH #655).
     * Assets store the Default company as NULL (storeTenant()) and callers pass that on, but
     * tenantSetting(null) means "the install-wide value only" - so a Default company with tags
     * switched on in Assets -> Settings, and the install-wide value off, made assets with no tag.
     * A company with no row of its own still falls back to the install-wide value.
     */
    public static function config(PDO $conn, ?int $tenantId): array
    {
        if (self::$override !== null) {
            return array_merge(self::DEFAULTS, self::$override);
        }
        $lookup = $tenantId ?? getDefaultTenantId($conn);
        $cfg = [];
        foreach (self::DEFAULTS as $key => $default) {
            $cfg[$key] = in_array($key, ['asset_tag_scope', 'asset_tag_reset'], true)
                ? (string)tenantSetting($conn, null, $key, $default)
                : (string)tenantSetting($conn, $lookup, $key, $default);
        }
        return $cfg;
    }

    /** True when asset tags are generated automatically for the company. */
    public static function isAutogenEnabled(PDO $conn, ?int $tenantId): bool
    {
        return (self::config($conn, $tenantId)['asset_tag_autogen_enabled'] ?? '0') === '1';
    }

    /**
     * What is wrong with a format, in words an administrator can act on. Empty
     * means it is usable.
     *
     * @param string $format  the proposed tag format, e.g. 'AST-{#####}'
     */
    public static function validateFormat(string $format): array
    {
        $problems = [];
        if (trim($format) === '') {
            return ['The format cannot be empty.'];
        }
        if (preg_match_all('/\{#+\}/', $format) !== 1) {
            // None: every asset gets the same tag. Two: nobody can say which is the number.
            $problems[] = 'The format needs exactly one number - for example {#####} where the digits should go.';
        }
        $rest = preg_replace('/\{#+\}/', '', $format);
        foreach (['{YYYY}', '{YY}', '{MM}', '{DD}', '{COMPANY}', '{TYPE}'] as $token) {
            $rest = str_replace($token, '', $rest);
        }
        if (str_contains($rest, '{') || str_contains($rest, '}')) {
            $problems[] = 'Only these tokens can be used: {#####}, {YYYY}, {YY}, {MM}, {DD}, {COMPANY} and {TYPE}.';
        }
        if (!preg_match('/^[A-Za-z0-9_\-\.\/]*$/', $rest)) {
            // The tag is printed, typed into searches and read out on the phone.
            $problems[] = 'Use letters, numbers, hyphens, underscores, dots and slashes only.';
        }
        if (mb_strlen(TicketNumbering::render(str_replace(['{COMPANY}', '{TYPE}'], ['ACMECO', 'TYPECODEXX'], $format), 999999)) > 64) {
            $problems[] = 'That format is too long - an asset tag can be at most 64 characters.';
        }
        return $problems;
    }

    /**
     * A few example tags for a proposed configuration. Writes nothing.
     *
     * @param array $cfg  the proposed settings; only asset_tag_format is used
     * @param int $start  the number of the first example (at least 1)
     * @param int $count  how many examples to return
     */
    public static function preview(array $cfg, int $start, int $count = 3): array
    {
        // A preview has no company, so {COMPANY} gets a stand-in: an empty one
        // would show "-00001" and look like a broken token.
        // {TYPE} likewise: an asset type's code, shown as PC.
        $format = str_replace(['{COMPANY}', '{TYPE}'], ['ACME', 'PC'], $cfg['asset_tag_format'] ?? self::DEFAULTS['asset_tag_format']);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = TicketNumbering::render($format, max(1, $start) + $i);
        }
        return $out;
    }

    // ====================================================================
    //  Companies and counters
    // ====================================================================

    /** Assets store the Default company as NULL; so does every check here. */
    public static function storeTenant(PDO $conn, ?int $tenantId): ?int
    {
        if ($tenantId === null) return null;
        return $tenantId === getDefaultTenantId($conn) ? null : $tenantId;
    }

    /**
     * Which counter a company draws from.
     *
     * Discussion #521: per_type adds the type's CODE (two types sharing a code share a counter),
     * and a yearly restart adds the year - so a new year is simply a new counter, and nothing
     * has to notice midnight on 31 December (ticket numbering's way). With the defaults (per
     * company, never) the key is exactly what it always was, so no counter moves on upgrade.
     *
     * @param array $cfg  the company's settings from config(); asset_tag_scope 'global' shares one counter
     * @param ?int $typeId  the asset's type, for per_type
     */
    public static function counterKey(PDO $conn, array $cfg, ?int $tenantId, ?int $typeId = null): string
    {
        $scope = $cfg['asset_tag_scope'] ?? 'per_company';
        $key = $scope === 'global' ? 'asset' : 'asset:co' . (int)(self::storeTenant($conn, $tenantId) ?? 0);
        if ($scope === 'per_type') $key .= ':ty' . self::typeCode($conn, $typeId);
        if (($cfg['asset_tag_reset'] ?? 'never') === 'yearly') $key .= ':' . gmdate('Y');
        return $key;
    }

    /**
     * The asset type's tag code for {TYPE} (discussion #521) - Assets -> Settings -> Asset types
     * -> Tag code ("PC", "SVR"). A type without one uses the first three letters of its name, so
     * a tag never has a hole in it; an asset with no type at all never gets a {TYPE} tag
     * (formatUsesType() - it waits for its type, see fillWaitingTag()).
     */
    public static function typeCode(PDO $conn, ?int $typeId): string
    {
        static $cache = [];
        if (!$typeId) return 'X';
        if (isset($cache[$typeId])) return $cache[$typeId];
        $row = null;
        try {
            $st = $conn->prepare('SELECT name, tag_code FROM asset_types WHERE id = ?');
            $st->execute([$typeId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            $st = $conn->prepare('SELECT name FROM asset_types WHERE id = ?');   // before Database Verification
            $st->execute([$typeId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($row['tag_code'] ?? '')));
        if ($code === '') $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)($row['name'] ?? '')), 0, 3));
        return $cache[$typeId] = ($code !== '' ? $code : 'X');
    }

    /** Whether the format has {TYPE} - then an asset without a type waits for its tag. */
    public static function formatUsesType(array $cfg): bool
    {
        return str_contains((string)($cfg['asset_tag_format'] ?? ''), '{TYPE}');
    }

    /** The format with {TYPE} filled in for one asset type. */
    private static function formatFor(PDO $conn, array $cfg, ?int $typeId): string
    {
        return str_replace('{TYPE}', self::typeCode($conn, $typeId), (string)$cfg['asset_tag_format']);
    }

    /** The number the next generated tag will carry. Reads only. */
    public static function nextNumber(PDO $conn, ?int $tenantId): int
    {
        $cfg = self::config($conn, $tenantId);
        try {
            $st = $conn->prepare("SELECT next_value FROM asset_tag_counters WHERE counter_key = ?");
            $st->execute([self::counterKey($conn, $cfg, $tenantId)]);
            $last = $st->fetchColumn();
        } catch (Throwable) {
            $last = false;   // table not created yet (before Database Verification)
        }
        // The column holds the LAST number issued, as ticket_number_counters does.
        return $last === false ? max(1, (int)$cfg['asset_tag_start']) : (int)$last + 1;
    }

    /**
     * Make the next generated tag at least $next. Only ever forward.
     *
     * @param int $next  the number the next generated tag should carry at least
     */
    public static function setNextNumber(PDO $conn, ?int $tenantId, int $next): void
    {
        $cfg = self::config($conn, $tenantId);
        self::windCounterTo($conn, self::counterKey($conn, $cfg, $tenantId), max(1, $next) - 1);
    }

    /**
     * Moves the tag counter forward to $lastIssued, never back.
     *
     * @param string $key  the asset_tag_counters key, from counterKey()
     * @param int $lastIssued  the number to treat as already issued; a lower value leaves the counter alone
     */
    private static function windCounterTo(PDO $conn, string $key, int $lastIssued): void
    {
        $conn->prepare(
            "INSERT INTO asset_tag_counters (counter_key, next_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE next_value = GREATEST(next_value, VALUES(next_value))"
        )->execute([$key, $lastIssued]);
    }

    /**
     * Claim the next number. Same statement, and the same rowCount() trap, as TicketNumbering::claimNext().
     *
     * @param string $key  the asset_tag_counters key, from counterKey()
     * @param int $start  the number to issue when the counter does not exist yet
     */
    private static function claimNext(PDO $conn, string $key, int $start): int
    {
        $stmt = $conn->prepare(
            "INSERT INTO asset_tag_counters (counter_key, next_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE next_value = LAST_INSERT_ID(next_value + 1)"
        );
        $stmt->execute([$key, $start]);
        // 1 = a fresh INSERT (the table has no AUTO_INCREMENT, so lastInsertId()
        // would be 0); 2 = the UPDATE ran and LAST_INSERT_ID() holds the number.
        if ($stmt->rowCount() === 1) {
            return $start;
        }
        return (int)$conn->lastInsertId();
    }

    // ====================================================================
    //  Making and checking a tag
    // ====================================================================

    /**
     * The next generated tag for a company. Call it inside withLock() and inside
     * the transaction that writes the asset, so a failed write gives the number
     * back. Uniqueness is proven against the assets, never assumed from the
     * counter: a counter can be behind (a restored backup, tags typed by hand).
     */
    public static function generate(PDO $conn, ?int $tenantId, ?int $typeId = null): string
    {
        $cfg   = self::config($conn, $tenantId);
        $key   = self::counterKey($conn, $cfg, $tenantId, $typeId);
        $format = self::formatFor($conn, $cfg, $typeId);
        $start = max(1, (int)$cfg['asset_tag_start']);
        $store = self::storeTenant($conn, $tenantId);
        $renderTenant = $store ?? getDefaultTenantId($conn);

        $step = 1;
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $seq = self::claimNext($conn, $key, $start);
            $tag = TicketNumbering::render($format, $seq, $conn, null, null, $renderTenant);
            if (assetTagAvailable($conn, $store, $tag)) {
                return $tag;
            }
            // Behind the tags already in use: jump, doubling each time, so a
            // counter hundreds behind is cleared in a handful of tries. The
            // counter holds the LAST number issued, so winding it to
            // $seq + $step - 1 makes the first retry the very next number -
            // stickers are printed in runs, and a needless gap reads as a
            // missing asset.
            self::windCounterTo($conn, $key, $seq + $step - 1);
            $step = min($step * 2, 65536);
        }
        throw new ServiceError('conflict', 'tag_generation_failed',
            'Could not find an unused asset tag. The counter looks far behind the tags already in use - check Assets -> Settings -> Asset tags.');
    }

    /**
     * A tag typed by hand that has the generated SHAPE and a number ahead of the
     * counter winds the counter past it, so the generator never has to skip it
     * later. Anything else is left alone.
     *
     * @param string $tag  the tag that was typed by hand
     */
    public static function noteManualTag(PDO $conn, ?int $tenantId, string $tag, ?int $typeId = null): void
    {
        $cfg = self::config($conn, $tenantId);
        $store = self::storeTenant($conn, $tenantId);
        $format = self::formatFor($conn, $cfg, $typeId);
        $rendered = TicketNumbering::render($format, 0, $conn, null, null, $store ?? getDefaultTenantId($conn));
        // Turn the rendered shape back into a pattern: the number becomes \d+.

        if (!preg_match('/\{(#+)\}/', $format, $m)) return;
        $zeroes = str_repeat('0', strlen($m[1]));
        $pos = strpos($rendered, $zeroes);
        if ($pos === false) return;
        $pattern = '/^' . preg_quote(substr($rendered, 0, $pos), '/') . '(\d+)' . preg_quote(substr($rendered, $pos + strlen($zeroes)), '/') . '$/i';
        if (!preg_match($pattern, $tag, $hit)) return;
        $number = (int)$hit[1];
        $key = self::counterKey($conn, $cfg, $tenantId, $typeId);
        $st = $conn->prepare("SELECT next_value FROM asset_tag_counters WHERE counter_key = ?");
        $st->execute([$key]);
        $last = $st->fetchColumn();
        if ($last === false || $number > (int)$last) self::windCounterTo($conn, $key, $number);
    }

    /**
     * Run $fn holding the per-company tag lock. Fails closed: a lock that cannot
     * be had is an error, never "carry on unguarded".
     *
     * @template T
     * @param callable():T $fn  the work to do while the lock is held; what it returns is passed back
     * @return T
     */
    public static function withLock(PDO $conn, ?int $tenantId, callable $fn)
    {
        $name = 'freeitsm_asset_tag_co' . (int)(self::storeTenant($conn, $tenantId) ?? 0);
        $st = $conn->prepare("SELECT GET_LOCK(?, 10)");
        $st->execute([$name]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new ServiceError('conflict', 'tag_lock_failed', 'Asset tags are busy - please try again.');
        }
        try {
            return $fn();
        } finally {
            $conn->prepare("SELECT RELEASE_LOCK(?)")->execute([$name]);
        }
    }

    /**
     * The plain message for a tag that is taken, naming where.
     *
     * @param ?int $storeTenant  the company as assets store it - null for the Default company
     * @param string $tag  the tag that is already taken
     * @param ?int $exceptAssetId  an asset to ignore (the one being changed), or null
     */
    public static function clashMessage(PDO $conn, ?int $storeTenant, string $tag, ?int $exceptAssetId = null): string
    {
        $sql = "SELECT hostname FROM assets WHERE tenant_id <=> ? AND asset_tag = ?";
        $args = [$storeTenant, $tag];
        if ($exceptAssetId !== null) { $sql .= " AND id <> ?"; $args[] = $exceptAssetId; }
        $find = $conn->prepare($sql . " LIMIT 1");
        $find->execute($args);
        $clash = $find->fetchColumn();
        // "Already in use" without saying where has somebody hunting through 4,000 assets.
        return $clash ? "That tag is already on {$clash}." : 'That tag is already in use in this company.';
    }

    /**
     * Create an asset that may carry a tag: typed in ($manualTag), generated
     * (when switched on for the company and nothing was typed), or none. Takes
     * the lock when a tag is involved, and runs $insert inside a transaction -
     * the caller's, if it already has one - so the counter claim, the insert and
     * whatever $insert audits succeed or fail together.
     *
     * @param ?string $manualTag  the tag typed in (trimmed, up to 64 characters); null or '' generates one if switched on
     * @param callable(?string):int $insert writes the asset with the given tag, returns its id
     * @return array{id:int, tag:?string}
     */
    public static function createWithTag(PDO $conn, ?int $tenantId, ?string $manualTag, callable $insert, ?int $typeId = null): array
    {
        $manualTag = $manualTag !== null ? trim($manualTag) : '';
        if (mb_strlen($manualTag) > 64) {
            throw new ServiceError('validation', 'invalid_field', "'asset_tag' must be at most 64 characters.");
        }
        $store = self::storeTenant($conn, $tenantId);
        $auto  = $manualTag === '' && self::isAutogenEnabled($conn, $store);
        // Discussion #521: a {TYPE} format and no type yet (Intune creates assets untyped and
        // types them a moment later) - no tag now; fillWaitingTag() gives it one when the type
        // arrives, rather than an "X" tag that would never match the rest.
        if ($auto && !$typeId && self::formatUsesType(self::config($conn, $store))) $auto = false;

        $run = function () use ($conn, $tenantId, $store, $manualTag, $auto, $insert, $typeId): array {
            $ownsTx = !$conn->inTransaction();
            if ($ownsTx) $conn->beginTransaction();
            try {
                $tag = null;
                if ($manualTag !== '') {
                    if (!assetTagAvailable($conn, $store, $manualTag)) {
                        throw new ServiceError('conflict', 'conflict', self::clashMessage($conn, $store, $manualTag));
                    }
                    $tag = $manualTag;
                    self::noteManualTag($conn, $tenantId, $manualTag, $typeId);
                } elseif ($auto) {
                    $tag = self::generate($conn, $tenantId, $typeId);
                }
                $id = $insert($tag);
                if ($ownsTx) $conn->commit();
                return ['id' => $id, 'tag' => $tag];
            } catch (Throwable $e) {
                if ($ownsTx && $conn->inTransaction()) $conn->rollBack();
                throw $e;
            }
        };
        // No tag at all: nothing to serialise.
        return ($manualTag !== '' || $auto) ? self::withLock($conn, $tenantId, $run) : $run();
    }

    /**
     * Change an existing asset's tag (the box on the asset page). Blank clears
     * it. Recorded in the asset's history. The caller has already checked the
     * analyst may see the asset.
     *
     * @param string $tag  the new tag as typed; '' clears it
     * @return array{asset_tag:string, unchanged:bool}
     */
    public static function assign(PDO $conn, ActorContext $ctx, int $assetId, string $tag): array
    {
        $tag = trim($tag);
        if (mb_strlen($tag) > 64) {
            throw new ServiceError('validation', 'invalid_field', 'An asset tag can be at most 64 characters.');
        }
        $st = $conn->prepare("SELECT tenant_id, asset_tag FROM assets WHERE id = ?");
        $st->execute([$assetId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new ServiceError('not_found', 'not_found', 'Asset not found.');
        $store = $row['tenant_id'] === null ? null : (int)$row['tenant_id'];
        $old = (string)($row['asset_tag'] ?? '');
        if ($old === $tag) {
            return ['asset_tag' => $tag, 'unchanged' => true];
        }

        return self::withLock($conn, $store, function () use ($conn, $ctx, $assetId, $store, $tag, $old) {
            if ($tag !== '' && !assetTagAvailable($conn, $store, $tag, $assetId)) {
                throw new ServiceError('conflict', 'conflict', self::clashMessage($conn, $store, $tag, $assetId));
            }
            $conn->prepare("UPDATE assets SET asset_tag = ? WHERE id = ?")->execute([$tag === '' ? null : $tag, $assetId]);
            if ($tag !== '') self::noteManualTag($conn, $store, $tag);
            try {
                $conn->prepare(
                    "INSERT INTO asset_history (asset_id, analyst_id, field_name, old_value, new_value, created_datetime)
                     VALUES (?, ?, 'Asset tag', ?, ?, UTC_TIMESTAMP())"
                )->execute([$assetId, $ctx->actorId > 0 ? $ctx->actorId : null, $old === '' ? null : $old, $tag === '' ? null : $tag]);
            } catch (Throwable) { /* history is best-effort, as it always was here */ }
            return ['asset_tag' => $tag, 'unchanged' => false];
        });
    }
    /**
     * Discussion #521: an asset that was created without a type while the format uses {TYPE}
     * waited for its tag; once it has a type (set by hand, by an import or by Intune's type
     * mapping), it gets one - only if it still has none and tags are generated for its company.
     * Called by AssetsService::updateFields() after a type change. Recorded in the asset's
     * history like any tag change.
     *
     * @return ?string  the tag given, or null when nothing was due
     */
    public static function fillWaitingTag(PDO $conn, ActorContext $ctx, int $assetId): ?string
    {
        $st = $conn->prepare('SELECT tenant_id, asset_type_id, asset_tag FROM assets WHERE id = ?');
        $st->execute([$assetId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a || trim((string)$a['asset_tag']) !== '' || empty($a['asset_type_id'])) return null;
        $store = $a['tenant_id'] === null ? null : (int)$a['tenant_id'];
        $cfg = self::config($conn, $store);
        if (($cfg['asset_tag_autogen_enabled'] ?? '0') !== '1' || !self::formatUsesType($cfg)) return null;
        $typeId = (int)$a['asset_type_id'];
        return self::withLock($conn, $store, function () use ($conn, $ctx, $assetId, $store, $typeId) {
            $owns = !$conn->inTransaction();
            if ($owns) $conn->beginTransaction();
            try {
                $tag = self::generate($conn, $store, $typeId);
                $up = $conn->prepare("UPDATE assets SET asset_tag = ? WHERE id = ? AND (asset_tag IS NULL OR asset_tag = '')");
                $up->execute([$tag, $assetId]);
                if ($up->rowCount() !== 1) { if ($owns) $conn->rollBack(); return null; }   // given one meanwhile
                try {
                    $conn->prepare("INSERT INTO asset_history (asset_id, analyst_id, field_name, old_value, new_value, created_datetime)
                                    VALUES (?, ?, 'Asset tag', NULL, ?, UTC_TIMESTAMP())")
                         ->execute([$assetId, $ctx->actorId > 0 ? $ctx->actorId : null, $tag]);
                } catch (Throwable) { /* history is best-effort, as in assign() */ }
                if ($owns) $conn->commit();
                return $tag;
            } catch (Throwable $e) {
                if ($owns && $conn->inTransaction()) $conn->rollBack();
                throw $e;
            }
        });
    }
}
