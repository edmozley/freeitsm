<?php
/**
 * Contracts: data processing agreements, TOMs and third-country transfers (GH #569).
 * Design and decisions: wiki Contracts-Data-Protection-Fields-Design.
 *
 * IN PLAIN TERMS
 * --------------
 * - A **DPA** (data processing agreement, German AVV) and the supplier's **TOMs**
 *   (technical and organisational measures) belong to the SUPPLIER: one framework DPA
 *   and one set of TOMs usually cover everything a supplier processes. Each contract
 *   shows the supplier's - unless it is ticked "This contract has its own DPA" / "own
 *   TOMs", when it keeps its own values (the requester's answers, 18 Dec 2026).
 * - **Third-country transfers** belong to the CONTRACT (they are part of the
 *   processing): not assessed / yes / no, and when yes, one row per destination country
 *   with its legal mechanism and a link.
 * - Everything starts **Not assessed**, so nothing changes for an existing install.
 * - "Open" means: a DPA required but not signed; TOMs asked for but not reviewed, or
 *   reviewed longer ago than Contracts -> Settings' review interval (12 months by
 *   default, 0 = no reminder); a transfer marked yes with no country, or a country
 *   with no mechanism.
 *
 * Every value is from a fixed list - a dropdown, never typed config.
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError

const CONTRACT_DPA_REQUIRED   = ['not_assessed', 'yes', 'no'];
const CONTRACT_DPA_STATUS     = ['outstanding', 'received', 'signed'];
const CONTRACT_TOMS_STATUS    = ['not_assessed', 'requested', 'received', 'reviewed', 'not_applicable'];
const CONTRACT_TRANSFER_STATE = ['not_assessed', 'yes', 'no'];
const CONTRACT_TRANSFER_MECHANISM = ['adequacy', 'scc', 'bcr', 'derogation', 'other'];

/** The data-protection fields on a supplier and on a contract, keyed by request name. */
const CONTRACT_DP_FIELDS = [
    'dpa_required'       => 'enum_required',
    'dpa_status'         => 'enum_status',
    'dpa_signed_date'    => 'date',
    'dpa_link'           => 'link',
    'toms_status'        => 'enum_toms',
    'toms_reviewed_date' => 'date',
    'toms_link'          => 'link',
];

/** True once Database Verification has added the columns and the transfers table. */
function contractDpReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $conn->query("SELECT dpa_required, toms_status FROM suppliers LIMIT 0");
            $conn->query("SELECT dpa_own, toms_own, transfer_state FROM contracts LIMIT 0");
            $conn->query("SELECT 1 FROM contract_transfers LIMIT 0");
            $ready = true;
        } catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/** ISO 3166-1 alpha-2 codes - stored on a transfer; named in the reader's language. */
function contractCountryCodes(): array
{
    return explode(' ', 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW');
}

/**
 * Countries as [code => name] in the reader's language, sorted by name. The names come
 * from PHP's intl extension (in the Docker image, and on any install that runs Domains'
 * international names); without it the code stands in for the name.
 */
function contractCountryList(string $locale = 'en'): array
{
    $out = [];
    foreach (contractCountryCodes() as $code) {
        $name = class_exists('Locale') ? (string)Locale::getDisplayRegion('-' . $code, str_replace('-', '_', $locale)) : '';
        $out[$code] = ($name !== '' && $name !== $code) ? $name : $code;
    }
    if (class_exists('Collator')) { $c = new Collator(str_replace('-', '_', $locale)); uasort($out, fn($a, $b) => $c->compare($a, $b)); }
    else asort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/**
 * Validates the data-protection fields present in a request. Only keys sent are
 * returned (an older screen or the API sending none changes nothing).
 *
 * @return array<string, ?string> column => value
 */
function contractDpValidate(array $in): array
{
    $out = [];
    foreach (CONTRACT_DP_FIELDS as $k => $type) {
        if (!array_key_exists($k, $in)) continue;
        $v = $in[$k];
        $v = is_string($v) ? trim($v) : $v;
        switch ($type) {
            case 'enum_required': $allowed = CONTRACT_DPA_REQUIRED; break;
            case 'enum_status':   $allowed = CONTRACT_DPA_STATUS; break;
            case 'enum_toms':     $allowed = CONTRACT_TOMS_STATUS; break;
            default: $allowed = null;
        }
        if ($allowed !== null) {
            if ($v === null || $v === '') { $out[$k] = $type === 'enum_status' ? null : 'not_assessed'; continue; }
            if (!in_array($v, $allowed, true)) throw new ServiceError('validation', 'invalid_field', "'$k' must be one of: " . implode(', ', $allowed) . '.');
            $out[$k] = $v;
        } elseif ($type === 'date') {
            if ($v === null || $v === '') { $out[$k] = null; continue; }
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v);
            if (!$d || $d->format('Y-m-d') !== $v) throw new ServiceError('validation', 'invalid_field', "'$k' must be a date (YYYY-MM-DD).");
            $out[$k] = $v;
        } else {   // a link: http(s) only, like the other DMS links
            if ($v === null || $v === '') { $out[$k] = null; continue; }
            if (!preg_match('#^https?://#i', (string)$v) || mb_strlen((string)$v) > 500) throw new ServiceError('validation', 'invalid_field', "'$k' must be an http(s) link of at most 500 characters.");
            $out[$k] = (string)$v;
        }
    }
    return $out;
}

/** Validated transfer rows: [[country, mechanism|null, link|null], ...]; blank rows are skipped. */
function contractDpCleanTransfers($rows): array
{
    $rows = is_array($rows) ? $rows : [];
    $codes = array_flip(contractCountryCodes());
    $clean = [];
    foreach ($rows as $r) {
        $c = strtoupper(trim((string)($r['country'] ?? '')));
        if ($c === '') continue;
        if (!isset($codes[$c])) throw new ServiceError('validation', 'invalid_field', "'$c' is not a country code (ISO 3166-1 alpha-2).");
        $m = (string)($r['mechanism'] ?? '');
        if ($m !== '' && !in_array($m, CONTRACT_TRANSFER_MECHANISM, true)) throw new ServiceError('validation', 'invalid_field', "'mechanism' must be one of: " . implode(', ', CONTRACT_TRANSFER_MECHANISM) . '.');
        $l = trim((string)($r['link'] ?? ''));
        if ($l !== '' && (!preg_match('#^https?://#i', $l) || mb_strlen($l) > 500)) throw new ServiceError('validation', 'invalid_field', 'A transfer link must be an http(s) link of at most 500 characters.');
        $clean[] = [$c, $m !== '' ? $m : null, $l !== '' ? $l : null];
    }
    return $clean;
}

/**
 * Checks everything data-protection in a request BEFORE the record itself is saved, so a
 * bad value never leaves the contract or supplier half-saved. Throws ServiceError.
 */
function contractDpCheck(array $in): void
{
    contractDpValidate($in);
    if (array_key_exists('transfer_state', $in) && !in_array((string)($in['transfer_state'] ?: 'not_assessed'), CONTRACT_TRANSFER_STATE, true)) {
        throw new ServiceError('validation', 'invalid_field', "'transfer_state' must be one of: " . implode(', ', CONTRACT_TRANSFER_STATE) . '.');
    }
    if (array_key_exists('transfers', $in)) contractDpCleanTransfers($in['transfers']);
}

/** Writes a supplier's DPA and TOMs fields - only those sent. */
function contractDpWriteSupplier(PDO $conn, int $supplierId, array $in): array
{
    if (!contractDpReady($conn)) return [];
    $f = contractDpValidate($in);
    if (!$f) return [];
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
    $conn->prepare("UPDATE suppliers SET $sets WHERE id = ?")->execute([...array_values($f), $supplierId]);
    return $f;
}

/**
 * Writes a contract's own DPA / TOMs (when it has its own), its transfer state and its
 * transfer rows - only what was sent. dpa_own / toms_own switch the override on or off;
 * the override's values are kept when it is switched off, so ticking it again brings
 * them back.
 *
 * @param array $in  dpa_own, toms_own (0/1), the CONTRACT_DP_FIELDS keys, transfer_state,
 *                   transfers: [{country, mechanism, link}]
 */
function contractDpWriteContract(PDO $conn, int $contractId, array $in): void
{
    if (!contractDpReady($conn)) return;
    $f = contractDpValidate($in);
    foreach (['dpa_own', 'toms_own'] as $k) if (array_key_exists($k, $in)) $f[$k] = !empty($in[$k]) ? 1 : 0;
    if (array_key_exists('transfer_state', $in)) {
        $s = (string)($in['transfer_state'] ?? '') ?: 'not_assessed';
        if (!in_array($s, CONTRACT_TRANSFER_STATE, true)) throw new ServiceError('validation', 'invalid_field', "'transfer_state' must be one of: " . implode(', ', CONTRACT_TRANSFER_STATE) . '.');
        $f['transfer_state'] = $s;
    }
    if ($f) {
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
        $conn->prepare("UPDATE contracts SET $sets WHERE id = ?")->execute([...array_values($f), $contractId]);
    }
    if (array_key_exists('transfers', $in)) {
        $clean = contractDpCleanTransfers($in['transfers']);
        $conn->prepare("DELETE FROM contract_transfers WHERE contract_id = ?")->execute([$contractId]);
        $ins = $conn->prepare("INSERT INTO contract_transfers (contract_id, country_code, mechanism, link, sort_order) VALUES (?, ?, ?, ?, ?)");
        foreach ($clean as $i => [$c, $m, $l]) $ins->execute([$contractId, $c, $m, $l, $i + 1]);
    }
}

/** The review interval in months for TOMs (Contracts -> Settings); 0 = no reminder. */
function contractTomsReviewMonths(PDO $conn): int
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_toms_review_months'");
        $st->execute();
        $v = $st->fetchColumn();
        return $v === false ? 12 : max(0, min(120, (int)$v));
    } catch (Throwable $e) { return 12; }
}

/**
 * A contract's data protection as it applies: DPA and TOMs from the supplier unless the
 * contract has its own, its transfers, and what is still open.
 *
 * @param array $contract  the contracts row (dpa_own, toms_own, dpa_*, toms_*, transfer_state)
 * @param ?array $supplier  the suppliers row (dpa_*, toms_*), or null for none / a customer contract
 * @param array $transfers  contract_transfers rows
 * @return array{dpa:array, toms:array, transfer_state:string, transfers:array, open:string[], assessed:bool}
 */
function contractDpEffective(array $contract, ?array $supplier, array $transfers, int $reviewMonths, ?string $today = null): array
{
    $today = $today ?? gmdate('Y-m-d');
    $pick = function (string $kind) use ($contract, $supplier) {
        $own = !empty($contract[$kind . '_own']) || $supplier === null;
        $src = $own ? $contract : $supplier;
        $keys = $kind === 'dpa' ? ['dpa_required', 'dpa_status', 'dpa_signed_date', 'dpa_link'] : ['toms_status', 'toms_reviewed_date', 'toms_link'];
        $out = ['source' => $own ? 'contract' : 'supplier'];
        foreach ($keys as $k) $out[substr($k, strlen($kind) + 1)] = $src[$k] ?? null;
        return $out;
    };
    $dpa = $pick('dpa');
    $toms = $pick('toms');
    $dpa['required'] = $dpa['required'] ?: 'not_assessed';
    $toms['status'] = $toms['status'] ?: 'not_assessed';
    $toms['review_due'] = null;
    if ($toms['status'] === 'reviewed' && $reviewMonths > 0 && !empty($toms['reviewed_date'])) {
        $due = (new DateTimeImmutable($toms['reviewed_date']))->modify("+{$reviewMonths} months")->format('Y-m-d');
        $toms['review_due'] = $due;
    }
    $state = (string)($contract['transfer_state'] ?? '') ?: 'not_assessed';
    $open = [];
    if ($dpa['required'] === 'yes' && $dpa['status'] !== 'signed') $open[] = 'dpa_unsigned';
    if (in_array($toms['status'], ['requested', 'received'], true)) $open[] = 'toms_unreviewed';
    if ($toms['review_due'] !== null && $toms['review_due'] <= $today) $open[] = 'toms_review_due';
    if ($state === 'yes') {
        if (!$transfers) $open[] = 'transfer_no_country';
        foreach ($transfers as $t) if (empty($t['mechanism'])) { $open[] = 'transfer_no_mechanism'; break; }
    }
    return [
        'dpa' => $dpa, 'toms' => $toms, 'transfer_state' => $state,
        'transfers' => array_map(fn($t) => ['country' => $t['country_code'], 'mechanism' => $t['mechanism'], 'link' => $t['link']], $transfers),
        'open' => $open,
        'assessed' => $dpa['required'] !== 'not_assessed' || $toms['status'] !== 'not_assessed' || $state !== 'not_assessed',
    ];
}

/** Loads what contractDpEffective() needs for one contract. Null before Database Verification. */
function contractDpForContract(PDO $conn, int $contractId): ?array
{
    if (!contractDpReady($conn)) return null;
    $c = $conn->prepare("SELECT * FROM contracts WHERE id = ?");
    $c->execute([$contractId]);
    $row = $c->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $sup = null;
    if (!empty($row['supplier_id']) && ($row['party_type'] ?? 'supplier') === 'supplier') {
        $s = $conn->prepare("SELECT dpa_required, dpa_status, dpa_signed_date, dpa_link, toms_status, toms_reviewed_date, toms_link FROM suppliers WHERE id = ?");
        $s->execute([(int)$row['supplier_id']]);
        $sup = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $t = $conn->prepare("SELECT country_code, mechanism, link FROM contract_transfers WHERE contract_id = ? ORDER BY sort_order, id");
    $t->execute([$contractId]);
    $eff = contractDpEffective($row, $sup, $t->fetchAll(PDO::FETCH_ASSOC) ?: [], contractTomsReviewMonths($conn));
    // The contract's own values too, so the edit form can show them while the override is off.
    $eff['own'] = ['dpa_own' => (int)($row['dpa_own'] ?? 0), 'toms_own' => (int)($row['toms_own'] ?? 0)];
    foreach (array_keys(CONTRACT_DP_FIELDS) as $k) $eff['own'][$k] = $row[$k] ?? null;
    $eff['has_supplier'] = $sup !== null;
    return $eff;
}

/**
 * SQL for "data protection: open" on the contract list (alias c = contracts, s = suppliers),
 * matching contractDpEffective()'s open rules. Empty before Database Verification.
 */
function contractDpOpenSql(PDO $conn): string
{
    if (!contractDpReady($conn)) return '';
    $m = contractTomsReviewMonths($conn);
    $own = fn(string $k, string $field) => "CASE WHEN c.{$k}_own = 1 OR s.id IS NULL THEN c.$field ELSE s.$field END";
    $dpaReq = $own('dpa', 'dpa_required');
    $dpaSt  = $own('dpa', 'dpa_status');
    $toms   = $own('toms', 'toms_status');
    $tomsD  = $own('toms', 'toms_reviewed_date');
    $due = $m > 0 ? " OR ($toms = 'reviewed' AND $tomsD IS NOT NULL AND DATE_ADD($tomsD, INTERVAL $m MONTH) <= UTC_DATE())" : '';
    return "(($dpaReq = 'yes' AND COALESCE($dpaSt, '') <> 'signed')"
         . " OR $toms IN ('requested', 'received')$due"
         . " OR (c.transfer_state = 'yes' AND (NOT EXISTS (SELECT 1 FROM contract_transfers ct WHERE ct.contract_id = c.id)"
         . "     OR EXISTS (SELECT 1 FROM contract_transfers ct WHERE ct.contract_id = c.id AND (ct.mechanism IS NULL OR ct.mechanism = '')))))";
}
