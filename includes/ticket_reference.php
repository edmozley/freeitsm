<?php
/**
 * A ticket as a PERSON refers to it - "146", "ticket 146", "#146", "TICKET-146",
 * "TICKET-000146" - resolved to ticket ids (Talk, 5 Dec 2026: Ed asked "what is ticket 146
 * about?" and was told it did not exist - his tickets are numbered TICKET-000146, and the
 * tools only matched the number as stored, then fell back to the hidden internal id).
 *
 * In order, stopping at the first that finds anything:
 *   1. the ticket number exactly as stored ("TICKET-000146");
 *   2. the number at the end of it, as people say it ("146" -> TICKET-000146, TKT-146,
 *      2026-0146 ... - every live ticket whose number ENDS in that number, leading zeros
 *      ignored);
 *   3. the internal id - last, because nobody sees ids: "146" must never mean id 146 when a
 *      ticket NUMBERED 146 exists.
 *
 * Callers apply their own scope (who may see it) to the ids, and say "which one?" when more
 * than one survives. Used by every tool that takes a ticket (includes/mcp/tools.php
 * ticket_summary, includes/warbot/tools.php related_tickets) - so the MCP server, Warbot and
 * Talk all understand the same references.
 */

/** @return int[] candidate ticket ids, best match kind first (empty = nothing like it) */
function ticketRefCandidates(PDO $conn, string $ref): array
{
    $ref = trim($ref);
    if ($ref === '' || mb_strlen($ref) > 60) return [];
    $live = 'deleted_datetime IS NULL AND merged_into_id IS NULL';

    // 1. Exactly as stored.
    $st = $conn->prepare("SELECT id FROM tickets WHERE ticket_number = ? AND $live LIMIT 5");
    $st->execute([$ref]);
    if ($ids = $st->fetchAll(PDO::FETCH_COLUMN)) return array_map('intval', $ids);

    // 2. The number at the end, as said: "ticket 146", "#146", "TICKET-146" -> 146.
    if (!preg_match('/(\d+)\D*$/', $ref, $m)) return [];
    $n = ltrim($m[1], '0');
    if ($n === '') $n = '0';
    $st = $conn->prepare("SELECT id, ticket_number FROM tickets WHERE ticket_number LIKE ? AND $live ORDER BY id DESC LIMIT 50");
    $st->execute(['%' . $n]);
    $ids = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // LIKE '%146' also finds TICKET-001146 - keep only numbers whose final digits ARE 146.
        if (preg_match('/(\d+)\D*$/', (string)$r['ticket_number'], $tm) && ltrim($tm[1], '0') === ltrim($n, '0')) $ids[] = (int)$r['id'];
    }
    if ($ids) return $ids;

    // 3. The internal id - only for a bare number, and only when no ticket is numbered so.
    if (ctype_digit($ref)) {
        $st = $conn->prepare("SELECT id FROM tickets WHERE id = ? AND $live");
        $st->execute([(int)$ref]);
        if ($id = $st->fetchColumn()) return [(int)$id];
    }
    return [];
}

/** " AND <alias>.id IN (...)" for the candidates - or a clause that matches nothing. */
function ticketRefIdSql(array $ids, string $alias = 't'): string
{
    return $ids ? " AND $alias.id IN (" . implode(',', array_map('intval', $ids)) . ')' : ' AND 1 = 0';
}
