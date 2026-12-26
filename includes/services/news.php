<?php
/**
 * News (wiki News-Design, stage 1) - the service every News screen, the portal, the REST
 * API, MCP and Report Packs go through. Endpoints stay thin: every rule that matters is here.
 *
 * A STORY is a title, a summary, a topic and a list of BLOCKS (never free HTML: what keeps
 * every story looking good, keeps it safe, and lets AI fill blocks later without writing
 * HTML). It is a draft, published or withdrawn; scheduled and expired are worked out from
 * publish_at / expire_at against UTC now - nothing has to run for a story to go live or
 * come down.
 *
 * WHO IT IS FOR: everyone, or chosen companies and/or chosen People groups (directory
 * groups). With both listed a person must match both. Worked out on the server for each
 * person - a story nobody may see is never sent to their browser.
 *
 * WHO MAY DO WHAT (analysts):
 *   - see stories: the News module (System -> Modules), narrowed by company: a story aimed
 *     at companies is seen by analysts who reach one of them;
 *   - write (drafts): Cap::NEWS_WRITE;  publish, withdraw and change a live story:
 *     Cap::NEWS_PUBLISH - separate, so a department can draft and IT approve (design);
 *   - TRAP: an analyst limited to some companies may only aim a story at THOSE companies,
 *     and must name at least one: "everyone" or groups alone would reach people in
 *     companies they cannot see. canAim() is the one check; save() and publish() call it.
 *
 * Times are UTC throughout (UTC_TIMESTAMP()); the screens convert.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../capabilities.php';
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../html_sanitise.php';

final class NewsService
{
    /** The block types, in the order the editor offers them. */
    public const BLOCK_TYPES = ['headline', 'text', 'facts', 'steps', 'quote', 'cta', 'event', 'people', 'gallery', 'items'];

    /** Limits that keep a story a story (and a request small). */
    public const MAX_BLOCKS = 40;
    public const MAX_GALLERY = 6;
    public const MAX_LIST_ITEMS = 12;
    public const MAX_TEXT = 20000;

    /** A story's colours, chosen on its headline block: the portal's own (default), its topic's, or a palette. */
    public const PALETTES = ['portal', 'topic', 'ocean', 'sunset', 'forest', 'berry', 'violet', 'slate', 'gold'];

    /** Each palette's two banner colours - the same pairs as news-story.css (.ns-pal-*). */
    private const PALETTE_COLOURS = ['ocean' => ['#0369a1', '#0c4a6e'], 'sunset' => ['#ea580c', '#be123c'], 'forest' => ['#15803d', '#14532d'],
        'berry' => ['#be185d', '#701a75'], 'violet' => ['#6d28d9', '#312e81'], 'slate' => ['#334155', '#0f172a'], 'gold' => ['#b45309', '#78350f']];

    /**
     * The CSS variables that colour a story's card or banner on the portal (--nwh-a1, --nwh-a2),
     * or '' for the portal's own colour. Each colour sits as a var() fallback, so a theme can
     * still override it (tests/css-colour-guard.php).
     */
    public static function paletteStyle(string $palette, ?array $topic): string
    {
        if (isset(self::PALETTE_COLOURS[$palette])) {
            [$a, $b] = self::PALETTE_COLOURS[$palette];
            return "--nwh-a1: var(--ns-$palette-1, $a); --nwh-a2: var(--ns-$palette-2, $b)";
        }
        if ($palette === 'topic' && $topic && preg_match('/^#[0-9a-f]{6}$/i', (string)$topic['colour'])) {
            return '--nwh-a1: ' . $topic['colour'] . '; --nwh-a2: color-mix(in srgb, ' . $topic['colour'] . ' 70%, #000000)';
        }
        return '';
    }

    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT 1 FROM news_stories LIMIT 0");
            $conn->query("SELECT 1 FROM news_blocks LIMIT 0");
            $conn->query("SELECT 1 FROM news_reads LIMIT 0");
            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    // ---- permissions --------------------------------------------------------------

    public static function canWrite(PDO $conn, int|ActorContext $analystId): bool
    {
        return analystHasCapability($conn, self::aid($analystId), Cap::NEWS_WRITE)
            || analystHasCapability($conn, self::aid($analystId), Cap::NEWS_PUBLISH);
    }

    public static function canPublish(PDO $conn, int|ActorContext $analystId): bool
    {
        return analystHasCapability($conn, self::aid($analystId), Cap::NEWS_PUBLISH);
    }

    /**
     * The companies this analyst may aim a story at: null = every company (a single-company
     * install, or an analyst who reaches them all). Given an ActorContext from the REST API or
     * MCP, the key's own company list narrows it (readerCompanyScope never widens) - so a key
     * limited to one company reads and aims only there, as the Logistics API does.
     */
    public static function aimScope(PDO $conn, int|ActorContext $analystId): ?array
    {
        $narrow = $analystId instanceof ActorContext && $analystId->source !== 'ui' ? $analystId->companyScope : null;
        return readerCompanyScope($conn, self::aid($analystId), $narrow);
    }

    /** The analyst's id, from an id or an ActorContext. */
    private static function aid(int|ActorContext $who): int
    {
        return $who instanceof ActorContext ? $who->actorId : $who;
    }

    /**
     * May this analyst aim a story at this audience? TRAP: a limited analyst must name at
     * least one company and only their own - see the class comment.
     */
    public static function canAim(PDO $conn, int|ActorContext $analystId, bool $everyone, array $companyIds): bool
    {
        $scope = self::aimScope($conn, $analystId);
        if ($scope === null) return true;
        if ($everyone || !$companyIds) return false;
        return !array_diff($companyIds, $scope);
    }

    // ---- state ----------------------------------------------------------------------

    /** draft | scheduled | live | expired | withdrawn - worked out, never stored. */
    public static function state(array $s, ?string $nowUtc = null): string
    {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        if ($s['status'] === 'withdrawn') return 'withdrawn';
        if ($s['status'] !== 'published') return 'draft';
        if (!empty($s['publish_at']) && $s['publish_at'] > $now) return 'scheduled';
        if (!empty($s['expire_at']) && $s['expire_at'] <= $now) return 'expired';
        return 'live';
    }

    /** The SQL that is true for a story people can read now (alias s). */
    public static function liveSql(string $a = 's'): string
    {
        return "$a.status = 'published' AND ($a.publish_at IS NULL OR $a.publish_at <= UTC_TIMESTAMP())"
             . " AND ($a.expire_at IS NULL OR $a.expire_at > UTC_TIMESTAMP())";
    }

    // ---- topics ---------------------------------------------------------------------

    public static function topics(PDO $conn, bool $activeOnly = false): array
    {
        $sql = "SELECT id, name, colour, display_order, is_active FROM news_topics"
             . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY display_order, name";
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'colour' => $r['colour'],
            'display_order' => (int)$r['display_order'], 'is_active' => (bool)$r['is_active']], $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function saveTopic(PDO $conn, ActorContext $ctx, array $in): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the topic a name.');
        if (mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'A topic name can be at most 60 characters.');
        $colour = self::colour($in['colour'] ?? '#2563eb');
        $active = array_key_exists('is_active', $in) ? (int)(bool)$in['is_active'] : 1;
        $id = (int)($in['id'] ?? 0);
        if ($id > 0) {
            $st = $conn->prepare("UPDATE news_topics SET name = ?, colour = ?, is_active = ? WHERE id = ?");
            $st->execute([$name, $colour, $active, $id]);
            if (!$st->rowCount() && !$conn->query("SELECT 1 FROM news_topics WHERE id = " . $id)->fetchColumn()) {
                throw new ServiceError('not_found', 'not_found', 'Topic not found.');
            }
            return $id;
        }
        $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM news_topics")->fetchColumn();
        $conn->prepare("INSERT INTO news_topics (name, colour, display_order, is_active) VALUES (?, ?, ?, ?)")->execute([$name, $colour, $order, $active]);
        return (int)$conn->lastInsertId();
    }

    /** Move a topic or a template up (-1) or down (+1). */
    public static function move(PDO $conn, string $kind, int $id, int $dir): void
    {
        $table = ['topic' => 'news_topics', 'template' => 'news_templates'][$kind] ?? null;
        if (!$table) throw new ServiceError('validation', 'invalid_field', 'Unknown list.');
        $ids = array_map('intval', $conn->query("SELECT id FROM $table ORDER BY display_order, id")->fetchAll(PDO::FETCH_COLUMN));
        $i = array_search($id, $ids, true);
        if ($i === false) throw new ServiceError('not_found', 'not_found', 'Not found.');
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $st = $conn->prepare("UPDATE $table SET display_order = ? WHERE id = ?");
        foreach ($ids as $n => $tid) $st->execute([$n + 1, $tid]);
    }

    private static function colour($v): string
    {
        $v = strtolower(trim((string)$v));
        if (!preg_match('/^#[0-9a-f]{6}$/', $v)) throw new ServiceError('validation', 'invalid_field', 'Choose a colour.');
        return $v;
    }

    // ---- settings -------------------------------------------------------------------

    /** News -> Settings -> General, with its defaults (design "Settings"). */
    public static function settings(PDO $conn): array
    {
        $out = ['default_expire_days' => 0, 'confirm_default' => false, 'confirm_days' => 14, 'rss_enabled' => false];
        try {
            $st = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'news\\_%'");
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
                if ($k === 'news_default_expire_days') $out['default_expire_days'] = max(0, (int)$v);
                if ($k === 'news_confirm_default') $out['confirm_default'] = $v === '1';
                if ($k === 'news_confirm_days') $out['confirm_days'] = max(1, (int)$v);
                if ($k === 'news_rss_enabled') $out['rss_enabled'] = $v === '1';
            }
        } catch (Throwable $e) { /* system_settings missing on a broken install: the defaults */ }
        return $out;
    }

    public static function saveSettings(PDO $conn, ActorContext $ctx, array $in): array
    {
        $days = (int)($in['default_expire_days'] ?? 0);
        if (!in_array($days, [0, 7, 14, 30, 60, 90, 180, 365], true)) throw new ServiceError('validation', 'invalid_field', 'Choose how long a story stays up.');
        $cdays = (int)($in['confirm_days'] ?? 14);
        if (!in_array($cdays, [3, 7, 14, 21, 30], true)) throw new ServiceError('validation', 'invalid_field', 'Choose how long people have to confirm.');
        $vals = ['news_default_expire_days' => (string)$days, 'news_confirm_default' => !empty($in['confirm_default']) ? '1' : '0', 'news_confirm_days' => (string)$cdays];
        // The RSS feed (off unless switched on). Its address carries a secret key, made when the
        // feed is first switched on and changed on request - changing it stops every old address.
        $cur = self::settings($conn);
        $rss = array_key_exists('rss_enabled', $in) ? !empty($in['rss_enabled']) : $cur['rss_enabled'];
        $vals['news_rss_enabled'] = $rss ? '1' : '0';
        if (($rss && self::rssKey($conn) === '') || !empty($in['rss_new_key'])) $vals['news_rss_key'] = bin2hex(random_bytes(20));
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($vals as $k => $v) $st->execute([$k, $v]);
        return self::settings($conn);
    }

    // ---- the RSS feed ---------------------------------------------------------------

    /**
     * Is this the feed's key? TRAP: the feed is read by feed readers that cannot sign in, so it
     * is open to anyone with its address - off unless an administrator switches it on, only
     * stories for EVERYONE, never their blocks (the title, summary and a link to the portal,
     * which asks the reader to sign in), and the key compared in constant time.
     */
    public static function rssKeyOk(PDO $conn, string $key): bool
    {
        $real = self::rssKey($conn);
        return self::settings($conn)['rss_enabled'] && $real !== '' && $key !== '' && hash_equals($real, $key);
    }

    /**
     * The feed's key. TRAP: never part of settings() - that goes to every writer (the editor's
     * options) - only to someone who may change News -> Settings -> General (Cap::NEWS_GENERAL).
     */
    public static function rssKey(PDO $conn): string
    {
        try {
            $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'news_rss_key'");
            $st->execute();
            return (string)$st->fetchColumn();
        } catch (Throwable $e) {
            return '';
        }
    }

    /** The live stories for everyone, pinned first and then newest - what the feed lists. */
    public static function rssStories(PDO $conn, int $limit = 30): array
    {
        $st = $conn->query("SELECT s.id, s.title, s.summary, COALESCE(s.publish_at, s.published_datetime) AS went_live, t.name AS topic_name
                            FROM news_stories s LEFT JOIN news_topics t ON t.id = s.topic_id
                            WHERE s.is_everyone = 1 AND " . self::liveSql('s') . "
                            ORDER BY s.is_pinned DESC, went_live DESC, s.id DESC LIMIT " . max(1, min(100, $limit)));
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'summary' => $r['summary'], 'went_live_utc' => $r['went_live'], 'topic' => $r['topic_name']],
            $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ---- blocks ---------------------------------------------------------------------

    /**
     * One block, cleaned to its type's shape. Anything not in the shape is dropped, text is
     * trimmed and capped, rich text goes through the HTML sanitiser, links must be http(s)
     * or mailto, and pictures must be news_images rows (checked again on save).
     *
     * @return array{type:string, content:array}
     */
    public static function cleanBlock(array $b): array
    {
        $type = (string)($b['type'] ?? '');
        if (!in_array($type, self::BLOCK_TYPES, true)) throw new ServiceError('validation', 'invalid_field', 'A block has an unknown type.');
        $c = is_array($b['content'] ?? null) ? $b['content'] : [];
        $s = fn($v, int $max) => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$v)), 0, $max);
        $img = fn($v) => ($v !== null && $v !== '' && (int)$v > 0) ? (int)$v : null;
        $url = function ($v) use ($s) {
            $u = $s($v, 1000);
            if ($u === '') return '';
            if (!preg_match('#^(https?://|mailto:)#i', $u)) throw new ServiceError('validation', 'invalid_field', 'A link must start with http://, https:// or mailto:.');
            return $u;
        };
        $list = fn($v) => array_slice(array_values(array_filter(is_array($v) ? $v : [], 'is_array')), 0, self::MAX_LIST_ITEMS);
        switch ($type) {
            case 'headline':
                $out = ['image_id' => $img($c['image_id'] ?? null), 'style' => in_array($c['style'] ?? '', ['image', 'gradient'], true) ? $c['style'] : 'gradient',
                        'palette' => in_array($c['palette'] ?? '', self::PALETTES, true) ? $c['palette'] : 'portal'];
                break;
            case 'text':
                $html = (string)($c['html'] ?? '');
                if (strlen($html) > self::MAX_TEXT) throw new ServiceError('validation', 'invalid_field', 'A text block is too long.');
                $out = ['html' => sanitiseUserHtml($html)];
                break;
            case 'facts':
                $items = [];
                foreach (array_slice($list($c['items'] ?? []), 0, 4) as $it) {
                    $v = $s($it['value'] ?? '', 20); $l = $s($it['label'] ?? '', 80);
                    if ($v !== '' || $l !== '') $items[] = ['value' => $v, 'label' => $l];
                }
                $out = ['items' => $items];
                break;
            case 'steps':
                $items = [];
                foreach (is_array($c['items'] ?? null) ? array_slice($c['items'], 0, self::MAX_LIST_ITEMS) : [] as $it) {
                    $t = $s(is_array($it) ? ($it['text'] ?? '') : $it, 300);
                    if ($t !== '') $items[] = $t;
                }
                $out = ['items' => $items];
                break;
            case 'quote':
                $out = ['text' => $s($c['text'] ?? '', 600), 'by' => $s($c['by'] ?? '', 120)];
                break;
            case 'cta':
                $kind = in_array($c['kind'] ?? '', ['url', 'form', 'article'], true) ? $c['kind'] : 'url';
                $out = ['text' => $s($c['text'] ?? '', 300), 'label' => $s($c['label'] ?? '', 40), 'kind' => $kind,
                        'url' => $kind === 'url' ? $url($c['url'] ?? '') : '',
                        'target_id' => $kind !== 'url' ? $img($c['target_id'] ?? null) : null];
                break;
            case 'event':
                $date = $s($c['date'] ?? '', 10);
                if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new ServiceError('validation', 'invalid_field', 'An event date must be YYYY-MM-DD.');
                $tm = fn($v) => preg_match('/^\d{2}:\d{2}$/', (string)$v) ? (string)$v : '';
                $out = ['title' => $s($c['title'] ?? '', 150), 'date' => $date, 'start' => $tm($c['start'] ?? ''), 'end' => $tm($c['end'] ?? ''), 'place' => $s($c['place'] ?? '', 200)];
                break;
            case 'people':
                $people = [];
                foreach ($list($c['people'] ?? []) as $p) {
                    $uid = $img($p['user_id'] ?? null);
                    $name = $s($p['name'] ?? '', 120);
                    if ($uid || $name !== '') $people[] = ['user_id' => $uid, 'name' => $name, 'line' => $s($p['line'] ?? '', 200)];
                }
                $out = ['people' => $people];
                break;
            case 'gallery':
                $imgs = [];
                foreach (array_slice($list($c['images'] ?? []), 0, self::MAX_GALLERY) as $g) {
                    if ($id = $img($g['image_id'] ?? null)) $imgs[] = ['image_id' => $id, 'caption' => $s($g['caption'] ?? '', 200)];
                }
                $out = ['images' => $imgs];
                break;
            case 'items':
            default:
                $items = [];
                foreach ($list($c['items'] ?? []) as $it) {
                    $h = $s($it['heading'] ?? '', 150); $t = $s($it['text'] ?? '', 400);
                    if ($h !== '' || $t !== '') $items[] = ['heading' => $h, 'text' => $t, 'url' => $url($it['url'] ?? '')];
                }
                $out = ['items' => $items];
        }
        return ['type' => $type, 'content' => $out];
    }

    /** Every block, cleaned; at most MAX_BLOCKS. */
    public static function cleanBlocks($blocks): array
    {
        if (!is_array($blocks)) return [];
        if (count($blocks) > self::MAX_BLOCKS) throw new ServiceError('validation', 'invalid_field', 'A story can have at most ' . self::MAX_BLOCKS . ' blocks.');
        return array_map(fn($b) => self::cleanBlock(is_array($b) ? $b : []), array_values($blocks));
    }

    /** The picture ids a set of blocks uses. */
    public static function imageIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $b) {
            $c = $b['content'];
            if ($b['type'] === 'headline' && !empty($c['image_id'])) $ids[] = (int)$c['image_id'];
            if ($b['type'] === 'gallery') foreach ($c['images'] as $g) $ids[] = (int)$g['image_id'];
        }
        return array_values(array_unique($ids));
    }

    // ---- templates ------------------------------------------------------------------

    /** The seven templates that ship (design "Templates"). */
    public static function builtinTemplates(): array
    {
        $h = ['type' => 'headline', 'content' => ['image_id' => null, 'style' => 'gradient']];
        $t = fn(string $html) => ['type' => 'text', 'content' => ['html' => $html]];
        $cta = fn(string $text, string $label) => ['type' => 'cta', 'content' => ['text' => $text, 'label' => $label, 'kind' => 'url', 'url' => '', 'target_id' => null]];
        return [
            'announcement' => ['Announcement', 'A headline picture, some text and a button.',
                [$h, $t('<p>What is happening, who it is for and why it matters.</p>'), $cta('Find out more', 'Read more')], []],
            'maintenance' => ['Planned maintenance', 'When, how long and what is affected, what to do, and when it comes down.',
                [$h, ['type' => 'event', 'content' => ['title' => 'Planned maintenance', 'date' => '', 'start' => '', 'end' => '', 'place' => '']],
                 ['type' => 'facts', 'content' => ['items' => [['value' => '', 'label' => 'When'], ['value' => '', 'label' => 'How long'], ['value' => '', 'label' => 'What is affected']]]],
                 ['type' => 'steps', 'content' => ['items' => ['Save your work before it starts', 'Sign in again afterwards']]],
                 $cta('Something not working afterwards?', 'Get help')], ['expire' => 'event']],
            'policy' => ['Policy change', 'What changes and when - and everyone confirms they have read it.',
                [$h, $t('<p>What is changing, from when, and what it means for you.</p>'),
                 ['type' => 'facts', 'content' => ['items' => [['value' => '', 'label' => 'From'], ['value' => '', 'label' => 'Who it applies to']]]],
                 $cta('Read the full policy', 'Open policy')], ['confirm' => true]],
            'starters' => ['Welcome our new starters', 'A headline and the people joining, with a line about each.',
                [$h, ['type' => 'people', 'content' => ['people' => [['user_id' => null, 'name' => '', 'line' => ''], ['user_id' => null, 'name' => '', 'line' => '']]]]], []],
            'event' => ['Event', 'A headline picture, when and where, and a button - it comes down after the event.',
                [$h, ['type' => 'event', 'content' => ['title' => '', 'date' => '', 'start' => '', 'end' => '', 'place' => '']], $t('<p>What it is and who should come.</p>'), $cta('Want to come?', 'Sign up')], ['expire' => 'event']],
            'newsletter' => ['Newsletter', 'Several short items, each a heading, a line and a link.',
                [$h, ['type' => 'items', 'content' => ['items' => [['heading' => '', 'text' => '', 'url' => ''], ['heading' => '', 'text' => '', 'url' => ''], ['heading' => '', 'text' => '', 'url' => '']]]]], []],
            'security' => ['Security alert', 'What is happening, what to do, and how to report something suspicious - pinned to the top.',
                [$h, $t('<p>What we have seen and why it matters.</p>'), ['type' => 'steps', 'content' => ['items' => ['Do not open unexpected attachments', 'Check the sender before you click a link']]],
                 $cta('Seen something suspicious?', 'Report it')], ['pinned' => true]],
        ];
    }

    /** Add any shipped template not there yet (by builtin_key). Returns how many were added. */
    public static function seedTemplates(PDO $conn): int
    {
        $have = array_flip($conn->query("SELECT builtin_key FROM news_templates WHERE builtin_key IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
        $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) FROM news_templates")->fetchColumn();
        $st = $conn->prepare("INSERT INTO news_templates (name, description, builtin_key, blocks, options, display_order) VALUES (?, ?, ?, ?, ?, ?)");
        $n = 0;
        foreach (self::builtinTemplates() as $key => [$name, $desc, $blocks, $opts]) {
            if (isset($have[$key])) continue;
            $st->execute([$name, $desc, $key, json_encode($blocks), json_encode((object)$opts), ++$order]);
            $n++;
        }
        return $n;
    }

    public static function templates(PDO $conn, bool $activeOnly = false): array
    {
        $rows = $conn->query("SELECT * FROM news_templates" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'templateOut'], $rows);
    }

    public static function template(PDO $conn, int $id): array
    {
        $st = $conn->prepare("SELECT * FROM news_templates WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'Template not found.');
        return self::templateOut($r);
    }

    private static function templateOut(array $r): array
    {
        $blocks = json_decode((string)$r['blocks'], true) ?: [];
        $opts = json_decode((string)($r['options'] ?? ''), true) ?: [];
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'description' => $r['description'], 'builtin_key' => $r['builtin_key'],
                'blocks' => $blocks, 'block_types' => array_column($blocks, 'type'),
                'options' => ['pinned' => !empty($opts['pinned']), 'confirm' => !empty($opts['confirm']), 'expire' => in_array($opts['expire'] ?? '', ['event'], true) ? $opts['expire'] : ''],
                'is_active' => (bool)$r['is_active'], 'display_order' => (int)$r['display_order']];
    }

    /**
     * Save a template: its name, description, options, and (optionally) the blocks of a story
     * to start from - "Save as template" in the editor. Pictures are never copied into a
     * template: a template is a shape, and a picture belongs to the story it was uploaded to.
     */
    public static function saveTemplate(PDO $conn, ActorContext $ctx, array $in): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the template a name.');
        if (mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'A template name can be at most 100 characters.');
        $desc = mb_substr(trim((string)($in['description'] ?? '')), 0, 300);
        $o = is_array($in['options'] ?? null) ? $in['options'] : [];
        $opts = ['pinned' => !empty($o['pinned']), 'confirm' => !empty($o['confirm']), 'expire' => ($o['expire'] ?? '') === 'event' ? 'event' : ''];
        $active = array_key_exists('is_active', $in) ? (int)(bool)$in['is_active'] : 1;
        $id = (int)($in['id'] ?? 0);
        $blocks = null;
        if (array_key_exists('blocks', $in)) {
            $blocks = self::cleanBlocks($in['blocks']);
            foreach ($blocks as &$b) {   // a template keeps the shape, not the pictures
                if ($b['type'] === 'headline') $b['content']['image_id'] = null;
                if ($b['type'] === 'gallery') $b['content']['images'] = [];
            }
            unset($b);
            if (!$blocks) throw new ServiceError('validation', 'missing_field', 'A template needs at least one block.');
        }
        if ($id > 0) {
            self::template($conn, $id);
            $conn->prepare("UPDATE news_templates SET name = ?, description = ?, options = ?, is_active = ?" . ($blocks !== null ? ", blocks = ?" : "") . " WHERE id = ?")
                 ->execute(array_merge([$name, $desc, json_encode($opts), $active], $blocks !== null ? [json_encode($blocks)] : [], [$id]));
            return $id;
        }
        if ($blocks === null) $blocks = [['type' => 'headline', 'content' => ['image_id' => null, 'style' => 'gradient']], ['type' => 'text', 'content' => ['html' => '']]];
        $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM news_templates")->fetchColumn();
        $conn->prepare("INSERT INTO news_templates (name, description, blocks, options, display_order, is_active) VALUES (?, ?, ?, ?, ?, ?)")
             ->execute([$name, $desc, json_encode($blocks), json_encode($opts), $order, $active]);
        return (int)$conn->lastInsertId();
    }

    // ---- stories: the analyst side ------------------------------------------------------

    /**
     * The SQL that limits stories to what this analyst may see (alias s), with its params.
     * All-company analysts: everything. Limited analysts: stories for everyone, for groups
     * only, or aimed at one of their companies.
     */
    private static function analystScopeSql(PDO $conn, int|ActorContext $analystId, string $a = 's'): array
    {
        $scope = self::aimScope($conn, $analystId);
        if ($scope === null) return ['1=1', []];
        if (!$scope) $scope = [0];
        $in = implode(',', array_fill(0, count($scope), '?'));
        return ["($a.is_everyone = 1 OR NOT EXISTS (SELECT 1 FROM news_audiences xa WHERE xa.story_id = $a.id AND xa.audience_type = 'company')"
              . " OR EXISTS (SELECT 1 FROM news_audiences xa WHERE xa.story_id = $a.id AND xa.audience_type = 'company' AND xa.audience_id IN ($in)))", $scope];
    }

    /**
     * [" AND ...", params] limiting news_stories $a to the ones this reader may see - the same
     * rule as the screens, for code that writes its own query (Report Packs, Global Search).
     */
    public static function readerSql(PDO $conn, int|ActorContext $analystId, string $a = 's'): array
    {
        [$w, $p] = self::analystScopeSql($conn, $analystId, $a);
        return $w === '1=1' ? ['', []] : [' AND ' . $w, $p];
    }

    public static function canSee(PDO $conn, int|ActorContext $analystId, int $id): bool
    {
        [$w, $p] = self::analystScopeSql($conn, $analystId);
        $st = $conn->prepare("SELECT 1 FROM news_stories s WHERE s.id = ? AND $w");
        $st->execute(array_merge([$id], $p));
        return (bool)$st->fetchColumn();
    }

    private static function row(PDO $conn, int|ActorContext $analystId, int $id): array
    {
        [$w, $p] = self::analystScopeSql($conn, $analystId);
        $st = $conn->prepare("SELECT s.* FROM news_stories s WHERE s.id = ? AND $w");
        $st->execute(array_merge([$id], $p));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'Story not found.');
        return $r;
    }

    /** May this analyst change this story? Drafts need Write; a published one needs Publish. */
    public static function canEdit(PDO $conn, int|ActorContext $analystId, array $row): bool
    {
        if (!self::canWrite($conn, $analystId)) return false;
        if ($row['status'] !== 'draft' && !self::canPublish($conn, $analystId)) return false;
        $aud = self::audiences($conn, (int)$row['id']);
        return self::canAim($conn, $analystId, (bool)$row['is_everyone'], $aud['companies']);
    }

    public static function audiences(PDO $conn, int $storyId): array
    {
        $st = $conn->prepare("SELECT audience_type, audience_id FROM news_audiences WHERE story_id = ? ORDER BY audience_type, audience_id");
        $st->execute([$storyId]);
        $out = ['companies' => [], 'groups' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['audience_type'] === 'company' ? 'companies' : 'groups'][] = (int)$r['audience_id'];
        }
        return $out;
    }

    /** The People groups a story can be aimed at (People -> Groups), for the editor. */
    public static function groupChoices(PDO $conn): array
    {
        try {
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['display_name'], 'members' => (int)$r['n']],
                $conn->query("SELECT g.id, g.display_name, (SELECT COUNT(*) FROM directory_group_members m WHERE m.group_id = g.id) AS n
                              FROM directory_groups g WHERE g.is_active = 1 ORDER BY g.display_name")->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {
            return [];   // directory sync never set up
        }
    }

    /** The companies this analyst may aim a story at (all of them for an all-company analyst). */
    public static function companyChoices(PDO $conn, int|ActorContext $analystId): array
    {
        if (!isMultiTenant($conn)) return [];
        $scope = self::aimScope($conn, $analystId);
        return array_values(array_filter(array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name']], getAllTenants($conn, true)),
            fn($t) => $scope === null || in_array($t['id'], $scope, true)));
    }

    /**
     * The list for the News screen. Filters: state (draft|scheduled|live|expired|withdrawn),
     * topic_id, q (title / summary). Each row carries its state, read and confirm counts.
     */
    public static function listFor(PDO $conn, int|ActorContext $analystId, array $f = [], int $limit = 500): array
    {
        [$w, $p] = self::analystScopeSql($conn, $analystId);
        $where = [$w];
        if (!empty($f['topic_id'])) { $where[] = 's.topic_id = ?'; $p[] = (int)$f['topic_id']; }
        if (($q = trim((string)($f['q'] ?? ''))) !== '') { $where[] = '(s.title LIKE ? OR s.summary LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
        $st = $conn->prepare("SELECT s.*, t.name AS topic_name, t.colour AS topic_colour,
                    (SELECT COUNT(*) FROM news_reads r WHERE r.story_id = s.id) AS read_count,   -- TRAP: never the alias reads - READS is a reserved word in MySQL
                    (SELECT COUNT(*) FROM news_reads r WHERE r.story_id = s.id AND r.confirmed_datetime IS NOT NULL) AS confirmed,
                    (SELECT COUNT(*) FROM news_audiences x WHERE x.story_id = s.id AND x.audience_type = 'company') AS company_count,
                    (SELECT COUNT(*) FROM news_audiences x WHERE x.story_id = s.id AND x.audience_type = 'group') AS group_count,
                    COALESCE(a.full_name, '') AS author
             FROM news_stories s
             LEFT JOIN news_topics t ON t.id = s.topic_id
             LEFT JOIN analysts a ON a.id = s.created_by
             WHERE " . implode(' AND ', $where) . "
             ORDER BY s.is_pinned DESC, COALESCE(s.publish_at, s.published_datetime, s.created_datetime) DESC, s.id DESC
             LIMIT " . max(1, min(1000, $limit)));
        $st->execute($p);
        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $state = self::state($r, $now);
            if (!empty($f['state']) && $f['state'] !== $state) continue;
            $rows[] = self::summaryOut($r, $state);
        }
        return $rows;
    }

    private static function summaryOut(array $r, string $state): array
    {
        return ['id' => (int)$r['id'], 'title' => $r['title'], 'summary' => $r['summary'], 'state' => $state,
                'topic' => $r['topic_id'] ? ['id' => (int)$r['topic_id'], 'name' => $r['topic_name'] ?? null, 'colour' => $r['topic_colour'] ?? null] : null,
                'is_pinned' => (bool)$r['is_pinned'], 'is_everyone' => (bool)$r['is_everyone'],
                'confirm_required' => (bool)$r['confirm_required'], 'confirm_by' => $r['confirm_by'],
                'publish_at_utc' => $r['publish_at'], 'expire_at_utc' => $r['expire_at'], 'published_utc' => $r['published_datetime'],
                'created_utc' => $r['created_datetime'], 'updated_utc' => $r['updated_datetime'], 'author' => $r['author'] ?? '',
                'reads' => (int)($r['read_count'] ?? 0), 'confirmed' => (int)($r['confirmed'] ?? 0), 'is_demo' => (bool)($r['is_demo'] ?? false),
                'company_count' => (int)($r['company_count'] ?? 0), 'group_count' => (int)($r['group_count'] ?? 0)];
    }

    /** One story with its blocks, audience, counts and what this analyst may do with it. */
    public static function get(PDO $conn, int|ActorContext $analystId, int $id): array
    {
        $r = self::row($conn, $analystId, $id);
        $topic = null;
        if ($r['topic_id']) {
            $st = $conn->prepare("SELECT id, name, colour FROM news_topics WHERE id = ?");
            $st->execute([(int)$r['topic_id']]);
            if ($t = $st->fetch(PDO::FETCH_ASSOC)) $topic = ['id' => (int)$t['id'], 'name' => $t['name'], 'colour' => $t['colour']];
        }
        $r['topic_name'] = $topic['name'] ?? null; $r['topic_colour'] = $topic['colour'] ?? null;
        $c = $conn->prepare("SELECT COUNT(*) AS read_count, SUM(confirmed_datetime IS NOT NULL) AS confirmed FROM news_reads WHERE story_id = ?");
        $c->execute([$id]);
        $counts = $c->fetch(PDO::FETCH_ASSOC);
        $r['read_count'] = (int)$counts['read_count']; $r['confirmed'] = (int)$counts['confirmed'];
        $aud = self::audiences($conn, $id);
        $r['company_count'] = count($aud['companies']); $r['group_count'] = count($aud['groups']);   // as listFor() counts them
        $out = self::summaryOut($r, self::state($r));
        $out['blocks'] = self::blocks($conn, $id);
        $out['audience'] = $aud;
        $out['audience_size'] = self::audienceSize($conn, $id);
        $out['template_id'] = $r['template_id'] ? (int)$r['template_id'] : null;
        $out['can_edit'] = self::canEdit($conn, $analystId, $r);
        $out['can_publish'] = self::canPublish($conn, $analystId) && $out['can_edit'];
        return $out;
    }

    public static function blocks(PDO $conn, int $storyId): array
    {
        $st = $conn->prepare("SELECT block_type, content FROM news_blocks WHERE story_id = ? ORDER BY display_order, id");
        $st->execute([$storyId]);
        return array_map(fn($b) => ['type' => $b['block_type'], 'content' => json_decode($b['content'], true) ?: []], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Create or update a story. Input: title, summary, topic_id, blocks, is_everyone,
     * companies [ids], groups [ids], is_pinned, confirm_required, confirm_by (YYYY-MM-DD),
     * publish_at_utc, expire_at_utc (YYYY-MM-DD HH:MM[:SS], UTC), template_id (create only).
     * Keeps the status: a draft stays a draft, a live story stays live (so changing a live
     * story needs Publish - canEdit()).
     */
    public static function save(PDO $conn, ActorContext $ctx, array $in): int
    {
        $id = (int)($in['id'] ?? 0);
        $aid = $ctx->actorId;
        if (!self::canWrite($conn, $ctx)) throw new ServiceError('forbidden', 'forbidden', 'You do not have permission to write news stories.');
        $row = $id > 0 ? self::row($conn, $ctx, $id) : null;
        if ($row && !self::canEdit($conn, $ctx, $row)) throw new ServiceError('forbidden', 'forbidden', 'Only someone allowed to publish news can change a published story.');

        $title = trim((string)($in['title'] ?? ($row['title'] ?? '')));
        if ($title === '') throw new ServiceError('validation', 'missing_field', 'Give the story a title.');
        if (mb_strlen($title) > 200) throw new ServiceError('validation', 'invalid_field', 'A title can be at most 200 characters.');
        $summary = mb_substr(trim((string)($in['summary'] ?? ($row['summary'] ?? ''))), 0, 500);
        $topic = array_key_exists('topic_id', $in) ? ((int)$in['topic_id'] ?: null) : ($row ? ($row['topic_id'] ? (int)$row['topic_id'] : null) : null);
        if ($topic && !$conn->query("SELECT 1 FROM news_topics WHERE id = " . (int)$topic)->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That topic does not exist.');

        $aud = $row ? self::audiences($conn, $id) : ['companies' => [], 'groups' => []];
        $everyone = array_key_exists('is_everyone', $in) ? (bool)$in['is_everyone'] : ($row ? (bool)$row['is_everyone'] : self::aimScope($conn, $ctx) === null);
        $companies = array_key_exists('companies', $in) ? array_values(array_unique(array_map('intval', (array)$in['companies']))) : $aud['companies'];
        $groups = array_key_exists('groups', $in) ? array_values(array_unique(array_map('intval', (array)$in['groups']))) : $aud['groups'];
        if ($everyone) { $companies = []; $groups = []; }
        if (!isMultiTenant($conn)) $companies = [];
        if (!$everyone && !$companies && !$groups) throw new ServiceError('validation', 'missing_field', 'Choose who the story is for: everyone, or at least one company or group.');
        if (!self::canAim($conn, $ctx, $everyone, $companies)) {
            throw new ServiceError('forbidden', 'forbidden', 'You can only aim a story at the companies you look after - choose at least one of them.');
        }
        foreach ($companies as $cid) if (!getTenantById($conn, $cid)) throw new ServiceError('validation', 'invalid_field', 'One of the companies does not exist.');
        if ($groups) {
            $known = array_column(self::groupChoices($conn), 'id');
            if (array_diff($groups, $known)) throw new ServiceError('validation', 'invalid_field', 'One of the groups does not exist.');
        }

        $blocks = array_key_exists('blocks', $in) ? self::cleanBlocks($in['blocks']) : null;
        $pinned = array_key_exists('is_pinned', $in) ? (int)(bool)$in['is_pinned'] : (int)($row['is_pinned'] ?? 0);
        $confirm = array_key_exists('confirm_required', $in) ? (int)(bool)$in['confirm_required'] : (int)($row['confirm_required'] ?? 0);
        $confirmBy = array_key_exists('confirm_by', $in) ? self::date($in['confirm_by'], 'confirm_by') : ($row['confirm_by'] ?? null);
        if (!$confirm) $confirmBy = null;
        $publishAt = array_key_exists('publish_at_utc', $in) ? self::utc($in['publish_at_utc'], 'publish_at_utc') : ($row['publish_at'] ?? null);
        $expireAt = array_key_exists('expire_at_utc', $in) ? self::utc($in['expire_at_utc'], 'expire_at_utc') : ($row['expire_at'] ?? null);
        if ($publishAt && $expireAt && $expireAt <= $publishAt) throw new ServiceError('validation', 'invalid_field', 'A story must come down after it goes up.');

        $conn->beginTransaction();
        try {
            if ($row) {
                $conn->prepare("UPDATE news_stories SET title = ?, summary = ?, topic_id = ?, is_everyone = ?, is_pinned = ?, confirm_required = ?, confirm_by = ?,
                                publish_at = ?, expire_at = ?, updated_by = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
                     ->execute([$title, $summary ?: null, $topic, (int)$everyone, $pinned, $confirm, $confirmBy, $publishAt, $expireAt, $aid, $id]);
            } else {
                $tpl = (int)($in['template_id'] ?? 0) ?: null;
                $conn->prepare("INSERT INTO news_stories (title, summary, topic_id, status, is_everyone, is_pinned, confirm_required, confirm_by, publish_at, expire_at, template_id, created_by, created_datetime)
                                VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
                     ->execute([$title, $summary ?: null, $topic, (int)$everyone, $pinned, $confirm, $confirmBy, $publishAt, $expireAt, $tpl, $aid]);
                $id = (int)$conn->lastInsertId();
                if ($blocks === null) $blocks = [];
            }
            $conn->prepare("DELETE FROM news_audiences WHERE story_id = ?")->execute([$id]);
            $ins = $conn->prepare("INSERT INTO news_audiences (story_id, audience_type, audience_id) VALUES (?, ?, ?)");
            foreach ($companies as $cid) $ins->execute([$id, 'company', $cid]);
            foreach ($groups as $gid) $ins->execute([$id, 'group', $gid]);
            if ($blocks !== null) {
                // TRAP: a picture must belong to THIS story. An id typed into the JSON must never
                // pull in another story's picture - which might be one its reader may not see.
                $imgs = self::imageIds($blocks);
                if ($imgs) {
                    $q = $conn->prepare("SELECT id FROM news_images WHERE story_id = ? AND id IN (" . implode(',', array_fill(0, count($imgs), '?')) . ")");
                    $q->execute(array_merge([$id], $imgs));
                    if (count($q->fetchAll(PDO::FETCH_COLUMN)) !== count($imgs)) throw new ServiceError('validation', 'invalid_field', 'A picture in the story does not belong to it.');
                }
                $conn->prepare("DELETE FROM news_blocks WHERE story_id = ?")->execute([$id]);
                $b = $conn->prepare("INSERT INTO news_blocks (story_id, block_type, display_order, content) VALUES (?, ?, ?, ?)");
                foreach ($blocks as $n => $blk) $b->execute([$id, $blk['type'], $n + 1, json_encode($blk['content'], JSON_UNESCAPED_UNICODE)]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Publish now, or at publish_at_utc if that is in the future (a scheduled story).
     * Needs Publish, a title and at least one block. If no expiry was chosen, the default
     * from Settings applies (never, unless changed), or the day after the event for a story
     * from a template that comes down after its event.
     */
    public static function publish(PDO $conn, ActorContext $ctx, int $id): array
    {
        $aid = $ctx->actorId;
        if (!self::canPublish($conn, $ctx)) throw new ServiceError('forbidden', 'forbidden', 'You do not have permission to publish news.');
        $row = self::row($conn, $ctx, $id);
        if (!self::canEdit($conn, $ctx, $row)) throw new ServiceError('forbidden', 'forbidden', 'You can only publish stories aimed at the companies you look after.');
        $blocks = self::blocks($conn, $id);
        if (!$blocks) throw new ServiceError('validation', 'missing_field', 'Add at least one block before publishing.');
        $expire = $row['expire_at'];
        if (!$expire && $row['template_id']) {
            try { $tpl = self::template($conn, (int)$row['template_id']); } catch (ServiceError $e) { $tpl = null; }
            if ($tpl && $tpl['options']['expire'] === 'event') {
                foreach ($blocks as $b) if ($b['type'] === 'event' && !empty($b['content']['date'])) { $expire = $b['content']['date'] . ' 23:59:59'; break; }
            }
        }
        if (!$expire && ($days = self::settings($conn)['default_expire_days']) > 0) {
            $from = $row['publish_at'] && $row['publish_at'] > gmdate('Y-m-d H:i:s') ? strtotime($row['publish_at'] . ' UTC') : time();
            $expire = gmdate('Y-m-d H:i:s', $from + $days * 86400);
        }
        $conn->prepare("UPDATE news_stories SET status = 'published', expire_at = ?, published_by = ?, published_datetime = UTC_TIMESTAMP(),
                        updated_by = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$expire, $aid, $aid, $id]);
        $story = self::get($conn, $ctx, $id);
        self::fireWorkflow($conn, $ctx, 'news_story.published', $story);
        self::tellWriter($conn, $ctx, (int)$row['created_by'], 'news_story.published', $story);
        return $story;
    }

    /** Take a published story down (it can be published again). Needs Publish. */
    public static function withdraw(PDO $conn, ActorContext $ctx, int $id): void
    {
        $aid = $ctx->actorId;
        if (!self::canPublish($conn, $ctx)) throw new ServiceError('forbidden', 'forbidden', 'You do not have permission to withdraw news.');
        $row = self::row($conn, $ctx, $id);
        if (!self::canEdit($conn, $ctx, $row)) throw new ServiceError('forbidden', 'forbidden', 'You can only withdraw stories aimed at the companies you look after.');
        if ($row['status'] !== 'published') throw new ServiceError('conflict', 'conflict', 'Only a published story can be withdrawn.');
        $conn->prepare("UPDATE news_stories SET status = 'withdrawn', updated_by = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$aid, $id]);
        $story = self::get($conn, $ctx, $id);
        self::fireWorkflow($conn, $ctx, 'news_story.withdrawn', $story);
        self::tellWriter($conn, $ctx, (int)$row['created_by'], 'news_story.withdrawn', $story);
    }

    /**
     * Tell the story's writer it was published or withdrawn by someone else (the bell, and email
     * if they chose it). Never to whoever did it, and never undoes the publish.
     */
    private static function tellWriter(PDO $conn, ActorContext $ctx, int $writer, string $type, array $s): void
    {
        if ($writer <= 0 || $writer === $ctx->actorId) return;
        try {
            require_once __DIR__ . '/notifications.php';
            if (!NotificationsService::typeEnabled($conn, $writer, $type)) return;
            NotificationsService::notify($conn, ['analyst_id' => $writer, 'event_type' => $type, 'entity_type' => 'news_story',
                'entity_id' => (int)$s['id'], 'title' => $s['title'],
                'actor_id' => $ctx->actorId ?: null, 'actor_name' => $ctx->actorName ?: null]);
        } catch (Throwable $e) {
            error_log('news notice: ' . $e->getMessage());   // a notice never undoes the publish
        }
    }

    /**
     * Workflows: "A news story is published" / "...withdrawn", with the story as it is after the
     * change. Never throws - a workflow problem must not undo the publish (it is logged, and a
     * failed run shows on Watchtower as every run does). The payload names companies and groups
     * by name, so a workflow can say who it is for without a lookup.
     */
    private static function fireWorkflow(PDO $conn, ActorContext $ctx, string $event, array $s): void
    {
        try {
            $names = function (string $sql, array $ids) use ($conn): array {
                if (!$ids) return [];
                $st = $conn->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
                $st->execute($ids);
                return $st->fetchAll(PDO::FETCH_COLUMN);
            };
            $payload = ['news_story' => [
                'id' => $s['id'], 'title' => $s['title'], 'summary' => $s['summary'], 'state' => $s['state'],
                'topic' => $s['topic']['name'] ?? null, 'is_everyone' => $s['is_everyone'],
                'companies' => $names("SELECT name FROM tenants WHERE id IN (%s) ORDER BY name", $s['audience']['companies']),
                'groups' => $names("SELECT display_name FROM directory_groups WHERE id IN (%s) ORDER BY display_name", $s['audience']['groups']),
                'audience_size' => $s['audience_size'], 'is_pinned' => $s['is_pinned'],
                'confirm_required' => $s['confirm_required'], 'confirm_by' => $s['confirm_by'],
                'publish_at' => $s['publish_at_utc'], 'expire_at' => $s['expire_at_utc'],
                'by' => ['id' => $ctx->actorId, 'name' => $ctx->actorName !== '' ? $ctx->actorName : null],
                'url' => 'news/edit.php?id=' . $s['id'], 'portal_url' => 'self-service/news.php?id=' . $s['id'],
            ]];
            require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
            WorkflowEngine::dispatch($event, $payload);
        } catch (Throwable $e) {
            error_log('news workflow ' . $event . ' #' . (int)($s['id'] ?? 0) . ': ' . $e->getMessage());
        }
    }

    /**
     * Delete a draft or withdrawn story, with its pictures. A published one must be withdrawn
     * first, so a live story never vanishes by accident.
     */
    public static function delete(PDO $conn, ActorContext $ctx, int $id): void
    {
        $aid = $ctx->actorId;
        $row = self::row($conn, $ctx, $id);
        if (!self::canEdit($conn, $ctx, $row)) throw new ServiceError('forbidden', 'forbidden', 'You do not have permission to delete this story.');
        if ($row['status'] === 'published') throw new ServiceError('conflict', 'conflict', 'Withdraw the story before deleting it.');
        $imgs = $conn->prepare("SELECT stored_name FROM news_images WHERE story_id = ?");
        $imgs->execute([$id]);
        $files = $imgs->fetchAll(PDO::FETCH_COLUMN);
        $conn->prepare("DELETE FROM news_images WHERE story_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM news_stories WHERE id = ?")->execute([$id]);   // blocks, audiences, reads cascade
        require_once __DIR__ . '/../file_stores.php';
        foreach ($files as $f) { $p = fileStorePath('news-images', $id . '/' . basename($f)); if (is_file($p)) @unlink($p); }
    }

    private static function date($v, string $field): ?string
    {
        if ($v === null || $v === '') return null;
        $v = substr(trim((string)$v), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) throw new ServiceError('validation', 'invalid_field', "'$field' must be a date, YYYY-MM-DD.");
        return $v;
    }

    /** A UTC date and time: YYYY-MM-DD HH:MM[:SS] or ISO 8601 with Z / an offset (converted). */
    private static function utc($v, string $field): ?string
    {
        if ($v === null || $v === '') return null;
        $v = trim((string)$v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+\-]\d{2}:?\d{2})?$/i', $v)) {
            throw new ServiceError('validation', 'invalid_field', "'$field' must be a UTC date and time, YYYY-MM-DDTHH:MM:SSZ.");
        }
        $hasZone = (bool)preg_match('/(Z|[+\-]\d{2}:?\d{2})$/i', $v);
        $ts = strtotime($hasZone ? $v : $v . ' UTC');
        if ($ts === false) throw new ServiceError('validation', 'invalid_field', "'$field' is not a date and time.");
        return gmdate('Y-m-d H:i:s', $ts);
    }

    // ---- who has read it -----------------------------------------------------------

    /**
     * The SQL that is true when portal person u may see story s - the ONE rule, used by the
     * portal, the counts and the "not yet confirmed" list. $defaultTenant is the Default
     * company's id (a person with no company is the Default company's).
     */
    public static function audienceSql(string $s = 's', string $u = 'u', int $defaultTenant = 1): string
    {
        return "($s.is_everyone = 1 OR ("
             . "(NOT EXISTS (SELECT 1 FROM news_audiences ac WHERE ac.story_id = $s.id AND ac.audience_type = 'company')"
             . "  OR EXISTS (SELECT 1 FROM news_audiences ac WHERE ac.story_id = $s.id AND ac.audience_type = 'company' AND ac.audience_id = COALESCE($u.tenant_id, $defaultTenant)))"
             . " AND (NOT EXISTS (SELECT 1 FROM news_audiences ag WHERE ag.story_id = $s.id AND ag.audience_type = 'group')"
             . "  OR EXISTS (SELECT 1 FROM news_audiences ag JOIN directory_group_members gm ON gm.group_id = ag.audience_id"
             . "             WHERE ag.story_id = $s.id AND ag.audience_type = 'group' AND gm.user_id = $u.id))"
             . "))";
    }

    /** The people a story is for who could sign in to the portal (active portal people). */
    private static function peopleSql(): string
    {
        return "u.is_active = 1";
    }

    public static function audienceSize(PDO $conn, int $storyId): int
    {
        $st = $conn->prepare("SELECT COUNT(*) FROM users u JOIN news_stories s ON s.id = ? WHERE " . self::peopleSql() . " AND " . self::audienceSql('s', 'u', getDefaultTenantId($conn)));
        $st->execute([$storyId]);
        return (int)$st->fetchColumn();
    }

    /**
     * Who has read it, who has confirmed, and (for a story that asks) who has not yet - at
     * most $limit names each, with the full counts.
     */
    public static function readers(PDO $conn, int|ActorContext $analystId, int $id, int $limit = 200): array
    {
        $row = self::row($conn, $analystId, $id);
        $lim = max(1, min(1000, $limit));
        $st = $conn->prepare("SELECT r.user_id, COALESCE(NULLIF(TRIM(u.display_name), ''), u.email) AS name,
                                     u.email, r.read_datetime, r.confirmed_datetime
                              FROM news_reads r JOIN users u ON u.id = r.user_id WHERE r.story_id = ? ORDER BY r.read_datetime DESC LIMIT $lim");
        $st->execute([$id]);
        $read = array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => $r['name'], 'email' => $r['email'],
            'read_utc' => $r['read_datetime'], 'confirmed_utc' => $r['confirmed_datetime']], $st->fetchAll(PDO::FETCH_ASSOC));
        $waiting = [];
        $waitingCount = 0;
        if ($row['confirm_required']) {
            $where = "FROM users u JOIN news_stories s ON s.id = ? WHERE " . self::peopleSql() . " AND " . self::audienceSql('s', 'u', getDefaultTenantId($conn))
                   . " AND NOT EXISTS (SELECT 1 FROM news_reads r WHERE r.story_id = s.id AND r.user_id = u.id AND r.confirmed_datetime IS NOT NULL)";
            $c = $conn->prepare("SELECT COUNT(*) $where");
            $c->execute([$id]);
            $waitingCount = (int)$c->fetchColumn();
            $w = $conn->prepare("SELECT u.id, COALESCE(NULLIF(TRIM(u.display_name), ''), u.email) AS name, u.email $where ORDER BY name LIMIT $lim");
            $w->execute([$id]);
            $waiting = array_map(fn($r) => ['user_id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email']], $w->fetchAll(PDO::FETCH_ASSOC));
        }
        $counts = $conn->prepare("SELECT COUNT(*) AS read_count, SUM(confirmed_datetime IS NOT NULL) AS confirmed FROM news_reads WHERE story_id = ?");
        $counts->execute([$id]);
        $n = $counts->fetch(PDO::FETCH_ASSOC);
        return ['reads' => (int)$n['read_count'], 'confirmed' => (int)$n['confirmed'], 'audience' => self::audienceSize($conn, $id),
                'read' => $read, 'waiting' => $waiting, 'waiting_count' => $waitingCount, 'confirm_required' => (bool)$row['confirm_required']];
    }

    // ---- stories: the portal side --------------------------------------------------------

    /**
     * The live stories this portal person may see: pinned first, then newest. Filters:
     * topic_id, limit. Each with read / confirmed flags for this person.
     */
    public static function forUser(PDO $conn, int $userId, array $f = []): array
    {
        if ($userId <= 0 || !self::ready($conn)) return [];
        $p = [$userId, $userId];
        $where = self::liveSql('s') . ' AND ' . self::audienceSql('s', 'u', getDefaultTenantId($conn));
        if (!empty($f['topic_id'])) { $where .= ' AND s.topic_id = ?'; $p[] = (int)$f['topic_id']; }
        $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
        $st = $conn->prepare("SELECT s.id, s.title, s.summary, s.is_pinned, s.confirm_required, s.confirm_by, s.topic_id,
                    COALESCE(s.publish_at, s.published_datetime) AS live_from, t.name AS topic_name, t.colour AS topic_colour,
                    r.read_datetime, r.confirmed_datetime
             FROM news_stories s
             JOIN users u ON u.id = ?
             LEFT JOIN news_topics t ON t.id = s.topic_id
             LEFT JOIN news_reads r ON r.story_id = s.id AND r.user_id = ?
             WHERE $where
             ORDER BY s.is_pinned DESC, live_from DESC, s.id DESC LIMIT $limit");
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $heroes = self::heroImages($conn, array_map(fn($r) => (int)$r['id'], $rows));
        $palettes = $heroes['palettes'] ?? [];
        unset($heroes['palettes']);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'summary' => $r['summary'],
            'is_pinned' => (bool)$r['is_pinned'], 'live_from_utc' => $r['live_from'],
            'topic' => $r['topic_id'] ? ['id' => (int)$r['topic_id'], 'name' => $r['topic_name'], 'colour' => $r['topic_colour']] : null,
            'image_id' => $heroes[(int)$r['id']] ?? null, 'palette' => $palettes[(int)$r['id']] ?? 'portal',
            'is_read' => $r['read_datetime'] !== null, 'confirm_required' => (bool)$r['confirm_required'], 'confirm_by' => $r['confirm_by'],
            'is_confirmed' => $r['confirmed_datetime'] !== null], $rows);
    }

    /** story id => the headline picture id, for the lists (and 'palettes' => story id => palette). */
    private static function heroImages(PDO $conn, array $ids): array
    {
        if (!$ids) return [];
        $pal = [];
        $st = $conn->prepare("SELECT story_id, content FROM news_blocks WHERE block_type = 'headline' AND story_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $c = json_decode($b['content'], true) ?: [];
            if (!isset($pal[(int)$b['story_id']])) $pal[(int)$b['story_id']] = in_array($c['palette'] ?? '', self::PALETTES, true) ? $c['palette'] : 'portal';
            if (!empty($c['image_id']) && ($c['style'] ?? '') === 'image' && !isset($out[(int)$b['story_id']])) $out[(int)$b['story_id']] = (int)$c['image_id'];
        }
        $out['palettes'] = $pal;
        return $out;
    }

    /** Can this portal person see this story now? */
    public static function userCanSee(PDO $conn, int $userId, int $id): bool
    {
        if ($userId <= 0 || !self::ready($conn)) return false;
        $st = $conn->prepare("SELECT 1 FROM news_stories s JOIN users u ON u.id = ? WHERE s.id = ? AND " . self::liveSql('s') . " AND " . self::audienceSql('s', 'u', getDefaultTenantId($conn)));
        $st->execute([$userId, $id]);
        return (bool)$st->fetchColumn();
    }

    /** One story for a portal person, or null - opening it records the read. */
    public static function storyForUser(PDO $conn, int $userId, int $id, bool $markRead = true): ?array
    {
        if (!self::userCanSee($conn, $userId, $id)) return null;
        $st = $conn->prepare("SELECT s.*, t.name AS topic_name, t.colour AS topic_colour FROM news_stories s LEFT JOIN news_topics t ON t.id = s.topic_id WHERE s.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($markRead) {
            $conn->prepare("INSERT IGNORE INTO news_reads (story_id, user_id, read_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$id, $userId]);
        }
        $rd = $conn->prepare("SELECT read_datetime, confirmed_datetime FROM news_reads WHERE story_id = ? AND user_id = ?");
        $rd->execute([$id, $userId]);
        $read = $rd->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['id' => (int)$r['id'], 'title' => $r['title'], 'summary' => $r['summary'], 'is_pinned' => (bool)$r['is_pinned'],
                'live_from_utc' => $r['publish_at'] ?: $r['published_datetime'],
                'topic' => $r['topic_id'] ? ['id' => (int)$r['topic_id'], 'name' => $r['topic_name'], 'colour' => $r['topic_colour']] : null,
                'blocks' => self::blocks($conn, $id), 'confirm_required' => (bool)$r['confirm_required'], 'confirm_by' => $r['confirm_by'],
                'is_confirmed' => !empty($read['confirmed_datetime']), 'confirmed_utc' => $read['confirmed_datetime'] ?? null];
    }

    /** "I've read this". Only on a story that asks for it and the person may see. */
    public static function confirm(PDO $conn, int $userId, int $id): string
    {
        if (!self::userCanSee($conn, $userId, $id)) throw new ServiceError('not_found', 'not_found', 'Story not found.');
        $st = $conn->prepare("SELECT confirm_required FROM news_stories WHERE id = ?");
        $st->execute([$id]);
        if (!(int)$st->fetchColumn()) throw new ServiceError('conflict', 'conflict', 'This story does not ask for a confirmation.');
        $conn->prepare("INSERT INTO news_reads (story_id, user_id, read_datetime, confirmed_datetime) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                        ON DUPLICATE KEY UPDATE confirmed_datetime = COALESCE(confirmed_datetime, UTC_TIMESTAMP())")->execute([$id, $userId]);
        $c = $conn->prepare("SELECT confirmed_datetime FROM news_reads WHERE story_id = ? AND user_id = ?");
        $c->execute([$id, $userId]);
        return (string)$c->fetchColumn();
    }

    /** The live stories that ask this person to confirm and they have not - for the person page and the portal. */
    public static function unconfirmedForUser(PDO $conn, int $userId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare("SELECT s.id, s.title, s.confirm_by FROM news_stories s JOIN users u ON u.id = ?
                              WHERE s.confirm_required = 1 AND " . self::liveSql('s') . " AND " . self::audienceSql('s', 'u', getDefaultTenantId($conn)) . "
                                AND NOT EXISTS (SELECT 1 FROM news_reads r WHERE r.story_id = s.id AND r.user_id = u.id AND r.confirmed_datetime IS NOT NULL)
                              ORDER BY s.confirm_by IS NULL, s.confirm_by, s.id");
        $st->execute([$userId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'confirm_by' => $r['confirm_by'],
            'overdue' => $r['confirm_by'] !== null && $r['confirm_by'] < gmdate('Y-m-d')], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The person page: the live stories that ask THIS person to confirm they have read them -
     * only stories the analyst may see - with when each is due and whether they have. Waiting
     * first (overdue first among them), then the confirmed ones. Returns rows, total, open.
     */
    public static function confirmationsForPerson(PDO $conn, int $analystId, int $userId, int $limit = 25): array
    {
        [$w, $p] = self::readerSql($conn, $analystId, 's');
        $st = $conn->prepare("SELECT s.id, s.title, s.confirm_by, r.read_datetime, r.confirmed_datetime
                                FROM news_stories s JOIN users u ON u.id = ?
                           LEFT JOIN news_reads r ON r.story_id = s.id AND r.user_id = u.id
                               WHERE s.confirm_required = 1 AND " . self::liveSql('s') . " AND " . self::audienceSql('s', 'u', getDefaultTenantId($conn)) . "$w
                            ORDER BY r.confirmed_datetime IS NOT NULL, s.confirm_by IS NULL, s.confirm_by, s.id DESC");
        $st->execute(array_merge([$userId], $p));
        $today = gmdate('Y-m-d');
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'confirm_by' => $r['confirm_by'],
            'read_utc' => $r['read_datetime'], 'confirmed_utc' => $r['confirmed_datetime'],
            'state' => $r['confirmed_datetime'] ? 'confirmed' : ($r['confirm_by'] && $r['confirm_by'] < $today ? 'overdue' : 'waiting')],
            $st->fetchAll(PDO::FETCH_ASSOC));
        return ['rows' => array_slice($rows, 0, max(1, $limit)), 'total' => count($rows),
                'open' => count(array_filter($rows, fn($r) => $r['state'] !== 'confirmed'))];
    }

    // ---- the dashboard ---------------------------------------------------------------

    public static function dashboard(PDO $conn, int|ActorContext $analystId): array
    {
        $rows = self::listFor($conn, $analystId, [], 1000);
        $n = ['live' => 0, 'scheduled' => 0, 'draft' => 0, 'expired' => 0, 'withdrawn' => 0];
        foreach ($rows as $r) $n[$r['state']]++;
        $confirm = array_values(array_filter($rows, fn($r) => $r['state'] === 'live' && $r['confirm_required']));
        $outstanding = 0;
        $overdue = 0;
        foreach ($confirm as &$r) {
            $r['audience'] = self::audienceSize($conn, $r['id']);
            $r['waiting'] = max(0, $r['audience'] - $r['confirmed']);
            $outstanding += $r['waiting'];
            if ($r['waiting'] > 0 && $r['confirm_by'] && $r['confirm_by'] < gmdate('Y-m-d')) $overdue++;
        }
        unset($r);
        $week = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        $recent = array_values(array_filter($rows, fn($r) => in_array($r['state'], ['live', 'scheduled'], true)));
        $reads7 = 0;
        try {
            [$w, $p] = self::analystScopeSql($conn, $analystId);
            $st = $conn->prepare("SELECT COUNT(*) FROM news_reads r JOIN news_stories s ON s.id = r.story_id WHERE r.read_datetime >= ? AND $w");
            $st->execute(array_merge([$week], $p));
            $reads7 = (int)$st->fetchColumn();
        } catch (Throwable $e) { /* counts only */ }
        return ['counts' => $n + ['confirmations_outstanding' => $outstanding, 'confirmations_overdue' => $overdue, 'reads_7_days' => $reads7],
                'confirm' => array_slice($confirm, 0, 20), 'recent' => array_slice($recent, 0, 10)];
    }

    /**
     * Watchtower's News card: the live stories past their confirm-by date with people still to
     * confirm, how many confirmations are outstanding, and what is live, scheduled and in draft -
     * the Dashboard's own counts, so the two never disagree.
     */
    public static function watchtowerSummary(PDO $conn, int $analystId): array
    {
        $c = self::dashboard($conn, $analystId)['counts'];
        return ['allowed' => true, 'overdue' => $c['confirmations_overdue'], 'outstanding' => $c['confirmations_outstanding'],
                'live' => $c['live'], 'scheduled' => $c['scheduled'], 'draft' => $c['draft']];
    }

    // ---- pictures ---------------------------------------------------------------------

    /**
     * Store an uploaded picture on a story (the editor saves a new story first). Needs the
     * right to change the story. Pictures only, never SVG (it can carry script), at most 5 MB.
     */
    public static function storeImage(PDO $conn, ActorContext $ctx, int $storyId, array $file): array
    {
        require_once __DIR__ . '/../uploads.php';
        require_once __DIR__ . '/../file_stores.php';
        $row = self::row($conn, $ctx, $storyId);
        if (!self::canEdit($conn, $ctx, $row)) throw new ServiceError('forbidden', 'forbidden', 'You cannot change this story.');
        $n = $conn->prepare("SELECT COUNT(*) FROM news_images WHERE story_id = ?");
        $n->execute([$storyId]);
        if ((int)$n->fetchColumn() >= 60) throw new ServiceError('validation', 'invalid_field', 'This story has as many pictures as it can hold.');
        $types = array_intersect_key(UPLOAD_TYPES_IMAGE, array_flip(['png', 'jpg', 'jpeg', 'gif', 'webp']));
        try {
            $stored = uploadStoreFile($file, fileStorePath('news-images', (string)$storyId), $types, 5 * 1024 * 1024);
        } catch (Exception $e) {
            throw new ServiceError('validation', 'invalid_file', $e->getMessage());
        }
        $mime = uploadDetectMime(fileStorePath('news-images', $storyId . '/' . $stored['stored_name'])) ?: 'application/octet-stream';
        $conn->prepare("INSERT INTO news_images (story_id, stored_name, original_name, mime, size_bytes, uploaded_by, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$storyId, $stored['stored_name'], $stored['original_name'], $mime, (int)$stored['size'], $ctx->actorId]);
        return ['id' => (int)$conn->lastInsertId(), 'name' => $stored['original_name']];
    }

    /** The picture's file and type, or null - for a reader already allowed to see its story. */
    public static function imageFile(PDO $conn, int $imageId): ?array
    {
        require_once __DIR__ . '/../file_stores.php';
        $st = $conn->prepare("SELECT story_id, stored_name, mime FROM news_images WHERE id = ?");
        $st->execute([$imageId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !$r['story_id']) return null;
        $path = fileStorePath('news-images', (int)$r['story_id'] . '/' . basename($r['stored_name']));
        if (!is_file($path) || strpos((string)$r['mime'], 'image/') !== 0 || $r['mime'] === 'image/svg+xml') return null;
        return ['story_id' => (int)$r['story_id'], 'path' => $path, 'mime' => $r['mime']];
    }

    // ---- search, preview -------------------------------------------------------------

    /** Global Search / the command palette: stories whose title or summary match. */
    public static function search(PDO $conn, int|ActorContext $analystId, string $q, int $limit = 10): array
    {
        if (!self::ready($conn) || trim($q) === '') return [];
        return array_slice(self::listFor($conn, $analystId, ['q' => $q], $limit), 0, $limit);
    }

    /** People names for the people spotlight block (portal people, active). */
    public static function personChoices(PDO $conn, string $q, int $limit = 10): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $st = $conn->prepare("SELECT id, COALESCE(NULLIF(TRIM(display_name), ''), email) AS name, job_title
                              FROM users WHERE is_active = 1 AND (display_name LIKE ? OR email LIKE ?)
                              ORDER BY name LIMIT " . max(1, min(25, $limit)));
        $like = "%$q%";
        $st->execute([$like, $like]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'job_title' => $r['job_title']], $st->fetchAll(PDO::FETCH_ASSOC));
    }
}
