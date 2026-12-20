<?php
/**
 * Domains — watching the outside world for your names.
 *
 * Two optional scans, both OFF by default (Domains → Settings → Monitoring):
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * CERTIFICATE TRANSPARENCY (crt.sh)
 *
 * Every publicly trusted certificate is published in public logs. crt.sh
 * indexes them, so asking it "what certificates exist for example.com?" shows
 * every one ever issued — including one somebody obtained without you knowing,
 * which is the first visible step of a lot of phishing. New ones are stored
 * unacknowledged and shown on the domain; the FIRST scan of a domain records
 * everything already there as acknowledged, so switching the watch on does not
 * produce a wall of "new" certificates that are years old.
 *
 * ⚠️ crt.sh is a free community service with no published terms and a low rate
 * limit (a handful of queries a minute per address). The scheduled run asks
 * about each domain at most weekly and paces the queries. It is slow and
 * sometimes times out; a failure is simply retried next time.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * LOOK-ALIKES (typo-squatting)
 *
 * The names one slip from yours — examp1e.com, exmaple.com, example-login.com,
 * example.co — generated here the way dnstwist does it, then resolved. A
 * look-alike that resolves exists; one with MAIL servers can receive the
 * invoices and password resets people mistype. Existence is all DNS can tell
 * us — whether it is malicious is a person's judgement, so each one can be
 * dismissed.
 *
 * Only primary and secondary domains are scanned: the look-alikes of a parked
 * name are not worth a thousand DNS queries.
 */

require_once __DIR__ . '/lookup.php';
require_once __DIR__ . '/dns.php';
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';

// ============================================================================
//  Certificate Transparency
// ============================================================================

/**
 * Asks crt.sh for the unexpired certificates issued for a domain and stores any
 * not seen before; the first scan stores them as acknowledged, later ones as new
 * and fire domain.certificate_issued.
 *
 * @param int    $domainId  the domain the certificates are stored against
 * @param string $name      the stored domain name to ask crt.sh about
 *
 * @writes domain_certificates - one row per crt.sh certificate id
 * @return array{ok:bool, new:int, total:int, error:?string, first_scan:bool}
 */
function domainCtScan(PDO $conn, int $domainId, string $name): array
{
    // GH #203: the gate, asked here as well as by the callers - crt.sh is a public service.
    if (!domainIdMayLeaveNetwork($conn, $domainId)) {
        return ['ok' => false, 'new' => 0, 'total' => 0, 'first_scan' => false, 'error' => 'This is an internal domain: it is never sent to Certificate Transparency.'];
    }
    [$code, $body, $err] = domainHttpGet('https://crt.sh/?q=' . rawurlencode($name) . '&output=json&exclude=expired', 'application/json', 45);
    if ($code !== 200) {
        return ['ok' => false, 'new' => 0, 'total' => 0, 'first_scan' => false, 'error' => 'crt.sh did not answer' . ($code ? " (HTTP $code)" : '') . ($err ? ": $err" : '')];
    }
    $rows = json_decode($body, true);
    if (!is_array($rows)) return ['ok' => false, 'new' => 0, 'total' => 0, 'first_scan' => false, 'error' => 'crt.sh sent an answer that could not be read'];

    return domainCtStore($conn, $domainId, $name, $rows);
}

/**
 * Stores crt.sh's entries for a domain and says which are new (GH #551). Split from the
 * scan so it can be tested without crt.sh.
 *
 * One certificate can be several log entries - a precertificate and its final certificate
 * share a serial number - so an entry whose serial is already stored is kept as 'same'
 * (seen, never "new", shown as one row). Every other new certificate is labelled against
 * everything stored before it, oldest first:
 *   new_name   - a host name never seen on this domain (the case worth a bell)
 *   new_issuer - names seen before, but an issuer (organisation) never seen
 *   renewal    - same names, same issuer: routine, no bell
 * The first scan stores everything as 'first', already seen.
 *
 * @param array $rows  crt.sh JSON rows: id, serial_number, common_name, name_value, issuer_name, not_before, not_after
 * @return array{ok:bool, new:int, total:int, error:?string, first_scan:bool, kinds:array}
 */
function domainCtStore(PDO $conn, int $domainId, string $name, array $rows): array
{
    $hasKind = domainCtKindReady($conn);
    $st = $conn->prepare("SELECT crtsh_id, name_value, issuer" . ($hasKind ? ", serial_number" : ", NULL AS serial_number") . " FROM domain_certificates WHERE domain_id = ?");
    $st->execute([$domainId]);
    $stored = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $firstScan = !$stored;
    $seenNames = []; $seenFamilies = []; $seenSerials = []; $seenIds = [];
    foreach ($stored as $s) {
        foreach (domainCtNames((string)$s['name_value']) as $n) $seenNames[$n] = true;
        $seenFamilies[domainCtIssuerFamily((string)$s['issuer'])] = true;
        if ((string)$s['serial_number'] !== '') $seenSerials[strtolower((string)$s['serial_number'])] = true;
        $seenIds[(string)$s['crtsh_id']] = true;
    }

    $ins = $conn->prepare($hasKind
        ? "INSERT IGNORE INTO domain_certificates (domain_id, crtsh_id, common_name, name_value, issuer, not_before, not_after, first_seen_datetime, acknowledged, serial_number, ct_kind)
           VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?, ?)"
        : "INSERT IGNORE INTO domain_certificates (domain_id, crtsh_id, common_name, name_value, issuer, not_before, not_after, first_seen_datetime, acknowledged)
           VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)");
    // Entries stored before #551 get their serial on the next scan, so they group too.
    $fill = $hasKind ? $conn->prepare("UPDATE domain_certificates SET serial_number = ? WHERE domain_id = ? AND crtsh_id = ? AND serial_number IS NULL") : null;

    usort($rows, fn($a, $b) => (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));   // oldest first: a precert before its certificate
    $new = 0; $newRows = []; $kinds = [];
    foreach ($rows as $r) {
        if (empty($r['id'])) continue;
        $serial = strtolower(trim((string)($r['serial_number'] ?? '')));
        $issuer = domainCtIssuer((string)($r['issuer_name'] ?? ''));
        $names  = domainCtNames((string)($r['name_value'] ?? ''));
        $family = domainCtIssuerFamily($issuer);
        if (isset($seenIds[(string)$r['id']])) {
            if ($fill && $serial !== '') $fill->execute([mb_substr($serial, 0, 100), $domainId, (int)$r['id']]);
            if ($serial !== '') $seenSerials[$serial] = true;
            continue;
        }
        if ($firstScan)                                          $kind = 'first';
        elseif ($serial !== '' && isset($seenSerials[$serial]))  $kind = 'same';
        elseif (array_diff($names, array_keys($seenNames)))      $kind = 'new_name';
        elseif (!isset($seenFamilies[$family]))                  $kind = 'new_issuer';
        else                                                     $kind = 'renewal';
        // A routine renewal is history, not news: stored as seen, so only a new name or issuer is "New".
        $ack = ($firstScan || $kind === 'same' || $kind === 'renewal') ? 1 : 0;
        $args = [
            $domainId, (int)$r['id'],
            mb_substr((string)($r['common_name'] ?? ''), 0, 255),
            mb_substr((string)($r['name_value'] ?? ''), 0, 5000),
            mb_substr($issuer, 0, 500),
            domainCtDate($r['not_before'] ?? null), domainCtDate($r['not_after'] ?? null),
            $ack,
        ];
        if ($hasKind) { $args[] = $serial !== '' ? mb_substr($serial, 0, 100) : null; $args[] = $kind; }
        $ins->execute($args);
        if ($ins->rowCount() !== 1) continue;
        $seenIds[(string)$r['id']] = true;
        if (!$firstScan && $kind !== 'same') {
            $new++;
            $r['_kind'] = $kind;
            $r['_new_names'] = array_values(array_diff($names, array_keys($seenNames)));
            $newRows[] = $r;
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
        }
        foreach ($names as $n) $seenNames[$n] = true;
        $seenFamilies[$family] = true;
        if ($serial !== '') $seenSerials[$serial] = true;
    }
    if ($new) {
        $kind = isset($kinds['new_name']) ? 'new_name' : (isset($kinds['new_issuer']) ? 'new_issuer' : 'renewal');
        $o = $conn->prepare("SELECT owner_analyst_id FROM domains WHERE id = ?");
        $o->execute([$domainId]);
        $owner = $o->fetchColumn();
        WorkflowEngine::dispatch('domain.certificate_issued', [
            'domain' => ['id' => $domainId, 'name' => $name, 'owner_analyst_id' => $owner !== false && $owner !== null ? (int)$owner : null],
            'count'  => $new,
            // GH #551: the most notable kind among them - the bell rings for new_name / new_issuer only.
            'kind'   => $kind,
            'new_names' => implode(', ', array_slice(array_values(array_unique(array_merge(...array_map(fn($r) => $r['_new_names'], $newRows)))), 0, 10)),
            'issuers' => implode(', ', array_unique(array_map(fn($r) => domainCtIssuer((string)($r['issuer_name'] ?? '')), $newRows))),
            'names'  => implode(', ', array_slice(array_unique(array_map(fn($r) => (string)($r['common_name'] ?? ''), $newRows)), 0, 10)),
        ]);
    }
    return ['ok' => true, 'new' => $new, 'total' => count($rows), 'first_scan' => $firstScan, 'error' => null, 'kinds' => $kinds];
}

/** True once Database Verification has added serial_number and ct_kind (GH #551). */
function domainCtKindReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT serial_number, ct_kind FROM domain_certificates LIMIT 0"); $ready = true; }
        catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/** The host names of a crt.sh entry's name_value (one per line), lower case, unique. */
function domainCtNames(string $nameValue): array
{
    return array_values(array_unique(array_filter(array_map(fn($n) => strtolower(trim($n)), preg_split('/[\r\n]+/', $nameValue)))));
}

/**
 * An issuer's family - its organisation, without the intermediate's name: "Let's Encrypt (R11)"
 * and "Let's Encrypt (R10)" are one family, so a rotation of intermediates is still a renewal.
 */
function domainCtIssuerFamily(string $issuer): string
{
    return strtolower(trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $issuer)));
}

/**
 * "C=US, O=Let's Encrypt, CN=R11" → "Let's Encrypt (R11)"
 *
 * @param string $dn  an issuer distinguished name as crt.sh gives it, e.g. "C=US, O=Let's Encrypt, CN=R11"
 */
function domainCtIssuer(string $dn): string
{
    $o = preg_match('/(?:^|,\s*)O=("?)([^,"]+)\1/', $dn, $m) ? trim($m[2]) : '';
    $cn = preg_match('/(?:^|,\s*)CN=("?)([^,"]+)\1/', $dn, $m) ? trim($m[2]) : '';
    if ($o && $cn && $cn !== $o) return "$o ($cn)";
    return $o ?: ($cn ?: $dn);
}

/**
 * Turns a crt.sh timestamp (UTC, with or without a Z) into a 'Y-m-d H:i:s' UTC string, or null.
 *
 * @param mixed $v  a crt.sh timestamp string, e.g. '2026-01-02T03:04:05'; empty or null gives null
 */
function domainCtDate($v): ?string
{
    if (!$v) return null;
    $t = strtotime($v . (!str_contains((string)$v, 'Z') ? ' UTC' : ''));
    return $t ? gmdate('Y-m-d H:i:s', $t) : null;
}

// ============================================================================
//  Look-alikes
// ============================================================================

/**
 * The look-alike candidates for a name, keyed by candidate => technique.
 * Deliberately bounded (a few hundred at most): every candidate is two DNS
 * queries.
 *
 * @param string $name  the stored domain name; the first label is varied and the rest kept as the ending
 */
function domainLookalikeCandidates(string $name): array
{
    $dot = strpos($name, '.');
    if ($dot === false) return [];
    $label = substr($name, 0, $dot);            // "example"
    $suffix = substr($name, $dot);              // ".com" / ".co.uk"
    if (strlen($label) < 3) return [];
    $out = [];
    $add = function (string $l, string $tech, ?string $sfx = null) use (&$out, $label, $suffix, $name) {
        $l = trim($l, '-');
        if ($l === '' || strlen($l) > 63 || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $l)) return;
        $cand = $l . ($sfx ?? $suffix);
        if ($cand !== $name && !isset($out[$cand])) $out[$cand] = $tech;
    };
    $len = strlen($label);

    // omission: exmple
    for ($i = 0; $i < $len; $i++) $add(substr($label, 0, $i) . substr($label, $i + 1), 'omission');
    // repetition: exxample
    for ($i = 0; $i < $len; $i++) $add(substr($label, 0, $i + 1) . $label[$i] . substr($label, $i + 1), 'repetition');
    // transposition: exmaple
    for ($i = 0; $i < $len - 1; $i++) $add(substr($label, 0, $i) . $label[$i + 1] . $label[$i] . substr($label, $i + 2), 'transposition');
    // keyboard replacement: exsmple
    $kb = ['q' => 'wa', 'w' => 'qes', 'e' => 'wrd', 'r' => 'etf', 't' => 'ryg', 'y' => 'tuh', 'u' => 'yij', 'i' => 'uok', 'o' => 'ipl', 'p' => 'o',
           'a' => 'qsz', 's' => 'awdz', 'd' => 'sefx', 'f' => 'drgc', 'g' => 'fthv', 'h' => 'gyjb', 'j' => 'hukn', 'k' => 'jilm', 'l' => 'kop',
           'z' => 'asx', 'x' => 'zsdc', 'c' => 'xdfv', 'v' => 'cfgb', 'b' => 'vghn', 'n' => 'bhjm', 'm' => 'njk'];
    for ($i = 0; $i < $len; $i++) {
        foreach (str_split($kb[$label[$i]] ?? '') as $r) $add(substr($label, 0, $i) . $r . substr($label, $i + 1), 'replacement');
    }
    // homoglyphs: examp1e, exarnple
    $glyph = ['o' => ['0'], 'l' => ['1', 'i'], 'i' => ['1', 'l'], 'e' => ['3'], 'a' => ['4'], 's' => ['5'], 'b' => ['8'], 'g' => ['9', 'q'], 'm' => ['rn'], 'w' => ['vv'], 'd' => ['cl']];
    for ($i = 0; $i < $len; $i++) {
        foreach ($glyph[$label[$i]] ?? [] as $g) $add(substr($label, 0, $i) . $g . substr($label, $i + 1), 'homoglyph');
    }
    if (str_contains($label, 'rn')) $add(str_replace('rn', 'm', $label), 'homoglyph');
    // hyphenation: ex-ample
    for ($i = 1; $i < $len; $i++) $add(substr($label, 0, $i) . '-' . substr($label, $i), 'hyphenation');
    // vowel swap: exumple
    $vowels = ['a', 'e', 'i', 'o', 'u'];
    for ($i = 0; $i < $len; $i++) {
        if (!in_array($label[$i], $vowels, true)) continue;
        foreach ($vowels as $v) if ($v !== $label[$i]) $add(substr($label, 0, $i) . $v . substr($label, $i + 1), 'vowel-swap');
    }
    // common additions phishers use
    foreach (['login', 'secure', 'support', 'account', 'mail', 'online', 'app', 'portal', 'pay'] as $w) {
        $add($label . '-' . $w, 'addition');
        $add($w . '-' . $label, 'addition');
    }
    // other endings
    foreach (['.com', '.net', '.org', '.co', '.io', '.co.uk', '.uk', '.info', '.biz', '.online', '.app', '.eu', '.de', '.us'] as $tld) {
        if ($tld !== $suffix) $add($label, 'tld-swap', $tld);
    }
    return $out;
}

/**
 * Resolve the candidates and store the ones that exist.
 *
 * @param int    $domainId       the domain the look-alikes are stored against
 * @param string $name           the stored domain name to make variations of
 * @param string $resolver       auto | system | google | cloudflare, as for domainDns()
 * @param float  $budgetSeconds  wall-clock seconds to spend before stopping with the rest unchecked
 *
 * @return array{checked:int, found:int, new:int, with_mx:int}
 */
function domainLookalikeScan(PDO $conn, int $domainId, string $name, string $resolver = 'auto', float $budgetSeconds = 60): array
{
    // GH #203: look-alikes of an internal name are public DNS questions about it.
    if (!domainIdMayLeaveNetwork($conn, $domainId)) return ['checked' => 0, 'found' => 0, 'new' => 0, 'with_mx' => 0, 'internal' => true];
    $cands = domainLookalikeCandidates($name);
    $start = microtime(true);
    $out = ['checked' => 0, 'found' => 0, 'new' => 0, 'with_mx' => 0];
    $upsert = $conn->prepare(
        "INSERT INTO domain_lookalikes (domain_id, lookalike, technique, has_a, has_mx, first_seen_datetime, last_seen_datetime)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE has_a = VALUES(has_a), has_mx = VALUES(has_mx), last_seen_datetime = UTC_TIMESTAMP()"
    );
    // The first scan of a domain is a baseline, like the CT watch: announcing
    // every look-alike that already existed as "new" would be noise.
    $st = $conn->prepare("SELECT COUNT(*) FROM domain_lookalikes WHERE domain_id = ?");
    $st->execute([$domainId]);
    $firstScan = (int)$st->fetchColumn() === 0;
    $newOnes = [];
    foreach ($cands as $cand => $tech) {
        if ((microtime(true) - $start) > $budgetSeconds) break;
        $out['checked']++;
        $a  = domainDns($cand, 'A', $resolver);
        if ($a['nxdomain']) continue;
        $mx = domainDns($cand, 'MX', $resolver);
        $hasA = $a['ok'] && $a['records'] ? 1 : 0;
        $hasMx = $mx['ok'] && $mx['records'] && !(count($mx['records']) === 1 && $mx['records'][0][1] === '') ? 1 : 0;
        if (!$hasA && !$hasMx) continue;
        $upsert->execute([$domainId, $cand, $tech, $hasA, $hasMx]);
        $out['found']++;
        if ($hasMx) $out['with_mx']++;
        if ($upsert->rowCount() === 1) { $out['new']++; $newOnes[] = $cand; }   // 1 = inserted, 2 = updated
    }
    if ($newOnes && !$firstScan) {
        WorkflowEngine::dispatch('domain.lookalike_found', [
            'domain' => ['id' => $domainId, 'name' => $name],
            'count' => count($newOnes),
            'lookalikes' => implode(', ', array_slice($newOnes, 0, 20)),
        ]);
    }
    return $out;
}
