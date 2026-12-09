<?php
/**
 * CatalogueAccountsService - a second account catalogue (6.4.0), ONCE.
 * Design: wiki Project-Numbering-Nesting-Accounts-Design, stage 3.
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT IT IS
 * Some organisations report their spending twice: in their own chart of accounts,
 * and in a catalogue someone else lays down - a lender's, or the public budget
 * codes every purchase must be bought under. This keeps that second catalogue
 * (code, name, active - one company's, like accounts) and a MAPPING: each of the
 * company's own accounts may point at one catalogue account (accounts.catalogue_account_id),
 * many to one. Nothing is entered twice - a cost is still given only its own account,
 * and the catalogue view is that same breakdown regrouped through the mapping
 * (projectBreakdownByCatalogue() in includes/projects/accounts.php).
 *
 * 🔑 The catalogue's NAME ("Public budget codes") is one setting for the install,
 *   accounts_catalogue_name. Empty = not set up: nothing new shows anywhere.
 * 🔑 THE CODE IS TEXT, unique per company ignoring case - the accounts rules.
 * 🔑 A catalogue account that accounts map to cannot be deleted - switch it off.
 * 🔑 A mapping stays in one company: an account maps only to its own company's
 *   catalogue account.
 * COMPANIES: by-id methods 404 a row in a company the caller cannot reach.
 *
 * @wiki Second-Account-Catalogue-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/accounts.php';

class CatalogueAccountsService
{
    const NAME_SETTING = 'accounts_catalogue_name';
    const LABEL_MAX = 60;

    /** Has Database Verification created the table and the mapping column? */
    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $conn->query("SELECT 1 FROM catalogue_accounts LIMIT 0");
                $conn->query("SELECT catalogue_account_id FROM accounts LIMIT 0");
                $ready = true;
            } catch (Throwable) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** The catalogue's name, or '' when it is not set up (then nothing about it is shown). */
    public static function name(PDO $conn): string
    {
        if (!self::ready($conn)) return '';
        try {
            $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
            $st->execute([self::NAME_SETTING]);
            return trim((string)$st->fetchColumn());
        } catch (Throwable) {
            return '';
        }
    }

    /** Name the catalogue; '' switches it off again (its accounts and mappings are kept). */
    public static function setName(PDO $conn, string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) > self::LABEL_MAX) throw new ServiceError('validation', 'invalid_field', 'Give the catalogue a name of at most ' . self::LABEL_MAX . ' characters.');
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
             ->execute([self::NAME_SETTING, $name]);
        return $name;
    }

    /**
     * One company's catalogue accounts, with how many of its own accounts map to each.
     *
     * @return array [{id, tenant_id, code, name, is_active, mapped}]
     */
    public static function listForCompany(PDO $conn, ActorContext $actor, int $tenantId): array
    {
        AccountsService::assertCompany($conn, $actor, $tenantId);
        $st = $conn->prepare("SELECT c.id, c.tenant_id, c.code, c.name, c.is_active,
                                     (SELECT COUNT(*) FROM accounts a WHERE a.catalogue_account_id = c.id) AS mapped
                                FROM catalogue_accounts c WHERE c.tenant_id = ? ORDER BY c.code");
        $st->execute([$tenantId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'tenant_id' => (int)$r['tenant_id'], 'code' => $r['code'], 'name' => $r['name'],
                                    'is_active' => (int)$r['is_active'], 'mapped' => (int)$r['mapped']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** One row, or not found when it is outside the caller's companies. */
    public static function load(PDO $conn, ActorContext $actor, int $id): array
    {
        $st = $conn->prepare("SELECT * FROM catalogue_accounts WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !self::canReach($actor, (int)$row['tenant_id'])) {
            throw new ServiceError('not_found', 'not_found', 'Catalogue account not found.');
        }
        return $row;
    }

    /** Add one: code and name required. Returns its id. */
    public static function create(PDO $conn, ActorContext $actor, int $tenantId, array $in): int
    {
        AccountsService::assertCompany($conn, $actor, $tenantId);
        $code = AccountsService::cleanCode($in['code'] ?? null);
        $name = self::cleanName($in['name'] ?? null);
        $active = array_key_exists('is_active', $in) ? AccountsService::cleanBool($in['is_active'], 'is_active') : 1;
        self::assertCodeFree($conn, $tenantId, $code, null);
        $conn->prepare("INSERT INTO catalogue_accounts (tenant_id, code, name, is_active) VALUES (?, ?, ?, ?)")->execute([$tenantId, $code, $name, $active]);
        return (int)$conn->lastInsertId();
    }

    /** Change one - only the keys present (code, name, is_active). */
    public static function update(PDO $conn, ActorContext $actor, int $id, array $in): void
    {
        $row = self::load($conn, $actor, $id);
        $set = [];
        if (array_key_exists('code', $in)) {
            $set['code'] = AccountsService::cleanCode($in['code']);
            self::assertCodeFree($conn, (int)$row['tenant_id'], $set['code'], $id);
        }
        if (array_key_exists('name', $in))      $set['name'] = self::cleanName($in['name']);
        if (array_key_exists('is_active', $in)) $set['is_active'] = AccountsService::cleanBool($in['is_active'], 'is_active');
        if (!$set) return;
        $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
        $conn->prepare("UPDATE catalogue_accounts SET $cols WHERE id = ?")->execute(array_merge(array_values($set), [$id]));
    }

    /** Delete one - refused while any account maps to it (switch it off instead). */
    public static function delete(PDO $conn, ActorContext $actor, int $id): void
    {
        self::load($conn, $actor, $id);
        $st = $conn->prepare("SELECT COUNT(*) FROM accounts WHERE catalogue_account_id = ?");
        $st->execute([$id]);
        if (($n = (int)$st->fetchColumn()) > 0) {
            throw new ServiceError('conflict', 'in_use', "Accounts mapped to it: $n. Map them elsewhere, or switch it off instead of deleting it.");
        }
        $conn->prepare("DELETE FROM catalogue_accounts WHERE id = ?")->execute([$id]);
    }

    /**
     * Map one of the company's own accounts to a catalogue account, or null to unmap.
     * The catalogue account must be the account's own company's.
     */
    public static function mapAccount(PDO $conn, ActorContext $actor, int $accountId, $catalogueId): void
    {
        $acc = AccountsService::load($conn, $actor, $accountId);
        $cid = $catalogueId === null || $catalogueId === '' || (int)$catalogueId === 0 ? null : (int)$catalogueId;
        if ($cid !== null) {
            $st = $conn->prepare("SELECT tenant_id FROM catalogue_accounts WHERE id = ?");
            $st->execute([$cid]);
            $t = $st->fetchColumn();
            if ($t === false || (int)$t !== (int)$acc['tenant_id']) {
                throw new ServiceError('validation', 'invalid_field', 'That catalogue account is not in this account\'s company.');
            }
        }
        $conn->prepare("UPDATE accounts SET catalogue_account_id = ? WHERE id = ?")->execute([$cid, $accountId]);
    }

    /**
     * The mapping for a set of accounts, for the breakdown: account id => catalogue {id, code, name}
     * (accounts with no mapping are left out). One query.
     *
     * @param int[] $accountIds
     */
    public static function mapFor(PDO $conn, array $accountIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if (!$ids || !self::ready($conn)) return [];
        $st = $conn->prepare("SELECT a.id AS account_id, c.id, c.code, c.name FROM accounts a JOIN catalogue_accounts c ON c.id = a.catalogue_account_id
                               WHERE a.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['account_id']] = ['id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name']];
        return $out;
    }

    private static function cleanName($v): string
    {
        $s = trim((string)$v);
        if ($s === '') throw new ServiceError('validation', 'missing_field', 'Give it a name.');
        if (mb_strlen($s) > AccountsService::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'The name is too long.');
        return $s;
    }

    private static function assertCodeFree(PDO $conn, int $tenantId, string $code, ?int $exceptId): void
    {
        $st = $conn->prepare("SELECT id FROM catalogue_accounts WHERE tenant_id = ? AND code = ?" . ($exceptId ? " AND id <> ?" : ''));
        $st->execute($exceptId ? [$tenantId, $code, $exceptId] : [$tenantId, $code]);
        if ($st->fetchColumn() !== false) {
            throw new ServiceError('conflict', 'conflict', "Code {$code} is already in this company's catalogue. Codes are matched ignoring capitals.");
        }
    }

    private static function canReach(ActorContext $actor, int $tenantId): bool
    {
        return $actor->companyScope === null || in_array($tenantId, array_map('intval', $actor->companyScope), true);
    }
}
