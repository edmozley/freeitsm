<?php
/**
 * Purchase orders: the organisations on a PO and their contacts (discussion #603, part 1).
 *
 * @acelr22: "support multiple associated vendors/suppliers or organizations within a single
 * PO ... separate contact information for each ... maintain a vendor directory and reuse these
 * details". The directory already existed - Contracts -> Suppliers and their Contacts, shared
 * with Purchase orders. This adds:
 *
 *   - THE SUPPLIER'S CONTACTS ON THE PO, each with their roles (includes/contact_roles.php),
 *     and a MAIN CONTACT for the PO (purchase_orders.main_contact_id) - Send offers them
 *     first and the PDF names them;
 *   - OTHER ORGANISATIONS involved (purchase_order_parties): a reseller, the manufacturer, an
 *     installer... each with a role from a list (purchase_order_org_roles, Settings ->
 *     Organisation roles) and optionally a contact. A directory supplier, or a one-off typed
 *     on the PO with its contact - and ADD TO SUPPLIERS turns a one-off (or the PO's own one-off
 *     organisation) into a directory supplier, so it is typed once.
 *
 * TRAP (answer 1a): only the PO's own supplier is paid on it. These organisations carry NO
 * money - no totals, tax, budget or supplier spend ever reads this table. A second supplier
 * paid means a second PO.
 *
 * Every change is written to the PO's history. Who may change: Register (mustRegister); who
 * may see: whoever can see the PO.
 *
 * @wiki Purchase-Orders-Parties-Developer-Guide
 */

require_once __DIR__ . '/purchase_orders.php';
require_once __DIR__ . '/../contact_roles.php';

final class PurchaseOrderParties
{
    /** Has Database Verification added part 1 (#603)? */
    public static function ready(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try {
            $conn->query("SELECT id, purchase_order_id, role_id, supplier_id, name, contact_id, contact_name, contact_email, contact_phone FROM purchase_order_parties LIMIT 0");
            $conn->query("SELECT id FROM purchase_order_org_roles LIMIT 0");
            $conn->query("SELECT main_contact_id FROM purchase_orders LIMIT 0");
            return $known = true;
        } catch (Throwable $e) {
            return $known = false;
        }
    }

    private static function need(PDO $conn): void
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
    }

    // ---------------------------------------------------------------- organisation roles

    /** Settings -> Organisation roles, in their order, each with how many POs use it. */
    public static function roles(PDO $conn, bool $activeOnly = false): array
    {
        if (!self::ready($conn)) return [];
        $rows = $conn->query("SELECT r.id, r.name, r.display_order, r.is_active,
                                     (SELECT COUNT(*) FROM purchase_order_parties p WHERE p.role_id = r.id) AS in_use
                                FROM purchase_order_org_roles r" . ($activeOnly ? " WHERE r.is_active = 1" : "") . "
                               ORDER BY r.display_order, r.name")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'display_order' => (int)$r['display_order'],
                    'is_active' => (bool)$r['is_active'], 'in_use' => (int)$r['in_use']];
        }, $rows);
    }

    public static function saveRole(PDO $conn, array $in, ?int $id = null): int
    {
        self::need($conn);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'A role needs a name of up to 60 characters.');
        $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
        if ($id) {
            $conn->prepare("UPDATE purchase_order_org_roles SET name = ?, is_active = ? WHERE id = ?")->execute([$name, $active, $id]);
            return $id;
        }
        $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_org_roles")->fetchColumn();
        $conn->prepare("INSERT INTO purchase_order_org_roles (name, display_order, is_active) VALUES (?, ?, ?)")->execute([$name, $order, $active]);
        return (int)$conn->lastInsertId();
    }

    /** Delete a role no PO uses; one in use is retired instead (untick In use). */
    public static function deleteRole(PDO $conn, int $id): void
    {
        self::need($conn);
        $st = $conn->prepare("SELECT COUNT(*) FROM purchase_order_parties WHERE role_id = ?");
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new ServiceError('validation', 'in_use', 'Purchase orders use this role. Untick In use to retire it instead.');
        $conn->prepare("DELETE FROM purchase_order_org_roles WHERE id = ?")->execute([$id]);
    }

    public static function moveRole(PDO $conn, int $id, int $dir): void
    {
        $ids = array_column(self::roles($conn), 'id');
        $i = array_search($id, $ids, true);
        $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $st = $conn->prepare("UPDATE purchase_order_org_roles SET display_order = ? WHERE id = ?");
        foreach ($ids as $k => $rid) $st->execute([($k + 1) * 10, $rid]);
    }

    // ---------------------------------------------------------------- a supplier's contacts

    /**
     * A directory supplier's contacts as the PO shows them: in use ones, plus $keep (the PO's
     * main contact, even if since switched off), each with roles, email and phones.
     */
    public static function contacts(PDO $conn, ?int $supplierId, ?int $keep = null): array
    {
        if (!$supplierId) return [];
        $st = $conn->prepare("SELECT id, first_name, surname, job_title, email, mobile, direct_dial, switchboard, is_active FROM contacts
                               WHERE supplier_id = ? AND (is_active = 1 OR id = ?) ORDER BY first_name, surname");
        $st->execute([$supplierId, (int)$keep]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $roles = contactRolesFor($conn, array_column($rows, 'id'));
        return array_map(function ($c) use ($roles) {
            return ['id' => (int)$c['id'], 'name' => trim($c['first_name'] . ' ' . $c['surname']), 'job_title' => (string)($c['job_title'] ?? ''),
                    'email' => (string)($c['email'] ?? ''), 'mobile' => (string)($c['mobile'] ?? ''), 'direct_dial' => (string)($c['direct_dial'] ?? ''),
                    'switchboard' => (string)($c['switchboard'] ?? ''), 'is_active' => (bool)$c['is_active'],
                    'roles' => $roles[(int)$c['id']] ?? []];
        }, $rows);
    }

    /** A contact of this supplier, or a validation error. */
    private static function supplierContact(PDO $conn, int $supplierId, int $contactId): array
    {
        $st = $conn->prepare("SELECT id, TRIM(CONCAT(first_name, ' ', surname)) AS name FROM contacts WHERE id = ? AND supplier_id = ?");
        $st->execute([$contactId, $supplierId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) throw new ServiceError('validation', 'invalid_field', 'Choose one of that supplier\'s contacts.');
        return $c;
    }

    /** The PO's main contact - one of its supplier's contacts - or none (null). */
    public static function setMainContact(PDO $conn, ActorContext $ctx, int $poId, ?int $contactId): void
    {
        self::need($conn);
        PurchaseOrdersService::mustRegister($conn, $ctx, $poId);
        $st = $conn->prepare("SELECT po.party_type, po.supplier_id, po.main_contact_id, TRIM(CONCAT(c.first_name, ' ', c.surname)) AS old_name
                                FROM purchase_orders po LEFT JOIN contacts c ON c.id = po.main_contact_id WHERE po.id = ?");
        $st->execute([$poId]);
        $po = $st->fetch(PDO::FETCH_ASSOC);
        $new = null;
        if ($contactId) {
            if ($po['party_type'] !== 'supplier' || !$po['supplier_id']) throw new ServiceError('validation', 'invalid_field', 'Only a purchase order with a supplier from your list has contacts.');
            $new = self::supplierContact($conn, (int)$po['supplier_id'], $contactId);
        }
        if ((int)$po['main_contact_id'] === (int)$contactId) return;
        $conn->prepare("UPDATE purchase_orders SET main_contact_id = ? WHERE id = ?")->execute([$contactId ?: null, $poId]);
        PurchaseOrdersService::audit($conn, $poId, $ctx, 'main_contact', $po['old_name'] ?: null, $new ? $new['name'] : null);
    }

    // ---------------------------------------------------------------- other organisations

    /** The other organisations on a PO, in order, as its page shows them. */
    public static function forPo(PDO $conn, int $poId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare("SELECT p.*, r.name AS role_name, COALESCE(NULLIF(s.trading_name, ''), s.legal_name) AS supplier_name,
                                     TRIM(CONCAT(c.first_name, ' ', c.surname)) AS c_name, c.email AS c_email, c.job_title AS c_job,
                                     COALESCE(NULLIF(c.direct_dial, ''), NULLIF(c.mobile, ''), c.switchboard) AS c_phone
                                FROM purchase_order_parties p
                                LEFT JOIN purchase_order_org_roles r ON r.id = p.role_id
                                LEFT JOIN suppliers s ON s.id = p.supplier_id
                                LEFT JOIN contacts c ON c.id = p.contact_id
                               WHERE p.purchase_order_id = ? ORDER BY p.display_order, p.id");
        $st->execute([$poId]);
        return array_map(function ($p) {
            $dir = $p['supplier_id'] !== null;
            $contact = $dir
                ? ($p['contact_id'] !== null ? ['name' => $p['c_name'], 'email' => (string)($p['c_email'] ?? ''), 'phone' => (string)($p['c_phone'] ?? ''), 'job_title' => (string)($p['c_job'] ?? '')] : null)
                : (($p['contact_name'] ?? '') !== '' || ($p['contact_email'] ?? '') !== '' || ($p['contact_phone'] ?? '') !== ''
                    ? ['name' => (string)$p['contact_name'], 'email' => (string)($p['contact_email'] ?? ''), 'phone' => (string)($p['contact_phone'] ?? ''), 'job_title' => ''] : null);
            return ['id' => (int)$p['id'], 'role_id' => $p['role_id'] !== null ? (int)$p['role_id'] : null, 'role' => $p['role_name'],
                    'supplier_id' => $dir ? (int)$p['supplier_id'] : null,
                    // A directory supplier deleted since leaves the row with no name: shown, never hidden.
                    'name' => $dir ? $p['supplier_name'] : ($p['name'] !== null && $p['name'] !== '' ? $p['name'] : null),
                    'one_off' => !$dir && $p['name'] !== null && $p['name'] !== '',
                    'contact_id' => $p['contact_id'] !== null ? (int)$p['contact_id'] : null, 'contact' => $contact,
                    'contact_name' => $dir ? '' : (string)($p['contact_name'] ?? ''), 'contact_email' => $dir ? '' : (string)($p['contact_email'] ?? ''),
                    'contact_phone' => $dir ? '' : (string)($p['contact_phone'] ?? '')];
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Adds an organisation to a PO, or changes one.
     *
     * @param array $in  role_id; supplier_id (a directory supplier, with contact_id one of its
     *                   contacts) OR name (a one-off, with contact_name / contact_email / contact_phone)
     * @return array  the PO's organisations (forPo)
     */
    public static function save(PDO $conn, ActorContext $ctx, int $poId, array $in, ?int $partyId = null): array
    {
        self::need($conn);
        PurchaseOrdersService::mustRegister($conn, $ctx, $poId);
        $before = null;
        if ($partyId) {
            $b = $conn->prepare("SELECT * FROM purchase_order_parties WHERE id = ? AND purchase_order_id = ?");
            $b->execute([$partyId, $poId]);
            $before = $b->fetch(PDO::FETCH_ASSOC);
            if (!$before) throw new ServiceError('not_found', 'not_found', 'That organisation is no longer on this purchase order.');
        } elseif (!PurchaseOrdersService::settings($conn)['other_orgs']) {
            throw new ServiceError('validation', 'switched_off', 'Other organisations on a PO are switched off (Purchase orders -> Settings -> General).');
        }

        // The role: one from the list (in use, or the one it already has).
        $roleId = (int)($in['role_id'] ?? 0) ?: null;
        $roles = self::roles($conn);
        if ($roleId) {
            $role = array_values(array_filter($roles, function ($r) use ($roleId) { return $r['id'] === $roleId; }))[0] ?? null;
            if (!$role || (!$role['is_active'] && (int)($before['role_id'] ?? 0) !== $roleId)) throw new ServiceError('validation', 'invalid_field', 'Choose a role from the list.');
        } elseif (array_filter($roles, function ($r) { return $r['is_active']; })) {
            throw new ServiceError('validation', 'invalid_field', 'Choose what the organisation does on this purchase order.');
        }

        // Who: a directory supplier, or a one-off with its contact typed in.
        $supplierId = (int)($in['supplier_id'] ?? 0) ?: null;
        $row = ['role_id' => $roleId, 'supplier_id' => null, 'name' => null, 'contact_id' => null, 'contact_name' => null, 'contact_email' => null, 'contact_phone' => null];
        if ($supplierId) {
            $s = $conn->prepare("SELECT 1 FROM suppliers WHERE id = ?");
            $s->execute([$supplierId]);
            if (!$s->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a supplier from the list.');
            $own = $conn->prepare("SELECT 1 FROM purchase_orders WHERE id = ? AND party_type = 'supplier' AND supplier_id = ?");
            $own->execute([$poId, $supplierId]);
            if ($own->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That is this purchase order\'s own supplier - its contacts are on the Contacts card.');
            $row['supplier_id'] = $supplierId;
            if ((int)($in['contact_id'] ?? 0)) $row['contact_id'] = (int)self::supplierContact($conn, $supplierId, (int)$in['contact_id'])['id'];
        } else {
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) throw new ServiceError('validation', 'invalid_field', 'Choose a supplier, or type the organisation\'s name.');
            $row['name'] = $name;
            $cn = trim((string)($in['contact_name'] ?? ''));
            $ce = trim((string)($in['contact_email'] ?? ''));
            $cp = trim((string)($in['contact_phone'] ?? ''));
            if (mb_strlen($cn) > 150) throw new ServiceError('validation', 'invalid_field', 'The contact\'s name is up to 150 characters.');
            if ($ce !== '' && (mb_strlen($ce) > 255 || !filter_var($ce, FILTER_VALIDATE_EMAIL))) throw new ServiceError('validation', 'invalid_field', "\"$ce\" is not an email address.");
            if (mb_strlen($cp) > 50) throw new ServiceError('validation', 'invalid_field', 'The phone number is up to 50 characters.');
            $row['contact_name'] = $cn !== '' ? $cn : null;
            $row['contact_email'] = $ce !== '' ? $ce : null;
            $row['contact_phone'] = $cp !== '' ? $cp : null;
        }

        // The same organisation in the same role twice says nothing new.
        $dup = $conn->prepare("SELECT COUNT(*) FROM purchase_order_parties WHERE purchase_order_id = ? AND id <> ? AND COALESCE(role_id, 0) = ?
                                 AND " . ($row['supplier_id'] ? "supplier_id = ?" : "supplier_id IS NULL AND LOWER(name) = LOWER(?)"));
        $dup->execute([$poId, (int)$partyId, (int)$roleId, $row['supplier_id'] ?: $row['name']]);
        if ((int)$dup->fetchColumn() > 0) throw new ServiceError('validation', 'duplicate', 'That organisation is already on this purchase order in that role.');

        $label = self::label($conn, $row);
        if ($before) {
            $set = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($row)));
            $conn->prepare("UPDATE purchase_order_parties SET $set WHERE id = ?")->execute(array_merge(array_values($row), [$partyId]));
            $old = self::label($conn, $before);
            if ($old !== $label) PurchaseOrdersService::audit($conn, $poId, $ctx, 'org_changed', $old, $label);
        } else {
            $row['purchase_order_id'] = $poId;
            $row['display_order'] = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_parties WHERE purchase_order_id = " . (int)$poId)->fetchColumn();
            $cols = array_keys($row);
            $conn->prepare("INSERT INTO purchase_order_parties (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")->execute(array_values($row));
            PurchaseOrdersService::audit($conn, $poId, $ctx, 'org_added', null, $label);
        }
        return self::forPo($conn, $poId);
    }

    public static function remove(PDO $conn, ActorContext $ctx, int $poId, int $partyId): array
    {
        self::need($conn);
        PurchaseOrdersService::mustRegister($conn, $ctx, $poId);
        $b = $conn->prepare("SELECT * FROM purchase_order_parties WHERE id = ? AND purchase_order_id = ?");
        $b->execute([$partyId, $poId]);
        $before = $b->fetch(PDO::FETCH_ASSOC);
        if ($before) {
            $conn->prepare("DELETE FROM purchase_order_parties WHERE id = ?")->execute([$partyId]);
            PurchaseOrdersService::audit($conn, $poId, $ctx, 'org_removed', self::label($conn, $before), null);
        }
        return self::forPo($conn, $poId);
    }

    /** "Reseller: Acme Ltd (Jo Bloggs)" - for the PO's history. */
    private static function label(PDO $conn, array $row): string
    {
        $q = function (string $sql, $id) use ($conn) { if (!$id) return null; $s = $conn->prepare($sql); $s->execute([(int)$id]); $v = $s->fetchColumn(); return $v === false ? null : $v; };
        $role = $q("SELECT name FROM purchase_order_org_roles WHERE id = ?", $row['role_id'] ?? null);
        $who = $row['supplier_id'] ? $q("SELECT COALESCE(NULLIF(trading_name, ''), legal_name) FROM suppliers WHERE id = ?", $row['supplier_id']) : $row['name'];
        $contact = $row['contact_id'] ? $q("SELECT TRIM(CONCAT(first_name, ' ', surname)) FROM contacts WHERE id = ?", $row['contact_id']) : ($row['contact_name'] ?? null);
        return mb_substr(($role ? $role . ': ' : '') . ($who ?: '?') . ($contact ? ' (' . $contact . ')' : ''), 0, 1000);
    }

    // ---------------------------------------------------------------- Add to suppliers

    /**
     * A one-off organisation into the supplier directory, so it is never typed again: a new
     * supplier (or the one already there with that name - matchSupplier()), and its typed
     * contact as a Contacts entry. The row then points at the directory.
     *
     * @return array{supplier_id:int, existing:bool, parties:array}
     */
    public static function toSupplier(PDO $conn, ActorContext $ctx, int $poId, int $partyId): array
    {
        self::need($conn);
        PurchaseOrdersService::mustRegister($conn, $ctx, $poId);
        $b = $conn->prepare("SELECT * FROM purchase_order_parties WHERE id = ? AND purchase_order_id = ?");
        $b->execute([$partyId, $poId]);
        $p = $b->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new ServiceError('not_found', 'not_found', 'That organisation is no longer on this purchase order.');
        if ($p['supplier_id'] !== null || trim((string)$p['name']) === '') throw new ServiceError('validation', 'invalid_field', 'It is already one of your suppliers.');
        [$supplierId, $existing] = self::directorySupplier($conn, (string)$p['name']);
        $contactId = self::directoryContact($conn, $supplierId, (string)($p['contact_name'] ?? ''), (string)($p['contact_email'] ?? ''), (string)($p['contact_phone'] ?? ''));
        $conn->prepare("UPDATE purchase_order_parties SET supplier_id = ?, name = NULL, contact_id = ?, contact_name = NULL, contact_email = NULL, contact_phone = NULL WHERE id = ?")
             ->execute([$supplierId, $contactId, $partyId]);
        PurchaseOrdersService::audit($conn, $poId, $ctx, 'added_to_suppliers', null, (string)$p['name']);
        return ['supplier_id' => $supplierId, 'existing' => $existing, 'parties' => self::forPo($conn, $poId)];
    }

    /**
     * The PO's OWN one-off organisation (party "A one-off organisation") into the directory: the
     * PO then names that supplier. Written straight, not through save(): it is the same
     * organisation, so an approved PO's lock (which guards what it was approved ON) does not
     * stand in the way - but it goes in the history.
     *
     * @return array{supplier_id:int, existing:bool}
     */
    public static function ownToSupplier(PDO $conn, ActorContext $ctx, int $poId): array
    {
        PurchaseOrdersService::mustRegister($conn, $ctx, $poId);
        $st = $conn->prepare("SELECT party_type, party_name FROM purchase_orders WHERE id = ?");
        $st->execute([$poId]);
        $po = $st->fetch(PDO::FETCH_ASSOC);
        if (!$po || $po['party_type'] !== 'other' || trim((string)$po['party_name']) === '') throw new ServiceError('validation', 'invalid_field', 'Only a one-off organisation is added to your suppliers.');
        [$supplierId, $existing] = self::directorySupplier($conn, (string)$po['party_name']);
        $conn->prepare("UPDATE purchase_orders SET party_type = 'supplier', supplier_id = ?, party_name = NULL WHERE id = ?")->execute([$supplierId, $poId]);
        PurchaseOrdersService::audit($conn, $poId, $ctx, 'added_to_suppliers', null, (string)$po['party_name']);
        return ['supplier_id' => $supplierId, 'existing' => $existing];
    }

    /** The supplier with this name (exactly, or the same apart from "Ltd" and the like), or a new one. */
    private static function directorySupplier(PDO $conn, string $name): array
    {
        $m = PurchaseOrdersService::matchSupplier($conn, $name);
        if ($m) return [(int)$m['id'], true];
        $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES (?, 1)")->execute([mb_substr(trim($name), 0, 255)]);
        $id = (int)$conn->lastInsertId();
        if (function_exists('wf_emit')) wf_emit('supplier', 'created', $id, trim($name));
        return [$id, false];
    }

    /** A typed contact into the supplier's Contacts (the one already there with that email, if any); null when none was typed. */
    private static function directoryContact(PDO $conn, int $supplierId, string $name, string $email, string $phone): ?int
    {
        $name = trim($name); $email = trim($email); $phone = trim($phone);
        if ($name === '' && $email === '') return null;
        if ($email !== '') {
            $f = $conn->prepare("SELECT id FROM contacts WHERE supplier_id = ? AND LOWER(email) = LOWER(?) LIMIT 1");
            $f->execute([$supplierId, $email]);
            if ($id = $f->fetchColumn()) return (int)$id;
        }
        // contacts needs a first name and a surname: "Jo Bloggs" -> Jo / Bloggs; one word is a first name.
        $parts = preg_split('/\s+/u', $name !== '' ? $name : strstr($email, '@', true));
        $first = array_shift($parts);
        $conn->prepare("INSERT INTO contacts (supplier_id, first_name, surname, email, direct_dial, is_active) VALUES (?, ?, ?, ?, ?, 1)")
             ->execute([$supplierId, mb_substr((string)$first, 0, 100), mb_substr(implode(' ', $parts), 0, 100), $email !== '' ? $email : null, $phone !== '' ? $phone : null]);
        $id = (int)$conn->lastInsertId();
        if (function_exists('wf_emit')) wf_emit('supplier_contact', 'created', $id, $name);
        return $id;
    }

    // ---------------------------------------------------------------- Send

    /** The other organisations' contacts Send can copy the PO to (optional, per send): those with an email. */
    public static function copyTo(PDO $conn, int $poId): array
    {
        $out = [];
        foreach (self::forPo($conn, $poId) as $p) {
            if (!$p['contact'] || $p['contact']['email'] === '') continue;
            $out[] = ['org' => (string)$p['name'], 'role' => (string)($p['role'] ?? ''), 'name' => $p['contact']['name'], 'email' => $p['contact']['email']];
        }
        return $out;
    }
}
