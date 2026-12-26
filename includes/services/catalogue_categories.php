<?php
/**
 * Catalogue categories (#628) - how the self-service portal's request catalogue is grouped and
 * ordered: Access & Permissions, Hardware, Software, Onboarding...
 *
 * A category is a name, an order and In use. A FORM offered on the portal (its catalogue card,
 * forms.catalogue_category_id / catalogue_sort_order) and a CATALOGUE ITEM (catalogue_items.
 * category_id / sort_order) each name one, or none.
 *
 * TODAY'S BEHAVIOUR IS THE DEFAULT: until a category in use holds something the portal can
 * offer, the catalogue is the one alphabetical list it always was (groupCatalogue() returns no
 * groups). Once one does, the portal shows a section per category in its order, each sorted by
 * its own order and then by name, and anything uncategorised comes last under "Other".
 *
 * Nothing is deleted (the house rule for lists other records point at): untick In use and the
 * category's forms and items fall back to "Other" - the category is still named on them, so
 * ticking it again puts everything back. The settings tab writes through here only.
 *
 * Grouping never decides WHO sees a form: the portal's own gates (visible on the portal, active,
 * the audience, a closed collection, catalogue items' audiences) run first, in get_catalogue.php.
 *
 * @wiki Forms
 */

require_once __DIR__ . '/../service_context.php';

final class CatalogueCategoriesService
{
    public const NAME_MAX = 100;

    /** Have Database Verification's table and columns been added? Nothing here runs until they have. */
    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT id, name, sort_order, is_active FROM catalogue_categories LIMIT 0");
            $conn->query("SELECT catalogue_category_id, catalogue_sort_order FROM forms LIMIT 0");
            $conn->query("SELECT category_id FROM catalogue_items LIMIT 0");
            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    /**
     * The categories in their order, each with how many forms and items name it.
     *
     * @param bool $inUseOnly  only those In use (the pickers); false for the settings tab
     */
    public static function all(PDO $conn, bool $inUseOnly = false): array
    {
        if (!self::ready($conn)) return [];
        $rows = $conn->query("SELECT c.id, c.name, c.sort_order, c.is_active,
                    (SELECT COUNT(*) FROM forms f WHERE f.catalogue_category_id = c.id
                       AND NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id)) AS form_count,
                    (SELECT COUNT(*) FROM catalogue_items i WHERE i.category_id = c.id) AS item_count
               FROM catalogue_categories c" . ($inUseOnly ? " WHERE c.is_active = 1" : "") . "
              ORDER BY c.sort_order, c.name, c.id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'sort_order' => (int)$r['sort_order'],
            'is_active' => (bool)$r['is_active'], 'form_count' => (int)$r['form_count'], 'item_count' => (int)$r['item_count']], $rows);
    }

    /** Add or change one: name (required, unique), In use. A new one goes last. */
    public static function save(PDO $conn, ActorContext $ctx, array $in): int
    {
        if (!self::ready($conn)) throw new ServiceError('unavailable', 'schema_not_ready', 'Run System -> Database Verification first.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the category a name.');
        if (mb_strlen($name) > self::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'A category name can be at most ' . self::NAME_MAX . ' characters.');
        $id = (int)($in['id'] ?? 0);
        $dupe = $conn->prepare("SELECT id FROM catalogue_categories WHERE LOWER(name) = LOWER(?) AND id <> ?");
        $dupe->execute([$name, $id]);
        if ($dupe->fetchColumn()) throw new ServiceError('validation', 'duplicate', 'There is already a category with that name.');
        $active = array_key_exists('is_active', $in) ? (int)(bool)$in['is_active'] : 1;
        if ($id > 0) {
            $st = $conn->prepare("UPDATE catalogue_categories SET name = ?, is_active = ? WHERE id = ?");
            $st->execute([$name, $active, $id]);
            if (!$st->rowCount() && !$conn->query("SELECT 1 FROM catalogue_categories WHERE id = " . $id)->fetchColumn()) {
                throw new ServiceError('not_found', 'not_found', 'Category not found.');
            }
            return $id;
        }
        $order = (int)$conn->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM catalogue_categories")->fetchColumn();
        $conn->prepare("INSERT INTO catalogue_categories (name, sort_order, is_active, created_by, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$name, $order, $active, $ctx->actorId ?: null]);
        return (int)$conn->lastInsertId();
    }

    /** Move one up (-1) or down (+1) - swaps places with its neighbour, then renumbers 1..n. */
    public static function move(PDO $conn, int $id, int $dir): void
    {
        if (!self::ready($conn)) return;
        $ids = array_map('intval', $conn->query("SELECT id FROM catalogue_categories ORDER BY sort_order, name, id")->fetchAll(PDO::FETCH_COLUMN));
        $i = array_search($id, $ids, true);
        if ($i === false) throw new ServiceError('not_found', 'not_found', 'Category not found.');
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $up = $conn->prepare("UPDATE catalogue_categories SET sort_order = ? WHERE id = ?");
        foreach ($ids as $n => $cid) $up->execute([$n + 1, $cid]);
    }

    /** A category id fit to store on a form or item: one that exists (In use or not), or null. */
    public static function cleanId(PDO $conn, $v): ?int
    {
        if ($v === null || $v === '' || (int)$v <= 0 || !self::ready($conn)) return null;
        $st = $conn->prepare("SELECT id FROM catalogue_categories WHERE id = ?");
        $st->execute([(int)$v]);
        $id = $st->fetchColumn();
        if ($id === false) throw new ServiceError('validation', 'invalid_field', 'That catalogue category does not exist.');
        return (int)$id;
    }

    /**
     * Arrange the portal's cards (each with category_id and sort_order) into groups, or return
     * null for "no grouping" - the alphabetical list it always was - when no category in use
     * holds any of them. Groups follow the categories' order; inside one, by sort_order then
     * title; the uncategorised (none, or a category not in use) last, as "other".
     *
     * @param array $cards  the portal's cards: title, category_id, sort_order, ...
     * @return ?array  [['id' => ?int, 'name' => ?string, 'cards' => [...]], ...]
     */
    public static function groupCatalogue(PDO $conn, array $cards): ?array
    {
        $cats = self::all($conn, true);
        if (!$cats) return null;
        $byId = array_column($cats, null, 'id');
        $groups = [];
        foreach ($cats as $c) $groups[$c['id']] = ['id' => $c['id'], 'name' => $c['name'], 'cards' => []];
        $other = ['id' => null, 'name' => null, 'cards' => []];
        foreach ($cards as $card) {
            $cid = (int)($card['category_id'] ?? 0);
            if ($cid > 0 && isset($byId[$cid])) $groups[$cid]['cards'][] = $card;
            else $other['cards'][] = $card;
        }
        $groups = array_values(array_filter($groups, fn($g) => $g['cards']));
        if (!$groups) return null;   // categories exist but hold nothing offered: as before
        $sort = fn($a, $b) => ((int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0)) ?: strcasecmp((string)$a['title'], (string)$b['title']);
        foreach ($groups as &$g) usort($g['cards'], $sort);
        unset($g);
        if ($other['cards']) { usort($other['cards'], $sort); $groups[] = $other; }
        return $groups;
    }
}
