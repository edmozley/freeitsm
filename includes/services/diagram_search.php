<?php
/**
 * Which diagrams show something - the AI tool find_diagram (MCP expansion Wave 3).
 *
 * Network Mapper: the LATEST version of each diagram (one no other diagram names as its parent
 * - the list's own rule in api/network-mapper/list_diagrams.php) whose title or description has
 * the words, or that places a CMDB item whose name has them. Process Mapper: process maps whose
 * title, description or a step's label has them.
 *
 * TRAP: network diagrams have no company yet (see api/network-mapper/get_diagram.php - nodes are
 * not filtered by company either), so nothing here can narrow to a key's companies. The tool is
 * therefore NOT company_safe and is never offered to a key limited to some companies. When
 * diagrams get a company, filter here and make it company_safe.
 *
 * @wiki Network-Mapper-Developer-Guide
 * @wiki Process-Mapper-Developer-Guide
 */
class DiagramSearch
{
    private static function like(string $words): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($words)) . '%';
    }

    /**
     * @return array rows: id, title, version_label, matched (CMDB item names that matched, or [] when the title/description did)
     */
    public static function networkDiagrams(PDO $conn, string $words, int $limit = 15): array
    {
        if (mb_strlen(trim($words)) < 2) return [];
        $like = self::like($words);
        $st = $conn->prepare("SELECT d.id, d.title, d.version_label,
                                     (d.title LIKE ? OR d.description LIKE ?) AS by_title,
                                     GROUP_CONCAT(DISTINCT CASE WHEN o.name LIKE ? THEN o.name END ORDER BY o.name SEPARATOR '||') AS matched
                                FROM network_diagrams d
                           LEFT JOIN network_diagram_nodes n ON n.diagram_id = d.id
                           LEFT JOIN cmdb_objects o ON o.id = n.cmdb_object_id
                               WHERE d.id NOT IN (SELECT parent_diagram_id FROM network_diagrams WHERE parent_diagram_id IS NOT NULL)
                            GROUP BY d.id, d.title, d.version_label, d.description
                              HAVING by_title = 1 OR matched IS NOT NULL
                            ORDER BY by_title DESC, d.title LIMIT " . max(1, $limit));
        $st->execute([$like, $like, $like]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['matched'] = $r['matched'] !== null ? array_slice(explode('||', $r['matched']), 0, 8) : [];
        return $rows;
    }

    /**
     * @return array rows: id, title, matched (step labels that matched, or [] when the title/description did)
     */
    public static function processMaps(PDO $conn, string $words, int $limit = 15): array
    {
        if (mb_strlen(trim($words)) < 2) return [];
        $like = self::like($words);
        $st = $conn->prepare("SELECT p.id, p.title, (p.title LIKE ? OR p.description LIKE ?) AS by_title,
                                     GROUP_CONCAT(DISTINCT CASE WHEN s.label LIKE ? THEN s.label END ORDER BY s.label SEPARATOR '||') AS matched
                                FROM processes p LEFT JOIN process_steps s ON s.process_id = p.id
                            GROUP BY p.id, p.title, p.description
                              HAVING by_title = 1 OR matched IS NOT NULL
                            ORDER BY by_title DESC, p.title LIMIT " . max(1, $limit));
        $st->execute([$like, $like, $like]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['matched'] = $r['matched'] !== null ? array_slice(explode('||', $r['matched']), 0, 8) : [];
        return $rows;
    }
}
