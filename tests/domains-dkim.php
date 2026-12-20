<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Domains DKIM diagnostics (GH #551): a selector that is not published at all is a
 * warning; a selector that IS published (a CNAME) but whose target has no key yet is
 * the provider's key lifecycle - told, with advice, and not counted against the grade.
 * And "selector@subdomain" checks a sending subdomain's key.
 *
 *   php tests/domains-dkim.php
 *
 * Part 1 needs nothing. Part 2 needs the internet and uses microsoft.com, which -
 * like every Microsoft 365 domain with DKIM on - publishes CNAMEs for selector1 and
 * selector2 but a key behind only the one in use: before #551 the other one cost the
 * domain 5 points. Touches no database rows.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/domains/checks.php';

$pass = 0; $fail = 0; $skip = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
function skip(string $what, string $why): void { global $skip; $skip++; echo "  SKIP  {$what} ({$why})\n"; }

echo "\nWhere a selector is looked up\n";
ok('a plain selector', domainDkimHost('selector1', 'Example.com') === 'selector1._domainkey.example.com');
ok('selector@subdomain', domainDkimHost('s1@mail', 'example.com') === 's1._domainkey.mail.example.com');
ok('a deeper subdomain', domainDkimHost('k1@news.mail', 'example.com') === 'k1._domainkey.news.mail.example.com');
ok('case and spaces do not matter', domainDkimHost(' S1@Mail ', 'example.com') === 's1._domainkey.mail.example.com');
ok('a word that is not a selector asks nothing', domainDkimHost('selector one', 'example.com') === null);
ok('an empty subdomain after @ asks nothing', domainDkimHost('s1@', 'example.com') === 's1._domainkey.example.com' || domainDkimHost('s1@', 'example.com') === null);
ok('a dot-dot subdomain is refused', domainDkimHost('s1@a..b', 'example.com') === null);
ok('a leading hyphen is refused', domainDkimHost('-s1', 'example.com') === null);

echo "\nThe findings (live DNS: microsoft.com)\n";
$row = ['domain_name' => 'microsoft.com', 'purpose' => 'primary', 'registry_statuses' => '', 'expiry_date' => null,
    'transfer_lock' => null, 'registry_lock' => 0, 'renewal_mode' => 'auto', 'nameservers' => '', 'dnssec' => null,
    'dkim_selectors' => 'selector1, selector2, zzq551none', 'ssl_hosts' => ''];
$res = domainRunChecks($row, ['domain_dns_resolver' => 'google', 'domain_ssl_warn_days' => 21]);
$dk = array_values(array_filter($res['findings'], fn($f) => strpos($f['key'], 'dkim_') === 0));
$by = [];
foreach ($dk as $f) $by[$f['params']['selector'] ?? ''] = $f;
if (!$dk) {
    skip('DKIM findings', 'no DNS answers - offline?');
} else {
    foreach (['selector1', 'selector2'] as $s) {
        $k = $by[$s]['key'] ?? '-';
        ok("$s (a published Microsoft 365 selector) is found or waiting for its key - never \"not published\"",
            in_array($k, ['dkim_found', 'dkim_key_pending'], true), $k);
    }
    $pending = array_values(array_filter($dk, fn($f) => $f['key'] === 'dkim_key_pending'));
    if ($pending) {
        ok('waiting for its key is info, with no deduction', $pending[0]['level'] === 'info' && (int)$pending[0]['weight'] === 0);
        ok('and names the CNAME target', strpos((string)($pending[0]['params']['target'] ?? ''), 'onmicrosoft.com') !== false, (string)($pending[0]['params']['target'] ?? ''));
    } else {
        skip('waiting-for-key detail', 'both selectors publish a key today');
    }
    ok('POSITIVE CONTROL: a selector with no record at all is still the warning', ($by['zzq551none']['key'] ?? '') === 'dkim_selector_missing'
        && ($by['zzq551none']['level'] ?? '') === 'warn' && (int)($by['zzq551none']['weight'] ?? 0) === 5);
}

printf("\n%d passed, %d failed, %d skipped\n", $pass, $fail, $skip);
exit($fail ? 1 : 0);
