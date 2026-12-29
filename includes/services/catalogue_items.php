<?php
/**
 * Catalogue items (#598, wiki Catalogue-Items-Design, stage 1).
 *
 * A catalogue item - "27-inch monitor", "Notebook", "Docking station" - is its own record
 * that POINTS AT A FORM. Many items share one form ("Hardware request"), so a question
 * changed once on the form is changed for every item. The item carries what makes it an
 * item: its name, card (picture, short description, price), who may request it, and
 * optionally a field of the form it fills with its own name, read-only.
 *
 * Approvals and ticket routing stay with the FORM (decided by @bigtrodat): one item can be
 * handled differently depending on who orders it, because the form's chain branches on the
 * requester.
 *
 * Nothing changes for an existing install until somebody adds an item. A form whose items
 * are offered stops being a card of its own, unless "show the form itself too" is ticked
 * (forms.catalogue_show_with_items).
 *
 * TRAP: forms are VERSIONED - each save of a design can make a new row, chained by
 * parent_form_id, and the leaf is the current one. An item stores whichever version it was
 * saved against and ALWAYS resolves the leaf (leafFormId()); and because form_fields ids
 * change with every version, the field an item fills is stored by its LABEL.
 *
 * TRAP: one rule decides who may see and request an item - visibleItem() / the SQL in
 * portalItems() - and the catalogue list, opening it, its picture and the submit all use
 * it. A list hiding a card has never been a check.
 */

require_once __DIR__ . '/../catalogue_card.php';
require_once __DIR__ . '/../rbac.php';

class CatalogueItemsService
{
    /** Field types an item may fill with its name: free text only (a choice field would need the name among its options). */
    public const FILL_TYPES = ['text', 'textarea'];
    /** GH #647: field types an item may fill with its PRICE - a number (so a calculation can read it) or one line of text. */
    public const PRICE_FILL_TYPES = ['number', 'text'];
    public const NAME_MAX = 150;

    /**
     * GH #647: has Database Verification added catalogue_items.fill_price_field_label?
     * TRAP: everything about the price fill goes through this, so an install that has
     * not run Database Verification yet keeps working (and simply has no price fill).
     */
    public static function priceFillReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { $conn->query('SELECT fill_price_field_label FROM catalogue_items LIMIT 0'); return $ok = true; }
        catch (Throwable $e) { return $ok = false; }
    }

    /**
     * GH #647: the id of the field an item fills with its price (a number or text field,
     * matched by label like the name fill - ids change with every version); null when none.
     */
    public static function priceFillFieldId(PDO $conn, int $formId, ?string $label): ?int
    {
        $label = trim((string)$label);
        if ($label === '') return null;
        $in = "'" . implode("','", self::PRICE_FILL_TYPES) . "'";
        $q = $conn->prepare("SELECT id FROM form_fields WHERE form_id = ? AND is_deleted = 0 AND field_type IN ($in) AND LOWER(TRIM(label)) = LOWER(?) ORDER BY sort_order, id LIMIT 1");
        $q->execute([$formId, $label]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * GH #647: what an item writes into its price field: the plain amount ("1499.00"), which
     * a number question takes and a calculation can read. '' when the item has no price.
     */
    public static function priceFillValue(array $item): string
    {
        $p = $item['price'] ?? null;
        return ($p === null || $p === '') ? '' : (string)$p;
    }

    /** Have the tables been made (Database Verification)? */
    public static function ready(PDO $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try {
            $conn->query('SELECT id FROM catalogue_items LIMIT 0');
            $conn->query('SELECT item_id FROM catalogue_item_audiences LIMIT 0');
            $conn->query('SELECT catalogue_item_id FROM form_submissions LIMIT 0');
            $conn->query('SELECT catalogue_show_with_items FROM forms LIMIT 0');
            return $ok = true;
        } catch (Throwable $e) {
            return $ok = false;
        }
    }

    /**
     * SQL naming a request for PEOPLE to read: the catalogue item it was made through
     * ("27-inch monitor"), else its form's title. For the lists people read (approvals,
     * Your requests, a person's requests) - never for workflow payloads, whose 'form'
     * must stay the form so a workflow that checks the form's name keeps matching.
     * TRAP: before Database Verification the column is missing, so this falls back to
     * the form's title instead of breaking the list.
     */
    public static function requestTitleSql(PDO $conn, string $s = 's', string $f = 'f'): string
    {
        return self::ready($conn) ? "COALESCE(NULLIF($s.catalogue_item_name, ''), $f.title)" : "$f.title";
    }

    /** The current version of a form: follow parent_form_id children to the leaf. Null when the form is gone. */
    public static function leafFormId(PDO $conn, int $formId): ?int
    {
        $exists = $conn->prepare('SELECT id FROM forms WHERE id = ?');
        $exists->execute([$formId]);
        if (!$exists->fetchColumn()) return null;
        $child = $conn->prepare('SELECT id FROM forms WHERE parent_form_id = ? ORDER BY id DESC LIMIT 1');
        $id = $formId;
        for ($i = 0; $i < 500; $i++) {   // a bound, in case a hand-edited chain loops
            $child->execute([$id]);
            $next = $child->fetchColumn();
            if ($next === false) return $id;
            $id = (int)$next;
        }
        return $id;
    }

    /** The id of the field an item fills on a form version, matched by label (case-insensitive); null when there is none. */
    public static function fillFieldId(PDO $conn, int $formId, ?string $label): ?int
    {
        $label = trim((string)$label);
        if ($label === '') return null;
        $in = "'" . implode("','", self::FILL_TYPES) . "'";
        $q = $conn->prepare("SELECT id FROM form_fields WHERE form_id = ? AND is_deleted = 0 AND field_type IN ($in) AND LOWER(TRIM(label)) = LOWER(?) ORDER BY sort_order, id LIMIT 1");
        $q->execute([$formId, $label]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * The audience condition for an item, as SQL on alias $a: no audience rows = everyone
     * who may use its form; otherwise a member of one of its people groups or directory
     * groups. Binds :itemUser. Mirrors FormsService::portalAudienceSql().
     */
    public static function audienceSql(PDO $conn, string $a = 'ci'): string
    {
        require_once __DIR__ . '/forms.php';
        $dir = FormsService::directoryGroupsAvailable($conn)
            ? " OR EXISTS (SELECT 1 FROM catalogue_item_audiences ia3
                             JOIN directory_group_members dm ON dm.group_id = ia3.principal_id AND dm.user_id = :itemUser
                             JOIN directory_groups dg ON dg.id = ia3.principal_id AND dg.is_active = 1
                            WHERE ia3.item_id = {$a}.id AND ia3.principal_type = 'dir_group')"
            : '';
        return "(NOT EXISTS (SELECT 1 FROM catalogue_item_audiences ia WHERE ia.item_id = {$a}.id)
                 OR EXISTS (SELECT 1 FROM catalogue_item_audiences ia2
                              JOIN knowledge_user_group_members gm ON gm.group_id = ia2.principal_id AND gm.member_type = 'user'
                                   AND gm.member_id = :itemUser AND (gm.expires_at IS NULL OR gm.expires_at > UTC_TIMESTAMP())
                              JOIN knowledge_user_groups g ON g.id = ia2.principal_id AND g.is_active = 1
                             WHERE ia2.item_id = {$a}.id AND ia2.principal_type = 'user_group'){$dir})";
    }

    /**
     * Can this portal user request the form at $leafId through an item? The form's own
     * gates apart from "offered on the portal" (the item offers it): active, its collection
     * open, its audience.
     */
    private static function formOpenToUser(PDO $conn, int $leafId, int $userId): bool
    {
        require_once __DIR__ . '/forms.php';
        $sql = "SELECT 1 FROM forms f WHERE f.id = :fid AND f.is_active = 1
                  AND NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id)"
             . FormsService::portalCatalogueFilter($conn, 'f')
             . ' AND ' . FormsService::portalAudienceSql($conn, 'f');
        $q = $conn->prepare($sql);
        $q->execute([':fid' => $leafId, ':audUser' => $userId]);
        return (bool)$q->fetchColumn();
    }

    /**
     * One item, if this portal user may request it: active, they are in its audience, and
     * its form (current version) is open to them. Returns the item row plus 'leaf_form_id',
     * or null - "not for you" and "does not exist" are the same answer.
     */
    public static function visibleItem(PDO $conn, int $itemId, int $userId): ?array
    {
        if (!self::ready($conn) || $itemId <= 0) return null;
        $q = $conn->prepare('SELECT ci.* FROM catalogue_items ci WHERE ci.id = :id AND ci.is_active = 1 AND ' . self::audienceSql($conn, 'ci'));
        $q->execute([':id' => $itemId, ':itemUser' => $userId]);
        $item = $q->fetch(PDO::FETCH_ASSOC);
        if (!$item) return null;
        $leaf = self::leafFormId($conn, (int)$item['form_id']);
        if ($leaf === null || !self::formOpenToUser($conn, $leaf, $userId)) return null;
        return $item + ['leaf_form_id' => $leaf];
    }

    /** Every item this portal user may request, in catalogue order. */
    public static function portalItems(PDO $conn, int $userId): array
    {
        if (!self::ready($conn)) return [];
        $q = $conn->prepare('SELECT ci.id FROM catalogue_items ci WHERE ci.is_active = 1 AND ' . self::audienceSql($conn, 'ci') . ' ORDER BY ci.sort_order, ci.name');
        $q->execute([':itemUser' => $userId]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($item = self::visibleItem($conn, (int)$id, $userId)) $out[] = $item;
        }
        return $out;
    }

    /**
     * Current form versions whose items are offered, so the form is not ALSO its own card -
     * unless the form says "show the form itself too".
     *
     * @return int[]  leaf form ids to leave out of the catalogue as forms
     */
    public static function formsHiddenByItems(PDO $conn): array
    {
        if (!self::ready($conn)) return [];
        $ids = [];
        foreach ($conn->query('SELECT DISTINCT form_id FROM catalogue_items WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            $leaf = self::leafFormId($conn, (int)$fid);
            if ($leaf !== null) $ids[$leaf] = true;
        }
        if (!$ids) return [];
        $in = implode(',', array_map('intval', array_keys($ids)));
        return array_map('intval', $conn->query("SELECT id FROM forms WHERE id IN ($in) AND catalogue_show_with_items = 0")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The card for the portal: name, summary, price label, picture address. */
    public static function cardForPortal(array $item, string $base = '../'): array
    {
        return [
            'summary'     => trim((string)($item['summary'] ?? '')),
            'price_label' => cataloguePriceLabel($item['price'] ?? null, $item['currency'] ?? null, $item['price_period'] ?? null),
            'image_url'   => !empty($item['image_path'])
                ? $base . 'api/forms/card_image.php?item=' . (int)$item['id'] . '&v=' . substr(md5((string)$item['image_path']), 0, 8)
                : '',
        ];
    }

    /** The price to keep on a request made through an item, as catalogueRequestPrice() does for a form. */
    public static function requestPrice(array $item): ?array
    {
        return catalogueRequestPrice(['catalogue_price' => $item['price'] ?? null, 'catalogue_currency' => $item['currency'] ?? null,
                                      'catalogue_price_period' => $item['price_period'] ?? null]);
    }

    // ── Managing items (Forms -> Catalogue items) ─────────────────────────────

    /** Every item, for the screen: its form's current title, audiences, and whether its fill field still exists. */
    public static function listForScreen(PDO $conn): array
    {
        if (!self::ready($conn)) return [];
        $rows = $conn->query('SELECT * FROM catalogue_items ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
        $aud = [];
        foreach ($conn->query('SELECT item_id, principal_type, principal_id FROM catalogue_item_audiences')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $aud[(int)$a['item_id']][$a['principal_type']][] = (int)$a['principal_id'];
        }
        $title = $conn->prepare('SELECT title, is_active FROM forms WHERE id = ?');
        $out = [];
        foreach ($rows as $r) {
            $leaf = self::leafFormId($conn, (int)$r['form_id']);
            $f = null;
            if ($leaf !== null) { $title->execute([$leaf]); $f = $title->fetch(PDO::FETCH_ASSOC) ?: null; }
            $id = (int)$r['id'];
            $out[] = [
                'id' => $id, 'name' => $r['name'], 'form_id' => $leaf, 'form_title' => $f['title'] ?? null, 'form_active' => $f ? (bool)$f['is_active'] : false,
                'summary' => $r['summary'], 'price' => $r['price'], 'currency' => $r['currency'], 'price_period' => $r['price_period'],
                'price_label' => cataloguePriceLabel($r['price'], $r['currency'], $r['price_period']),
                'image_path' => $r['image_path'], 'image_url' => $r['image_path'] ? '../api/forms/card_image.php?item=' . $id . '&v=' . substr(md5((string)$r['image_path']), 0, 8) : '',
                'fill_field_label' => $r['fill_field_label'],
                'fill_field_found' => $r['fill_field_label'] === null || ($leaf !== null && self::fillFieldId($conn, $leaf, $r['fill_field_label']) !== null),
                // GH #647: the field filled with the price (null before Database Verification adds the column).
                'fill_price_field_label' => $r['fill_price_field_label'] ?? null,
                'fill_price_field_found' => ($r['fill_price_field_label'] ?? null) === null || ($leaf !== null && self::priceFillFieldId($conn, $leaf, $r['fill_price_field_label']) !== null),
                'is_active' => (bool)$r['is_active'], 'sort_order' => (int)$r['sort_order'],
                'category_id' => isset($r['category_id']) && $r['category_id'] !== null ? (int)$r['category_id'] : null,   // #628
                'groups' => $aud[$id]['user_group'] ?? [], 'dir_groups' => $aud[$id]['dir_group'] ?? [],
            ];
        }
        return $out;
    }

    /** The fields of a form's current version an item may fill (free-text ones), for the picker. */
    public static function fillableFields(PDO $conn, int $formId, array $types = self::FILL_TYPES): array
    {
        $leaf = self::leafFormId($conn, $formId);
        if ($leaf === null) return [];
        $in = "'" . implode("','", $types) . "'";   // the constants only - never input
        $q = $conn->prepare("SELECT label FROM form_fields WHERE form_id = ? AND is_deleted = 0 AND field_type IN ($in) ORDER BY sort_order, id");
        $q->execute([$leaf]);
        return array_values(array_unique($q->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Designing items is designing forms: the "Design forms" permission, and not read-only Forms. */
    private static function guard(PDO $conn, ActorContext $ctx): void
    {
        require_once __DIR__ . '/forms.php';   // FormsService (directory groups) for save()
        if ($ctx->actorId > 0 && analystModuleLevel($conn, $ctx->actorId, 'forms') === 'read') {
            throw new ServiceError('forbidden', 'read_only', 'You have read-only access to Forms.');
        }
        if (!analystMayAct($conn, $ctx->actorId, Cap::FORMS_DESIGN)) {
            throw new ServiceError('forbidden', 'forbidden', 'Catalogue items need the "Design forms" permission.');
        }
        if (!self::ready($conn)) {
            throw new ServiceError('conflict', 'not_ready', 'Catalogue items need Database Verification to be run first.');
        }
    }

    /**
     * Add or change an item.
     *
     * @param array $in  id (0 = new), name, form_id, summary, price, currency, price_period, image_path,
     *                   fill_field_label, is_active, sort_order, groups[], dir_groups[]
     * @return int  the item id
     */
    public static function save(PDO $conn, ActorContext $ctx, array $in): int
    {
        self::guard($conn, $ctx);
        $id = (int)($in['id'] ?? 0);
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($in['name'] ?? ''))));
        if ($name === '') throw new ServiceError('validation', 'invalid_field', 'An item needs a name.');
        if (mb_strlen($name) > self::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'The name is longer than ' . self::NAME_MAX . ' characters.');
        $leaf = self::leafFormId($conn, (int)($in['form_id'] ?? 0));
        if ($leaf === null) throw new ServiceError('validation', 'invalid_field', 'Choose the form the item uses.');

        // The card: the same checks a form's own card gets (catalogue_card.php); a picture must
        // have been uploaded for this form, or a version of it.
        $card = catalogueCardFromInput($conn, $leaf, [
            'catalogue_summary' => $in['summary'] ?? null, 'catalogue_price' => $in['price'] ?? null,
            'catalogue_currency' => $in['currency'] ?? null, 'catalogue_price_period' => $in['price_period'] ?? null,
            'catalogue_image_path' => $in['image_path'] ?? null,
        ]);
        $fill = trim((string)($in['fill_field_label'] ?? ''));
        if ($fill !== '' && self::fillFieldId($conn, $leaf, $fill) === null) {
            throw new ServiceError('validation', 'invalid_field', 'The form has no text field called "' . $fill . '".');
        }
        // GH #647: the field filled with the item's price - a number or text field on the form.
        $priceFill = trim((string)($in['fill_price_field_label'] ?? ''));
        if ($priceFill !== '' && self::priceFillFieldId($conn, $leaf, $priceFill) === null) {
            throw new ServiceError('validation', 'invalid_field', 'The form has no number or text field called "' . $priceFill . '".');
        }
        $groups = self::checkedGroups($conn, (array)($in['groups'] ?? []), 'knowledge_user_groups');
        $dirGroups = FormsService::directoryGroupsAvailable($conn) ? self::checkedGroups($conn, (array)($in['dir_groups'] ?? []), 'directory_groups') : [];

        $vals = [
            'name' => $name, 'form_id' => $leaf,
            'summary' => $card['catalogue_summary'] ?? null, 'price' => $card['catalogue_price'] ?? null,
            'currency' => $card['catalogue_currency'] ?? null, 'price_period' => $card['catalogue_price_period'] ?? null,
            'image_path' => $card['catalogue_image_path'] ?? null, 'fill_field_label' => $fill !== '' ? $fill : null,
            'is_active' => !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0,
            'sort_order' => max(0, min(100000, (int)($in['sort_order'] ?? 0))),
        ];
        // GH #647: only when sent, and only once Database Verification has added the column.
        if (array_key_exists('fill_price_field_label', $in) && self::priceFillReady($conn)) {
            $vals['fill_price_field_label'] = $priceFill !== '' ? $priceFill : null;
        }
        // #628: its section of the portal catalogue - only when sent, so a caller that predates it keeps the item's.
        require_once __DIR__ . '/catalogue_categories.php';
        if (array_key_exists('category_id', $in) && CatalogueCategoriesService::ready($conn)) {
            $vals['category_id'] = CatalogueCategoriesService::cleanId($conn, $in['category_id']);
        }
        $conn->beginTransaction();
        try {
            if ($id > 0) {
                $chk = $conn->prepare('SELECT id FROM catalogue_items WHERE id = ?');
                $chk->execute([$id]);
                if (!$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Item not found.');
                $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($vals)));
                $conn->prepare("UPDATE catalogue_items SET $set, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([...array_values($vals), $id]);
            } else {
                $cols = array_keys($vals);
                $conn->prepare('INSERT INTO catalogue_items (' . implode(',', $cols) . ', created_by, created_datetime) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ', ?, UTC_TIMESTAMP())')
                     ->execute([...array_values($vals), $ctx->actorId ?: null]);
                $id = (int)$conn->lastInsertId();
            }
            $conn->prepare('DELETE FROM catalogue_item_audiences WHERE item_id = ?')->execute([$id]);
            $ins = $conn->prepare('INSERT INTO catalogue_item_audiences (item_id, principal_type, principal_id) VALUES (?, ?, ?)');
            foreach ($groups as $g) $ins->execute([$id, 'user_group', $g]);
            foreach ($dirGroups as $g) $ins->execute([$id, 'dir_group', $g]);
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Remove an item. Requests already made keep its name (form_submissions.catalogue_item_name). */
    public static function delete(PDO $conn, ActorContext $ctx, int $id): void
    {
        self::guard($conn, $ctx);
        $conn->prepare('DELETE FROM catalogue_items WHERE id = ?')->execute([$id]);
    }

    /** Real, active groups only - an unknown id is refused rather than silently dropped. */
    private static function checkedGroups(PDO $conn, array $ids, string $table): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($g) => $g > 0)));
        if (!$ids) return [];
        $q = $conn->prepare("SELECT id FROM $table WHERE is_active = 1 AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute($ids);
        $real = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if (array_diff($ids, $real)) throw new ServiceError('validation', 'unknown_group', 'Unknown group: ' . implode(', ', array_diff($ids, $real)) . '.');
        return $real;
    }

    /** Carry "show the form itself too" to a new version of the form (called from FormsService::copyForm()). */
    public static function copyFormSetting(PDO $conn, array $src, int $newId): void
    {
        if (!self::ready($conn) || !array_key_exists('catalogue_show_with_items', $src)) return;
        $conn->prepare('UPDATE forms SET catalogue_show_with_items = ? WHERE id = ?')->execute([(int)$src['catalogue_show_with_items'], $newId]);
    }
}
