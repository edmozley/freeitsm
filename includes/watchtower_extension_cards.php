<?php
/**
 * The browser extension's cards, described by the server (wiki Browser-Extension-Design,
 * stages 4-5).
 *
 * The extension used to draw nine cards it knew about, in English, with one link. Now the
 * server sends the cards themselves - title, a status dot, numbers and lines, each with
 * the link the Watchtower page uses (Watchtower-Links-Developer-Guide) - in the reader's
 * language and in the install's card order, leaving out cards that are hidden, switched
 * off or for a module the reader cannot open. The extension draws whatever arrives, so a
 * card added to Watchtower reaches the extension with a FreeITSM upgrade and no store
 * release; an older FreeITSM sends no `ext_cards` and the extension draws its old cards.
 *
 * Built from getWatchtowerData()'s payload - the same numbers as the page, never a second
 * query. TRAP: each wtExt*() mirrors watchtower/index.php's render*(); a count or link
 * changed on one must change on the other.
 *
 * Card:  ['id', 'title', 'link', 'dot' => red|amber|green, 'metrics' => [metric], 'lines' => [line]]
 * Metric: ['value', 'label', 'tone' => red|amber|green|muted|plain, 'colour' => ?#hex, 'link' => ?path]
 * Line:   ['text', 'tone' => red|amber|green|blue|neutral, 'link' => ?path, 'time' => ?UTC datetime, 'all_day' => bool]
 * Links are paths from the install's root ("tickets/?status_id=3"); the extension adds its server address.
 */

require_once __DIR__ . '/watchtower_settings.php';

/** A status colour stored by an administrator, only when it really is a colour. */
function wtExtColour($v): ?string
{
    $v = trim((string)$v);
    return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) ? $v : null;
}

function wtExtMetric($value, string $label, string $tone, ?string $link = null, ?string $colour = null): array
{
    return ['value' => is_int($value) || is_float($value) ? $value : (string)$value, 'label' => wtExtText($label), 'tone' => $tone, 'colour' => $colour, 'link' => $link];
}

/**
 * Plain text: some Watchtower strings carry <strong> for the page. The extension shows
 * text with textContent, so the tags go and the entities become characters.
 */
function wtExtText(string $s): string
{
    return trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function wtExtLine(string $text, string $tone, ?string $link = null): array
{
    return ['text' => wtExtText($text), 'tone' => $tone, 'link' => $link];
}

/**
 * Every card the reader should see, in the install's order.
 *
 * @param array $data   getWatchtowerData()'s payload (counts already scoped to the reader)
 * @param string $scope mine | team | all - carried onto the Projects links, as the page does
 * @param int $analystId the reader - a card for a module they cannot open is never sent
 */
function wtExtCards(PDO $conn, array $data, string $scope, int $analystId): array
{
    $visible = $data['cards'] ?? [];
    $scopeQ = $scope !== WT_SCOPE_ALL ? '&scope=' . rawurlencode($scope) : '';
    $build = [
        'morning_checks' => fn() => wtExtMorningChecks($data['morning_checks'] ?? null),
        'tickets'        => fn() => wtExtTickets($data['tickets'] ?? null),
        'changes'        => fn() => wtExtChanges($data['changes'] ?? null),
        'calendar'       => fn() => wtExtCalendar($data['calendar'] ?? null),
        'service_status' => fn() => wtExtServiceStatus($data['service_status'] ?? null),
        'contracts'      => fn() => wtExtContracts($data['contracts'] ?? null),
        'software'       => fn() => wtExtSoftware($data['software'] ?? null),
        'domains'        => fn() => wtExtDomains($data['domains'] ?? null),
        'purchase_orders' => fn() => wtExtPurchaseOrders($data['purchase_orders'] ?? null),   // 7.0.0
        'logistics'      => fn() => wtExtLogistics($data['logistics'] ?? null),   // #554
        'news'           => fn() => wtExtNews($data['news'] ?? null),
        'major_incidents' => fn() => wtExtMajorIncidents($data['major_incidents'] ?? null),
        'knowledge'      => fn() => wtExtKnowledge($data['knowledge'] ?? null),
        'assets'         => fn() => wtExtAssets($data['assets'] ?? null),
        'tasks'          => fn() => wtExtTasks($data['tasks'] ?? null),
        'projects'       => fn() => wtExtProjects($data['projects'] ?? null, $scopeQ),
        'workflows'      => fn() => wtExtWorkflows($data['workflows'] ?? null),
    ];
    $registry = wtCardRegistry();
    $out = [];
    foreach (wtCardOrder($conn) as $key) {
        if (!isset($build[$key]) || ($visible[$key] ?? true) === false) continue;
        // The module itself - a card for one the reader cannot open is never sent.
        if (!empty($registry[$key]['module']) && !analystCanAccessModule($conn, $analystId, $registry[$key]['module'])) continue;
        $card = $build[$key]();
        if ($card === null) continue;
        $out[] = ['id' => $key] + $card;
    }
    return $out;
}

function wtExtMorningChecks(?array $mc): ?array
{
    if (!$mc) return null;
    $total = (int)($mc['total_checks'] ?? 0);
    $done = (int)($mc['completed_today'] ?? 0);
    $complete = $done >= $total && $total > 0;
    $allBest = !empty($mc['statuses']) && (int)($mc['attention_count'] ?? 0) === 0;
    $m = [wtExtMetric("$done/$total", t('watchtower.mc.metric_done'), $complete ? 'green' : 'amber', 'morning-checks/')];
    foreach ($mc['statuses'] ?? [] as $s) $m[] = wtExtMetric((int)$s['count'], (string)$s['label'], (int)$s['count'] > 0 ? 'plain' : 'muted', 'morning-checks/', (int)$s['count'] > 0 ? wtExtColour($s['colour'] ?? '') : null);
    $l = [];
    if (!empty($mc['not_started'])) $l[] = wtExtLine(t('watchtower.mc.not_started'), 'red', 'morning-checks/');
    elseif ($done < $total) $l[] = wtExtLine(t('watchtower.mc.pending', ['count' => $total - $done]), 'amber', 'morning-checks/');
    if ($complete) $l[] = wtExtLine(t('watchtower.mc.all_completed'), $allBest ? 'green' : 'amber');
    return ['title' => t('watchtower.cards.morning_checks'), 'link' => 'morning-checks/',
            'dot' => !empty($mc['not_started']) ? 'red' : ($complete && $allBest ? 'green' : 'amber'), 'metrics' => $m, 'lines' => $l];
}

function wtExtTickets(?array $tk): ?array
{
    if (!$tk) return null;
    $urgent = (int)($tk['urgent_high'] ?? 0); $unassigned = (int)($tk['unassigned'] ?? 0); $paused = (int)($tk['paused_too_long'] ?? 0);
    $m = [wtExtMetric((int)($tk['total_open'] ?? 0), t('watchtower.tickets.metric_open'), 'plain', 'tickets/')];
    foreach ($tk['by_status'] ?? [] as $s) $m[] = wtExtMetric((int)$s['count'], (string)$s['name'], (int)$s['count'] > 0 ? 'plain' : 'muted', 'tickets/?status_id=' . (int)$s['id'], (int)$s['count'] > 0 ? wtExtColour($s['colour'] ?? '') : null);
    $l = [];
    if ($urgent > 0) {
        $names = implode(', ', array_map('strval', $tk['high_priority_names'] ?? []));
        $l[] = wtExtLine(t('watchtower.tickets.urgent_high', ['count' => $urgent]) . ($names !== '' ? " ($names)" : ''), 'red', 'tickets/');
    }
    if ($unassigned > 0) $l[] = wtExtLine(t('watchtower.tickets.unassigned', ['count' => $unassigned]), 'amber', 'tickets/');
    if ($paused > 0) $l[] = wtExtLine(t($paused === 1 ? 'watchtower.tickets.paused_one' : 'watchtower.tickets.paused_many', ['count' => $paused, 'hours' => (int)($tk['paused_threshold_hours'] ?? 24)]), 'amber', 'tickets/');
    if (!$urgent && !$unassigned && !$paused) $l[] = wtExtLine(t('watchtower.tickets.all_clear'), 'green');
    return ['title' => t('watchtower.cards.tickets'), 'link' => 'tickets/', 'dot' => $urgent ? 'red' : (($unassigned || $paused) ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

function wtExtChanges(?array $ch): ?array
{
    if (!$ch) return null;
    $un = (int)($ch['unapproved'] ?? 0); $em = (int)($ch['emergency_unapproved'] ?? 0); $ip = (int)($ch['in_progress_today'] ?? 0);
    $over = (int)($ch['overrunning'] ?? 0); $up = (int)($ch['upcoming_7d'] ?? 0);
    $m = [wtExtMetric((int)($ch['total_open'] ?? 0), t('watchtower.changes.metric_open'), 'plain', 'change-management/?statuses=open')];
    foreach ($ch['by_status'] ?? [] as $s) $m[] = wtExtMetric((int)$s['count'], (string)$s['name'], (int)$s['count'] > 0 ? 'plain' : 'muted', 'change-management/?status_id=' . (int)$s['id'], (int)$s['count'] > 0 ? wtExtColour($s['colour'] ?? '') : null);
    $l = [];
    if ($un > 0) $l[] = wtExtLine(t('watchtower.changes.awaiting', ['count' => $un]), 'amber', 'change-management/?statuses=open');
    if ($em > 0) $l[] = wtExtLine(t('watchtower.changes.emergency_unapproved', ['count' => $em]), 'amber', 'change-management/?statuses=open');
    if ($ip > 0) $l[] = wtExtLine(t('watchtower.changes.in_progress', ['count' => $ip]), 'blue', 'change-management/?statuses=open');
    if ($over > 0) $l[] = wtExtLine(t('watchtower.changes.overrunning', ['count' => $over]), 'amber', 'change-management/?statuses=open');
    if ($up > 0) $l[] = wtExtLine(t('watchtower.changes.scheduled', ['count' => $up]), 'neutral', 'change-management/');
    if (!$un && !$em && !$ip && !$up && !$over) $l[] = wtExtLine(t('watchtower.changes.all_clear'), 'green');
    return ['title' => t('watchtower.cards.changes'), 'link' => 'change-management/', 'dot' => ($un || $em) ? 'amber' : 'green', 'metrics' => $m, 'lines' => $l];
}

function wtExtCalendar(?array $cal): ?array
{
    if (!$cal) return null;
    $today = (int)($cal['today_count'] ?? 0);
    $m = [wtExtMetric($today, t('watchtower.calendar.metric_today'), $today > 0 ? 'amber' : 'muted', 'calendar/'),
          wtExtMetric((int)($cal['week_count'] ?? 0), t('watchtower.calendar.metric_week'), 'plain', 'calendar/')];
    $l = [];
    foreach ($cal['today_events'] ?? [] as $ev) {
        // The time is formatted by the extension, in the reader's own clock.
        $l[] = ['text' => (string)$ev['title'], 'tone' => 'neutral', 'link' => 'calendar/', 'time' => $ev['start_datetime'] ?? null, 'all_day' => (int)($ev['all_day'] ?? 0) === 1,
                'all_day_label' => t('watchtower.calendar.all_day')];
    }
    if (!$l) $l[] = wtExtLine(t('watchtower.calendar.no_events'), 'green');
    return ['title' => t('watchtower.cards.calendar'), 'link' => 'calendar/', 'dot' => $today > 0 ? 'amber' : 'green', 'metrics' => $m, 'lines' => $l];
}

function wtExtServiceStatus(?array $ss): ?array
{
    if (!$ss) return null;
    if (!empty($ss['all_operational'])) {
        return ['title' => t('watchtower.cards.service_status'), 'link' => 'service-status/', 'dot' => 'green', 'metrics' => [],
                'lines' => [wtExtLine(t('watchtower.service.all_operational'), 'green')]];
    }
    $serious = false;
    $l = [];
    if ((int)($ss['active_incidents'] ?? 0) > 0) $l[] = wtExtLine(t('watchtower.service.active_incidents', ['count' => (int)$ss['active_incidents']]), 'red', 'service-status/');
    foreach ($ss['degraded_services'] ?? [] as $svc) {
        $serious = $serious || !empty($svc['is_serious']);
        $l[] = wtExtLine($svc['name'] . ' - ' . $svc['current_status'], !empty($svc['is_serious']) ? 'red' : 'amber', 'service-status/');
    }
    return ['title' => t('watchtower.cards.service_status'), 'link' => 'service-status/', 'dot' => $serious ? 'red' : 'amber', 'metrics' => [], 'lines' => $l];
}

/** Contracts and Software licences share a shape: expiring in 30 / 90 days and notice periods. */
function wtExtExpiring(array $d, string $ns, string $base, string $title): array
{
    $e30 = (int)($d['expiring_30d'] ?? 0); $e90 = (int)($d['expiring_90d'] ?? 0); $n30 = (int)($d['notice_periods_30d'] ?? 0);
    $m = [wtExtMetric($e30, t("watchtower.$ns.metric_30d"), $e30 > 0 ? 'red' : 'muted', $base . '?expiring=30'),
          wtExtMetric($e90, t("watchtower.$ns.metric_90d"), $e90 > 0 ? 'amber' : 'muted', $base . '?expiring=90'),
          wtExtMetric($n30, t("watchtower.$ns.metric_notices"), $n30 > 0 ? 'amber' : 'muted', $base . '?notice=30')];
    $l = [];
    if ($e30 > 0) $l[] = wtExtLine(t("watchtower.$ns.expiring", ['count' => $e30]), 'red', $base . '?expiring=30');
    if ($n30 > 0) $l[] = wtExtLine(t("watchtower.$ns.notices", ['count' => $n30]), 'amber', $base . '?notice=30');
    return [$m, $l, $e30 ? 'red' : (($e90 || $n30) ? 'amber' : 'green'), !$e30 && !$e90 && !$n30];
}

function wtExtContracts(?array $ct): ?array
{
    if (!$ct) return null;
    [$m, $l, $dot, $clear] = wtExtExpiring($ct, 'contracts', 'contracts/', 'contracts');
    if ($clear) $l[] = wtExtLine(t('watchtower.contracts.all_clear'), 'green');
    return ['title' => t('watchtower.cards.contracts'), 'link' => 'contracts/', 'dot' => $dot, 'metrics' => $m, 'lines' => $l];
}

function wtExtSoftware(?array $sw): ?array
{
    if (!$sw) return null;
    if (empty($sw['show'])) return ['title' => t('watchtower.cards.software'), 'link' => 'software/licences/', 'dot' => 'green', 'metrics' => [], 'lines' => [wtExtLine(t('watchtower.software.none'), 'green')]];
    [$m, $l, $dot, $clear] = wtExtExpiring($sw, 'software', 'software/licences/', 'software');
    if ($clear) $l[] = wtExtLine(t((int)($sw['total_licences'] ?? 0) > 0 ? 'watchtower.software.all_clear' : 'watchtower.software.none'), 'green');
    return ['title' => t('watchtower.cards.software'), 'link' => 'software/licences/', 'dot' => $dot, 'metrics' => $m, 'lines' => $l];
}

function wtExtDomains(?array $dm): ?array
{
    if (!$dm || ($dm['allowed'] ?? true) === false) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.domains.' . $k, $p);
    if (empty($dm['show'])) return ['title' => t('watchtower.cards.domains'), 'link' => 'domains/', 'dot' => 'green', 'metrics' => [], 'lines' => [wtExtLine($T('none'), 'green')]];
    $risk = (int)($dm['services_at_risk'] ?? 0);
    $red = (int)$dm['expired'] + (int)$dm['expiring_30d'] + $risk;
    $amber = (int)$dm['expiring_90d'] + (int)$dm['ssl_expiring'] + (int)$dm['unlocked'] + (int)$dm['weak'];
    $m = [];
    if (($dm['show_expiry'] ?? true) !== false) {
        $m[] = wtExtMetric((int)$dm['expiring_30d'], $T('metric_30d'), (int)$dm['expiring_30d'] > 0 ? 'red' : 'muted', 'domains/?expiring=30');
        $m[] = wtExtMetric((int)$dm['expiring_90d'], $T('metric_90d'), (int)$dm['expiring_90d'] > 0 ? 'amber' : 'muted', 'domains/?expiring=90');
    }
    if (($dm['show_cert'] ?? true) !== false) $m[] = wtExtMetric((int)$dm['ssl_expiring'], $T('metric_ssl'), (int)$dm['ssl_expiring'] > 0 ? 'amber' : 'muted', 'domains/?ssl=due');
    $l = [];
    if ($risk > 0) $l[] = wtExtLine($T('services_at_risk', ['count' => $risk]), 'red', 'domains/');
    if ((int)$dm['expired'] > 0) $l[] = wtExtLine($T('expired', ['count' => (int)$dm['expired']]), 'red', 'domains/');
    if ((int)$dm['expiring_30d'] > 0) $l[] = wtExtLine($T('expiring', ['count' => (int)$dm['expiring_30d']]), 'red', 'domains/?expiring=30');
    if ((int)$dm['unlocked'] > 0) $l[] = wtExtLine($T('unlocked', ['count' => (int)$dm['unlocked']]), 'amber', 'domains/');
    if ((int)$dm['weak'] > 0) $l[] = wtExtLine($T('weak', ['count' => (int)$dm['weak']]), 'amber', 'domains/');
    if (!$red && !$amber) $l[] = wtExtLine($T('all_clear', ['count' => (int)($dm['total'] ?? 0)]), 'green');
    return ['title' => t('watchtower.cards.domains'), 'link' => 'domains/', 'dot' => $red ? 'red' : ($amber ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

/** Purchase orders (7.0.0) - mirrors renderPurchaseOrders() in watchtower/index.php. */
function wtExtPurchaseOrders(?array $po): ?array
{
    if (!$po || empty($po['allowed'])) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.purchase_orders.' . $k, $p);
    $mine = (int)$po['waiting_me']; $over = (int)$po['overdue']; $stuck = (int)$po['stuck'];
    $m = [wtExtMetric($mine, $T('metric_mine'), $mine > 0 ? 'amber' : 'muted', 'purchase-orders/?tile=mine'),
          wtExtMetric($over, $T('metric_overdue'), $over > 0 ? 'red' : 'muted', 'purchase-orders/?tile=overdue'),
          wtExtMetric($stuck, $T('metric_stuck'), $stuck > 0 ? 'red' : 'muted', 'purchase-orders/')];
    $l = [];
    foreach ($po['spend'] ?? [] as $sp) $l[] = wtExtLine($T('spend_month', ['amount' => $sp['text']]), 'neutral', 'purchase-orders/');
    if (!$mine && !$over && !$stuck && !$l) $l[] = wtExtLine($T('all_clear'), 'green');
    return ['title' => t('watchtower.cards.purchase_orders'), 'link' => 'purchase-orders/', 'dot' => ($over || $stuck) ? 'red' : ($mine ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

/** Logistics (#554) - mirrors renderLogistics() in watchtower/index.php. */
function wtExtMajorIncidents(?array $mi): ?array
{
    // Mirrors renderMajorIncidents() in watchtower/index.php.
    if (!$mi || empty($mi['allowed'])) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.major_incidents.' . $k, $p);
    $act = (int)$mi['active']; $miss = (int)$mi['roles_missing']; $end = (int)$mi['ended_30d'];
    $m = [wtExtMetric($act, $T('metric_active'), $act > 0 ? 'red' : 'muted', 'major-incidents/?status=active'),
          wtExtMetric($miss, $T('metric_missing'), $miss > 0 ? 'amber' : 'muted', 'major-incidents/?status=active'),
          wtExtMetric($end, $T('metric_ended'), 'muted', 'major-incidents/?status=closed')];
    $l = [];
    if ($act > 0) $l[] = wtExtLine(strip_tags($T('active', ['count' => $act])), 'red', 'major-incidents/?status=active');
    if ($miss > 0) $l[] = wtExtLine(strip_tags($T('roles_missing', ['count' => $miss])), 'amber', 'major-incidents/?status=active');
    $rev = (int)($mi['reviews_overdue'] ?? 0);   // stage 4
    if ($rev > 0) $l[] = wtExtLine(strip_tags($T('reviews_overdue', ['count' => $rev])), 'amber', 'major-incidents/?status=review_overdue');
    $sug = (int)($mi['suggested'] ?? 0);   // stage 6
    if ($sug > 0) $l[] = wtExtLine(strip_tags($T('suggested', ['count' => $sug])), 'amber', 'major-incidents/dashboard.php');
    if (!$act && !$rev && !$sug) $l[] = wtExtLine($T('all_clear'), 'green');
    return ['title' => t('watchtower.cards.major_incidents'), 'link' => 'major-incidents/dashboard.php', 'dot' => $act ? 'red' : 'green', 'metrics' => $m, 'lines' => $l];
}

/** Logistics (#554) - mirrors renderLogistics() in watchtower/index.php. */
function wtExtLogistics(?array $lg): ?array
{
    if (!$lg || empty($lg['allowed'])) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.logistics.' . $k, $p);
    $exc = (int)$lg['exception']; $over = (int)$lg['overdue']; $arr = (int)$lg['arrived']; $ack = (int)$lg['awaiting_ack']; $road = (int)$lg['in_transit'];
    $m = [wtExtMetric($exc, $T('metric_exception'), $exc > 0 ? 'red' : 'muted', 'logistics/?tile=exception'),
          wtExtMetric($over, $T('metric_overdue'), $over > 0 ? 'red' : 'muted', 'logistics/?tile=overdue'),
          wtExtMetric($arr, $T('metric_arrived'), $arr > 0 ? 'amber' : 'muted', 'logistics/?tile=arrived')];
    $l = [];
    if ($ack > 0) $l[] = wtExtLine(strip_tags($T('awaiting_ack', ['count' => $ack])), 'amber', 'logistics/?tile=awaiting_ack');
    if ($road > 0) $l[] = wtExtLine(strip_tags($T('in_transit', ['count' => $road])), 'neutral', 'logistics/?tile=in_transit');
    if (!$exc && !$over && !$arr && !$ack) $l[] = wtExtLine($T('all_clear'), 'green');
    return ['title' => t('watchtower.cards.logistics'), 'link' => 'logistics/dashboard.php', 'dot' => ($exc || $over) ? 'red' : (($arr || $ack) ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

/** News - mirrors renderNews() in watchtower/index.php. */
function wtExtNews(?array $nw): ?array
{
    if (!$nw || empty($nw['allowed'])) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.news.' . $k, $p);
    $over = (int)$nw['overdue']; $out = (int)$nw['outstanding']; $live = (int)$nw['live']; $sch = (int)$nw['scheduled']; $dr = (int)$nw['draft'];
    $m = [wtExtMetric($over, $T('metric_overdue'), $over > 0 ? 'red' : 'muted', 'news/dashboard.php'),
          wtExtMetric($out, $T('metric_outstanding'), $out > 0 ? 'amber' : 'muted', 'news/dashboard.php'),
          wtExtMetric($live, $T('metric_live'), 'muted', 'news/?state=live')];
    $l = [];
    if ($sch > 0) $l[] = wtExtLine(strip_tags($T('scheduled', ['count' => $sch])), 'neutral', 'news/?state=scheduled');
    if ($dr > 0) $l[] = wtExtLine(strip_tags($T('drafts', ['count' => $dr])), 'neutral', 'news/?state=draft');
    if (!$over && !$out) $l[] = wtExtLine($T('all_clear'), 'green');
    return ['title' => t('watchtower.cards.news'), 'link' => 'news/dashboard.php', 'dot' => $over ? 'red' : ($out ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

function wtExtKnowledge(?array $kb): ?array
{
    if (!$kb) return null;
    $overdue = (int)($kb['overdue_reviews'] ?? 0);
    $l = [];
    if ($overdue > 0) $l[] = wtExtLine(t('watchtower.knowledge.overdue', ['count' => $overdue]), 'amber', 'knowledge/');
    foreach ($kb['recent_articles'] ?? [] as $a) {
        $title = is_array($a) ? (string)($a['title'] ?? '') : (string)$a;
        if ($title === '') continue;
        $id = is_array($a) ? (int)($a['id'] ?? 0) : 0;
        $l[] = wtExtLine($title, 'neutral', $id > 0 ? 'knowledge/?article=' . $id : 'knowledge/');
    }
    if (!$l) $l[] = wtExtLine(t('watchtower.knowledge.up_to_date'), 'green');
    return ['title' => t('watchtower.cards.knowledge'), 'link' => 'knowledge/', 'dot' => $overdue ? 'amber' : 'green', 'metrics' => [], 'lines' => $l];
}

function wtExtAssets(?array $as): ?array
{
    if (!$as) return null;
    $w = !empty($as['warranty_show']) && (int)$as['warranty_soon'] > 0;
    $ls = !empty($as['lease_show']) && (int)$as['lease_soon'] > 0;
    $off = (int)($as['not_seen_7d'] ?? 0);
    $m = [wtExtMetric((int)($as['total'] ?? 0), t('watchtower.assets.metric_total'), 'plain', 'asset-management/'),
          wtExtMetric($off, t('watchtower.assets.metric_offline'), $off > 0 ? 'amber' : 'muted', 'asset-management/table.php?stale=7')];
    if (!empty($as['warranty_show'])) $m[] = wtExtMetric((int)$as['warranty_soon'], t('watchtower.assets.metric_warranty'), $w ? 'red' : 'muted', 'asset-management/table.php?due=warranty');
    if (!empty($as['lease_show'])) $m[] = wtExtMetric((int)$as['lease_soon'], t('watchtower.assets.metric_lease'), $ls ? 'red' : 'muted', 'asset-management/table.php?due=lease');
    if (!empty($as['consumables_show'])) $m[] = wtExtMetric((int)$as['consumables_low'], t('watchtower.assets.metric_consumables'), (int)$as['consumables_low'] > 0 ? 'amber' : 'muted', 'asset-management/consumables/?status=low');
    $l = [];
    if ($w) $l[] = wtExtLine(t('watchtower.assets.warranty', ['count' => (int)$as['warranty_soon'], 'days' => (int)($as['warranty_days'] ?? 0)]), 'red', 'asset-management/table.php?due=warranty');
    if ($ls) $l[] = wtExtLine(t('watchtower.assets.lease', ['count' => (int)$as['lease_soon'], 'days' => (int)($as['lease_days'] ?? 0)]), 'red', 'asset-management/table.php?due=lease');
    if ($off > 0) $l[] = wtExtLine(t('watchtower.assets.offline', ['count' => $off]), 'amber', 'asset-management/table.php?stale=7');
    elseif (!$w && !$ls) $l[] = wtExtLine(t('watchtower.assets.all_active'), 'green');
    return ['title' => t('watchtower.cards.assets'), 'link' => 'asset-management/', 'dot' => ($w || $ls) ? 'red' : ($off ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

function wtExtTasks(?array $tk): ?array
{
    if (!$tk) return null;
    $over = (int)($tk['overdue'] ?? 0); $today = (int)($tk['due_today'] ?? 0);
    $m = [wtExtMetric((int)($tk['total_open'] ?? 0), t('watchtower.tasks.metric_open'), 'plain', 'tasks/?statuses=open')];
    foreach ($tk['by_status'] ?? [] as $s) $m[] = wtExtMetric((int)$s['count'], (string)$s['name'], (int)$s['count'] > 0 ? 'plain' : 'muted', 'tasks/?status_id=' . (int)$s['id'], (int)$s['count'] > 0 ? wtExtColour($s['colour'] ?? '') : null);
    $l = [];
    if ($over > 0) $l[] = wtExtLine(t('watchtower.tasks.overdue', ['count' => $over]), 'red', 'tasks/?statuses=open');
    if ($today > 0) $l[] = wtExtLine(t('watchtower.tasks.due_today', ['count' => $today]), 'amber', 'tasks/?statuses=open');
    if (!$over && !$today) $l[] = wtExtLine(t('watchtower.tasks.all_clear'), 'green');
    return ['title' => t('watchtower.cards.tasks'), 'link' => 'tasks/', 'dot' => $over ? 'red' : ($today ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

function wtExtProjects(?array $pj, string $scopeQ): ?array
{
    if (!$pj || ($pj['allowed'] ?? true) === false) return null;
    $T = fn(string $k, array $p = []) => t('watchtower.projects.' . $k, $p);
    if (empty($pj['show']) || (int)($pj['live'] ?? 0) === 0) return ['title' => t('watchtower.cards.projects'), 'link' => 'projects/', 'dot' => 'green', 'metrics' => [], 'lines' => [wtExtLine($T('none'), 'green')]];
    $red = (int)$pj['red']; $amber = (int)$pj['amber']; $breaches = (int)($pj['breaches'] ?? 0);
    $week = (int)($pj['stages_week'] ?? 0) + (int)($pj['milestones_week'] ?? 0); $missed = (int)($pj['milestones_missed'] ?? 0);
    $m = [wtExtMetric($red, $T('metric_red'), $red > 0 ? 'red' : 'muted', 'projects/?health=red' . $scopeQ),
          wtExtMetric($amber, $T('metric_amber'), $amber > 0 ? 'amber' : 'muted', 'projects/?health=amber' . $scopeQ),
          wtExtMetric((int)($pj['projects_week'] ?? 0), $T('metric_week'), (int)($pj['projects_week'] ?? 0) > 0 ? 'amber' : 'muted', 'projects/?stages=week' . $scopeQ)];
    $l = [];
    foreach ($pj['off_track'] ?? [] as $p) $l[] = wtExtLine($T('off_track', ['name' => (string)$p['name']]), 'red', 'projects/view.php?id=' . (int)$p['id']);
    $more = $red - count($pj['off_track'] ?? []);
    if ($more > 0) $l[] = wtExtLine($T('more_off_track', ['count' => $more]), 'red', 'projects/?health=red' . $scopeQ);
    if ($breaches > 0) $l[] = wtExtLine($T('breaches', ['count' => $breaches]), 'amber', 'projects/');
    if ($missed > 0) $l[] = wtExtLine($T('milestones_missed', ['count' => $missed]), 'amber', 'projects/');
    if ((int)($pj['stages_week'] ?? 0) > 0) $l[] = wtExtLine($T('stages_week', ['count' => (int)$pj['stages_week']]), 'amber', 'projects/?stages=week' . $scopeQ);
    if ((int)($pj['milestones_week'] ?? 0) > 0) $l[] = wtExtLine($T('milestones_week', ['count' => (int)$pj['milestones_week']]), 'amber', 'projects/');
    if (!$red && !$amber && !$breaches && !$week && !$missed) $l[] = wtExtLine($T('all_clear', ['count' => (int)$pj['live']]), 'green');
    return ['title' => t('watchtower.cards.projects'), 'link' => 'projects/', 'dot' => $red ? 'red' : (($amber + $breaches + $week + $missed) ? 'amber' : 'green'), 'metrics' => $m, 'lines' => $l];
}

function wtExtWorkflows(?array $wf): ?array
{
    if (!$wf || empty($wf['available'])) return null;
    $broken = (int)$wf['failed_24h'] + (int)$wf['aborted_24h'];
    $dot = ($broken > 0 || (int)($wf['access_failed'] ?? 0) > 0) ? 'red' : (((int)$wf['dead_webhooks'] > 0 || (int)$wf['attention_24h'] > 0) ? 'amber' : 'green');
    $l = [];
    if (!empty($wf['all_clear'])) {
        $l[] = wtExtLine(t('watchtower.workflows.all_clear'), 'green');
    } else {
        if ((int)$wf['failed_24h'] > 0) $l[] = wtExtLine(t('watchtower.workflows.failed', ['count' => (int)$wf['failed_24h']]), 'red', 'workflow/executions.php?status=failed');
        if ((int)$wf['aborted_24h'] > 0) $l[] = wtExtLine(t('watchtower.workflows.aborted', ['count' => (int)$wf['aborted_24h']]), 'red', 'workflow/executions.php?status=aborted');
        if ((int)$wf['dead_webhooks'] > 0) $l[] = wtExtLine(t('watchtower.workflows.dead_webhooks', ['count' => (int)$wf['dead_webhooks']]), 'amber', 'system/webhooks/');
        if ((int)($wf['access_failed'] ?? 0) > 0) $l[] = wtExtLine(t('watchtower.workflows.access_failed', ['count' => (int)$wf['access_failed'], 'name' => (string)($wf['access_last'] ?? '')]), 'red', 'access/');
        if ((int)$wf['attention_24h'] > 0) $l[] = wtExtLine(t('watchtower.workflows.attention', ['count' => (int)$wf['attention_24h'], 'name' => (string)($wf['attention_last'] ?? '')]), 'amber', 'workflow/executions.php?status=attention');
    }
    return ['title' => t('watchtower.cards.workflows'), 'link' => 'workflow/', 'dot' => $dot, 'metrics' => [], 'lines' => $l];
}

/**
 * What is red or amber on Watchtower now, for one analyst - the AI tool alerts_now (MCP
 * expansion Wave 3). The same cards the browser extension shows (wtExtCards() over
 * getWatchtowerData()), so the AI and the screen cannot disagree; only their red and amber
 * lines are kept, red first.
 *
 * TRAP: Watchtower's counts follow the ANALYST - their active company, as the header's switcher
 * last left it (wtCompanyClause() -> ticketTenantFilter()), and their departments - not an API
 * key's narrower list. So alerts_now is not company_safe and is never offered to a key limited
 * to some companies: it answers what the analyst's own Watchtower page shows.
 *
 * @param string $scope  mine | team | all (Watchtower's own switch)
 * @return array rows: card (its title), text, tone (red|amber)
 */
function wtAlertsNow(PDO $conn, int $analystId, string $scope = 'all'): array
{
    require_once __DIR__ . '/watchtower_queries.php';
    require_once __DIR__ . '/watchtower_settings.php';
    if (!wtScopeIsValid($scope)) $scope = WT_SCOPE_ALL;
    $cards = wtExtCards($conn, getWatchtowerData($conn, $analystId, $scope), $scope, $analystId);
    $out = [];
    foreach ($cards as $c) {
        foreach ($c['lines'] ?? [] as $l) {
            if (in_array($l['tone'], ['red', 'amber'], true)) $out[] = ['card' => $c['title'], 'text' => $l['text'], 'tone' => $l['tone']];
        }
    }
    usort($out, fn($a, $b) => ($a['tone'] === 'red' ? 0 : 1) <=> ($b['tone'] === 'red' ? 0 : 1));
    return $out;
}

/**
 * The two task changes store a value as JSON for the web bell. Older extensions
 * display body literally, so give them the sentence rather than the wire format.
 * Other events can carry useful detail (such as an approver's note). Keep it.
 */
function wtExtBellBody(array $row): string
{
    $type = $row['event_type'];
    $body = (string)($row['body'] ?? '');
    if ($type !== 'task.status_changed' && $type !== 'task.due_date_changed') return $body;

    $detail = json_decode($body, true);
    $to = is_string($detail['to'] ?? null) ? $detail['to'] : '';
    $actor = (string)($row['actor_name'] ?? '');
    if (($row['actor_kind'] ?? '') === 'workflow') {
        $actor = t('common.notifications.actor_workflow', ['name' => $actor]);
    } elseif (($row['actor_kind'] ?? '') === 'system') {
        $actor = t(($row['source'] ?? '') === 'mail_import' ? 'common.notifications.actor_email' : 'common.notifications.actor_system');
    }
    $key = 'common.notifications.event.' . $type . ($to === '' ? '_plain' : '');
    return t($key, ['actor' => $actor !== '' ? $actor : t('common.notifications.someone'), 'to' => $to]);
}
