<?php
/**
 * Projects - settings: the keys, their defaults, the one reader, and the
 * permission rules they drive (3.2.0).
 *
 * Every key lives in `system_settings` and is written only by
 * api/projects/settings.php, which validates it and checks the capability of
 * the tab it belongs to (projects/settings/manifest.php explains why the
 * generic settings writer may not touch these).
 *
 * 🔑 THE DEFAULTS ARE THE BEHAVIOUR PHASE 1 SHIPPED WITH, except one: changing a
 * project defaults to its TEAM (project manager, creator, members, Projects
 * managers) rather than everyone with the module - Ed's call, 2026-10-06, because
 * a project page is somebody's plan and the delete button sat on it.
 */

require_once __DIR__ . '/methodologies.php';
require_once __DIR__ . '/../money.php';   // GH #189

if (!defined('PROJECT_SETTINGS_LOADED')) {
    define('PROJECT_SETTINGS_LOADED', true);

    /** key => [default, validator, tab]. */
    function projectSettingDefinitions(): array
    {
        return [
            // ---- General ----------------------------------------------------
            'project_default_method'   => ['simple',   'method',      'general'],
            // Who may create a project: anyone who can open Projects, or only
            // those holding Manage Projects.
            'project_create_policy'    => ['anyone',   'create',      'general'],
            // Who may change one: everyone who can open Projects, or its team.
            'project_change_policy'    => ['team',     'change',      'general'],
            // What goes on the shared Calendar: nothing, target end dates, or end
            // dates and stage ends (includes/projects/calendar.php).
            'project_calendar'         => ['all',      'calendar',    'general'],
            // How a project announces planned disruption on Service Status (Ed's
            // call, 2026-10-08: a setting, not a decision made for him):
            //   off      no Announce button
            //   now      an ordinary incident straight away, at the level chosen
            //   planned  planned maintenance: shown as upcoming, and it becomes an
            //            incident by itself at its start and resolves at its end
            'project_disruption'       => ['planned',  'disruption',  'general'],
            // 3.3.0. The four priority words, lowest first (empty = the defaults in
            // each viewer's language, as the RAID scales); how the portfolio is
            // sorted until somebody picks another order; and what the burn-up counts.
            'project_priority_labels'  => ['',         'labels4',     'general'],
            'project_portfolio_sort'   => ['target',   'sort',        'general'],
            'project_burnup_measure'   => ['tasks',    'measure',     'general'],
            // Change control (3.3.0) - includes/projects/control.php. When a baseline
            // is taken by itself (never / the project going active / that and each
            // stage starting), who decides change requests (the team / the project
            // manager / Manage Projects only), whether the person who raised one may
            // decide it, and what approving does (a new baseline only, or also move
            // the target finish and add the cost to the budget).
            'project_baseline_auto'    => ['stage',    'baseline',    'general'],
            'project_change_approver'  => ['owner',    'approver',    'general'],
            'project_change_self'      => ['1',        'bool',        'general'],
            'project_change_apply'     => ['plan',     'apply',       'general'],
            // Intake and approval (3.3.0) - includes/projects/intake.php. Which new
            // projects wait for approval before they can start (those proposed on
            // a form / every new one / none), who approves (Manage Projects, or a
            // named analyst as well), and what approving does (leave it proposed
            // for its project manager to start, or start it).
            'project_proposal_approval'    => ['forms',    'proposal',    'general'],
            'project_proposal_approver'    => ['managers', 'approver2',   'general'],
            'project_proposal_approver_id' => ['0',        'analyst',     'general'],
            'project_proposal_on_approve'  => ['proposed', 'onapprove',   'general'],
            // Benefits (3.3.0) - includes/projects/benefits.php. How often a new
            // benefit is reviewed (months; 0 = once, no repeat), and who the review
            // reminder goes to: its owner and the project manager, or its owner
            // only (the project manager when it has none).
            'project_benefit_review_months' => ['3',       'int:0:24',    'general'],
            // Gate checklists (3.3.0) - includes/projects/gatecheck.php. An open
            // item stops a go (block), or the go is recorded with what was still
            // open written into its notes (warn).
            'project_gate_checklist'        => ['block',   'gatecheck',   'general'],
            // The Toolbox on the Overview (3.3.0) - assets/js/projects-toolbox.js: the
            // tools a project is not using yet, to add as it grows. Off for teams
            // who would rather set tools once in the Edit form.
            'project_toolbox'               => ['1',       'bool',        'general'],
            // The AI project assistant's memory (3.3.0) - includes/projects/assistant_chat.php:
            // one private conversation per person per project, or one the project shares.
            'project_assistant_memory'      => ['person',  'memory',      'general'],
            'project_benefit_notify'        => ['both',    'bnotify',     'general'],
            // Contractors (3.3.0) - includes/task_contractors.php. Whether a task's
            // contact at a supplier is emailed when given it, two days before it is
            // due and once it is missed. Off: contractor work is tracked only.
            'project_contractor_email'      => ['off',     'onoff',       'general'],
            // Members-only projects (3.3.0) - includes/projects/visibility.php. Who
            // can see a NEW project: everyone with Projects, or its members only.
            // Each project can be changed on its own form.
            'project_default_visibility'    => ['everyone', 'visibility', 'general'],
            // GH #585: who sees the TASKS of a members-only project. 'tasks' (default,
            // as always): whoever the Tasks module lets see them. 'project': only those
            // who may see the project, plus the task's assignee and collaborators -
            // includes/projects/task_visibility.php.
            'project_task_visibility'       => ['tasks',    'taskvis',    'general'],
            // Reminders (3.3.0) - includes/projects/nudges.php. How often the project
            // manager gets a list of the project's overdue tasks (weekly / daily /
            // off), and after how many days something waiting for a decision - a
            // proposal, a change request, a sign-off, a report draft - nudges the
            // people who decide it, and again every as many days (0 = never).
            'project_overdue_digest'        => ['weekly',  'digest',      'general'],
            'project_nudge_days'            => ['3',       'int:0:30',    'general'],
            // ---- Health -----------------------------------------------------
            // Amber when the target is this close and less than this share is done.
            'project_amber_days'       => ['14',       'int:1:120',   'health'],
            'project_amber_progress'   => ['75',       'int:1:100',   'health'],
            // Red when this share (%) or more of the open work is overdue.
            'project_red_overdue_pct'  => ['25',       'int:1:100',   'health'],
            // Amber when this many linked tickets were raised in the last 7 days -
            // the jump after a go-live. 0 = not used.
            'project_ticket_amber'     => ['5',        'int:0:500',   'health'],
            // Capacity (3.3.0) - includes/projects/capacity.php. The hours a person
            // works in a week, the load (%) that shows amber (over 100% is red), and
            // how many live projects at once is "several".
            'project_capacity_hours'    => ['37.5',     'num:1:80',    'health'],
            'project_capacity_amber'    => ['85',       'int:50:100',  'health'],
            'project_capacity_projects' => ['3',        'int:2:20',    'health'],
            // Which days are working days (ISO 1 = Monday ... 7 = Sunday) - where
            // capacity spreads a task's hours - and whether rota shifts count as time
            // away from projects (some rotas are on-call only).
            'project_capacity_days'     => ['1,2,3,4,5', 'weekdays',   'health'],
            'project_capacity_desk'     => ['1',        'bool',        'health'],
            // What a missed milestone, and a dependency or decision past its date, do
            // to worked-out health: nothing, amber (the default) or red.
            'project_health_milestones' => ['amber',    'effect',      'health'],
            'project_health_raid_late'  => ['amber',    'effect',      'health'],
            // ---- RAID -------------------------------------------------------
            // Five labels each, lowest first, stored as a JSON array. Empty means
            // "the defaults in the viewer's language" - see projectScaleLabels().
            'project_probability_labels' => ['', 'labels5', 'raid'],
            'project_impact_labels'      => ['', 'labels5', 'raid'],
            // ---- Budget (3.2.0) - includes/projects/budget.php ---------------
            // The currency new projects take (each project keeps the one it was
            // given), whether a project may choose another, and how labour is
            // costed: hours only, one rate (with a per-project override), or a
            // rate per analyst. Rates themselves live in project_labour_rates.
            // Unset, it follows the install's default currency (System -> Currencies, GH #189).
            'project_currency'             => [Money::defaultCurrency(), 'currency', 'budget'],
            'project_currency_per_project' => ['0',     'bool',     'budget'],
            'project_labour_mode'          => ['hours', 'labour',   'budget'],
            // 3.3.0 - the forecast. Whether the cost tolerance measures what HAS been
            // spent (the 3.2.0 behaviour) or what the project is now expected to
            // cost; and whether the hours still estimated on open tasks count in the
            // forecast (priced at today's rate).
            'project_cost_basis'           => ['actual', 'basis',   'budget'],
            'project_forecast_labour'      => ['1',     'bool',     'budget'],
            // #282: where a project's spending and time count when neither the line nor
            // the project names an account - an account CODE, because accounts are per
            // company and the same chart is usually in every company (projects/accounts.php).
            'project_default_labour_account' => ['',   'account_code', 'budget'],
            'project_default_other_account'  => ['',   'account_code', 'budget'],
            // #282 slice 3 (Ed, 2026-11-12: a setting, default all): when a task's account
            // split changes, do ALL its hours follow the new split, or only hours logged
            // from then on (each hour by the split in force the day it was logged)?
            'project_account_resplit'        => ['all', 'resplit', 'budget'],
            // ---- Templates --------------------------------------------------
            // Built-in template keys not offered for new projects. Written only by
            // ProjectTemplatesService::setBuiltinHidden(), never by the settings save.
            'project_hidden_templates'   => ['', 'builtin_keys', 'templates'],
        ];
    }

    /**
     * Every setting with its default applied. Cached; $fresh after a save.
     *
     * @param bool $fresh  true to re-read from the database (after a save) instead of the per-request cache
     */
    function projectSettings(PDO $conn, bool $fresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$fresh) return $cache;
        $out = [];
        foreach (projectSettingDefinitions() as $k => $d) $out[$k] = $d[0];
        try {
            $keys = array_keys($out);
            $in = implode(',', array_fill(0, count($keys), '?'));
            $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['setting_value'] !== null && $r['setting_value'] !== '') $out[$r['setting_key']] = (string)$r['setting_value'];
            }
        } catch (Throwable) {
            // Before Database Verification: the defaults.
        }
        return $cache = $out;
    }

    /**
     * One Projects setting as a string; '' when it is not set.
     *
     * @param string $key  the setting key, e.g. 'project_currency' (see projectSettingDefinitions())
     */
    function projectSetting(PDO $conn, string $key): string
    {
        return (string)(projectSettings($conn)[$key] ?? '');
    }

    /**
     * Saves one Projects setting to system_settings (insert or update).
     *
     * @param string $key  the setting key, e.g. 'project_currency'
     * @param string $value  the value to store, already checked by projectSettingValidate()
     */
    function projectSettingWrite(PDO $conn, string $key, string $value): void
    {
        $conn->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, updated_datetime)
             VALUES (?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_datetime = UTC_TIMESTAMP()"
        )->execute([$key, $value]);
    }

    /**
     * Validate one incoming value; throws InvalidArgumentException with a message fit to show.
     *
     * @param string $key  the setting key; an unknown one throws
     * @param mixed $raw  the value as sent by the settings form (untrusted) - a string, or an array for scales and weekdays
     */
    function projectSettingValidate(string $key, $raw): string
    {
        $defs = projectSettingDefinitions();
        if (!isset($defs[$key])) throw new InvalidArgumentException("Unknown setting: $key");
        $rule = $defs[$key][1];
        $v = is_array($raw) ? '' : trim((string)$raw);
        if ($rule === 'method') {
            if (!isset(projectMethodologies()[$v])) throw new InvalidArgumentException('Choose a way of running projects.');
            return $v;
        }
        if ($rule === 'create') {
            if (!in_array($v, ['anyone', 'managers'], true)) throw new InvalidArgumentException('Choose who may create projects.');
            return $v;
        }
        if ($rule === 'currency') {
            return (string)Money::normalise($v);
        }
        if ($rule === 'bool') {
            return in_array($v, ['1', 'true', 'on'], true) ? '1' : '0';
        }
        if ($rule === 'resplit') {
            if (!in_array($v, ['all', 'from_then'], true)) throw new InvalidArgumentException('Choose all hours or only hours from then on.');
            return $v;
        }
        if ($rule === 'account_code') {
            // Chosen from a list of the Default company's accounts; blank = none.
            if (mb_strlen($v) > 50 || preg_match('/[\x00-\x1F\x7F]/', $v)) throw new InvalidArgumentException('Choose an account from the list.');
            return $v;
        }
        if ($rule === 'labour') {
            if (!in_array($v, ['hours', 'rate', 'analyst'], true)) throw new InvalidArgumentException('Choose how labour is costed.');
            return $v;
        }
        if ($rule === 'disruption') {
            if (!in_array($v, ['off', 'now', 'planned'], true)) throw new InvalidArgumentException('Choose how disruption is announced.');
            return $v;
        }
        if ($rule === 'taskvis') {   // GH #585
            if (!in_array($v, ['tasks', 'project'], true)) throw new InvalidArgumentException('Choose who sees the tasks of a members-only project.');
            return $v;
        }
        if ($rule === 'calendar') {
            if (!in_array($v, ['off', 'ends', 'all'], true)) throw new InvalidArgumentException('Choose what goes on the Calendar.');
            return $v;
        }
        if ($rule === 'change') {
            if (!in_array($v, ['anyone', 'team'], true)) throw new InvalidArgumentException('Choose who may change a project.');
            return $v;
        }
        if (str_starts_with($rule, 'num:')) {
            // A number with up to two decimals (37.5 hours a week).
            [, $min, $max] = explode(':', $rule);
            $v = str_replace(',', '.', $v);
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $v) || (float)$v < (float)$min || (float)$v > (float)$max) {
                throw new InvalidArgumentException("Enter a number from $min to $max.");
            }
            return (string)(float)$v;
        }
        if (str_starts_with($rule, 'int:')) {
            [, $min, $max] = explode(':', $rule);
            if (!preg_match('/^\d+$/', $v) || (int)$v < (int)$min || (int)$v > (int)$max) {
                throw new InvalidArgumentException("Enter a whole number from $min to $max.");
            }
            return (string)(int)$v;
        }
        if ($rule === 'labels5' || $rule === 'labels4') {
            $n = (int)substr($rule, 6);
            $parts = is_array($raw) ? array_map(fn($p) => trim((string)$p), array_values($raw)) : projectScaleParse($v);
            if (count($parts) !== $n || in_array('', $parts, true)) throw new InvalidArgumentException($n === 5 ? 'Give a word for each of the five steps.' : 'Give a word for each of the four steps.');
            foreach ($parts as $p) if (mb_strlen($p) > 40) throw new InvalidArgumentException('Each label must be 40 characters or fewer.');
            // The defaults, unchanged, are stored as "not set" so the scale keeps
            // following each viewer's language.
            if ($parts === projectScaleDefaults(substr($key, 8, -7))) return '';
            return json_encode($parts, JSON_UNESCAPED_UNICODE);
        }
        if ($rule === 'sort') {
            if (!in_array($v, ['target', 'priority', 'health', 'name'], true)) throw new InvalidArgumentException('Choose how the portfolio is sorted.');
            return $v;
        }
        if ($rule === 'measure') {
            if (!in_array($v, ['tasks', 'hours'], true)) throw new InvalidArgumentException('Choose tasks or hours.');
            return $v;
        }
        if ($rule === 'effect') {
            if (!in_array($v, ['off', 'amber', 'red'], true)) throw new InvalidArgumentException('Choose nothing, amber or red.');
            return $v;
        }
        if ($rule === 'onoff') {
            if (!in_array($v, ['off', 'on'], true)) throw new InvalidArgumentException('Choose on or off.');
            return $v;
        }
        if ($rule === 'memory') {
            if (!in_array($v, ['person', 'project'], true)) throw new InvalidArgumentException('Choose each person or the whole project.');
            return $v;
        }
        if ($rule === 'digest') {
            if (!in_array($v, ['weekly', 'daily', 'off'], true)) throw new InvalidArgumentException('Choose weekly, daily or off.');
            return $v;
        }
        if ($rule === 'visibility') {
            if (!in_array($v, ['everyone', 'members'], true)) throw new InvalidArgumentException('Choose everyone or members only.');
            return $v;
        }
        if ($rule === 'gatecheck') {
            if (!in_array($v, ['block', 'warn'], true)) throw new InvalidArgumentException('Choose block or warn.');
            return $v;
        }
        if ($rule === 'bnotify') {
            if (!in_array($v, ['both', 'owner'], true)) throw new InvalidArgumentException('Choose who is reminded.');
            return $v;
        }
        if ($rule === 'proposal') {
            if (!in_array($v, ['forms', 'all', 'off'], true)) throw new InvalidArgumentException('Choose which new projects need approval.');
            return $v;
        }
        if ($rule === 'approver2') {
            if (!in_array($v, ['managers', 'person'], true)) throw new InvalidArgumentException('Choose who approves proposals.');
            return $v;
        }
        if ($rule === 'onapprove') {
            if (!in_array($v, ['proposed', 'active'], true)) throw new InvalidArgumentException('Choose what approving a proposal does.');
            return $v;
        }
        if ($rule === 'analyst') {
            // An active analyst's id, or 0 for nobody. Checked against the table by the settings endpoint's caller.
            if (!preg_match('/^\d+$/', $v)) throw new InvalidArgumentException('Choose an analyst.');
            return (string)(int)$v;
        }
        if ($rule === 'basis') {
            if (!in_array($v, ['actual', 'forecast'], true)) throw new InvalidArgumentException('Choose actual or forecast spend.');
            return $v;
        }
        if ($rule === 'baseline') {
            if (!in_array($v, ['off', 'start', 'stage'], true)) throw new InvalidArgumentException('Choose when a baseline is taken.');
            return $v;
        }
        if ($rule === 'approver') {
            if (!in_array($v, ['team', 'owner', 'managers'], true)) throw new InvalidArgumentException('Choose who decides change requests.');
            return $v;
        }
        if ($rule === 'apply') {
            if (!in_array($v, ['baseline', 'plan'], true)) throw new InvalidArgumentException('Choose what approving a change does.');
            return $v;
        }
        if ($rule === 'weekdays') {
            $days = is_array($raw) ? $raw : explode(',', $v);
            $days = array_values(array_unique(array_filter(array_map('intval', $days), fn($d) => $d >= 1 && $d <= 7)));
            sort($days);
            if (!$days) throw new InvalidArgumentException('Choose at least one working day.');
            return implode(',', $days);
        }
        if ($rule === 'builtin_keys') {
            throw new InvalidArgumentException('Hide or show templates on the Templates tab.');
        }
        throw new InvalidArgumentException("Unknown setting: $key");
    }

    // ======================================================================
    //  RAID risk scales - five words each, lowest first
    // ======================================================================

    /**
     * The five default words for a scale ('probability' or 'impact') in the
     * viewer's language. They live in lang/<locale>/projects.php, not in the
     * setting, so an install that never changed them reads them in German for a
     * German analyst.
     *
     * @param string $scale  'probability', 'impact' or 'priority'
     */
    function projectScaleDefaults(string $scale): array
    {
        if (!class_exists('I18n')) {
            require_once __DIR__ . '/../i18n.php';
            I18n::initFromSession();
        }
        $out = [];
        for ($i = 1; $i <= projectScaleSize($scale); $i++) $out[] = t('projects.scale.' . $scale . '_' . $i);
        return $out;
    }

    /**
     * Read a stored scale. A JSON array is the format; a comma-separated string
     * is what the first 3.2.0 builds wrote, read the same way so nothing needs
     * migrating (it is rewritten as JSON the next time the tab is saved).
     *
     * @param string $stored  the setting as stored: a JSON array, or the older comma-separated list; '' gives []
     */
    function projectScaleParse(string $stored): array
    {
        $stored = trim($stored);
        if ($stored === '') return [];
        if ($stored[0] === '[') {
            $a = json_decode($stored, true);
            return is_array($a) ? array_map(fn($p) => trim((string)$p), array_values($a)) : [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $stored)), fn($p) => $p !== ''));
    }

    /**
     * How many steps a scale has: five for the RAID scales, four for priority (3.3.0).
     *
     * @param string $scale  'probability', 'impact' or 'priority'
     */
    function projectScaleSize(string $scale): int
    {
        return $scale === 'priority' ? 4 : 5;
    }

    /**
     * The words to show for a scale: the saved ones, or the translated defaults.
     *
     * @param string $scale  'probability', 'impact' or 'priority'
     */
    function projectScaleLabels(PDO $conn, string $scale): array
    {
        $saved = projectScaleParse(projectSetting($conn, 'project_' . $scale . '_labels'));
        return count($saved) === projectScaleSize($scale) ? $saved : projectScaleDefaults($scale);
    }

    // ======================================================================
    //  Permissions (the General tab's rules, applied everywhere)
    // ======================================================================

    /** Holds Manage Projects (admins always do - analystHasCapability short-circuits is_admin). */
    function projectIsManager(PDO $conn, int $analystId): bool
    {
        if ($analystId <= 0) return false;
        try {
            require_once __DIR__ . '/../rbac.php';
            return analystHasCapability($conn, $analystId, Cap::PROJECTS_MANAGE);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * True when the analyst may create projects - anyone, if the create policy says so,
     * else project managers only.
     */
    function projectCanCreate(PDO $conn, int $analystId): bool
    {
        return projectSetting($conn, 'project_create_policy') === 'anyone' || projectIsManager($conn, $analystId);
    }

    /**
     * Is this analyst on the project's team: its manager, its creator or a
     * member? (Members arrive with project_members; until that table exists the
     * team is the manager and the creator.)
     *
     * @param array $project  the projects row - id, owner_analyst_id and created_by_id are read
     */
    function projectIsTeam(PDO $conn, int $analystId, array $project): bool
    {
        if ($analystId <= 0) return false;
        if ((int)($project['owner_analyst_id'] ?? 0) === $analystId || (int)($project['created_by_id'] ?? 0) === $analystId) return true;
        try {
            $st = $conn->prepare("SELECT 1 FROM project_members m
                                   LEFT JOIN analyst_teams at ON at.team_id = m.team_id AND at.analyst_id = ?
                                         AND at.team_id IN (SELECT id FROM teams WHERE COALESCE(is_active, 1) = 1)   -- a retired team is no membership
                                   WHERE m.project_id = ? AND (m.analyst_id = ? OR at.analyst_id IS NOT NULL) LIMIT 1");
            $st->execute([$analystId, (int)$project['id'], $analystId]);
            return (bool)$st->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Can this analyst see the project's company? (GH #210)
     *
     * A project is one company's work, and being on it never lets anyone past
     * that: every read checks the company first (ProjectsService::loadForActor()).
     * So somebody who cannot see the company could be listed as the manager or a
     * member and still never open the project - while its notifications named it
     * to them. They are refused instead. Always true on a single-company install.
     *
     * @param mixed $projectTenant  projects.tenant_id as stored; NULL is the Default company
     */
    function projectAnalystReachesCompany(PDO $conn, int $analystId, $projectTenant): bool
    {
        if (!isMultiTenant($conn)) return true;
        $tid = $projectTenant === null ? getDefaultTenantId($conn) : (int)$projectTenant;
        return analystCanAccessTenant($conn, $analystId, $tid);
    }

    /**
     * Does this TEAM give access to the project's company - every company, or that
     * one under System -> Teams? (GH #210) A team on a project makes everyone in it
     * part of the project's team, so the team itself must reach the company; whether
     * some of its people happen to reach it on their own does not count.
     *
     * @param mixed $projectTenant  projects.tenant_id as stored; NULL is the Default company
     */
    function projectTeamReachesCompany(PDO $conn, int $teamId, $projectTenant): bool
    {
        if (!isMultiTenant($conn)) return true;
        $tid = $projectTenant === null ? getDefaultTenantId($conn) : (int)$projectTenant;
        try {
            $st = $conn->prepare("SELECT can_access_all_tenants FROM teams WHERE id = ?");
            $st->execute([$teamId]);
            if ((int)$st->fetchColumn() === 1) return true;
            $st = $conn->prepare("SELECT 1 FROM team_tenant_access WHERE team_id = ? AND tenant_id = ?");
            $st->execute([$teamId, $tid]);
            return (bool)$st->fetchColumn();
        } catch (Exception $e) {
            return tenancyDegradeAllowed($e);
        }
    }

    /**
     * True when the analyst may change the project - anyone, if the change policy says so,
     * else its team and project managers.
     *
     * @param array $project  the projects row - id, owner_analyst_id and created_by_id are read
     */
    function projectCanChange(PDO $conn, int $analystId, array $project): bool
    {
        if (projectSetting($conn, 'project_change_policy') === 'anyone') return true;
        return projectIsTeam($conn, $analystId, $project) || projectIsManager($conn, $analystId);
    }

    /**
     * Deleting is never "anyone": the project manager, its creator, or Manage Projects.
     *
     * @param array $project  the projects row - owner_analyst_id and created_by_id are read
     */
    function projectCanDelete(PDO $conn, int $analystId, array $project): bool
    {
        if ((int)($project['owner_analyst_id'] ?? 0) === $analystId || (int)($project['created_by_id'] ?? 0) === $analystId) return true;
        return projectIsManager($conn, $analystId);
    }
}
