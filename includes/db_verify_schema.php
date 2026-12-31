<?php
/**
 * The expected COLUMNS of every table, table => [column => definition].
 *
 * Database Verification creates any missing table from this and ALTERs in any
 * missing column. It is one of the schema's two hand-maintained sources of
 * truth — `database/freeitsm.sql` (used by a FRESH install) is the other, and
 * the two must agree.
 *
 * ⚠️ They can silently disagree, and that has shipped a real bug: a column here
 * but not in freeitsm.sql leaves a NEW install missing it until someone runs
 * Verification, while a column in freeitsm.sql but not here means an EXISTING
 * install never gains it. dbVerifyColumnSelfCheck() (includes/db_verify_column_parse.php)
 * compares the two on every Verification run and raises a red card on drift.
 *
 * Lives in its own file — rather than inline in db_verify.php — precisely so the
 * guard, and any future tooling, can `require` it. Same reasoning as
 * includes/db_verify_indexes.php.
 *
 * NOTE: this array carries COLUMNS (+ PRIMARY KEY) only. UNIQUE keys, other
 * indexes and FOREIGN KEYs are NOT built from it — indexes come from the
 * generated includes/db_verify_indexes.php, and FKs from the explicit FK groups
 * in db_verify.php.
 */

return [

    'analysts' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'username'               => 'VARCHAR(50) NOT NULL',
        'password_hash'          => 'VARCHAR(255) NOT NULL',
        'full_name'              => 'VARCHAR(100) NOT NULL',
        'email'                  => 'VARCHAR(100) NOT NULL',
        // Profile details an analyst can put in their signature (#80). Deliberately
        // on the analyst rather than borrowed from a users row: an analyst may have no
        // person record at all, and a signature that silently loses its phone number
        // because a link is missing is worse than one that never had it.
        'job_title'              => 'VARCHAR(100) NULL',
        'department'             => 'VARCHAR(100) NULL',
        'phone'                  => 'VARCHAR(50) NULL',
        'mobile'                 => 'VARCHAR(50) NULL',
        'is_active'              => 'TINYINT(1) NULL DEFAULT 1',
        'created_datetime'       => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'last_login_datetime'    => 'DATETIME NULL',
        'last_modified_datetime' => 'DATETIME NULL',
        'totp_secret'            => 'VARCHAR(500) NULL',
        'totp_enabled'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'trust_device_enabled'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'password_changed_datetime' => 'DATETIME NULL',
        'failed_login_count'     => 'INT NOT NULL DEFAULT 0',
        'locked_until'           => 'DATETIME NULL',
        'auth_provider_id'       => 'INT NULL',
        // 1 = take the sign-in method from their teams (GH #41); auth_provider_id then
        // holds the result, copied in by includes/analyst_signin.php. Defaults to 0 so
        // nobody's sign-in changes on upgrade.
        'auth_follow_team'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'can_access_all_tenants' => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Only administrators may enter the System module. New analysts default to
        // non-admin; existing analysts are grandfathered to admin on first upgrade
        // (see the one-time backfill below) so nobody is locked out.
        'is_admin'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Module access (issue #30) — mirrors can_access_all_tenants. 1 = every
        // module; 0 = restricted to analyst_modules (+ any team grants). Defaults to
        // 1 so a new analyst is unrestricted; the upgrade back-fill sets it to 0 for
        // analysts who already had analyst_modules rows (i.e. were restricted).
        'can_access_all_modules' => 'TINYINT(1) NOT NULL DEFAULT 1',
        // The help assistant is on for this analyst (it also needs the install-wide
        // switch) - System -> Help assistant, includes/help_assistant.php.
        'help_assistant'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Record this analyst's name with a question the help assistant could not
        // answer - an admin's choice, per analyst, and the analyst is told.
        'help_assistant_named'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Talk (voice assistant stage 2): on for this analyst - nobody until an admin ticks
        // them under System -> Talk. includes/talk.php.
        'talk_access'            => 'TINYINT(1) NOT NULL DEFAULT 0',
        // May connect the browser extension, when System -> Browser extension allows only
        // those an administrator ticks. includes/extension_keys.php.
        'extension_access'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Make this analyst change their password before they can do anything else.
        // Set on the seeded `admin` account, because admin/freeitsm was permanent:
        // there was no column like this and nothing anywhere forced, warned about or
        // even nagged on the change. Cleared the moment they set a new one.
        'must_change_password'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        // MFA code-step throttling (S6). Deliberately SEPARATE from
        // failed_login_count / locked_until above, and that separation is the fix:
        // a successful password step resets those two, so an attacker holding a
        // valid password never tripped them, and the MFA count had nowhere durable
        // to live. Only entering a correct code clears these.
        // See includes/mfa_throttle.php.
        'mfa_failed_count'       => 'INT NOT NULL DEFAULT 0',
        'mfa_locked_until'       => 'DATETIME NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'auth_providers' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'display_name'           => 'VARCHAR(100) NOT NULL',
        'protocol'               => "VARCHAR(20) NOT NULL DEFAULT 'oidc'",
        'issuer_url'             => 'VARCHAR(500) NOT NULL',
        'client_id'              => 'VARCHAR(255) NOT NULL',
        'client_secret'          => 'VARCHAR(500) NULL',
        'scopes'                 => "VARCHAR(255) NOT NULL DEFAULT 'openid email profile'",
        // --- LDAP / Active Directory (protocol = 'ldap') ---
        // Mutually exclusive with the OIDC columns above. ldap_bind_password is
        // the service account's password, encrypted at rest via encryptValue().
        // ldap_attr_guid names the immutable id attribute (objectGUID on AD,
        // entryUUID on OpenLDAP) used as the stable `subject` link — a DN is not
        // safe for that, it changes when a user is renamed or moved between OUs.
        'ldap_host'              => 'VARCHAR(255) NULL',
        'ldap_port'              => 'INT NULL',
        'ldap_encryption'        => 'VARCHAR(10) NULL',
        'ldap_bind_dn'           => 'VARCHAR(255) NULL',
        'ldap_bind_password'     => 'VARCHAR(500) NULL',
        'ldap_base_dn'           => 'VARCHAR(255) NULL',
        'ldap_user_filter'       => 'VARCHAR(500) NULL',
        'ldap_attr_username'     => 'VARCHAR(64) NULL',
        'ldap_attr_email'        => 'VARCHAR(64) NULL',
        'ldap_attr_name'         => 'VARCHAR(64) NULL',
        'ldap_attr_guid'         => 'VARCHAR(64) NULL',
        // Group gating (issue #47). ldap_analyst_group / ldap_user_group name the
        // directory groups that grant access; both blank = gate off (anyone the
        // directory authenticates becomes an analyst). ldap_group_filter finds the
        // groups a user is in — %s is their DN.
        'ldap_group_base_dn'     => 'VARCHAR(255) NULL',
        'ldap_group_filter'      => 'VARCHAR(500) NULL',
        'ldap_analyst_group'     => 'VARCHAR(255) NULL',
        'ldap_user_group'        => 'VARCHAR(255) NULL',
        // --- directory sync (slice 2) ---
        // Sign-in asks about ONE person who is standing there; sync enumerates
        // everybody, so they exist before anyone signs in.
        'sync_enabled'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'sync_base_dn'           => 'VARCHAR(255) NULL',
        // Ticked branches, one DN per line, and the carve-outs within them.
        // TEXT rather than a child table: this is a setting belonging to one
        // provider, never queried across providers and never joined to.
        // ⚠️ Both NULL is the ONLY state an upgraded install can be in, so it
        // must keep meaning exactly what sync_base_dn alone used to mean.
        'sync_ou_includes'       => 'TEXT NULL',
        'sync_ou_excludes'       => 'TEXT NULL',
        'sync_filter'            => 'VARCHAR(500) NULL',
        // adopt | flag — see the note in freeitsm.sql: adopting stops their
        // local portal password working, which is why it is a choice.
        'sync_on_conflict'       => 'VARCHAR(20) NOT NULL DEFAULT \'adopt\'',
        // Discussion #545: bring photos across with the import. includes/person_photos.php.
        'import_photos'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'sync_deactivate_after'  => 'INT NOT NULL DEFAULT 3',
        // The sanity brake. A run finding this many percent fewer people than
        // the last good one stops and changes nothing.
        'sync_brake_percent'     => 'INT NOT NULL DEFAULT 20',
        // GH #658: 'directory' (the directory's manager wins) or 'keep_manual' (a manager set
        // by hand is kept by the import) - includes/users.php.
        'sync_manager_mode'      => "VARCHAR(16) NOT NULL DEFAULT 'directory'",
        'ldap_attr_job_title'    => 'VARCHAR(64) NULL',
        'ldap_attr_department'   => 'VARCHAR(64) NULL',
        'ldap_attr_office'       => 'VARCHAR(64) NULL',
        'ldap_attr_phone'        => 'VARCHAR(64) NULL',
        'ldap_attr_mobile'       => 'VARCHAR(64) NULL',
        'ldap_attr_employee_id'  => 'VARCHAR(64) NULL',
        'ldap_attr_manager'      => 'VARCHAR(64) NULL',

        // --- CardDAV address book (protocol = 'carddav') ---
        // A contact source rather than a sign-in method: an address book cannot
        // authenticate anybody, so a carddav provider has no Signing in tab and
        // never appears on the login page. See the wiki: CardDAV Contact Sync.
        //
        // 🔑 The `sync_*` columns above are reused UNCHANGED — on_conflict,
        // deactivate_after and brake_percent are policy, not transport, and
        // that policy layer is the expensive part nobody should rebuild. Only
        // the LDAP-shaped ones (`sync_base_dn`, `sync_ou_*`, `sync_filter`) do
        // not apply; `carddav_addressbook` is this transport's equivalent.
        'carddav_url'            => 'VARCHAR(500) NULL',
        'carddav_username'       => 'VARCHAR(255) NULL',
        // Encrypted at rest with encryptValue(), exactly like
        // `ldap_bind_password`, and never returned by a GET endpoint — those
        // report `has_carddav_password` instead.
        'carddav_password'       => 'VARCHAR(500) NULL',
        // Which address book to read. NULL means "every book this account can
        // see", which is almost never what somebody wants — the request behind
        // this feature was explicitly to scope it to one group.
        'carddav_addressbook'    => 'VARCHAR(500) NULL',
        // 'auto' | 'digest' | 'basic'. ⚠️ Defaults to auto and should stay
        // there: a stock Baikal ships Digest, and Basic against it is a flat
        // 401 that reads to an operator as a wrong password. The override
        // exists for a server that mis-advertises, not for normal use.
        'carddav_auth'           => "VARCHAR(10) NOT NULL DEFAULT 'auto'",
        // WHICH records to bring in, within the chosen address book.
        // 'all' | 'group' | 'category' — the three things "a specific contact
        // group" can mean in CardDAV, because it means three different things
        // and only the operator knows which one their server uses:
        //   all       every ordinary card in the book
        //   group     the MEMBERs of a KIND:group card (how Apple stores one)
        //   category  cards carrying a CATEGORIES value (Thunderbird, Android)
        // `carddav_scope_value` holds the group's UID or the category name.
        'carddav_scope'          => "VARCHAR(10) NOT NULL DEFAULT 'all'",
        // ⚠️ TEXT and newline-separated, holding as MANY groups or tags as the
        // operator ticks — not one. Restricting an import to a single group was
        // an arbitrary limit: a service desk plausibly wants "itsm" and
        // "partners" and not the other forty. Same shape and same storage
        // convention as `sync_ou_includes`, which has held a newline-separated
        // list since directory sync shipped, so there is one idiom rather than
        // two. Read with cardDavScopeList().
        'carddav_scope_value'    => 'TEXT NULL',
        // 🔴 DEFAULT 0, and it must stay 0. This is the switch that turns a
        // provably read-only integration into one that can modify somebody
        // else's address book, and an upgrade that silently enabled it would be
        // the worst kind of surprise. An operator who wants write-back says so.
        //
        // ⚠️ Only ever set after cardDavCanWrite() has confirmed the account
        // actually holds the privilege — see the note there on why the server is
        // asked rather than a list of known-good products kept.
        'carddav_write_back'     => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Whether an analyst may ADD a person to this address book (a new card),
        // as opposed to correcting one that is already there. Off by default and
        // a separate decision from write-back: being in the address book is, for
        // some organisations, the record that they may hold somebody's details.
        // Meaningless unless write-back is on; the save forces it off otherwise.
        'carddav_allow_create'   => 'TINYINT(1) NOT NULL DEFAULT 0',

        // Microsoft Entra ID directory sync on an OIDC provider - includes/entra_sync.php.
        'graph_tenant_id'        => 'VARCHAR(64) NULL',
        'graph_client_id'        => 'VARCHAR(255) NULL',
        'graph_client_secret'    => 'VARCHAR(500) NULL',
        'graph_user_scope'       => "VARCHAR(10) NOT NULL DEFAULT 'all'",
        'graph_user_groups'      => 'TEXT NULL',
        'graph_include_guests'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'graph_group_scope'      => "VARCHAR(10) NOT NULL DEFAULT 'none'",
        'graph_groups'           => 'TEXT NULL',
        // GH #505: changing group membership. Off until an administrator turns it on,
        // and ALWAYS its own app registration (GroupMember.ReadWrite.All), never the
        // import's: the import keeps its read-only one. Secret encrypted like the others.
        'graph_write_enabled'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'graph_write_client_id'     => 'VARCHAR(255) NULL',
        'graph_write_client_secret' => 'VARCHAR(500) NULL',
        // GH #505 stage 2: Active Directory - import groups, and change their membership
        // (LDAPS / StartTLS only; the service account or a separate write account).
        'ldap_import_groups'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ldap_import_group_filter'  => 'VARCHAR(500) NULL',
        'ldap_write_enabled'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ldap_write_bind_dn'        => 'VARCHAR(255) NULL',
        'ldap_write_bind_password'  => 'VARCHAR(500) NULL',
        // Which Entra attribute fills each person field - the ldap_attr_* idea
        // for Graph. NULL = the default in ESYNC_ATTR_DEFAULTS (entra_sync.php).
        'graph_attr_name'        => 'VARCHAR(128) NULL',
        'graph_attr_username'    => 'VARCHAR(128) NULL',
        'graph_attr_email'       => 'VARCHAR(128) NULL',
        'graph_attr_job_title'   => 'VARCHAR(128) NULL',
        'graph_attr_department'  => 'VARCHAR(128) NULL',
        'graph_attr_office'      => 'VARCHAR(128) NULL',
        'graph_attr_phone'       => 'VARCHAR(128) NULL',
        'graph_attr_mobile'      => 'VARCHAR(128) NULL',
        'graph_attr_employee_id' => 'VARCHAR(128) NULL',

        'sync_last_run_datetime' => 'DATETIME NULL',
        'sync_last_count'        => 'INT NULL',
        'enabled'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'auto_create_users'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'auto_create_analysts'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'analyst_fallback_mode'  => "ENUM('confirm','redirect','block') NOT NULL DEFAULT 'confirm'",
        'require_verified_email' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'profile_sync_mode'      => "ENUM('always','initial','never') NOT NULL DEFAULT 'never'",
        'default_modules'        => 'VARCHAR(500) NULL',
        // 3.5.0: companies an auto-created analyst can see - all | provider | none. See ssoApplyJitCompanies().
        'jit_company_access'     => "VARCHAR(10) NOT NULL DEFAULT 'all'",
        // SSO claim mapping (3.5.0, OIDC only) - see includes/sso_claims.php.
        'oidc_group_claim'       => 'VARCHAR(100) NULL',
        'oidc_analyst_group'     => 'VARCHAR(255) NULL',
        'oidc_admin_group'       => 'VARCHAR(255) NULL',
        'oidc_groups_last_seen'  => 'TEXT NULL',
        'sort_order'             => 'INT NOT NULL DEFAULT 0',
        'tenant_id'              => 'INT NULL',
        // GH #147 - portal email-first routing. Domains one per line; an
        // address on one goes straight to this provider. NULL = none.
        'portal_email_domains'   => 'TEXT NULL',
        // DEFAULT 1 so an upgrade keeps every portal button where it was.
        'portal_show_button'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        // 5.11.0 - the same for the analyst login. DEFAULT 1 for the same reason.
        'analyst_show_button'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'       => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'last_modified_datetime' => 'DATETIME NULL',
    ],

    'analyst_sso_identities' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'          => 'INT NOT NULL',
        'provider_id'         => 'INT NOT NULL',
        'subject'             => 'VARCHAR(255) NOT NULL',
        'email'               => 'VARCHAR(100) NULL',
        'linked_datetime'     => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'last_login_datetime' => 'DATETIME NULL',
    ],

    'departments' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'display_order'     => 'INT NULL DEFAULT 0',
        // 'confidential' = every ticket in, or moved into, this department becomes
        // confidential (discussion #62). Only ever raises; see ticket_sensitivity.php.
        'default_sensitivity' => "VARCHAR(20) NOT NULL DEFAULT 'normal'",
        // GH #560: the department's default team, for the workflow action of that name.
        'default_team_id'   => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'teams' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        // Team company access. Defaults to 0 (grants nothing) — NOT 1 — so
        // existing teams don't silently widen their members' access on upgrade.
        'can_access_all_tenants' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Team module access (issue #30). Defaults to 0 (grants no modules) — same
        // reasoning: a team must be explicitly granted modules, and under the default
        // 'most' (union) mode a team defaulting to all would blow away every member's
        // individual restrictions. Grants are in team_modules.
        'can_access_all_modules' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Default sign-in method for members set to "Follow team" (GH #41).
        // NULL = not set, 'local' = password, 'provider' = auth_provider_id.
        'auth_method'       => 'VARCHAR(10) NULL',
        'auth_provider_id'  => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'analyst_teams' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'team_id'           => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // SSO groups -> teams, and the groups seen at sign-in (3.5.0). includes/sso_claims.php.
    'sso_group_teams' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'provider_id'      => 'INT NOT NULL',
        'group_name'       => 'VARCHAR(255) NOT NULL',
        'team_id'          => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'sso_groups_seen' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'provider_id'         => 'INT NOT NULL',
        'group_name'          => 'VARCHAR(255) NOT NULL',
        'first_seen_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'last_seen_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'label'               => 'VARCHAR(100) NULL',   // the admin's name for the group
    ],

    'department_teams' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'department_id'     => 'INT NOT NULL',
        'team_id'           => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Per-team module grants (issue #30) — the team twin of analyst_modules,
    // mirroring team_tenant_access. A row = "this team grants this module".
    'team_modules' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'team_id'     => 'INT NOT NULL',
        'module_key'  => 'VARCHAR(50) NOT NULL',
        'access_level' => "VARCHAR(10) NOT NULL DEFAULT 'full'",   // full | read (#180) - see analystModuleLevel()
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'analyst_modules' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'  => 'INT NOT NULL',
        'module_key'  => 'VARCHAR(50) NOT NULL',
        'access_level' => "VARCHAR(10) NOT NULL DEFAULT 'full'",   // full | read (#180) - see analystModuleLevel()
    ],

    // RBAC Layer 2 — per-module settings permissions (see docs/design/rbac.md).
    // Deny by default; is_admin bypasses. Capability keys validated against the
    // code registry in includes/rbac.php. Unique keys + FKs added below.
    'rbac_roles' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        // 3.5.0 (PR #174): the analyst whose REST-API-managed role this is; NULL =
        // an ordinary role. See includes/services/analysts.php.
        'managed_for_analyst_id' => 'INT NULL',
    ],

    'rbac_role_capabilities' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'role_id'           => 'INT NOT NULL',
        'capability_key'    => 'VARCHAR(100) NOT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'rbac_analyst_roles' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'role_id'           => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rbac_team_roles' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'team_id'           => 'INT NOT NULL',
        'role_id'           => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'user_preferences' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'preference_key'    => 'VARCHAR(100) NOT NULL',
        'preference_value'  => 'TEXT NULL',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The same idea for SELF-SERVICE PORTAL users, who have no analyst row and
    // so cannot use the table above. The portal's colour palette was given its
    // own column on `users` when this gap first appeared; this is the generic
    // twin, so the next portal preference does not become a third column.
    //
    // 🔴 Everything that reads it degrades when it is absent (see
    // includes/portal_preferences.php): the code ships before an operator runs
    // Database Verification, so on that install this table does not exist yet.
    'portal_user_preferences' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'           => 'INT NOT NULL',
        'preference_key'    => 'VARCHAR(100) NOT NULL',
        'preference_value'  => 'TEXT NULL',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // --- Custom ticket fields (discussion #179) ------------------------------
    // Tickets -> Settings -> Custom fields. A field is defined once, linked to
    // some ticket types (or all of them), and answered per ticket. The values
    // run on the same engine as custom asset fields (includes/typed_fields.php).
    'ticket_fields' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'          => 'VARCHAR(100) NOT NULL',
        'label'              => 'VARCHAR(150) NOT NULL',
        'field_type'         => 'VARCHAR(20) NOT NULL',
        'config'             => 'LONGTEXT NULL',
        'help_text'          => 'VARCHAR(500) NULL',
        'all_types'          => 'TINYINT(1) NOT NULL DEFAULT 1',
        'required_on_create' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'required_on_close'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ask_requester'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'      => 'INT NOT NULL DEFAULT 0',
        'tenant_id'          => 'INT NULL',
        'is_deleted'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_field_options' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'          => 'INT NOT NULL',
        'option_value'      => 'VARCHAR(255) NOT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
    ],

    'ticket_field_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'          => 'INT NOT NULL',
        'ticket_type_id'    => 'INT NOT NULL',
    ],

    'ticket_field_values' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'     => 'INT NOT NULL',
        'field_id'      => 'INT NOT NULL',
        'seq'           => 'INT NOT NULL DEFAULT 0',
        'value_text'    => 'TEXT NULL',
        'value_number'  => 'DECIMAL(20,4) NULL',
        'value_date'    => 'DATETIME NULL',
        'value_boolean' => 'TINYINT(1) NULL',
        'value_ref_id'  => 'INT NULL',
    ],

    'ticket_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'display_order'     => 'INT NULL DEFAULT 0',
        // Multi-tenancy: NULL = a global default type (shared by every company);
        // set = a type that company added for itself. Existing rows stay NULL, so
        // a single-company install is unaffected (all types are global). NB this
        // is the *config* meaning of tenant_id (NULL = global default) — different
        // from scoped data tables like `tickets` where NULL means "unrouted".
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        // GH #653: tickets of this type show "Service interruption" on Time and SLA. Off by default.
        'records_service_interruption' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // GH #230: the type a new ticket gets when nobody chose one - see
    // includes/ticket_type_rules.php. tenant_id NULL = a shared rule (every company).
    'ticket_type_rules' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NULL',
        'name'              => 'VARCHAR(100) NOT NULL',
        'ticket_type_id'    => 'INT NOT NULL',
        'conditions_json'   => 'TEXT NOT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL',
    ],

    'ticket_origins' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        // Multi-tenancy: NULL = global default origin; set = a company's own.
        // (Config meaning of tenant_id — see ticket_types.) Existing rows stay
        // NULL, so a single-company install is unaffected.
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Ticket classification (#1540). The tree behind BOTH the category a ticket is
    // raised with and the one it is closed with — the same list, asked twice.
    'ticket_categories' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        // Sub-categories. NULL = a root. Depth capped at 3 in the API, not here.
        // ⚠️ The ticket stores the LEAF id ONLY — there is deliberately no
        // parent_category_id on `tickets`. Ancestors are DERIVED for roll-up
        // reporting; storing both would let them disagree.
        'parent_id'         => 'INT NULL',
        // Optional link to a ticket type. 🔑 ONLY MEANINGFUL ON A ROOT — a child
        // inherits its root's type and the API refuses to set this on a child.
        'ticket_type_id'    => 'INT NULL',
        'is_portal_visible' => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Retire rather than delete, so closed tickets keep their label.
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'display_order'     => 'INT NULL DEFAULT 0',
        // Multi-tenancy: NULL = a global default; set = a company's own.
        // (Config meaning of tenant_id — see ticket_types.)
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // How a ticket ENDED, not what it was about. Flat on purpose: the moment this
    // grows a hierarchy it is a second category tree and the two will drift.
    'ticket_resolution_codes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'display_order'     => 'INT NULL DEFAULT 0',
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Multi-tenancy: the per-company "hide" layer for global config (the add+hide
    // override model — design §7). A row means "this company does NOT want global
    // <entity_type> #<entity_id> in its lists". Generic so one table serves every
    // overridable config type (ticket_type, ticket_origin, department, …). The
    // global row itself is never touched, so history/closed tickets still resolve
    // it — hiding only removes it from that company's pickers, and is reversible.
    'tenant_config_hidden' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NOT NULL',
        'entity_type'       => 'VARCHAR(50) NOT NULL',
        'entity_id'         => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Watchtower settings. analyst_id 0 = the installation's setting; real ids are
    // reserved for per-person overrides later. is_customised distinguishes "not
    // configured" from "configured to nothing".
    'watchtower_items' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'    => 'INT NOT NULL DEFAULT 0',
        'item_key'      => 'VARCHAR(60) NOT NULL',
        'is_visible'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_customised' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Which statuses/priorities feed one Watchtower item. Rows rather than a flag
    // on the status, so an item can hold a set and each member can carry its own
    // severity later. entity_type is polymorphic, so no foreign key is possible.
    'watchtower_item_members' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'  => 'INT NOT NULL DEFAULT 0',
        'item_key'    => 'VARCHAR(60) NOT NULL',
        'entity_type' => 'VARCHAR(30) NOT NULL',
        'entity_id'   => 'INT NOT NULL',
        'severity'    => 'VARCHAR(10) NULL',
    ],

    'ticket_prefixes' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'prefix'        => 'VARCHAR(3) NOT NULL',
        'description'   => 'VARCHAR(100) NULL',
        'department_id' => 'INT NULL',
        'is_default'    => 'TINYINT(1) NULL DEFAULT 0',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'users' => [
        'id'              => 'INT NOT NULL AUTO_INCREMENT',
        // NULL because a directory (LDAP) user may genuinely have no mailbox —
        // warehouse and shop-floor staff are never given one. The UNIQUE index
        // stays: MySQL permits many NULLs in a unique index, so any number of
        // mailbox-less people coexist while real addresses stay unique.
        //
        // ⚠️ ABSENT MUST BE NULL, NEVER ''. The analyst side gets away with ''
        // (#872) only because analysts.email is NOT unique; here the second
        // empty string collides. Enforced in api/tickets/save_user.php, which
        // converts a blank address to NULL before it ever reaches this column.
        'email'           => 'VARCHAR(255) NULL',
        // What a directory user types to sign in when they have no email.
        // NULL for every local/registered account, which is why it is nullable
        // and why UNIQUE tolerates it repeatedly.
        'username'        => 'VARCHAR(50) NULL',
        'display_name'    => 'VARCHAR(255) NULL',
        'preferred_name'  => 'VARCHAR(100) NULL',
        'password_hash'   => 'VARCHAR(255) NULL',
        'totp_secret'     => 'VARCHAR(500) NULL',
        'totp_enabled'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        // The portal twin of the analyst MFA throttle (S6). The portal login has the
        // same second factor, so it had the same session-scoped counter and the same
        // hole. See includes/mfa_throttle.php.
        'mfa_failed_count' => 'INT NOT NULL DEFAULT 0',
        'mfa_locked_until' => 'DATETIME NULL',
        'auth_provider_id' => 'INT NULL',
        // Portal user's colour palette ('default' | 'dark'); NULL = install
        // default. Analysts use user_preferences, which is keyed by analyst_id
        // and so unavailable to portal users.
        'theme_preference' => 'VARCHAR(32) NULL',
        // The company this requester belongs to. NULL = unknown → their tickets
        // land in triage, the same meaning NULL carries on `tickets`. Scoped-data
        // shape, not config: NULL is "not yet known", never "shared".
        'tenant_id'       => 'INT NULL',
        'location_id'     => 'INT NULL',   // GH #311: System -> Locations - see includes/record_locations.php
        'cost_centre_id'  => 'INT NULL',   // GH #160: the cost centre it is charged to - see includes/cost_centre_assign.php
        // 5.12.0: NULL = nothing held; 'pending' = waiting for an administrator;
        // 'declined'; 'approved' = an administrator let them in. includes/portal_registration.php
        'portal_approval' => 'VARCHAR(16) NULL',
        'created_at'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',

        // --- the person, as opposed to the login (directory sync slice 1) ---
        // Everything above describes how somebody authenticates; these describe
        // who they are, which is what an asset register and an approval chain
        // need. Filled in by hand today, by a directory sync later.
        //
        // DEFAULT 1 matters on an upgrade: every existing row becomes active
        // without a data migration, which is the only sane reading of a column
        // that did not exist yesterday.
        'is_active'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'deactivated_datetime' => 'DATETIME NULL',
        'job_title'       => 'VARCHAR(150) NULL',
        'department'      => 'VARCHAR(150) NULL',
        // The ticket asset-picker searches an asset's location and almost nobody
        // sets one by hand; a directory knows this and never forgets it.
        'office'          => 'VARCHAR(150) NULL',
        'phone'           => 'VARCHAR(50) NULL',
        'mobile'          => 'VARCHAR(50) NULL',
        'employee_id'     => 'VARCHAR(64) NULL',
        // Self-referencing manager. FK is ON DELETE SET NULL — deleting a
        // manager must never delete their reports.
        'manager_id'      => 'INT NULL',
        // GH #160 C2: "away until" - a cost centre's deputy covers meanwhile.
        'approvals_away_until' => 'DATE NULL',
        // Discussion #330 / GH #572: "Never appear in portal lookups" - left out of every
        // People question on the self-service portal, whatever the form allows.
        'portal_lookup_hidden' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // What the DIRECTORY calls them, which is a different fact from what
        // they type into the portal: sAMAccountName is unique per directory,
        // `username` is unique per install. Keeping them apart is what stops a
        // sync ever having to mangle somebody's name into `smithj2`.
        'directory_username' => 'VARCHAR(255) NULL',
        // Explicit, not inferred from auth_provider_id: an account may be pinned
        // to a provider for SIGN-IN without being owned by a sync, and only the
        // latter should make its fields read-only.
        'is_managed'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'last_seen_in_source' => 'DATETIME NULL',
        // Consecutive runs that failed to find this person. Missing once is
        // noise; missing repeatedly is a fact. Any sighting resets it to 0.
        'sync_missed_count' => 'INT NOT NULL DEFAULT 0',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'user_sso_identities' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'             => 'INT NOT NULL',
        'provider_id'         => 'INT NOT NULL',
        'subject'             => 'VARCHAR(255) NOT NULL',
        'email'               => 'VARCHAR(255) NULL',
        'linked_datetime'     => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'last_login_datetime' => 'DATETIME NULL',
        // WHERE this person's record lives in the source, as opposed to WHAT the
        // source calls them (`subject`, above). For LDAP it is the distinguished
        // name; for CardDAV the URL of the individual .vcf. Named for the job
        // rather than the protocol because `subject` already means two different
        // things on this table depending on which provider owns the row.
        //
        // 🔴 Load-bearing for CardDAV write-back: without it, changing one
        // contact's phone number means re-fetching the ENTIRE address book to
        // find which card is theirs — slow, and a race against anybody else
        // editing in between.
        'source_ref'          => 'VARCHAR(1000) NULL',
        // The version marker the source gave us for that record — a CardDAV
        // ETag. Sent back as `If-Match` on a write, which is what makes the
        // server refuse rather than clobber when the card changed underneath us.
        // NULL for LDAP and OIDC, which have no equivalent.
        'source_etag'         => 'VARCHAR(255) NULL',
    ],

    'user_verification_tokens' => [
        'id'            => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'email'         => 'VARCHAR(255) NOT NULL',
        'password_hash' => 'VARCHAR(255) NOT NULL',
        'display_name'  => 'VARCHAR(255) NULL',
        'token_hash'    => 'CHAR(64) NOT NULL',
        'expires_at'    => 'DATETIME NOT NULL',
        'created_at'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #308: a person's other addresses, portal claims waiting for confirmation, and their history - see freeitsm.sql.
    'user_email_addresses' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'             => 'INT NOT NULL',
        'email'               => 'VARCHAR(255) NOT NULL',
        'added_via'           => "VARCHAR(20) NOT NULL DEFAULT 'analyst'",
        'added_by_analyst_id' => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'user_email_claims' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'          => 'INT NOT NULL',
        'email'            => 'VARCHAR(255) NOT NULL',
        'token_hash'       => 'CHAR(64) NOT NULL',
        'expires_at'       => 'DATETIME NOT NULL',
        'created_at'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'user_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'          => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Custom fields on companies and people (GH #279) - includes/services/record_fields.php.
    'company_fields' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'        => 'VARCHAR(100) NOT NULL',
        'label'            => 'VARCHAR(150) NOT NULL',
        'field_type'       => 'VARCHAR(20) NOT NULL',
        'config'           => 'LONGTEXT NULL',
        'help_text'        => 'VARCHAR(500) NULL',
        'is_required'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_deleted'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'company_field_options' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'      => 'INT NOT NULL',
        'option_value'  => 'VARCHAR(255) NOT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
    ],

    'company_field_values' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'     => 'INT NOT NULL',
        'field_id'      => 'INT NOT NULL',
        'seq'           => 'INT NOT NULL DEFAULT 0',
        'value_text'    => 'TEXT NULL',
        'value_number'  => 'DECIMAL(20,4) NULL',
        'value_date'    => 'DATETIME NULL',
        'value_boolean' => 'TINYINT(1) NULL',
        'value_ref_id'  => 'INT NULL',
    ],

    'company_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'app'",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'person_fields' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'        => 'VARCHAR(100) NOT NULL',
        'label'            => 'VARCHAR(150) NOT NULL',
        'field_type'       => 'VARCHAR(20) NOT NULL',
        'config'           => 'LONGTEXT NULL',
        'help_text'        => 'VARCHAR(500) NULL',
        'is_required'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'tenant_id'        => 'INT NULL',
        'is_deleted'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'person_field_options' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'      => 'INT NOT NULL',
        'option_value'  => 'VARCHAR(255) NOT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
    ],

    'person_field_values' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'       => 'INT NOT NULL',
        'field_id'      => 'INT NOT NULL',
        'seq'           => 'INT NOT NULL DEFAULT 0',
        'value_text'    => 'TEXT NULL',
        'value_number'  => 'DECIMAL(20,4) NULL',
        'value_date'    => 'DATETIME NULL',
        'value_boolean' => 'TINYINT(1) NULL',
        'value_ref_id'  => 'INT NULL',
    ],

    // Password reset for SELF-SERVICE PORTAL users (GH #134). Separate from
    // `password_reset_tokens`, which is the analyst one and is hard-wired to
    // analyst_id — see the note beside this table in database/freeitsm.sql for
    // why the two are not merged.
    'user_password_reset_tokens' => [
        'id'         => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'user_id'    => 'INT NOT NULL',
        'token_hash' => 'CHAR(64) NOT NULL',
        'expires_at' => 'DATETIME NOT NULL',
        'used'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_at' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'is_closed'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'pauses_sla'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        // GH #562: snooze tickets in this status (includes/ticket_status_snooze.php).
        'snooze_mode'       => "VARCHAR(20) NOT NULL DEFAULT 'none'",
        'snooze_max_days'   => 'INT NULL',
        'wake_status_id'    => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_priorities' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'name'                    => 'VARCHAR(50) NOT NULL',
        'colour'                  => 'VARCHAR(20) NULL',
        'is_default'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'           => 'INT NOT NULL DEFAULT 0',
        'is_active'               => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sla_response_minutes'    => 'INT NULL',
        'sla_resolution_minutes'  => 'INT NULL',
        'sla_calendar_id'         => 'INT NULL',
        'tenant_id'               => 'INT NULL',
        'created_datetime'        => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'sla_calendars' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'timezone'          => "VARCHAR(50) NOT NULL DEFAULT 'Europe/London'",
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    'sla_calendar_hours' => [
        'id'           => 'INT NOT NULL AUTO_INCREMENT',
        'calendar_id'  => 'INT NOT NULL',
        'weekday'      => 'TINYINT NOT NULL',
        'start_time'   => 'TIME NOT NULL',
        'end_time'     => 'TIME NOT NULL',
    ],

    'sla_calendar_holidays' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'calendar_id'   => 'INT NOT NULL',
        'holiday_date'  => 'DATE NOT NULL',
        'name'          => 'VARCHAR(100) NULL',
    ],

    'sla_notification_rules' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'department_id'            => 'INT NULL',
        'trigger_type'             => "ENUM('warning','breach') NOT NULL",
        'target_type'              => "ENUM('response','resolution','both') NOT NULL DEFAULT 'both'",
        'notify_assignee'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'notify_department_teams'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'notify_analyst_id'        => 'INT NULL',
        'notify_emails'            => 'TEXT NULL',
        'is_active'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'sla_notifications_sent' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'      => 'INT NOT NULL',
        'target_type'    => "ENUM('response','resolution') NOT NULL",
        'trigger_type'   => "ENUM('warning','breach') NOT NULL",
        'sent_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'recipients'     => 'TEXT NULL',
    ],

    'sla_cron_runs' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'started_at'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ended_at'       => 'DATETIME NULL',
        'duration_ms'    => 'INT NULL',
        'invocation'     => "ENUM('cli','http') NOT NULL",
        'client_ip'      => 'VARCHAR(45) NULL',
        'outcome'        => "ENUM('ok','auth_failed','rate_limited','error','config_missing') NOT NULL",
        'sent_count'     => 'INT NULL DEFAULT 0',
        'skipped_count'  => 'INT NULL DEFAULT 0',
        'error_count'    => 'INT NULL DEFAULT 0',
        'notes'          => 'TEXT NULL',
    ],

    // --- Background job health (#182) --------------------------------------
    // One row per run of any background job (includes/job_runs.php); see freeitsm.sql.
    'job_runs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'job_key'           => 'VARCHAR(40) NOT NULL',
        'trigger_kind'      => 'VARCHAR(10) NOT NULL',
        'outcome'           => "VARCHAR(10) NOT NULL DEFAULT 'running'",
        'started_datetime'  => 'DATETIME NOT NULL',
        'finished_datetime' => 'DATETIME NULL',
        'duration_ms'       => 'INT NULL',
        'counts_json'       => 'TEXT NULL',
        'summary'           => 'VARCHAR(500) NULL',
        'analyst_id'        => 'INT NULL',
    ],
    // GH #557: verbose import logs (Reporting -> Logs -> Imports) - includes/import_log.php
    'import_logs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'kind'              => 'VARCHAR(30) NOT NULL',
        'mode'              => 'VARCHAR(10) NOT NULL',
        'outcome'           => 'VARCHAR(10) NOT NULL',
        'tenant_id'         => 'INT NULL',
        'analyst_id'        => 'INT NULL',
        'started_datetime'  => 'DATETIME NOT NULL',
        'finished_datetime' => 'DATETIME NULL',
        'duration_ms'       => 'INT NULL',
        'file_name'         => 'VARCHAR(255) NULL',
        'file_type'         => 'VARCHAR(100) NULL',
        'file_size'         => 'BIGINT NULL',
        'file_modified'     => 'DATETIME NULL',
        'file_sha256'       => 'CHAR(64) NULL',
        'row_count'         => 'INT NULL',
        'counts_json'       => 'TEXT NULL',
        'summary'           => 'VARCHAR(500) NULL',
    ],
    'import_log_lines' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'log_id'      => 'INT NOT NULL',
        'seq'         => 'INT NOT NULL',
        'step'        => 'VARCHAR(12) NOT NULL',
        'outcome'     => 'VARCHAR(12) NOT NULL',
        'line_no'     => 'INT NULL',
        'message'     => 'VARCHAR(1000) NOT NULL',
        'detail_json' => 'TEXT NULL',
        'at_ms'       => 'INT NULL',
    ],
    'job_run_sources' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'run_id'           => 'INT NOT NULL',
        'job_key'          => 'VARCHAR(40) NOT NULL',
        'source_key'       => 'VARCHAR(80) NOT NULL',
        'source_label'     => 'VARCHAR(190) NULL',
        'ok'               => 'TINYINT(1) NOT NULL DEFAULT 1',
        'message'          => 'VARCHAR(500) NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // The built-in scheduler (#233). ⚠️ job_key is the PK, declared in db_verify.php's
    // $primaryKeys map: the claim is one UPDATE of one row.
    'job_schedules' => [
        'job_key'          => 'VARCHAR(40) NOT NULL',
        'mode'             => "VARCHAR(10) NOT NULL DEFAULT 'interval'",
        'interval_minutes' => 'INT NULL',
        'at_time'          => 'CHAR(5) NULL',
        'next_due_at'      => 'DATETIME NULL',
        'last_claimed_at'  => 'DATETIME NULL',
        'updated_by'       => 'INT NULL',
        'updated_datetime' => 'DATETIME NULL',
    ],

    // --- Ticket numbering (GH #71) ------------------------------------------
    // ⚠️ ticket_number_counters has NO auto-increment id: counter_key is the
    // primary key, which is what lets the read-and-increment be one statement.
    'ticket_number_counters' => [
        'counter_key'      => 'VARCHAR(64) NOT NULL',
        'next_value'       => 'BIGINT NOT NULL DEFAULT 1',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        // ⚠️ The PK is declared in db_verify.php's $primaryKeys map, NOT here —
        // this array is columns only, and a 'PRIMARY KEY' entry would be built
        // as a column literally called that.
    ],

    'ticket_number_history' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'ticket_number'    => 'VARCHAR(50) NOT NULL',
        'reason'           => "VARCHAR(30) NOT NULL DEFAULT 'renumber'",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'tickets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NULL',
        'location_id'     => 'INT NULL',   // GH #311: System -> Locations - see includes/record_locations.php
        'ticket_number'         => 'VARCHAR(50) NOT NULL',
        'subject'               => 'VARCHAR(500) NOT NULL',
        'status_id'             => 'INT NULL',
        'priority_id'           => 'INT NULL',
        'department_id'         => 'INT NULL',
        'ticket_type_id'        => 'INT NULL',
        // Ticket classification (#1540). Three different questions:
        //   category_id          what it was REPORTED as (set when raised)
        //   closure_category_id  what it TURNED OUT to be (set at close, from the SAME tree)
        //   resolution_code_id   HOW it ended
        // All three are NULL on every existing ticket and NOTHING is backfilled —
        // NULL means "never categorised", shown as "Not categorised", never guessed.
        // 🔑 Each holds the LEAF category id ONLY; the parent is DERIVED.
        'category_id'           => 'INT NULL',
        'closure_category_id'   => 'INT NULL',
        'resolution_code_id'    => 'INT NULL',
        // Which TEAM owns this ticket (#1566). NULL on every existing ticket and
        // on every install that does not use teams — nothing is backfilled.
        // 🔑 A different fact from assigned_analyst_id: team = which queue owns
        // it, analyst = who is doing it, owner_id = whose calendar it appears in.
        // Setting one never sets or clears the other; clearing the analyst leaves
        // the team, so a ticket falls back to the queue rather than the void.
        // 🔴 Routing, NOT permission — it must never change who can see a ticket.
        'assigned_team_id'      => 'INT NULL',
        'assigned_analyst_id'   => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'closed_datetime'       => 'DATETIME NULL',
        'origin_id'             => 'INT NULL',
        'first_time_fix'        => 'TINYINT(1) NULL',
        'it_training_provided'  => 'TINYINT(1) NULL',
        'user_id'               => 'INT NULL',
        'owner_id'              => 'INT NULL',
        'work_start_datetime'   => 'DATETIME NULL',
        // NULL end = "scheduled before this column existed"; readers apply the
        // one-hour default. Nothing is backfilled, so an upgrade is a no-op.
        'work_end_datetime'     => 'DATETIME NULL',
        'work_all_day'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'deleted_datetime'      => 'DATETIME NULL',
        'deleted_by'            => 'INT NULL',
        // Messaging channels: when the customer last messaged in (drives the 24h
        // provider service window on the reply box). NULL for non-channel tickets.
        'last_inbound_at'       => 'DATETIME NULL',
        // Set when this ticket has been merged AWAY into another one. NULL = a live
        // ticket, which is every ticket until somebody merges it.
        //
        // The banner, the search redirect and the inbound-email redirect all key off
        // THIS COLUMN and never off a status name. Statuses are user-configurable
        // (an install may rename or add its own), so "merged" as a status string
        // would be a rule that quietly stops working the day somebody edits a list
        // in settings — the same trap the reopen-on-reply rule avoids by reading
        // ticket_statuses.is_closed rather than hardcoding "Closed".
        'merged_into_id'        => 'INT NULL',
        // Snooze (#933): the ticket is out of the working queue until this instant.
        // "Asleep" is `snoozed_until > UTC_TIMESTAMP()` and nothing else — no cron
        // clears it, so a ticket returns on time even on an install with the
        // schedulers switched off. A past value simply means it has woken.
        'snoozed_until'         => 'DATETIME NULL',
        'snoozed_at'            => 'DATETIME NULL',
        // GH #504: when the ticket entered its current status - how long it has waited.
        'status_changed_datetime' => 'DATETIME NULL',
        'snoozed_by'            => 'INT NULL',
        'snooze_reason'         => 'VARCHAR(255) NULL',
        // 'normal' or 'confidential' (discussion #62). Confidential keeps a ticket
        // from the requester's managers; see includes/ticket_sensitivity.php.
        'sensitivity'           => "VARCHAR(20) NOT NULL DEFAULT 'normal'",
        'is_workspace'          => 'TINYINT NOT NULL DEFAULT 0',
        // GH #228: the company the wrong-company warning suggested when Dismissed.
        'company_warning_dismissed_tenant_id' => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Collision detection (#934): who is looking at which ticket right now.
    // Ephemeral by nature — one row per (ticket, analyst), refreshed by a
    // heartbeat and meaningless once `last_seen` goes stale. Deliberately NOT
    // an audit trail: rows are overwritten and deleted freely.
    'ticket_presence' => [
        'id'           => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'    => 'INT NOT NULL',
        'analyst_id'   => 'INT NOT NULL',
        'last_seen'    => 'DATETIME NULL',
        // 1 while the reply/forward/note composer is open — the state worth
        // warning about, as opposed to merely having the ticket on screen.
        'is_composing' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    'ticket_audit' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'         => 'INT NOT NULL',
        // 🔴 NULLABLE. A workflow writes history entries that no analyst made,
        // and #1391 made freeitsm.sql and the live migration agree on that while
        // leaving THIS copy behind — so every verification run since has reported
        // the two files disagreeing (GH #123, and Ed saw it on his own install).
        'analyst_id'        => 'INT NULL',
        'field_name'        => 'VARCHAR(100) NOT NULL',
        'old_value'         => 'VARCHAR(500) NULL',
        'new_value'         => 'VARCHAR(500) NULL',
        // GH #430: who did it when it was not a person (API key, workflow), and the facts
        // a line needs that old/new cannot hold - a time entry's id, minutes and work date.
        'actor_kind'        => 'VARCHAR(20) NULL',
        'actor_name'        => 'VARCHAR(255) NULL',
        'detail_json'       => 'TEXT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Management lines (discussion #62, step 3): who a portal user may see the
    // tickets of, as a MANAGER. One row per line; exclusions always win. See
    // includes/managers.php. uq_manager_grant (db_verify_indexes.php) stops the
    // same line being added twice.
    'manager_grants' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'manager_user_id'       => 'INT NOT NULL',
        'grant_type'            => 'VARCHAR(20) NOT NULL',         // everyone | user | group | department | reports
        'target_id'             => 'INT NOT NULL DEFAULT 0',       // users.id or knowledge_user_groups.id
        'target_value'          => "VARCHAR(150) NOT NULL DEFAULT ''", // department name, or 'all' for reports
        'is_exclusion'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Who has looked at a ticket (discussion #62, step 2). ONE ROW PER VIEWER PER
    // DAY - opening a ticket twenty times is one row with view_count 20 - which is
    // what uq_ticket_views_day (db_verify_indexes.php) makes true. Kept apart from
    // ticket_audit because its actor can only be an analyst, and a manager reading
    // in the portal is not one. See includes/ticket_views.php.
    'ticket_views' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'             => 'INT NOT NULL',
        'viewer_type'           => 'VARCHAR(10) NOT NULL',   // 'analyst' or 'user' (portal)
        'viewer_id'             => 'INT NOT NULL',
        'view_date'             => 'DATE NOT NULL',          // UTC day
        'first_viewed_datetime' => 'DATETIME NOT NULL',
        'last_viewed_datetime'  => 'DATETIME NOT NULL',
        'view_count'            => 'INT NOT NULL DEFAULT 1',
    ],

    'ticket_notes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'         => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',   // NULL = System: no person wrote it (#281)
        'note_text'         => 'LONGTEXT NOT NULL',
        'is_internal'       => 'TINYINT(1) NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #626: edited / deleted - who and when. includes/ticket_entries.php.
        'edited_datetime'        => 'DATETIME NULL',
        'edited_by_analyst_id'   => 'INT NULL',
        'deleted_datetime'       => 'DATETIME NULL',
        'deleted_by_analyst_id'  => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'ticket_time_entries' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'           => 'INT NOT NULL',
        'analyst_id'          => 'INT NOT NULL',
        'notes'               => 'LONGTEXT NULL',
        'time_spent_minutes'  => 'INT NOT NULL',
        'entry_datetime'      => 'DATETIME NOT NULL',
        'is_active'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    // GH #653: service interruptions on a ticket - one row per interruption; each milestone
    // keeps its value (UTC), zone, note, who recorded it and when. NULL = not known yet.
    // See includes/services/ticket_service_interruption.php.
    'ticket_service_intervals' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'               => 'INT NOT NULL',
        'seq'                     => 'INT NOT NULL DEFAULT 1',
        'impact_started_utc'      => 'DATETIME NULL',
        'impact_started_tz'       => 'VARCHAR(64) NULL',
        'impact_started_note'     => 'VARCHAR(500) NULL',
        'impact_started_by'       => 'INT NULL',
        'impact_started_recorded' => 'DATETIME NULL',
        'restored_utc'            => 'DATETIME NULL',
        'restored_tz'             => 'VARCHAR(64) NULL',
        'restored_note'           => 'VARCHAR(500) NULL',
        'restored_by'             => 'INT NULL',
        'restored_recorded'       => 'DATETIME NULL',
        'technical_done_utc'      => 'DATETIME NULL',
        'technical_done_tz'       => 'VARCHAR(64) NULL',
        'technical_done_note'     => 'VARCHAR(500) NULL',
        'technical_done_by'       => 'INT NULL',
        'technical_done_recorded' => 'DATETIME NULL',
        'created_by'              => 'INT NULL',
        'created_datetime'        => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #653: every entry and correction of a milestone (the first entry too). Never changed.
    'ticket_service_interval_history' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'interval_id'      => 'INT NOT NULL',
        'ticket_id'        => 'INT NOT NULL',
        'milestone'        => 'VARCHAR(20) NOT NULL',
        'old_utc'          => 'DATETIME NULL',
        'new_utc'          => 'DATETIME NULL',
        'old_note'         => 'VARCHAR(500) NULL',
        'new_note'         => 'VARCHAR(500) NULL',
        'tz'               => 'VARCHAR(64) NULL',
        'reason'           => 'VARCHAR(500) NULL',
        'changed_by'       => 'INT NULL',
        'changed_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Multi-tenancy foundation — a single install can host multiple client
    // companies (tenants). Invisible until a second tenant exists.
    'tenants' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(150) NOT NULL',
        'slug'             => 'VARCHAR(100) NULL',
        // The short code that stands in for this company in a ticket number
        // ({COMPANY}). NULL means "derive one from the name" — see
        // TicketNumbering::companyCode().
        'ticket_code'      => 'VARCHAR(12) NULL',
        // The company's own logo (System -> Companies), shown on the Files
        // desktop. NULL falls back to the organisation logo.
        'logo_path'        => 'VARCHAR(255) NULL',
        // GH #279: the company's reference in an ERP / CRM (what POST /companies/upsert
        // matches on) and its tax ID. Optional, unique when set.
        'external_ref'     => 'VARCHAR(100) NULL',
        'tax_id'           => 'VARCHAR(50) NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Domains owned by a tenant (used by shared-intake email routing).
    'tenant_domains' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'domain'           => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Admin-added public/free-email domains (gmail.com etc. are built into the
    // code; this table holds extra ones an MSP wants treated as public). These
    // are never mapped to a company — their mail is filed by hand from triage.
    'freemail_domains' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'domain'           => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Specific sender addresses mapped to a company (shared-intake routing). The
    // address-level twin of tenant_domains: matched before the domain, so a
    // personal/freemail address (jane@gmail.com) can route to a company even
    // though its domain is never mappable. UNIQUE so one address routes one way.
    'tenant_sender_addresses' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'email'            => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // "Company B supports company A" (GH #228) - see includes/tenant_support.php.
    'tenant_support_links' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'supporter_tenant_id' => 'INT NOT NULL',
        'supported_tenant_id' => 'INT NOT NULL',
        'quiet_warning'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'portal_raise'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Messaging channel "inbox" — the channel twin of target_mailboxes. One row per
    // WhatsApp number wired to a provider (Twilio / Meta Cloud). Pinned (tenant_id set)
    // or shared intake (NULL, routed by sender phone). `credentials` = encrypted JSON
    // (per-provider shape). See includes/messaging/.
    'messaging_channels' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'channel_type'          => "VARCHAR(20) NOT NULL DEFAULT 'whatsapp'",
        'provider'              => "VARCHAR(20) NOT NULL DEFAULT 'twilio'",
        'phone_number'          => 'VARCHAR(40) NULL',
        // What this channel points at, in the provider's own terms, when that is
        // not a phone number: for Slack the workspace (team) id, T0123ABCD. NULL
        // on phone channels, which use phone_number instead.
        'channel_ref'           => 'VARCHAR(190) NULL',
        'credentials'           => 'LONGTEXT NULL',
        'verify_token'          => 'VARCHAR(255) NULL',
        'ingress_mode'          => "VARCHAR(10) NOT NULL DEFAULT 'direct'",
        'relay_secret'          => 'VARCHAR(255) NULL',
        'tenant_id'             => 'INT NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_inbound_datetime' => 'DATETIME NULL',
        // GH #452: whether a reply starts with the analyst's name - none / name / name_team.
        'reply_signature'       => "VARCHAR(10) NOT NULL DEFAULT 'none'",
    ],

    // Specific sender phone numbers mapped to a company (shared-intake channel
    // routing). Phone numbers have no domain, so for a shared channel an exact-number
    // map is the only routing key (else triage). UNIQUE so one number routes one way.
    'tenant_channel_senders' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'identifier'       => 'VARCHAR(64) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Pre-approved provider message templates (replying after the WhatsApp 24h window).
    // FreeITSM stores the definition; the template is created/approved at the provider.
    // provider_ref = Twilio Content SID or Meta template name. language used by Meta.
    'messaging_templates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'provider'         => "VARCHAR(20) NOT NULL DEFAULT 'twilio'",
        'language'         => "VARCHAR(20) NOT NULL DEFAULT 'en'",
        'provider_ref'     => 'VARCHAR(255) NOT NULL',
        'body'             => 'LONGTEXT NOT NULL',
        'tenant_id'        => 'INT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Which requester a chat belongs to, on ONE channel (Telegram, PR #159).
    // Keyed per channel, not per chat id - see freeitsm.sql for why.
    'messaging_identity_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'       => 'INT NOT NULL',
        'channel_type'     => 'VARCHAR(20) NOT NULL',
        'external_id'      => 'VARCHAR(190) NOT NULL',
        'user_id'          => 'INT NOT NULL',
        'phone'            => 'VARCHAR(40) NULL',
        'locale'           => 'VARCHAR(10) NULL',
        'linked_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Embed config for one website chat widget. Drives a messaging_channels row
    // (channel_type='webchat', provider='freeitsm'); company routing + active flag
    // live there. widget_key is public (ships in the site's <script>) — abuse is
    // contained by allowed_origins + rate limiting, not by hiding this.
    'webchat_widgets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'       => 'INT NOT NULL',
        'widget_key'       => 'VARCHAR(64) NOT NULL',
        'allowed_origins'  => 'LONGTEXT NULL',
        'greeting'         => 'VARCHAR(500) NULL',
        'accent_colour'    => 'VARCHAR(20) NULL',
        'launcher_text'    => 'VARCHAR(60) NULL',
        'offline_message'  => 'VARCHAR(500) NULL',
        'require_email'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Availability (business-hours calendar), offline email delivery, and AI answers.
        'business_calendar_id' => 'INT NULL',
        'email_when_away'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ai_enabled'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ai_mode'          => "VARCHAR(10) NOT NULL DEFAULT 'assist'",
        'ai_offer_agent'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'ai_offer_email'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'ai_max_replies'   => 'INT NOT NULL DEFAULT 0',   // GH #525: AI answers before it offers a person; 0 = no limit
        'agent_name_mode'  => "VARCHAR(10) NOT NULL DEFAULT 'first'",   // GH #525: an analyst's reply is shown as first / full / widget
        'allow_end_chat'     => 'TINYINT(1) NOT NULL DEFAULT 0',   // GH #605: the visitor may end the chat
        'end_chat_status_id' => 'INT NULL',                        // GH #605: the ticket's status when they do; NULL = leave it
        'show_article_images' => 'TINYINT(1) NOT NULL DEFAULT 0',  // GH #605: pictures from the articles an answer used
        'ai_label'           => 'TINYINT(1) NOT NULL DEFAULT 1',   // tell visitors an answer came from AI (on by default)
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // External issue trackers — see freeitsm.sql for the full commentary.
    //
    // ⚠️ CONNECTION-shaped tenancy (same as messaging_channels): tenant_id NULL =
    // SHARED across every company, set = PINNED to one. Never scope reads with
    // activeTenantFilter(), which treats NULL as Default-owned.
    'integration_connections' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'provider'              => "VARCHAR(20) NOT NULL DEFAULT 'jira'",
        'base_url'              => 'VARCHAR(500) NOT NULL',
        'auth_type'             => "VARCHAR(20) NOT NULL DEFAULT 'api_token'",
        'credentials'           => 'LONGTEXT NULL',
        'webhook_secret'        => 'VARCHAR(2000) NULL',
        'ingress_mode'          => "VARCHAR(10) NOT NULL DEFAULT 'poll'",
        'inbound_enabled'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'send_attachments'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        'poll_interval_minutes' => 'INT NOT NULL DEFAULT 5',
        'account_identity'      => 'VARCHAR(255) NULL',
        'tenant_id'             => 'INT NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'last_poll_datetime'    => 'DATETIME NULL',
        'last_poll_watermark'   => 'VARCHAR(100) NULL',
        'created_by'            => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The ticket ↔ external issue spine. entity_type is polymorphic from day one
    // (V1 only writes 'ticket'). status_category (todo|in_progress|done|cancelled)
    // drives every decision; status_name is display only.
    'integration_links' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'        => 'INT NOT NULL',
        'entity_type'          => "VARCHAR(20) NOT NULL DEFAULT 'ticket'",
        'entity_id'            => 'INT NOT NULL',
        'external_id'          => 'VARCHAR(100) NOT NULL',
        'external_key'         => 'VARCHAR(100) NULL',
        'external_url'         => 'VARCHAR(1000) NULL',
        'status_name'          => 'VARCHAR(100) NULL',
        'status_category'      => 'VARCHAR(20) NULL',
        'assignee_name'        => 'VARCHAR(255) NULL',
        'last_synced_datetime' => 'DATETIME NULL',
        'last_error'           => 'VARCHAR(500) NULL',
        'created_by'           => 'INT NULL',
        'created_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // What our values mean in the tracker's vocabulary (V3 mapping). map_type is
    // project | issue_type | priority | custom.
    //
    // ⚠️ local_key is a STRING, not an FK — what it points at depends on map_type.
    // Project routing namespaces it ('tenant:5' / 'dept:3' / '*') so one map_type
    // covers both routing dimensions and the fallback.
    'integration_field_maps' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'    => 'INT NOT NULL',
        'map_type'         => 'VARCHAR(20) NOT NULL',
        'local_key'        => 'VARCHAR(100) NOT NULL',
        'external_key'     => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Echo suppression + idempotency for comment sync. One row per comment that
    // has crossed in either direction. direction is 'in' (tracker -> note) or
    // 'out' (note -> tracker).
    //
    // ⚠️ UNIQUE (link_id, external_comment_id) — declared in freeitsm.sql, not
    // here — is the thing that actually guarantees a comment is imported once.
    // The "have I seen this?" read is an optimisation; the key is the guarantee,
    // and it is what makes two overlapping cron runs safe.
    'integration_comment_map' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'link_id'             => 'INT NOT NULL',
        'direction'           => "VARCHAR(3) NOT NULL DEFAULT 'in'",
        'external_comment_id' => 'VARCHAR(100) NOT NULL',
        'local_note_id'       => 'INT NULL',
        'author_identity'     => 'VARCHAR(255) NULL',
        'author_name'         => 'VARCHAR(255) NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Zabbix integration: every event received and what was done with it - see
    // freeitsm.sql and includes/integrations/zabbix.php.
    'zabbix_events' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'problem_id'        => 'VARCHAR(64) NOT NULL',
        'event_value'       => 'TINYINT NOT NULL DEFAULT 1',
        'host'              => 'VARCHAR(255) NOT NULL',
        'trigger_name'      => 'VARCHAR(500) NULL',
        'severity'          => 'TINYINT NOT NULL DEFAULT 3',
        'ticket_id'         => 'INT NULL',
        'action'            => 'VARCHAR(30) NOT NULL',
        'detail'            => 'VARCHAR(255) NULL',
        'received_datetime' => 'DATETIME NOT NULL',
    ],

    // Microsoft Teams channel alerts - see freeitsm.sql and includes/integrations/msteams.php.
    'msteams_channels' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'webhook_url'           => 'VARCHAR(2000) NULL',
        'alerts'                => 'TEXT NULL',
        'priority_threshold_id' => 'INT NULL',
        'team_ids'              => 'TEXT NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    'msteams_channel_workflows' => [
        'channel_id'  => 'INT NOT NULL',
        'alert_key'   => 'VARCHAR(40) NOT NULL',
        'workflow_id' => 'INT NOT NULL',
    ],

    // 3CX integration: every call reported and what was done with it - see
    // freeitsm.sql and includes/integrations/threecx.php.
    'threecx_calls' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'call_key'          => 'VARCHAR(80) NOT NULL',
        'call_type'         => 'VARCHAR(20) NOT NULL',
        'number'            => 'VARCHAR(50) NOT NULL',
        'agent'             => 'VARCHAR(50) NULL',
        'agent_email'       => 'VARCHAR(255) NULL',
        'analyst_id'        => 'INT NULL',
        'user_id'           => 'INT NULL',
        'ticket_id'         => 'INT NULL',
        'duration_seconds'  => 'INT NULL',
        'started_datetime'  => 'DATETIME NULL',
        'action'            => 'VARCHAR(30) NOT NULL',
        'detail'            => 'VARCHAR(255) NULL',
        'received_datetime' => 'DATETIME NOT NULL',
    ],

    // Pre-ticket chat transcript (AI 'deflect' mode) — see freeitsm.sql. sender is
    // 'visitor'|'ai'|'agent'|'system'. Source for the ticket opening message + .txt log.
    'webchat_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'conversation_id'  => 'INT NOT NULL',
        'sender'           => "VARCHAR(10) NOT NULL DEFAULT 'visitor'",
        'body'             => 'LONGTEXT NULL',
        'source_email_id'  => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // One website chat conversation. token is the visitor's browser-held capability for
    // this chat (needed on every send/poll); ticket_id is set lazily on the first
    // message so a conversation maps to exactly one ticket. visitor_ip is for rate limits.
    'webchat_conversations' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'             => 'INT NOT NULL',
        'token'                  => 'VARCHAR(64) NOT NULL',
        'ticket_id'              => 'INT NULL',
        'visitor_name'           => 'VARCHAR(150) NULL',
        'visitor_email'          => 'VARCHAR(255) NULL',
        'visitor_ip'             => 'VARCHAR(45) NULL',
        'created_datetime'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_activity_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #525: the hand-off to a person. Asked for (the AI stops answering), the AI's
        // limit reached and a person offered, and the first analyst reply (named in the chat).
        'handoff_datetime'         => 'DATETIME NULL',
        'handoff_offered_datetime' => 'DATETIME NULL',
        'agent_joined_datetime'    => 'DATETIME NULL',
        'end_offered_datetime'     => 'DATETIME NULL',   // GH #605: the AI offered to end the chat
        'ended_datetime'           => 'DATETIME NULL',   // GH #605: the visitor ended it
    ],

    // Which analysts may access which tenants (only consulted when an analyst
    // is NOT flagged can_access_all_tenants).
    'analyst_tenant_access' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'tenant_id'        => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Which companies a TEAM grants its members (only consulted when the team
    // is NOT flagged can_access_all_tenants). Unioned with each member's own
    // analyst_tenant_access in getAccessibleTenantIds().
    'team_tenant_access' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'team_id'          => 'INT NOT NULL',
        'tenant_id'        => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'target_mailboxes' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'name'                    => 'VARCHAR(100) NOT NULL',
        'provider'                => "VARCHAR(20) NOT NULL DEFAULT 'microsoft'",
        'azure_tenant_id'         => 'TEXT NOT NULL',
        'azure_client_id'         => 'TEXT NOT NULL',
        'azure_client_secret'     => 'TEXT NOT NULL',
        'oauth_redirect_uri'      => 'TEXT NOT NULL',
        'oauth_scopes'            => 'VARCHAR(500) NOT NULL DEFAULT \'openid email offline_access User.Read Mail.Read Mail.ReadWrite Mail.Send\'',
        'imap_server'             => 'TEXT NOT NULL',
        'imap_port'               => 'INT NOT NULL DEFAULT 993',
        'imap_encryption'         => 'VARCHAR(10) NOT NULL DEFAULT \'ssl\'',
        // Basic IMAP / SMTP mailboxes: username + password auth (no OAuth). Encrypted
        // columns are TEXT NULL (empty on Microsoft/Google mailboxes).
        'imap_username'           => 'TEXT NULL',
        'imap_password'           => 'TEXT NULL',
        'smtp_server'             => 'TEXT NULL',
        'smtp_port'               => 'INT NULL DEFAULT 587',
        'smtp_encryption'         => 'VARCHAR(10) NULL DEFAULT \'tls\'',
        'smtp_auth_enabled'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Separate sending credentials; blank means "use the IMAP ones".
        'smtp_username'           => 'TEXT NULL',
        'smtp_password'           => 'TEXT NULL',
        'target_mailbox'          => 'TEXT NOT NULL',
        // 'delegated' = OAuth sign-in (acts as the signed-in user, /me); 'app_only' =
        // client-credentials (the app reads the specific /users/<target_mailbox>).
        'auth_mode'               => "VARCHAR(20) NOT NULL DEFAULT 'delegated'",
        // The account actually authenticated in delegated mode (the primary address,
        // for display). Compared against target_mailbox to catch "reading the wrong
        // inbox". NULL = not yet authenticated / needs (re)authentication.
        'authenticated_as'        => 'VARCHAR(255) NULL',
        // JSON array of EVERY address the authenticated mailbox owns (primary SMTP, UPN
        // and aliases, from Graph proxyAddresses). The target matches if it's any of
        // these — so an alias (e.g. ed@ on the edmozley@ mailbox) is accepted, not flagged.
        'authenticated_addresses' => 'TEXT NULL',
        'token_data'              => 'LONGTEXT NULL',
        'email_folder'            => 'VARCHAR(100) NOT NULL DEFAULT \'INBOX\'',
        'max_emails_per_check'    => 'INT NOT NULL DEFAULT 10',
        'mark_as_read'            => 'TINYINT(1) NOT NULL DEFAULT 0',
        'rejected_action'         => 'VARCHAR(20) NOT NULL DEFAULT \'delete\'',
        'imported_action'         => 'VARCHAR(20) NOT NULL DEFAULT \'delete\'',
        'imported_folder'         => 'VARCHAR(100) NULL',
        'is_active'               => 'TINYINT(1) NOT NULL DEFAULT 1',
        'tenant_id'               => 'INT NULL',
        // The ticket origin stamped on tickets this mailbox opens (#79). Stored as
        // an ID so renaming the origin can't break it; NULL = don't set one.
        'default_origin_id'       => 'INT NULL',
        // JSON array of mailbox-health warning keys the admin has acknowledged.
        'health_dismissed'        => 'TEXT NULL',
        // What the last check said when it did NOT work — the provider's own
        // words, so a mailbox that has stopped collecting can say why instead of
        // just going quiet. Cleared on the next clean check.
        'last_error'              => 'TEXT NULL',
        'last_error_datetime'     => 'DATETIME NULL',
        'created_datetime'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_checked_datetime'   => 'DATETIME NULL',
        // 'confidential' = every ticket arriving here is confidential (discussion #62).
        // Needed on its own: emailed tickets get no department, so an HR mailbox
        // is the only thing that can protect a grievance the moment it lands.
        'default_sensitivity'     => "VARCHAR(20) NOT NULL DEFAULT 'normal'",
        // The department new tickets from this mailbox start in (GH #315). NULL =
        // the company's default department, as before.
        'department_id'           => 'INT NULL',
        // This mailbox's own rules for emails over the attachment size limits (GH
        // #170) - JSON, see includes/attachment_limits.php. NULL = use the defaults
        // in Tickets -> Settings -> Mailboxes.
        'oversize_policy'         => 'TEXT NULL',
        // Basic IMAP (GH #270): save a copy of each sent email to a folder over IMAP.
        // Off by default - some SMTP servers file sent mail themselves. sent_folder
        // NULL/blank = the folder the server marks \Sent. includes/mailbox_imap.php.
        'save_sent_copy'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'sent_folder'             => 'VARCHAR(255) NULL',
    ],

    'emails' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'exchange_message_id'     => 'VARCHAR(255) NULL',
        'subject'                 => 'VARCHAR(500) NULL',
        // NULL = the sender has no email address at all — a portal requester who
        // signs in through a directory and was never given a mailbox. Only ever
        // NULL for portal-raised messages; anything that arrived BY email has a
        // sender by definition. `from_name` identifies these people instead.
        'from_address'            => 'VARCHAR(255) NULL',
        'from_name'               => 'VARCHAR(255) NULL',
        'to_recipients'           => 'LONGTEXT NULL',
        'cc_recipients'           => 'LONGTEXT NULL',
        'received_datetime'       => 'DATETIME NULL',
        'body_preview'            => 'LONGTEXT NULL',
        'body_content'            => 'LONGTEXT NULL',
        'body_type'               => 'VARCHAR(20) NULL',
        'has_attachments'         => 'TINYINT(1) NULL DEFAULT 0',
        'importance'              => 'VARCHAR(20) NULL',
        'is_read'                 => 'TINYINT(1) NULL DEFAULT 0',
        'processed_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'ticket_created'          => 'TINYINT(1) NULL DEFAULT 0',
        'ticket_id'               => 'INT NULL',
        'department_id'           => 'INT NULL',
        'ticket_type_id'          => 'INT NULL',
        'assigned_analyst_id'     => 'INT NULL',
        'status'                  => 'VARCHAR(50) NULL DEFAULT \'New\'',
        'assigned_datetime'       => 'DATETIME NULL',
        'is_initial'              => 'TINYINT(1) NULL DEFAULT 0',
        'direction'               => 'VARCHAR(20) NULL DEFAULT \'Inbound\'',
        'mailbox_id'              => 'INT NULL',
        // GH #120: the conversation an inbound message belongs to (Graph conversationId,
        // Gmail threadId, IMAP References root) - see includes/email_threading.php.
        'thread_key'              => 'VARCHAR(255) NULL',
        // GH #432: an automatic reply (out-of-office) - see includes/email_auto_reply.php.
        'is_auto_reply'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        // GH #452: the analyst who sent this outbound message from a ticket. NULL for
        // inbound mail and for what FreeITSM sends by itself. includes/reply_sender.php.
        'sent_by_analyst_id'      => 'INT NULL',
        // Which channel this message arrived/left on. 'email' (default) leaves every
        // existing row and the email pipeline untouched; 'whatsapp' reuses this table.
        'channel'                 => 'VARCHAR(20) NOT NULL DEFAULT \'email\'',
        // For channel messages: the messaging_channels row (which provider/number to
        // reply from). NULL for email.
        'channel_id'              => 'INT NULL',
        // GH #626: a sent reply edited / deleted on the ticket - who and when. includes/ticket_entries.php.
        'edited_datetime'         => 'DATETIME NULL',
        'edited_by_analyst_id'    => 'INT NULL',
        'deleted_datetime'        => 'DATETIME NULL',
        'deleted_by_analyst_id'   => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'email_attachments' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'email_id'                  => 'INT NOT NULL',
        'exchange_attachment_id'    => 'VARCHAR(255) NULL',
        'filename'                  => 'VARCHAR(255) NOT NULL',
        'content_type'              => 'VARCHAR(100) NOT NULL',
        'content_id'                => 'VARCHAR(255) NULL',
        'file_path'                 => 'VARCHAR(500) NOT NULL',
        'file_size'                 => 'INT NOT NULL',
        'is_inline'                 => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'          => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Text pulled out of an attachment (discussion #53). The DURABLE record —
    // search_documents holds a derived copy. See freeitsm.sql for why that
    // distinction matters. ⚠️ Its PK is attachment_id, not `id`, so it must also
    // be listed in $primaryKeys in api/system/db_verify.php.
    'attachment_text' => [
        'attachment_id'      => 'INT NOT NULL',
        'status'             => 'VARCHAR(16) NOT NULL',
        'extractor'          => 'VARCHAR(20) NULL',
        'extracted_text'     => 'LONGTEXT NULL',
        'chars'              => 'INT NOT NULL DEFAULT 0',
        'extracted_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Extracted text for an attached document (discussion #76).
    //
    // Its own table rather than a source_type column on attachment_text: that
    // table's primary key is the attachment id ALONE, and a document id is a
    // different small integer from a different table, so the two would collide.
    // What the pipelines genuinely share — attTextExtractFile() — is a function
    // taking a path, and both use it.
    //
    // ⚠️ PK is document_id, so it is registered in $primaryKeys in db_verify.php.
    'document_text' => [
        'document_id'        => 'INT NOT NULL',
        'status'             => 'VARCHAR(16) NOT NULL',
        'extractor'          => 'VARCHAR(20) NULL',
        'extracted_text'     => 'LONGTEXT NULL',
        'chars'              => 'INT NOT NULL DEFAULT 0',
        'extracted_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_recordings' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'           => 'INT NULL',
        // Which message the recording came with. NULL = the ticket's opening
        // message, which is what every recording was before replies could carry
        // one — so existing rows are already correct and need no backfill.
        'email_id'            => 'INT NULL',
        'recorded_by_user_id' => 'INT NULL',
        'filename'            => 'VARCHAR(255) NOT NULL',
        'original_filename'   => 'VARCHAR(255) NULL',
        'content_type'        => 'VARCHAR(100) NOT NULL',
        'file_path'           => 'VARCHAR(500) NOT NULL',
        'file_size'           => 'INT NOT NULL',
        'duration_seconds'    => 'INT NULL',
        'has_audio'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_at'          => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'mailbox_email_whitelist' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'mailbox_id'        => 'INT NOT NULL',
        'entry_type'        => 'VARCHAR(10) NOT NULL',
        'entry_value'       => 'VARCHAR(255) NOT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'mailbox_activity_log' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'mailbox_id'        => 'INT NOT NULL',
        'action'            => 'VARCHAR(20) NOT NULL',
        'from_address'      => 'VARCHAR(255) NOT NULL',
        'from_name'         => 'VARCHAR(255) NULL',
        'subject'           => 'VARCHAR(500) NULL',
        'reason'            => 'VARCHAR(255) NULL',
        'ticket_id'         => 'INT NULL',
        'processing_log'    => 'TEXT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // One row per directory sync RUN — the attempt, not just the success. A sync
    // that did nothing and a sync that never ran are otherwise indistinguishable.
    'directory_sync_runs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'provider_id'       => 'INT NOT NULL',
        'mode'              => 'VARCHAR(10) NOT NULL DEFAULT \'live\'',
        // running | ok | stopped | failed. 'stopped' is the sanity brake: a
        // refusal, not an error, and kept distinct so protecting somebody never
        // reads as breaking.
        'status'            => 'VARCHAR(12) NOT NULL DEFAULT \'running\'',
        'started_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime' => 'DATETIME NULL',
        'seen_count'        => 'INT NOT NULL DEFAULT 0',
        'created_count'     => 'INT NOT NULL DEFAULT 0',
        'updated_count'     => 'INT NOT NULL DEFAULT 0',
        'adopted_count'     => 'INT NOT NULL DEFAULT 0',
        'deactivated_count' => 'INT NOT NULL DEFAULT 0',
        'conflict_count'    => 'INT NOT NULL DEFAULT 0',
        'error_count'       => 'INT NOT NULL DEFAULT 0',
        'message'           => 'TEXT NULL',
        'triggered_by_analyst_id' => 'INT NULL',
    ],

    // What a run did to each PERSON. "47 updated" is a number; this is the
    // answer to "updated how, and who", which is the only actionable version.
    'directory_sync_entries' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'run_id'             => 'INT NOT NULL',
        'action'             => 'VARCHAR(16) NOT NULL',
        'user_id'            => 'INT NULL',
        'directory_username' => 'VARCHAR(255) NULL',
        'display_name'       => 'VARCHAR(255) NULL',
        'detail'             => 'VARCHAR(1000) NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Groups imported from a directory (Entra ID), and who is in them. Never
    // deleted; a group out of scope is marked inactive. includes/entra_sync.php.
    'directory_groups' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'provider_id'         => 'INT NOT NULL',
        'external_id'         => 'VARCHAR(255) NOT NULL',
        'display_name'        => 'VARCHAR(255) NOT NULL',
        'description'         => 'VARCHAR(1000) NULL',
        'mail'                => 'VARCHAR(255) NULL',
        'group_kind'          => 'VARCHAR(20) NULL',
        'member_count'        => 'INT NOT NULL DEFAULT 0',
        'is_active'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        // GH #505: what Microsoft will refuse to change. A group synced from on-premises
        // AD can only be changed there; a role-assignable group needs far more than
        // GroupMember.ReadWrite.All. NULL = not read yet (imported before 5.19.0).
        'on_prem_synced'      => 'TINYINT(1) NULL',
        'role_assignable'     => 'TINYINT(1) NULL',
        // GH #505 stage 2: an Active Directory group's distinguished name - where a write goes.
        'ldap_dn'             => 'VARCHAR(1000) NULL',
        'last_seen_in_source' => 'DATETIME NULL',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL',
    ],
    'directory_group_members' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'group_id'         => 'INT NOT NULL',
        'user_id'          => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Every attempt to write a contact back to an address book — succeeded,
    // refused, or failed.
    //
    // 🔴 THE ATTEMPT, NOT THE SUCCESS. An import records its runs and every
    // person it touched; write-back, which is the half that changes SOMEBODY
    // ELSE'S data, recorded nothing at all until this table. When an operator
    // says "it isn't writing", the difference between "we never tried", "we
    // tried and the server said no", and "we refused on purpose because their
    // copy had changed" is the whole of the diagnosis, and none of it was
    // recoverable afterwards.
    //
    // ⚠️ Deliberately NOT folded into `directory_sync_runs`. A write-back is not
    // a run: it is one contact, triggered by one person saving one form, and
    // giving it a synthetic run per save would make the import history unreadable.
    'carddav_write_log' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'provider_id'       => 'INT NOT NULL',
        'user_id'           => 'INT NULL',
        'display_name'      => 'VARCHAR(255) NULL',   // denormalised: still answerable after a delete
        // ok | conflict | failed | skipped. `conflict` is kept distinct from
        // `failed` for the same reason the import keeps 'stopped' apart from
        // 'failed' — refusing to overwrite somebody is the feature working.
        'outcome'           => 'VARCHAR(12) NOT NULL',
        'fields'            => 'VARCHAR(255) NULL',   // which ones were written, comma-separated
        'http_status'       => 'INT NULL',
        // 🔑 The server's OWN words, kept verbatim and truncated rather than
        // summarised. A tidied message is the one thing that cannot be used to
        // diagnose a server nobody here can log in to.
        'server_response'   => 'TEXT NULL',
        'message'           => 'VARCHAR(1000) NULL',  // what FreeITSM concluded, in plain English
        'triggered_by_analyst_id' => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // A document is either a file we hold or a link to somewhere else (an external
    // DMS). It carries NO permissions of its own — see includes/documents.php:
    // visibility is inherited from whatever it is attached to.
    'documents' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'kind'              => "VARCHAR(8) NOT NULL DEFAULT 'file'",   // file | link
        'title'             => 'VARCHAR(255) NOT NULL',
        // For a LINK this is all search will ever have to go on — there is no
        // document to extract text from, only a URL. Hence not "optional".
        'description'       => 'TEXT NULL',
        // Opaque key, never a path: the files can move without a data migration.
        'storage_key'       => 'VARCHAR(255) NULL',
        'original_name'     => 'VARCHAR(255) NULL',
        'mime_type'         => 'VARCHAR(100) NULL',
        'size_bytes'        => 'BIGINT NULL',
        // Lets the same warranty PDF attached to eleven laptops be stored once.
        'content_hash'      => 'CHAR(64) NULL',
        'external_url'      => 'VARCHAR(2048) NULL',
        'tenant_id'         => 'INT NULL',
        'uploaded_by_id'    => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL',
        'deleted_datetime'  => 'DATETIME NULL',
        // GH #287: a REST client's retry reference, unique per uploader.
        'client_reference'  => 'VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL',
        'files_item_id'     => 'INT NULL',   // GH #303: kind 'files'
    ],

    // What each document is attached to. A ROW, deliberately, not a column on
    // `documents` — that is what lets one document belong to several things
    // later without a migration or a rewrite of every query that touches it.
    'document_links' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'document_id'       => 'INT NOT NULL',
        'parent_type'       => 'VARCHAR(32) NOT NULL',   // documentEntityTypes()
        'parent_id'         => 'INT NOT NULL',
        'linked_by_id'      => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // Knowledge articles only (GH #177): may portal users download this
        // document from the Help Centre? On the LINK, not the document, so the
        // same file can be shown on one article and held back on another.
        // TRAP: keep the column DEFAULT 0. Adding it gives every EXISTING link 0, so
        //   nothing attached before 3.7.0 goes public on upgrade; new article links
        //   are written with 1 by documentLinkHelpCentreDefault().
        'show_in_help_centre' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // Who fetched which document, and when. One row per download, written at the
    // only place a document can actually be obtained — which is also the only
    // place that can honestly claim to have recorded every access.
    'document_access_log' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        // #627: NULL for a ticket message's file - email_attachment_id says which (db_verify relaxes old installs).
        'document_id'       => 'INT NULL',
        'email_attachment_id' => 'INT NULL',
        'analyst_id'        => 'INT NULL',
        'action'            => "VARCHAR(12) NOT NULL DEFAULT 'download'",
        'ip_address'        => 'VARCHAR(45) NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #287: the API key (NULL = the app) and the bytes sent - the download guard counts these.
        'api_key_id'        => 'INT NULL',
        'bytes'             => 'BIGINT NULL',
    ],

    // Per-company answers to settings that otherwise live install-wide in
    // system_settings (discussion #72). A company with no row follows the
    // install default — see includes/tenant_settings.php.
    'tenant_settings' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NOT NULL',
        'setting_key'       => 'VARCHAR(100) NOT NULL',
        'setting_value'     => 'TEXT NULL',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'email_send_log' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'mailbox_id'        => 'INT NULL',
        'ticket_id'         => 'INT NULL',
        'route'             => 'VARCHAR(30) NOT NULL',
        'provider'          => 'VARCHAR(20) NULL',
        'auth_mode'         => 'VARCHAR(20) NULL',
        'to_address'        => 'VARCHAR(255) NOT NULL',
        'subject'           => 'VARCHAR(500) NULL',
        'status'            => 'VARCHAR(10) NOT NULL',
        'error_message'     => 'TEXT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_email_templates' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'event_trigger'     => 'VARCHAR(50) NOT NULL',
        'subject_template'  => 'VARCHAR(500) NOT NULL',
        'body_template'     => 'LONGTEXT NOT NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],


    /**
     * An analyst's email signatures (discussion #80, request 3).
     *
     * PER ANALYST, ALWAYS. There is deliberately no shared or install-wide signature:
     * a signature is a person signing their own name, and one signature for a whole
     * team is either wrong for everybody or has to be filled in by merge codes anyway.
     *
     * SEVERAL ARE ALLOWED, and exactly one is the default. The default is what gets
     * inserted without being asked for — an analyst who only ever wants one signature
     * never sees a choice. Picking a different one is a deliberate act, which is what
     * keeps "several" from taxing every single reply with a decision.
     */
    'analyst_signatures' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'body'             => 'LONGTEXT NOT NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    /**
     * Which senders an email template applies to (discussion #80).
     *
     * A template with NO rows here applies to EVERYONE, and that is the state a new
     * template starts in — so an installation always has a catch-all unless somebody
     * deliberately removes it. "No rules" meaning "everyone" rather than "nobody" is
     * the whole safety property: the empty case is the permissive one.
     *
     * match_type is 'address' (someone@a.com) or 'domain' (a.com, stored without
     * the @). Selection is by SPECIFICITY, not by order: address beats domain beats
     * everyone, so display_order cannot change which template is chosen.
     */
    'ticket_email_template_rules' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'       => 'INT NOT NULL',
        'match_type'        => 'VARCHAR(10) NOT NULL',
        'match_value'       => 'VARCHAR(255) NOT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    /**
     * One merge: which ticket was folded away, and into what.
     *
     * WHY THIS TABLE EXISTS AT ALL
     * ---------------------------
     * "Whatever happened to ticket ABC?" has to have an answer years later. The
     * merged-away ticket is never deleted, so the row it points at here is what turns
     * a dead end into a redirect — and not only for humans: inbound email still
     * arrives quoting `[SDREF:ABC-…]` from notifications sent before the merge, and
     * this is the lookup that lands those replies on the surviving ticket instead of
     * on a closed one nobody reads.
     *
     * `source_ticket_number` is a SNAPSHOT, deliberately duplicating what the source
     * ticket row already says. It costs nothing and makes the record self-describing:
     * a merge log you can read without a join is a merge log people will actually
     * consult, and it survives any future decision to hard-delete very old tickets.
     *
     * `reference_mode` / `originals_mode` record the settings AS THEY WERE at the time
     * (Tickets → Settings → Merge behaviour). An admin who changes the policy next
     * month must not silently rewrite the history of merges done under the old one.
     */
    // The AI-written ticket summary, kept as a history — see freeitsm.sql for why
    // a refresh writes a new version instead of overwriting the old one.
    'ticket_ai_summaries' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'     => 'INT NOT NULL',
        // 'summary' = the standing panel; 'read' = a "read it for me" briefing.
        'kind'          => "VARCHAR(16) NOT NULL DEFAULT 'summary'",
        // Numbered per (ticket, kind).
        'version'       => 'INT NOT NULL DEFAULT 1',
        'summary'       => 'MEDIUMTEXT NOT NULL',
        'provider'      => 'VARCHAR(32) NULL',
        'model'         => 'VARCHAR(120) NULL',
        'message_count' => 'INT NOT NULL DEFAULT 0',
        'note_count'    => 'INT NOT NULL DEFAULT 0',
        // The newest message this summary read: what makes "out of date" a fact.
        'last_email_id' => 'INT NULL',
        // NULL = FreeITSM refreshed it by itself; an id = somebody pressed the button.
        'generated_by'  => 'INT NULL',
        // Cut off before it finished — said out loud rather than served as if whole.
        'truncated'     => 'TINYINT(1) NOT NULL DEFAULT 0',
        'tokens_in'     => 'INT NOT NULL DEFAULT 0',
        'tokens_out'    => 'INT NOT NULL DEFAULT 0',
        'created_at'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #396: every version of the Reply Cleanup prompt; the newest is in use. Never updated or deleted.
    'ticket_reply_cleanup_prompts' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        // NULL = the built-in default (a Reset, or the built-in text saved as it is).
        'prompt_text'      => 'MEDIUMTEXT NULL',
        // 'edit', 'reset' or 'restore'.
        'action'           => "VARCHAR(20) NOT NULL DEFAULT 'edit'",
        // For a restore: the version it copied.
        'restored_from'    => 'INT NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    'ticket_merges' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'source_ticket_id'     => 'INT NOT NULL',
        'source_ticket_number' => 'VARCHAR(50) NULL',
        'target_ticket_id'     => 'INT NOT NULL',
        'reference_mode'       => "VARCHAR(20) NOT NULL DEFAULT 'survivor'",
        'originals_mode'       => "VARCHAR(20) NOT NULL DEFAULT 'thread'",
        // Which messages moved, as a JSON array of email ids — see the same column on
        // ticket_splits for why text and not a child table. Recorded now so unmerge
        // becomes possible later; merges done BEFORE this column existed cannot be
        // reconstructed, which is the whole reason for adding it early.
        'moved_email_ids'      => 'TEXT NULL',
        // Everything ELSE the merge moved, as JSON {table: [row ids]} — notes, time
        // entries, recordings, tasks, form submissions, CMDB/problem/change links.
        // Messages alone are not a merge: unmerging without these would leave a
        // ticket's notes and logged time stranded on somebody else's ticket.
        'moved_related'        => 'TEXT NULL',
        // The system message carrying the HTML snapshot, when the originals mode made
        // one. Created by the merge rather than moved, so it is not in
        // moved_email_ids, and an unmerge has to delete it (and its file).
        'snapshot_email_id'    => 'INT NULL',
        // What the source ticket looked like before it was closed by the merge. A
        // merge sets it to the install's first closed status; putting it back to
        // "Open" would be a guess, and a wrong one for anything that had been
        // resolved before it was merged.
        'source_prev_status_id'       => 'INT NULL',
        'source_prev_closed_datetime' => 'DATETIME NULL',
        'undone_datetime'      => 'DATETIME NULL',
        'undone_by_id'         => 'INT NULL',
        'merged_by_id'         => 'INT NULL',
        'merged_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    /**
     * One split: messages that were moved OUT of a ticket into a new one.
     *
     * The mirror of ticket_merges, and needed for the same reason: "why does this
     * conversation jump from Tuesday to Friday?" must be answerable. The original
     * also carries an inline marker message where the split happened, but that is a
     * display convenience — this is the record.
     *
     * NOTE the asymmetry with merging. A merge leaves a REDIRECT, because the
     * merged-away reference is one the customer already holds and may reply to. A
     * split creates a reference nobody has ever seen, so there is nothing to redirect
     * and no equivalent of merged_into_id: both tickets stay live and independent.
     *
     * message_count is denormalised on purpose — it is the one fact you want when
     * reading the log ("four messages left here") and recomputing it later is
     * impossible once those messages have moved on again.
     */
    'ticket_splits' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'source_ticket_id'     => 'INT NOT NULL',
        'source_ticket_number' => 'VARCHAR(50) NULL',
        'new_ticket_id'        => 'INT NOT NULL',
        'new_ticket_number'    => 'VARCHAR(50) NULL',
        'message_count'        => 'INT NOT NULL DEFAULT 0',
        // EXACTLY which messages moved, as a JSON array of email ids. A count alone
        // cannot be undone: you would have to guess which rows to send back, and
        // guessing wrong scatters a conversation across two tickets permanently.
        //
        // Stored as text rather than a child table on purpose. This list is only ever
        // read whole ("undo this split") — never joined, filtered or aggregated — and
        // a child table with an FK to `emails` would CASCADE the record away the day
        // one of those messages is deleted, which is precisely when you most want to
        // know what happened.
        'moved_email_ids'      => 'TEXT NULL',
        // The system message left behind in the original thread, so an undo can
        // remove it rather than leaving a marker pointing at a split that no longer
        // exists.
        'marker_email_id'      => 'INT NULL',
        'undone_datetime'      => 'DATETIME NULL',
        'undone_by_id'         => 'INT NULL',
        'split_by_id'          => 'INT NULL',
        'split_datetime'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    /**
     * Canned responses an ANALYST inserts into a reply by hand.
     *
     * Not to be confused with `ticket_email_templates` directly above, which is the
     * automated mail the SYSTEM sends a requester on an event ("your ticket has been
     * logged"). Nobody clicks those. These are the opposite: a human picks one
     * mid-conversation because they have typed it two hundred times already.
     *
     * TWO nullable columns, and they mean DIFFERENT things — read carefully:
     *
     *   analyst_id  NULL = a SHARED team template, curated on the settings tab under
     *                      Cap::TICKETS_REPLY_TEMPLATES. Set = one analyst's private
     *                      template, saved straight from the reply box, visible to
     *                      nobody else — not even to an administrator's picker.
     *   tenant_id   NULL = a global default shared by every company. Set = a template
     *                      one company added for itself. This is the *config* meaning
     *                      of tenant_id (as ticket_types), NOT the scoped-data meaning
     *                      used by `tickets`. Resolved via getTenantConfigRows().
     *
     * A private template is therefore analyst_id = me, and a global shared one is both
     * columns NULL. The pair is never a wildcard: reads filter on both axes.
     */
    'ticket_reply_templates' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'body'              => 'LONGTEXT NOT NULL',
        'analyst_id'        => 'INT NULL',
        'tenant_id'         => 'INT NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #565: the departments a shared reply template is shown on (none = every ticket).
    'ticket_reply_template_departments' => [
        'template_id'       => 'INT NOT NULL',
        'department_id'     => 'INT NOT NULL',
    ],

    // GH #564: a private reply template suggested for everyone, waiting for (or past) a
    // decision by somebody with Manage the shared reply templates. name/body are a copy.
    'ticket_reply_template_suggestions' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'         => 'INT NULL',
        'analyst_id'          => 'INT NULL',
        'name'                => 'VARCHAR(100) NOT NULL',
        'body'                => 'LONGTEXT NOT NULL',
        'department_ids'      => 'TEXT NULL',
        'note'                => 'VARCHAR(500) NULL',
        'status'              => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'decided_by'          => 'INT NULL',
        'decided_datetime'    => 'DATETIME NULL',
        'decline_reason'      => 'VARCHAR(500) NULL',
        'shared_template_id'  => 'INT NULL',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #563: a reply or forward started and not yet sent. One per analyst + ticket + mode;
    // only its author reads it. See includes/ticket_reply_drafts.php.
    'ticket_reply_drafts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'ticket_id'         => 'INT NOT NULL',
        'mode'              => 'VARCHAR(10) NOT NULL',
        'to_addresses'      => 'VARCHAR(2000) NULL',
        'cc_addresses'      => 'VARCHAR(2000) NULL',
        'subject'           => 'VARCHAR(255) NULL',
        'body'              => 'LONGTEXT NULL',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_csat_responses' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'          => 'INT NOT NULL',
        'token'              => 'VARCHAR(64) NOT NULL',
        'sent_datetime'      => 'DATETIME NULL',
        'responded_datetime' => 'DATETIME NULL',
        'rating'             => 'TINYINT NULL',
        'comment'            => 'TEXT NULL',
        'analyst_id'         => 'INT NULL',
        'created_at'         => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // PR #166 - which chat a rating request was asked in (NULL = emailed).
        'channel_id'         => 'INT NULL',
        'channel_from'       => 'VARCHAR(255) NULL',
        // GH #301 - the optional one reminder; the site address the survey's link used.
        'reminder_sent_datetime' => 'DATETIME NULL',
        'link_base'          => 'VARCHAR(255) NULL',
        // 1 = `token` holds the link token's SHA-256, not the token (includes/csat.php).
        'token_is_hash'      => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // GH #301: surveys waiting out "Delay before sending" (unique per ticket - db_verify_indexes.php).
    // GH #277: who watches a ticket (unique per ticket + analyst - db_verify_indexes.php).
    'ticket_watchers' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'added_by_id'      => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // GH #432: end users copied on a ticket's emails (unique per ticket + person - db_verify_indexes.php).
    'ticket_participants' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'user_id'          => 'INT NOT NULL',
        'added_by_id'      => 'INT NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'analyst'",
        'added_datetime'   => 'DATETIME NOT NULL',
    ],

    'csat_queue' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'due_datetime'     => 'DATETIME NOT NULL',
        'analyst_id'       => 'INT NULL',
        'link_base'        => 'VARCHAR(255) NULL',   // the site address it was closed from (no request when the job sends)
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    'ticket_rota_shifts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'start_time'        => 'TIME NOT NULL',
        'end_time'          => 'TIME NOT NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rota_locations' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_rota_entries' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'rota_date'         => 'DATE NOT NULL',
        'shift_id'          => 'INT NOT NULL',
        'location_id'       => 'INT NULL',
        'is_on_call'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Generated asset tag counters (PR #164) - ticket_number_counters' shape,
    // and the same ⚠️: counter_key is the PK, declared in db_verify.php's
    // $primaryKeys map, not here.
    'asset_tag_counters' => [
        'counter_key'       => 'VARCHAR(64) NOT NULL',
        'next_value'        => 'BIGINT NOT NULL DEFAULT 1',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    // GH #229: label designs and the fonts uploaded for them.
    'asset_label_designs' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'stock_json'       => 'TEXT NOT NULL',
        'design_json'      => 'MEDIUMTEXT NOT NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'version'          => 'INT NOT NULL DEFAULT 1',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_by'       => 'INT NULL',
        'updated_datetime' => 'DATETIME NULL',
    ],
    'asset_label_fonts' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'original_name'    => 'VARCHAR(255) NULL',
        'stored_name'      => 'VARCHAR(100) NOT NULL',
        'format'           => 'VARCHAR(10) NOT NULL',
        'size_bytes'       => 'INT NOT NULL DEFAULT 0',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'assets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'hostname'          => 'VARCHAR(50) NULL',
        'manufacturer'      => 'VARCHAR(50) NULL',
        'model'             => 'VARCHAR(50) NULL',
        'memory'            => 'BIGINT NULL',
        'service_tag'       => 'VARCHAR(50) NULL',
        'operating_system'  => 'VARCHAR(50) NULL',
        'feature_release'   => 'VARCHAR(10) NULL',
        'build_number'      => 'VARCHAR(50) NULL',
        'cpu_name'          => 'VARCHAR(250) NULL',
        'speed'             => 'BIGINT NULL',
        'bios_version'      => 'VARCHAR(20) NULL',
        'first_seen'        => 'DATETIME NULL',
        'last_seen'         => 'DATETIME NULL',
        'asset_type_id'     => 'INT NULL',
        'asset_status_id'   => 'INT NULL',
        'location_id'       => 'INT NULL',
        'domain'            => 'VARCHAR(100) NULL',
        'logged_in_user'    => 'VARCHAR(100) NULL',
        'last_boot_utc'     => 'DATETIME NULL',
        'tpm_version'       => 'VARCHAR(50) NULL',
        'bitlocker_status'  => 'VARCHAR(20) NULL',
        'gpu_name'          => 'VARCHAR(250) NULL',
        'purchase_date'     => 'DATE NULL',
        'purchase_cost'     => 'DECIMAL(12,2) NULL',
        'purchase_cost_basis' => 'VARCHAR(5) NULL',   // GH #403: net / gross / NULL = not specified
        'supplier_id'       => 'INT NULL',
        'cost_centre_id'  => 'INT NULL',   // GH #160: the cost centre it is charged to - see includes/cost_centre_assign.php
        'order_number'      => 'VARCHAR(100) NULL',
        'warranty_expiry'   => 'DATE NULL',
        'lease_start'       => 'DATE NULL',   // when a leased asset's lease began (3.5.0)
        'lease_expiry'      => 'DATE NULL',
        'retired_datetime'  => 'DATETIME NULL',      // when it moved into a retired status - see freeitsm.sql
        'retired_reason'    => 'VARCHAR(255) NULL',
        // Multi-tenancy: the company this asset belongs to (NULL = Default).
        'tenant_id'         => 'INT NULL',
        // QR labels (#935). asset_tag is the printed human number, unique per
        // company in application code (a UNIQUE index can't hold it — NULL
        // tenant_id defeats it). qr_token is what the QR encodes.
        'asset_tag'         => 'VARCHAR(64) NULL',
        'qr_token'          => 'VARCHAR(64) NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'asset_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'tag_code'          => 'VARCHAR(10) NULL',   // discussion #521: {TYPE} in generated asset tags
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'icon_id'           => 'INT NULL',
        'cmdb_class_id'     => 'INT NULL',   // GH #201: the class "Create linked CI" makes; NULL = not mapped
        // Multi-tenancy config: NULL = global default type, set = a company's own.
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'asset_status_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_retired'        => 'TINYINT(1) NOT NULL DEFAULT 0',   // assets in it have left the estate - see freeitsm.sql
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        // Multi-tenancy config: NULL = global default status, set = a company's own.
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Arbitrary-depth physical location tree (adjacency list). Self-ref FK +
    // parent index added in the post-schema section below.
    'asset_locations' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'parent_id'         => 'INT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        // Multi-tenancy SCOPED DATA (not a config list, unlike the two lists
        // above): a company's sites are entirely its own, so NULL = the Default
        // company's, set = that company's. Read via activeTenantFilter().
        'tenant_id'         => 'INT NULL',
        // 2.6.0: a location every company can pick (a shared data centre or
        // head office). Stored with tenant_id NULL. See includes/asset_locations.php.
        'is_shared'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Who is holding an asset. EITHER a requester (user_id) OR a member of the
    // desk (analyst_id) - never both, never neither. TicketsService' sibling
    // AssetsService enforces that; the database cannot, because a CHECK across
    // two columns is not portable to the MySQL versions this supports.
    //
    // 🔴 user_id is NULLABLE, and was not. Assets could only ever be assigned to
    // a requester, and analysts are not requesters - on a real install most of
    // the desk had no `users` row at all, so an analyst holding a laptop could
    // not be recorded. api/system/db_verify.php relaxes the column on existing
    // installs, the same probe-then-MODIFY it has used five times before.
    'users_assets' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'                   => 'INT NULL',
        'analyst_id'                => 'INT NULL',
        'asset_id'                  => 'INT NOT NULL',
        'assigned_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'assigned_by_analyst_id'    => 'INT NULL',
        'notes'                     => 'VARCHAR(500) NULL',
        'expected_return_date'      => 'DATE NULL',
        // Where the assignment came from: AssetAssignmentSource (GH #335) - what
        // decides which holders Intune may move. NULL = from before the column.
        'assigned_source'           => 'VARCHAR(16) NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Check-in / check-out custody trail. FK + index in post-schema section.
    'asset_checkout_log' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'              => 'INT NOT NULL',
        'user_id'               => 'INT NULL',
        'user_name'             => 'VARCHAR(150) NULL',
        'action'                => 'VARCHAR(10) NOT NULL',
        'expected_return_date'  => 'DATE NULL',
        'analyst_id'            => 'INT NULL',
        'notes'                 => 'VARCHAR(500) NULL',
        'action_datetime'       => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_history' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'          => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',
        'field_name'        => 'VARCHAR(100) NOT NULL',
        'old_value'         => 'VARCHAR(500) NULL',
        'new_value'         => 'VARCHAR(500) NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // REST inventory (#194 Part B). Which analyst - an integration's service account -
    // owns a source name in a company: the first to write it. A rotated key acts as
    // the same analyst, so it keeps the source.
    'asset_inventory_source_owners' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'source'           => 'VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        'owner_analyst_id' => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // Which asset each (source, the tool's own device reference) is linked to.
    'asset_inventory_sources' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'          => 'INT NOT NULL',
        'tenant_id'         => 'INT NOT NULL',
        'source'            => 'VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        'source_device_ref' => 'VARCHAR(128) COLLATE utf8mb4_bin NOT NULL',
    ],
    'asset_inventory_sections' => [
        'id'=>'INT NOT NULL AUTO_INCREMENT', 'inventory_source_id'=>'INT NOT NULL',
        'section_name'=>'VARCHAR(32) NOT NULL', 'observed_at'=>'DATETIME NULL', 'imported_at'=>'DATETIME NULL',
        'imported_by_id'=>'INT NULL', 'fingerprint'=>'CHAR(64) NULL',
        // GH #200 Part B: what the last attempt at this section came to.
        'last_outcome'=>'VARCHAR(16) NULL', 'last_error'=>'VARCHAR(500) NULL', 'last_attempt_at'=>'DATETIME NULL',
    ],

    'asset_disks' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'      => 'INT NOT NULL',
        'drive'         => 'VARCHAR(10) NULL',
        'label'         => 'VARCHAR(100) NULL',
        'file_system'   => 'VARCHAR(20) NULL',
        'size_bytes'    => 'BIGINT NULL',
        'free_bytes'    => 'BIGINT NULL',
        'used_percent'  => 'DECIMAL(5,1) NULL',
        'source'        => "VARCHAR(64) NOT NULL DEFAULT 'agent'",
        'observed_at'=>'DATETIME NULL',
        'imported_at'=>'DATETIME NULL',
        'external_id'=>'VARCHAR(128) COLLATE utf8mb4_bin NULL',
    ],

    // The physical drives themselves, as opposed to the lettered volumes above.
    //
    // WHY A SECOND TABLE. asset_disks describes a VOLUME — a drive letter, a
    // label, how full it is — and is rewritten on every report. A physical disk
    // is a different thing with a different lifetime: one NVMe stick can carry
    // C: and D:, and one volume can span two disks. Squeezing both into
    // asset_disks would mean half the columns being NULL in every row and no
    // honest answer to "how many drives are in this machine".
    //
    // 🔑 THE SERIAL IS THE POINT. The agent has collected model/serial/size/
    // media/interface since the beginning and the server threw all of it away —
    // asset_disks had nowhere to put it. It is what you need when a drive fails
    // under warranty, and what an auditor asks for when a machine is disposed
    // of (discussion #97).
    'asset_physical_disks' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'       => 'INT NOT NULL',
        'model'          => 'VARCHAR(255) NULL',
        'serial'         => 'VARCHAR(100) NULL',
        'size_bytes'     => 'BIGINT NULL',
        'media_type'     => 'VARCHAR(100) NULL',
        // Not `interface`: harmless in MySQL, but a reserved word in enough of
        // the places this name gets copied to that the suffix is cheap insurance.
        'interface_type' => 'VARCHAR(50) NULL',
    ],

    // Drives you have told FreeITSM you do not want to look at.
    //
    // 🔴 A RULE, NOT A FLAG ON THE DISK ROW. asset_physical_disks is cleared and
    // rewritten on EVERY agent report, so a `hidden` column there would be gone
    // by the next scheduled run — hours later, silently, and looking exactly
    // like the button never worked. The same reasoning rules out remembering a
    // disk's id: those are reissued on every report too (watched go 9/10 → 11/12
    // between two runs of the same machine).
    //
    // 🔑 MATCHED EXACTLY on model AND size, both NULL-safe, with no "any size"
    // wildcard. Ed's rule about the drive serial applies here as well: a clever
    // rule is one that behaves unpredictably on data nobody has seen yet. If a
    // "Microsoft Virtual Disk" shows up at a different size it stays visible
    // until somebody hides that one too, which is the answer you can predict.
    //
    // asset_id NULL = every asset ("hide others like this"); set = this one only.
    'asset_disk_hide_rules' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NULL',
        'asset_id'              => 'INT NULL',
        'model'                 => 'VARCHAR(255) NULL',
        'size_bytes'            => 'BIGINT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_network_adapters' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'      => 'INT NOT NULL',
        'name'          => 'VARCHAR(255) NULL',
        'mac_address'   => 'VARCHAR(17) NULL',
        'ip_address'    => 'VARCHAR(45) NULL',
        'subnet_mask'   => 'VARCHAR(45) NULL',
        'gateway'       => 'VARCHAR(45) NULL',
        'dhcp_enabled'  => 'TINYINT(1) NULL',
        'observed_at'=>'DATETIME NULL',
        'imported_at'=>'DATETIME NULL',
        'external_id'=>'VARCHAR(128) COLLATE utf8mb4_bin NULL',
        'source'=>"VARCHAR(64) NOT NULL DEFAULT 'agent'",
    ],

    'asset_devices' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'          => 'INT NOT NULL',
        'device_class'      => 'VARCHAR(100) NULL',
        'device_name'       => 'VARCHAR(255) NOT NULL',
        'status'            => 'VARCHAR(20) NULL',
        'manufacturer'      => 'VARCHAR(255) NULL',
        'driver_version'    => 'VARCHAR(50) NULL',
        'driver_date'       => 'DATE NULL',
    ],

    // --- Custom asset fields (docs/design/flexible-asset-fields.md) ---------
    // The catalogue, the sets that bundle fields, the two ways a set attaches
    // (to a type, or to one asset), and the answers.

    'asset_fields' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'         => 'VARCHAR(100) NOT NULL',
        'label'             => 'VARCHAR(150) NOT NULL',
        'field_type'        => 'VARCHAR(20) NOT NULL',
        'config'            => 'LONGTEXT NULL',
        'help_text'         => 'VARCHAR(500) NULL',
        'is_unique'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_searchable'     => 'TINYINT(1) NOT NULL DEFAULT 0',
        'show_in_list'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'tenant_id'         => 'INT NULL',
        'is_deleted'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_field_options' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'          => 'INT NOT NULL',
        'option_value'      => 'VARCHAR(255) NOT NULL',
        'colour'            => 'VARCHAR(7) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
    ],

    'asset_field_sets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(150) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'tenant_id'         => 'INT NULL',
        'is_deleted'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_field_set_fields' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'set_id'            => 'INT NOT NULL',
        'field_id'          => 'INT NOT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'is_required'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'default_value'     => 'VARCHAR(255) NULL',
    ],

    'asset_type_field_sets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_type_id'     => 'INT NOT NULL',
        'set_id'            => 'INT NOT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
    ],

    // GH #200 part C: physical connections between assets, one row per source.
    'asset_connections' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'            => 'INT NOT NULL',
        'connected_asset_id'  => 'INT NOT NULL',
        'source'              => 'VARCHAR(64) NOT NULL',
        'connected_at'        => 'DATETIME NOT NULL',
        'first_observed_at'   => 'DATETIME NULL',
        'last_observed_at'    => 'DATETIME NULL',
        'disconnected_at'     => 'DATETIME NULL',
        'confirmed_by_id'     => 'INT NULL',
        'disconnected_by_id'  => 'INT NULL',
    ],

    // GH #201: the asset <-> CI link, one row per period of being linked (never deleted).
    'asset_ci_links' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'          => 'INT NOT NULL',
        'original_asset_id' => 'INT NOT NULL',
        'asset_name'        => 'VARCHAR(255) NULL',
        'cmdb_object_id'    => 'INT NOT NULL',
        'linked_at'         => 'DATETIME NOT NULL',
        'linked_by_id'      => 'INT NULL',
        'link_source'       => "VARCHAR(80) NOT NULL DEFAULT 'ui'",
        'unlinked_at'       => 'DATETIME NULL',
        'unlinked_by_id'    => 'INT NULL',
        'unlink_source'     => 'VARCHAR(80) NULL',
        'unlink_reason'     => 'VARCHAR(20) NULL',
        'ci_name'           => 'VARCHAR(255) NULL',
        'ci_class_name'     => 'VARCHAR(150) NULL',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    // #607: virtual machines turned into assets (Assets -> Servers). One VM, one asset.
    'asset_vm_links' => [
        'id'              => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'        => 'INT NOT NULL',
        'vm_key'          => 'VARCHAR(191) NOT NULL',
        'source'          => 'VARCHAR(20) NOT NULL',
        'vm_name'         => 'VARCHAR(255) NULL',
        'linked_how'      => "VARCHAR(10) NOT NULL DEFAULT 'created'",
        'linked_by_id'    => 'INT NULL',
        'linked_datetime' => 'DATETIME NOT NULL',
    ],

    // GH #200 part D: matching cases kept for a person to decide.
    'asset_review_items' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'kind'             => 'VARCHAR(32) NOT NULL',
        'match_key'        => 'VARCHAR(191) NOT NULL',
        'asset_id'         => 'INT NULL',
        'other_asset_id'   => 'INT NULL',
        'source'           => 'VARCHAR(64) NULL',
        'detail'           => 'VARCHAR(1000) NULL',
        'first_seen_at'    => 'DATETIME NOT NULL',
        'last_seen_at'     => 'DATETIME NOT NULL',
        'status'           => "VARCHAR(16) NOT NULL DEFAULT 'open'",
        'resolved_by_id'   => 'INT NULL',
        'resolved_at'      => 'DATETIME NULL',
    ],

    // GH #200 part D: manufacturer and model names shown one way ("HP").
    'asset_name_mappings' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'field'          => 'VARCHAR(16) NOT NULL',
        'from_value'     => 'VARCHAR(100) NOT NULL',
        'to_value'       => 'VARCHAR(100) NOT NULL',
        'created_by_id'  => 'INT NULL',
        'created_at'     => 'DATETIME NOT NULL',
    ],

    // GH #658: a person's field set by hand that the directory import keeps (manager_id).
    'user_protected_fields' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'          => 'INT NOT NULL',
        'field_name'       => 'VARCHAR(32) NOT NULL',
        'protected_by_id'  => 'INT NULL',
        'protected_at'     => 'DATETIME NOT NULL',
        'reported_value'   => 'VARCHAR(255) NULL',
        'reported_at'      => 'DATETIME NULL',
    ],

    // GH #200 part D: values a person set that no reporting tool may overwrite.
    'asset_protected_fields' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'         => 'INT NOT NULL',
        'field_name'       => 'VARCHAR(32) NOT NULL',
        'protected_by_id'  => 'INT NULL',
        'protected_at'     => 'DATETIME NOT NULL',
        'reported_value'   => 'VARCHAR(255) NULL',
        'reported_source'  => 'VARCHAR(64) NULL',
        'reported_at'      => 'DATETIME NULL',
    ],

    // GH #200 part D: what a merged-away asset's label and REST id still find.
    'asset_merges' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'merged_asset_id'    => 'INT NOT NULL',
        'into_asset_id'      => 'INT NOT NULL',
        'tenant_id'          => 'INT NULL',
        'merged_hostname'    => 'VARCHAR(50) NULL',
        'merged_service_tag' => 'VARCHAR(50) NULL',
        'merged_asset_tag'   => 'VARCHAR(64) NULL',
        'merged_qr_token'    => 'VARCHAR(64) NULL',
        'merged_by_id'       => 'INT NULL',
        'merged_at'          => 'DATETIME NOT NULL',
        'summary'            => 'TEXT NULL',
    ],

    // GH #200: built-in sections and tabs per asset type. No row = shown.
    'asset_type_layout' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_type_id'     => 'INT NOT NULL',
        'item_kind'         => 'VARCHAR(10) NOT NULL',
        'item_key'          => 'VARCHAR(32) NOT NULL',
        'is_shown'          => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
    ],

    // GH #404: expected fields per asset type, and per-asset Not applicable.
    'asset_type_expected_fields' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_type_id'     => 'INT NOT NULL',
        'field_key'         => 'VARCHAR(40) NOT NULL',
    ],

    'asset_field_not_applicable' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'          => 'INT NOT NULL',
        'field_key'         => 'VARCHAR(40) NOT NULL',
        'set_by_analyst_id' => 'INT NULL',
        'set_datetime'      => 'DATETIME NULL',
    ],

    'asset_field_set_assets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'              => 'INT NOT NULL',
        'set_id'                => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_field_values' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'asset_id'      => 'INT NOT NULL',
        'field_id'      => 'INT NOT NULL',
        'seq'           => 'INT NOT NULL DEFAULT 0',
        'value_text'    => 'TEXT NULL',
        'value_number'  => 'DECIMAL(20,4) NULL',
        'value_date'    => 'DATETIME NULL',
        'value_boolean' => 'TINYINT(1) NULL',
        'value_ref_id'  => 'INT NULL',
    ],

    // --- Asset import (docs/design/flexible-asset-fields.md §6) -------------

    'asset_import_profiles' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'target'                => "VARCHAR(20) NOT NULL DEFAULT 'asset'",
        'source_kind'           => "VARCHAR(10) NOT NULL DEFAULT 'csv'",
        'source_config'         => 'LONGTEXT NULL',
        'match_keys'            => 'LONGTEXT NULL',
        'on_missing'            => "VARCHAR(20) NOT NULL DEFAULT 'ignore'",
        'on_unknown_option'     => "VARCHAR(10) NOT NULL DEFAULT 'reject'",
        'write_mode'            => "VARCHAR(10) NOT NULL DEFAULT 'fill'",
        'default_asset_type_id' => 'INT NULL',
        'default_status_id'     => 'INT NULL',
        'apply_field_set_id'    => 'INT NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'tenant_id'             => 'INT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_import_mappings' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'profile_id'  => 'INT NOT NULL',
        'source_key'  => 'VARCHAR(255) NOT NULL',
        'target_kind' => 'VARCHAR(10) NOT NULL',
        'target_key'  => 'VARCHAR(100) NOT NULL',
        'transform'   => 'LONGTEXT NULL',
    ],

    'asset_import_runs' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'profile_id'              => 'INT NULL',
        'mode'                    => "VARCHAR(10) NOT NULL DEFAULT 'live'",
        'status'                  => "VARCHAR(12) NOT NULL DEFAULT 'running'",
        'source_name'             => 'VARCHAR(255) NULL',
        'stored_file'             => 'VARCHAR(255) NULL',
        'started_datetime'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime'       => 'DATETIME NULL',
        'seen_count'              => 'INT NOT NULL DEFAULT 0',
        'created_count'           => 'INT NOT NULL DEFAULT 0',
        'updated_count'           => 'INT NOT NULL DEFAULT 0',
        'unchanged_count'         => 'INT NOT NULL DEFAULT 0',
        'conflict_count'          => 'INT NOT NULL DEFAULT 0',
        'skipped_count'           => 'INT NOT NULL DEFAULT 0',
        'error_count'             => 'INT NOT NULL DEFAULT 0',
        'message'                 => 'TEXT NULL',
        'triggered_by_analyst_id' => 'INT NULL',
        'tenant_id'               => 'INT NULL',
    ],

    'asset_import_run_entries' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'run_id'            => 'INT NOT NULL',
        'row_number'        => 'INT NULL',
        'action'            => 'VARCHAR(16) NOT NULL',
        'asset_id'          => 'INT NULL',
        'source_ref'        => 'VARCHAR(255) NULL',
        'display_name'      => 'VARCHAR(255) NULL',
        'detail'            => 'VARCHAR(1000) NULL',
        'raw_row'           => 'LONGTEXT NULL',
        'resolved_datetime' => 'DATETIME NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'asset_dashboard_widgets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(100) NOT NULL',
        'description'           => 'VARCHAR(255) NULL',
        'chart_type'            => "VARCHAR(20) NOT NULL DEFAULT 'bar'",
        'aggregate_property'    => 'VARCHAR(50) NOT NULL',
        'is_status_filterable'  => 'TINYINT(1) NOT NULL DEFAULT 1',
        'default_status_id'     => 'INT NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'analyst_dashboard_widgets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'widget_id'         => 'INT NOT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'status_filter_id'  => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'ticket_dashboard_widgets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(100) NOT NULL',
        'description'           => 'VARCHAR(255) NULL',
        'chart_type'            => "VARCHAR(20) NOT NULL DEFAULT 'bar'",
        'aggregate_property'    => 'VARCHAR(50) NOT NULL',
        'series_property'       => 'VARCHAR(20) NULL DEFAULT NULL',
        'is_status_filterable'  => 'TINYINT(1) NOT NULL DEFAULT 1',
        'default_status'        => 'VARCHAR(50) NULL',
        'date_range'            => 'VARCHAR(20) NULL DEFAULT NULL',
        'department_filter'     => 'JSON NULL',
        'time_grouping'         => 'VARCHAR(10) NULL DEFAULT NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'analyst_ticket_dashboard_widgets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'widget_id'         => 'INT NOT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'status_filter'     => 'VARCHAR(50) NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'software_dashboard_widgets' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'title'                     => 'VARCHAR(100) NOT NULL',
        'description'               => 'VARCHAR(255) NULL',
        'chart_type'                => "VARCHAR(20) NOT NULL DEFAULT 'bar'",
        'aggregate_property'        => "VARCHAR(50) NOT NULL DEFAULT 'version_distribution'",
        'app_id'                    => 'INT NULL',
        'exclude_system_components' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'             => 'INT NOT NULL DEFAULT 0',
        'is_active'                 => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'          => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'analyst_software_dashboard_widgets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'widget_id'         => 'INT NOT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'servers' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'vm_id'                 => 'VARCHAR(100) NOT NULL',
        'name'                  => 'VARCHAR(255) NULL',
        'power_state'           => 'VARCHAR(20) NULL',
        'memory_gb'             => 'DECIMAL(10,2) NULL',
        'num_cpu'               => 'INT NULL',
        'ip_address'            => 'VARCHAR(50) NULL',
        'hard_disk_size_gb'     => 'DECIMAL(10,2) NULL',
        'host'                  => 'VARCHAR(255) NULL',
        'cluster'               => 'VARCHAR(255) NULL',
        'guest_os'              => 'VARCHAR(255) NULL',
        'last_synced'           => 'DATETIME NULL',
        'raw_data'              => 'LONGTEXT NULL',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    // Proxmox VE servers (several per install). Passwords are encrypted at rest.
    'proxmox_connections' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'host'                  => 'VARCHAR(255) NOT NULL',
        'username'              => 'VARCHAR(100) NOT NULL',
        'password_enc'          => 'LONGTEXT NULL',
        'verify_ssl'            => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sync_interval_minutes' => 'INT NOT NULL DEFAULT 60',
        'last_sync_datetime'    => 'DATETIME NULL',
        'last_sync_status'      => 'VARCHAR(20) NULL',
        'last_sync_message'     => 'TEXT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    'proxmox_nodes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'     => 'INT NOT NULL',
        'node_name'         => 'VARCHAR(100) NOT NULL',
        'cluster_name'      => 'VARCHAR(100) NULL',
        'status'            => 'VARCHAR(20) NULL',
        'cpu_cores'         => 'INT NULL',
        'memory_mb'         => 'INT NULL',
        'last_seen_datetime'=> 'DATETIME NULL',
    ],

    'proxmox_vms' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'     => 'INT NOT NULL',
        'vmid'              => 'INT NOT NULL',
        'vm_type'           => 'VARCHAR(10) NOT NULL',
        'node_name'         => 'VARCHAR(100) NULL',
        'cluster_name'      => 'VARCHAR(100) NULL',
        'name'              => 'VARCHAR(255) NULL',
        'status'            => 'VARCHAR(20) NULL',
        'vcpus'             => 'INT NULL',
        'memory_mb'         => 'INT NULL',
        'disk_gb'           => 'DECIMAL(10,2) NULL',
        'os_type'           => 'VARCHAR(50) NULL',
        'ip_addresses'      => 'TEXT NULL',
        'mac_addresses'     => 'TEXT NULL',
        'details_json'      => 'LONGTEXT NULL',
        'last_seen_datetime'=> 'DATETIME NULL',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    // VMware Cloud Director servers (several per install). Passwords are encrypted at rest.
    'vcloud_connections' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'host'                  => 'VARCHAR(255) NOT NULL',
        'org'                   => 'VARCHAR(100) NOT NULL',
        'username'              => 'VARCHAR(100) NOT NULL',
        'password_enc'          => 'LONGTEXT NULL',
        'api_version'           => "VARCHAR(10) NOT NULL DEFAULT '38.0'",
        'verify_ssl'            => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sync_interval_minutes' => 'INT NOT NULL DEFAULT 60',
        'last_sync_datetime'    => 'DATETIME NULL',
        'last_sync_status'      => 'VARCHAR(20) NULL',
        'last_sync_message'     => 'TEXT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    'vcloud_vms' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'     => 'INT NOT NULL',
        'vm_uuid'           => 'VARCHAR(64) NOT NULL',
        'name'              => 'VARCHAR(255) NULL',
        'org_vdc'           => 'VARCHAR(255) NULL',
        'vapp_name'         => 'VARCHAR(255) NULL',
        'status'            => 'VARCHAR(20) NULL',
        'vcpus'             => 'INT NULL',
        'memory_mb'         => 'INT NULL',
        'disk_gb'           => 'DECIMAL(10,2) NULL',
        'ip_addresses'      => 'TEXT NULL',
        'mac_addresses'     => 'TEXT NULL',
        'details_json'      => 'LONGTEXT NULL',
        'last_seen_datetime'=> 'DATETIME NULL',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
    ],

    'vcloud_edge_gateways' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'     => 'INT NOT NULL',
        'gateway_id'        => 'VARCHAR(64) NOT NULL',
        'name'              => 'VARCHAR(255) NULL',
        'org_vdc'           => 'VARCHAR(255) NULL',
        'status'            => 'VARCHAR(20) NULL',
        'uplink_ips'        => 'TEXT NULL',
        'details_json'      => 'LONGTEXT NULL',
        'last_seen_datetime'=> 'DATETIME NULL',
    ],

    // GH #199 Part A: the virtual estate (see database/freeitsm.sql).
    'virt_connections' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'name'                       => 'VARCHAR(150) NOT NULL',
        'source_kind'                => "VARCHAR(20) NOT NULL DEFAULT 'hyperv'",
        'tenant_id'                  => 'INT NULL',
        'expected_interval_minutes'  => 'INT NOT NULL DEFAULT 15',
        'grace_minutes'              => 'INT NOT NULL DEFAULT 15',
        'retention_days'             => 'INT NULL',
        'api_key_id'                 => 'INT NULL',
        'is_active'                  => 'TINYINT(1) NOT NULL DEFAULT 1',
        'last_report_at'             => 'DATETIME NULL',
        'last_observed_at'           => 'DATETIME NULL',
        'last_outcome'               => 'VARCHAR(20) NULL',
        'last_summary'               => 'VARCHAR(1000) NULL',
        'collector_json'             => 'TEXT NULL',
        'created_by_id'              => 'INT NULL',
        'created_datetime'           => 'DATETIME NULL',
        'is_demo'                    => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the Virtualisation demo (System -> Demo Data)
        'stale_alerted_at'           => 'DATETIME NULL',   // #296 review: the "stopped reporting" bell was sent (virt_watch job)
    ],

    'virt_clusters' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'tenant_id'                  => 'INT NULL',
        'external_id'                => 'VARCHAR(100) NOT NULL',
        'name'                       => 'VARCHAR(255) NULL',
        'quorum_type'                => 'VARCHAR(100) NULL',
        'witness'                    => 'VARCHAR(255) NULL',
        'storage_last_attempted_at'   => 'DATETIME NULL',
        'storage_last_observed_at'    => 'DATETIME NULL',
        'storage_read_error'          => 'VARCHAR(300) NULL',
        'storage_failing_since'       => 'DATETIME NULL',
        'storage_failed_runs'         => 'INT NOT NULL DEFAULT 0',
        'storage_alerted_at'          => 'DATETIME NULL',
        'first_seen_at'              => 'DATETIME NULL',
        'last_seen_observed_at'      => 'DATETIME NULL',
        'not_seen_since'             => 'DATETIME NULL',
        'not_confirmed_since'        => 'DATETIME NULL',
    ],

    'virt_storage_volumes' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'             => 'INT NOT NULL',
        'tenant_id'                 => 'INT NULL',
        'cluster_id'                => 'INT NOT NULL',
        'external_id'               => 'VARCHAR(100) NOT NULL',
        'resource_id'               => 'VARCHAR(191) NOT NULL',
        'volume_id'                 => 'VARCHAR(191) NOT NULL',
        'name'                      => 'VARCHAR(255) NULL',
        'path'                      => 'VARCHAR(500) NULL',
        'filesystem'                => 'VARCHAR(60) NULL',
        'state'                     => 'VARCHAR(30) NULL',
        'coordinator_node'          => 'VARCHAR(255) NULL',
        'total_bytes'               => 'BIGINT NULL',
        'free_bytes'                => 'BIGINT NULL',
        'used_bytes'                => 'BIGINT NULL',
        'first_seen_at'             => 'DATETIME NULL',
        'last_seen_observed_at'      => 'DATETIME NULL',
        'not_seen_since'            => 'DATETIME NULL',
        'not_confirmed_since'        => 'DATETIME NULL',
    ],

    'virt_hosts' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'tenant_id'                  => 'INT NULL',
        'external_id'                => 'VARCHAR(100) NOT NULL',
        'identity_kind'              => "VARCHAR(10) NOT NULL DEFAULT 'source'",
        'name'                       => 'VARCHAR(255) NULL',
        'cluster_id'                 => 'INT NULL',
        'node_state'                 => 'VARCHAR(30) NULL',
        'os_version'                 => 'VARCHAR(100) NULL',
        'cpu_count'                  => 'INT NULL',
        'memory_bytes'               => 'BIGINT NULL',
        'first_seen_at'              => 'DATETIME NULL',
        'last_seen_observed_at'      => 'DATETIME NULL',
        'not_seen_since'             => 'DATETIME NULL',
        'not_confirmed_since'        => 'DATETIME NULL',
    ],

    'virt_cluster_roles' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'tenant_id'                  => 'INT NULL',
        'external_id'                => 'VARCHAR(100) NOT NULL',
        'name'                       => 'VARCHAR(255) NULL',
        'cluster_id'                 => 'INT NULL',
        'role_type'                  => 'VARCHAR(60) NULL',
        'owner_host_id'              => 'INT NULL',
        'state'                      => 'VARCHAR(30) NULL',
        'preferred_owners_json'      => 'TEXT NULL',
        'first_seen_at'              => 'DATETIME NULL',
        'last_seen_observed_at'      => 'DATETIME NULL',
        'not_seen_since'             => 'DATETIME NULL',
        'not_confirmed_since'        => 'DATETIME NULL',
    ],

    'virt_vms' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'tenant_id'                  => 'INT NULL',
        'external_id'                => 'VARCHAR(100) NOT NULL',
        'name'                       => 'VARCHAR(255) NULL',
        'host_id'                    => 'INT NULL',
        'cluster_id'                 => 'INT NULL',
        'state'                      => 'VARCHAR(30) NULL',
        'is_clustered'               => 'TINYINT(1) NULL',
        'cluster_role_id'            => 'INT NULL',
        'possible_owners_json'       => 'TEXT NULL',
        'generation'                 => 'INT NULL',
        'cpu_count'                  => 'INT NULL',
        'memory_bytes'               => 'BIGINT NULL',
        'guest_addresses'            => 'VARCHAR(1000) NULL',
        'os_name'                    => 'VARCHAR(255) NULL',
        'first_seen_at'              => 'DATETIME NULL',
        'last_seen_observed_at'      => 'DATETIME NULL',
        'not_seen_since'             => 'DATETIME NULL',
        'not_confirmed_since'        => 'DATETIME NULL',
    ],

    'virt_vm_disks' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'vm_id'                      => 'INT NOT NULL',
        'external_id'                => 'VARCHAR(191) NOT NULL',
        'path'                       => 'VARCHAR(500) NULL',
        'size_bytes'                 => 'BIGINT NULL',
        'used_bytes'                 => 'BIGINT NULL',
        'controller'                 => 'VARCHAR(60) NULL',
        'observed_at'                => 'DATETIME NULL',
    ],

    'virt_vm_networks' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'vm_id'                      => 'INT NOT NULL',
        'external_id'                => 'VARCHAR(191) NOT NULL',
        'name'                       => 'VARCHAR(255) NULL',
        'switch_name'                => 'VARCHAR(255) NULL',
        'mac_address'                => 'VARCHAR(20) NULL',
        'ip_addresses'               => 'VARCHAR(1000) NULL',
        'vlan_id'                    => 'INT NULL',
        'observed_at'                => 'DATETIME NULL',
    ],

    'virt_placements' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'vm_id'                      => 'INT NOT NULL',
        'host_id'                    => 'INT NULL',
        'cluster_id'                 => 'INT NULL',
        'from_observed_at'           => 'DATETIME NOT NULL',
        'to_observed_at'             => 'DATETIME NULL',
    ],

    'virt_reports' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'scope_key'                  => 'VARCHAR(191) NOT NULL',
        'observed_at'                => 'DATETIME NOT NULL',
        'received_at'                => 'DATETIME NOT NULL',
        'fingerprint'                => 'CHAR(64) NOT NULL',
        'outcome'                    => 'VARCHAR(20) NOT NULL',
        'sections_json'              => 'TEXT NULL',
        'unreadable_json'            => 'TEXT NULL',
        'collector_json'             => 'TEXT NULL',
        'api_key_id'                 => 'INT NULL',
    ],

    'virt_identity_reviews' => [
        'id'                         => 'INT NOT NULL AUTO_INCREMENT',
        'connection_id'              => 'INT NOT NULL',
        'tenant_id'                  => 'INT NULL',
        'object_kind'                => 'VARCHAR(10) NOT NULL',
        'old_object_id'              => 'INT NOT NULL',
        'new_object_id'              => 'INT NOT NULL',
        'name'                       => 'VARCHAR(255) NULL',
        'old_external_id'            => 'VARCHAR(100) NULL',
        'new_external_id'            => 'VARCHAR(100) NULL',
        'status'                     => "VARCHAR(16) NOT NULL DEFAULT 'open'",
        'raised_at'                  => 'DATETIME NOT NULL',
        'decided_by_id'              => 'INT NULL',
        'decided_at'                 => 'DATETIME NULL',
    ],

    // GH #199 Part B: discovered objects as CIs (see database/freeitsm.sql).
    'virt_cmdb_mappings' => [
        'connection_id'        => 'INT NOT NULL',
        'enabled'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'cluster_class_id'     => 'INT NULL',
        'host_class_id'        => 'INT NULL',
        'vm_class_id'          => 'INT NULL',
        'role_class_id'        => 'INT NULL',
        'member_type_id'       => 'INT NULL',
        'runs_on_ha_type_id'   => 'INT NULL',
        'runs_on_type_id'      => 'INT NULL',
        'role_in_type_id'      => 'INT NULL',
        'sync_names'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'last_sync_at'         => 'DATETIME NULL',
        'last_sync_summary'    => 'VARCHAR(500) NULL',
        'updated_by_id'        => 'INT NULL',
        'updated_at'           => 'DATETIME NULL',
    ],

    'cmdb_object_sources' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'cmdb_object_id'       => 'INT NOT NULL',
        'connection_id'        => 'INT NOT NULL',
        'object_kind'          => 'VARCHAR(10) NOT NULL',
        'virt_object_id'       => 'INT NOT NULL',
        'started_at'           => 'DATETIME NOT NULL',
        'started_by_id'        => 'INT NULL',
        'start_source'         => 'VARCHAR(80) NOT NULL',
        'ended_at'             => 'DATETIME NULL',
        'ended_by_id'          => 'INT NULL',
        'end_source'           => 'VARCHAR(80) NULL',
        'end_reason'           => 'VARCHAR(20) NULL',
        'ci_name'              => 'VARCHAR(255) NULL',
    ],

    'cmdb_relationship_sources' => [
        'relationship_id'      => 'INT NOT NULL',
        'connection_id'        => 'INT NOT NULL',
        'created_at'           => 'DATETIME NOT NULL',
    ],

    'virt_cmdb_decisions' => [
        'object_kind'          => 'VARCHAR(10) NOT NULL',
        'virt_object_id'       => 'INT NOT NULL',
        'connection_id'        => 'INT NOT NULL',
        'decision'             => 'VARCHAR(20) NOT NULL',
        'decided_by_id'        => 'INT NULL',
        'decided_at'           => 'DATETIME NOT NULL',
    ],

    'intune_devices' => [
        'id'                            => 'INT NOT NULL AUTO_INCREMENT',
        'intune_id'                     => 'VARCHAR(64) NOT NULL',
        'asset_id'                      => 'INT NULL',
        'device_name'                   => 'VARCHAR(256) NULL',
        'user_principal_name'           => 'VARCHAR(256) NULL',
        'user_display_name'             => 'VARCHAR(256) NULL',
        'user_id'                       => 'VARCHAR(64) NULL',
        'operating_system'              => 'VARCHAR(64) NULL',
        'os_version'                    => 'VARCHAR(64) NULL',
        'compliance_state'              => 'VARCHAR(32) NULL',
        'management_state'              => 'VARCHAR(32) NULL',
        'managed_device_owner_type'     => 'VARCHAR(32) NULL',
        'device_enrollment_type'        => 'VARCHAR(64) NULL',
        'device_registration_state'     => 'VARCHAR(32) NULL',
        'chassis_type'                  => 'VARCHAR(32) NULL',   // Graph's chassisType: laptop, desktop, phone... (GH #336)
        'enrolled_datetime'             => 'DATETIME NULL',
        'last_sync_datetime'            => 'DATETIME NULL',
        'model'                         => 'VARCHAR(128) NULL',
        'manufacturer'                  => 'VARCHAR(128) NULL',
        'serial_number'                 => 'VARCHAR(128) NULL',
        'imei'                          => 'VARCHAR(64) NULL',
        'meid'                          => 'VARCHAR(64) NULL',
        'wifi_mac_address'              => 'VARCHAR(64) NULL',
        'ethernet_mac_address'          => 'VARCHAR(64) NULL',
        'azure_ad_device_id'            => 'VARCHAR(64) NULL',
        'is_encrypted'                  => 'TINYINT(1) NULL',
        'is_supervised'                 => 'TINYINT(1) NULL',
        'jail_broken'                   => 'VARCHAR(16) NULL',
        'total_storage_bytes'           => 'BIGINT NULL',
        'free_storage_bytes'            => 'BIGINT NULL',
        'raw_json'                      => 'LONGTEXT NULL',
        'last_seen_local'               => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #512: when the import filter (company-owned only, say) first left out this
        // device, imported before; NULL = imported. includes/intune_device_filter.php.
        'excluded_datetime'             => 'DATETIME NULL',
    ],

    // Every primary user a device has had in Intune, as the sync saw it (GH #335).
    // One row when a device is first seen, then one per change. The sync used to
    // overwrite intune_devices.user_id, so who had a device before was lost.
    // includes/intune.php: intuneRecordUserChange(), intuneResolveUserHistory().
    'intune_device_user_history' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'intune_device_id'  => 'INT NOT NULL',
        'asset_id'          => 'INT NULL',            // the device's asset when it was seen, if linked
        'old_user_id'       => 'VARCHAR(64) NULL',    // Entra object id; NULL on a device's first row
        'old_upn'           => 'VARCHAR(256) NULL',
        'old_name'          => 'VARCHAR(256) NULL',
        'old_person_id'     => 'INT NULL',            // users.id that object id matched, if anybody
        'new_user_id'       => 'VARCHAR(64) NULL',
        'new_upn'           => 'VARCHAR(256) NULL',
        'new_name'          => 'VARCHAR(256) NULL',
        'new_person_id'     => 'INT NULL',
        'outcome'           => 'VARCHAR(20) NULL',    // what FreeITSM did about it; NULL until the sync decides
        'seen_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'intune_sync_jobs' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'started_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime'     => 'DATETIME NULL',
        'status'                => "VARCHAR(16) NOT NULL DEFAULT 'running'",
        'total'                 => 'INT NOT NULL DEFAULT 0',
        'processed'             => 'INT NOT NULL DEFAULT 0',
        'message'               => 'LONGTEXT NULL',
    ],

    'intune_app_sync_jobs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'started_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime' => 'DATETIME NULL',
        'status'            => "VARCHAR(16) NOT NULL DEFAULT 'pending'",
        'total'             => 'INT NOT NULL DEFAULT 0',
        'processed'         => 'INT NOT NULL DEFAULT 0',
        'failed'            => 'INT NOT NULL DEFAULT 0',
        'message'           => 'LONGTEXT NULL',
    ],

    'intune_app_sync_job_assets' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'job_id'            => 'INT NOT NULL',
        'asset_id'          => 'INT NOT NULL',
        'status'            => "VARCHAR(16) NOT NULL DEFAULT 'pending'",
        'error_message'     => 'LONGTEXT NULL',
        'synced_datetime'   => 'DATETIME NULL',
        'app_count'         => 'INT NULL',
    ],

    'change_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        // review | emergency (#180). Emergency = may go ahead before its approval, which
        // is decided afterwards. Pre-authorisation comes from templates, never a type.
        'approval_route'    => "VARCHAR(20) NOT NULL DEFAULT 'review'",
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #652: completion checks for this type - JSON {item: warn|required}; NULL = all Off
        // (includes/changes/completion_checks.php).
        'completion_checks' => 'TEXT NULL',
    ],

    'change_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        // draft|awaiting|approved|implementing|done|stopped; NULL = not classified yet.
        // The approval rules ask about the stage, never the name - see includes/changes/approvals.php.
        'stage'             => 'VARCHAR(20) NULL',
        'is_closed'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_priorities' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_impacts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Layout tables that drive the Change form's section structure.
    // Sections are user-editable (admin can add / rename / reorder / delete).
    // Each field_key in change_field_layout corresponds to a fixed slot in the
    // form (validated against a hardcoded catalogue in api/change-management/
    // get_field_layout.php) — what's configurable is which section the field
    // appears in, the order within that section, and whether it's visible.
    'change_field_sections' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_field_layout' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'         => 'VARCHAR(50) NOT NULL',
        'section_id'        => 'INT NOT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_visible'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'label'             => 'VARCHAR(100) NULL',   // GH #435: the field's own name; NULL = the standard one
    ],

    'changes' => [
        'id'                            => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'                     => 'INT NULL',
        'title'                         => 'VARCHAR(255) NOT NULL',
        'change_type_id'                => 'INT NULL',
        'status_id'                     => 'INT NULL',
        'priority_id'                   => 'INT NULL',
        'impact_id'                     => 'INT NULL',
        'category'                      => 'VARCHAR(100) NULL',
        'requester_id'                  => 'INT NULL',
        'assigned_to_id'                => 'INT NULL',
        'approver_id'                   => 'INT NULL',
        'approval_datetime'             => 'DATETIME NULL',
        'approval_id'                   => 'INT NULL',   // the current approval round, open or approved (#180); NULL = none
        'template_version_id'           => 'INT NULL',   // the approved template version it was raised from (#180 §8)
        'work_start_datetime'           => 'DATETIME NULL',
        'work_end_datetime'             => 'DATETIME NULL',
        'outage_start_datetime'         => 'DATETIME NULL',
        'outage_end_datetime'           => 'DATETIME NULL',
        'description'                   => 'LONGTEXT NULL',
        'reason_for_change'             => 'LONGTEXT NULL',
        'risk_evaluation'               => 'LONGTEXT NULL',
        'test_plan'                     => 'LONGTEXT NULL',
        'rollback_plan'                 => 'LONGTEXT NULL',
        'post_implementation_review'    => 'LONGTEXT NULL',
        'risk_likelihood'               => 'TINYINT NULL',
        'risk_impact_score'             => 'TINYINT NULL',
        'risk_score'                    => 'TINYINT NULL',
        'risk_level'                    => 'VARCHAR(50) NULL',   // the result as stored, in its policy's words (#246; was 20)
        'risk_policy_version_id'        => 'INT NULL',   // the risk policy version it was assessed under; NULL = built-in 5 x 5 (#246)
        'pir_was_successful'            => 'TINYINT(1) NULL',
        'pir_actual_start'              => 'DATETIME NULL',
        'pir_actual_end'                => 'DATETIME NULL',
        'pir_lessons_learned'           => 'LONGTEXT NULL',
        'pir_follow_up'                 => 'LONGTEXT NULL',
        'category_id'                   => 'INT NULL',
        'template_id'                   => 'INT NULL',
        'cab_required'                  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'cab_approval_type'             => 'VARCHAR(20) NOT NULL DEFAULT \'all\'',
        'created_by_id'                 => 'INT NULL',
        'created_datetime'              => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_datetime'             => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'change_attachments' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'             => 'INT NOT NULL',
        'file_name'             => 'VARCHAR(255) NOT NULL',
        'file_path'             => 'VARCHAR(500) NOT NULL',
        'file_size'             => 'INT NULL',
        'file_type'             => 'VARCHAR(100) NULL',
        'uploaded_by_id'        => 'INT NULL',
        'uploaded_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // sha256 of the file as uploaded, so the evidence export can show that the
        // file in the change is the file that was attached. NULL = uploaded before #180.
        'sha256'                => 'CHAR(64) NULL',
        'client_reference'    => 'VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL',
    ],

    // One row per approval round (#180 Part 1). A round opens when a change is
    // submitted, keeps a snapshot of exactly what was submitted, and closes as
    // approved, rejected, withdrawn or superseded - never deleted, never reopened.
    // See includes/changes/approvals.php.
    'change_approvals' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',             // FK RESTRICT: a change with rounds is evidence
        'round_no'          => 'INT NOT NULL',             // 1, 2, 3... per change
        'route'             => 'VARCHAR(20) NOT NULL',     // cab | approver | manual | emergency | override | pre_authorised | legacy
        'state'             => 'VARCHAR(20) NOT NULL',     // open | approved | rejected | withdrawn | superseded
        'is_independent'    => 'TINYINT(1) NULL',          // NULL until decided; 0 = one of the change's own people decided
        'content_hash'      => 'CHAR(64) NULL',            // sha256 of the material fields at submission
        'snapshot'          => 'LONGTEXT NULL',            // JSON: material values, long fields by revision id
        'opened_by_id'      => 'INT NULL',
        'opened_datetime'   => 'DATETIME NOT NULL',
        'decided_by_id'     => 'INT NULL',
        'decided_datetime'  => 'DATETIME NULL',
        'decision_note'     => 'TEXT NULL',
        'closed_reason'     => 'VARCHAR(255) NULL',        // why withdrawn / superseded, in words
    ],

    // Every vote ever cast, never updated. change_cab_members.vote is "this member's vote
    // in the current round"; this is the history.
    'change_approval_votes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'approval_id'       => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',                 // SET NULL: a vote outlives its voter
        'is_required'       => 'TINYINT(1) NOT NULL',
        'is_counted'        => 'TINYINT(1) NOT NULL',      // 0 = one of the change's own people (Enforce, independence on)
        'vote'              => 'VARCHAR(20) NOT NULL',     // Approve | Reject | Abstain
        'comment'           => 'TEXT NULL',
        'content_hash'      => 'CHAR(64) NULL',            // the version the voter's page showed, sent by the browser
        'was_current'       => 'TINYINT(1) NULL',          // 0 = cast from an out-of-date page; NULL = not stated (API)
        'voted_datetime'    => 'DATETIME NOT NULL',
    ],

    // Every saved version of a change's long-text fields, in full (#180 Part 2).
    // Written only by ChangesService, in the same transaction as the save; never
    // updated or deleted by any endpoint. See includes/changes/revisions.php.
    'change_text_revisions' => [
        'id'                => 'BIGINT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',
        'field_key'         => 'VARCHAR(40) NOT NULL',     // test_plan, ... ; 'comment' for a deleted comment
        'content'           => 'LONGTEXT NULL',            // the WHOLE value after this save; NULL = cleared
        'content_format'    => 'VARCHAR(10) NOT NULL',     // html | text
        'content_hash'      => 'CHAR(64) NOT NULL',        // sha256 of content ('' for NULL)
        'is_baseline'       => 'TINYINT(1) NOT NULL DEFAULT 0',   // 1 = "as found when history began"
        'editor_id'         => 'INT NULL',                 // NULL for a baseline
        'source'            => 'VARCHAR(10) NOT NULL',     // ui | api | system | upgrade | deleted
        'created_datetime'  => 'DATETIME NOT NULL',        // UTC
    ],

    'change_audit' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',
        'analyst_id'        => 'INT NOT NULL',
        'action_type'       => 'VARCHAR(50) NOT NULL',
        'field_name'        => 'VARCHAR(100) NULL',
        'old_value'         => 'VARCHAR(1000) NULL',
        'new_value'         => 'VARCHAR(1000) NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'change_comments' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',
        'analyst_id'        => 'INT NOT NULL',
        'comment_text'      => 'LONGTEXT NOT NULL',
        'is_internal'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'change_cab_members' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',
        'analyst_id'        => 'INT NOT NULL',
        'is_required'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'vote'              => 'VARCHAR(20) NULL',
        'vote_comment'      => 'TEXT NULL',
        'vote_datetime'     => 'DATETIME NULL',
        'added_by_id'       => 'INT NULL',
        'added_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'change_checklist_items' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'             => 'INT NOT NULL',
        'description'           => 'VARCHAR(500) NOT NULL',
        'is_completed'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'completed_by_id'       => 'INT NULL',
        'completed_datetime'    => 'DATETIME NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #509: the configuration items a change touches (as ticket_cmdb_objects for tickets).
    'change_cmdb_objects' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'        => 'INT NOT NULL',
        'cmdb_object_id'   => 'INT NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_relations' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'         => 'INT NOT NULL',
        'related_type'      => 'VARCHAR(20) NOT NULL',
        'related_id'        => 'INT NOT NULL',
        'relation_type'     => 'VARCHAR(30) NOT NULL',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_categories' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'change_templates' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'name'                      => 'VARCHAR(200) NOT NULL',
        'description'               => 'VARCHAR(500) NULL',
        'change_type_id'            => 'INT NULL',
        'priority_id'               => 'INT NULL',
        'impact_id'                 => 'INT NULL',
        'category_id'               => 'INT NULL',
        'risk_likelihood'           => 'TINYINT NULL',
        'risk_impact_score'         => 'TINYINT NULL',
        'description_template'      => 'LONGTEXT NULL',
        'reason_template'           => 'LONGTEXT NULL',
        'risk_template'             => 'LONGTEXT NULL',
        'test_plan_template'        => 'LONGTEXT NULL',
        'rollback_plan_template'    => 'LONGTEXT NULL',
        'is_active'                 => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'             => 'INT NOT NULL DEFAULT 0',
        'created_by_id'             => 'INT NULL',
        'created_datetime'          => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // Approved standard-change templates (#180 §8) - see includes/changes/templates.php.
        // The columns above are the WORKING DRAFT; approved versions live in change_template_versions.
        'scope_use'                 => 'TEXT NULL',      // "Use this template for..."
        'scope_not'                 => 'TEXT NULL',      // "Do not use it for..."
        'open_fields'               => "VARCHAR(255) NOT NULL DEFAULT 'description'",   // completed per change
        'current_version_id'        => 'INT NULL',       // the approved version in use
        'retired_datetime'          => 'DATETIME NULL',
        'risk_policy_version_id'    => 'INT NULL',       // the risk policy its ratings were given under; NULL = built-in (#246)
        'checklist_template_id'     => 'INT NULL',       // GH #558: the checklist a change raised from it gets (frozen into each version)
    ],

    // Every version of a template submitted for approval (#180 §8). Immutable once approved.
    'change_template_versions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'       => 'INT NOT NULL',
        'version_no'        => 'INT NOT NULL',
        'state'             => 'VARCHAR(20) NOT NULL',     // draft (awaiting approval) | approved | superseded | retired
        'content'           => 'LONGTEXT NOT NULL',        // JSON: every field, scope, per-change fields, who may use it
        'content_hash'      => 'CHAR(64) NOT NULL',        // sha256 of the FIXED fields
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL',
        'approved_by_id'    => 'INT NULL',
        'approved_datetime' => 'DATETIME NULL',
        'approval_note'     => 'TEXT NULL',
    ],

    // Change risk policies (#246) - see includes/changes/risk_policy.php. One row per
    // install (tenant_id NULL) today; a company may have its own later.
    'change_risk_policies' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'          => 'INT NULL',          // NULL = the install's policy
        'current_version_id' => 'INT NULL',          // NULL = the built-in 5 x 5
        'updated_by_id'      => 'INT NULL',
        'updated_datetime'   => 'DATETIME NULL',
    ],

    // Every saved version of a risk policy. Immutable: a change points at the version it was assessed under.
    'change_risk_policy_versions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'policy_id'        => 'INT NOT NULL',
        'version_no'       => 'INT NOT NULL',
        'content'          => 'LONGTEXT NOT NULL',   // JSON: name, likelihood, impact, results, matrix
        'content_hash'     => 'CHAR(64) NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    // Who may use a template (#180 §8): no rows = everyone with Change Management.
    'change_template_teams' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'template_id' => 'INT NOT NULL',
        'team_id'     => 'INT NOT NULL',
    ],

    'change_notifications' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'change_id'         => 'INT NOT NULL',
        'notification_type' => 'VARCHAR(50) NOT NULL',
        'message'           => 'VARCHAR(500) NOT NULL',
        'is_read'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // ---- Problem Management ----
    // A Problem is the root cause behind one or more incidents (tickets). It carries
    // RCA, a workaround and a known-error flag, and links to the incidents it explains
    // (problem_tickets) and the change that fixes it (via change_relations). Company-
    // scoped via tenant_id like tickets (NULL = Default), invisible at N=1.
    // Major incidents (wiki Major-Incidents-Design) - a module on top of a ticket; see freeitsm.sql.
    'major_incidents' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NULL',
        'ticket_id'         => 'INT NOT NULL',
        'status'            => "VARCHAR(12) NOT NULL DEFAULT 'active'",
        'summary'           => 'VARCHAR(1000) NULL',
        'bridge_url'        => 'VARCHAR(500) NULL',
        'declared_by'       => 'INT NULL',
        'declared_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'resolved_by'       => 'INT NULL',
        'resolved_datetime' => 'DATETIME NULL',
        'stood_down_reason' => 'VARCHAR(1000) NULL',
        // Stage 3, communication
        'status_incident_id'       => 'INT NULL',
        'warroom_channel_id'       => 'INT NULL',
        'update_every_minutes'     => 'INT NULL',
        'last_comms_datetime'      => 'DATETIME NULL',
        'update_due_told_datetime' => 'DATETIME NULL',
        'stakeholder_emails'       => 'VARCHAR(2000) NULL',
        // Stage 5, playbooks
        'playbook_id'              => 'INT NULL',
        'stage_id'                 => 'INT NULL',
        'stage_datetime'           => 'DATETIME NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_criteria' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(150) NOT NULL',
        'description'   => 'VARCHAR(500) NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_criteria_met' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id' => 'INT NOT NULL',
        'criterion_id'      => 'INT NULL',
        'name'              => 'VARCHAR(150) NOT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_roles' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(100) NOT NULL',
        'description'   => 'VARCHAR(500) NULL',
        'is_manager'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_required'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'gets_update_reminders' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_role_holders' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id' => 'INT NOT NULL',
        'role_id'           => 'INT NOT NULL',
        'analyst_id'        => 'INT NOT NULL',
        'assigned_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_events' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id' => 'INT NOT NULL',
        'event'             => 'VARCHAR(30) NOT NULL',
        'analyst_id'        => 'INT NULL',
        'detail'            => 'VARCHAR(1000) NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_comms' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id' => 'INT NOT NULL',
        'message'           => 'TEXT NOT NULL',
        'audiences'         => "VARCHAR(100) NOT NULL DEFAULT ''",
        'wording'           => 'TEXT NULL',
        'results'           => 'VARCHAR(2000) NULL',
        'sent_by'           => 'INT NULL',
        'sent_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Stage 4: the post-incident review
    'major_incident_review_questions' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'question'      => 'VARCHAR(300) NOT NULL',
        'hint'          => 'VARCHAR(500) NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_reviews' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id'  => 'INT NOT NULL',
        'status'             => "VARCHAR(12) NOT NULL DEFAULT 'open'",
        'owner_analyst_id'   => 'INT NULL',
        'due_date'           => 'DATE NULL',
        'root_cause_known'   => 'TINYINT(1) NULL',
        'root_cause'         => 'TEXT NULL',
        'problem_id'         => 'INT NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_by'       => 'INT NULL',
        'completed_datetime' => 'DATETIME NULL',
        'is_demo'            => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_review_answers' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'review_id'     => 'INT NOT NULL',
        'question_id'   => 'INT NULL',
        'question'      => 'VARCHAR(300) NOT NULL',
        'hint'          => 'VARCHAR(500) NULL',
        'answer'        => 'TEXT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_review_actions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'review_id'        => 'INT NOT NULL',
        'task_id'          => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Stage 5: playbooks
    'major_incident_playbooks' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'name'                   => 'VARCHAR(150) NOT NULL',
        'description'            => 'VARCHAR(1000) NULL',
        'is_default'             => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'              => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'          => 'INT NOT NULL DEFAULT 0',
        'on_declare_channel'     => 'TINYINT(1) NOT NULL DEFAULT 0',
        'on_declare_status'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'on_declare_priority_id' => 'INT NULL',
        'update_every_minutes'   => 'INT NULL',
        'children_on_resolve'    => 'VARCHAR(10) NULL',
        'review_mode'            => 'VARCHAR(10) NULL',
        'review_due_days'        => 'INT NULL',
        'is_demo'                => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_playbook_stages' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'playbook_id'   => 'INT NOT NULL',
        'name'          => 'VARCHAR(100) NOT NULL',
        'description'   => 'VARCHAR(500) NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_stage_items' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'stage_id'      => 'INT NOT NULL',
        'item'          => 'VARCHAR(300) NOT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Stage 6: signals
    'portal_designs' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL DEFAULT 0',
        'look'             => "VARCHAR(20) NOT NULL DEFAULT 'classic'",
        'template'         => "VARCHAR(20) NOT NULL DEFAULT ''",
        'style'            => 'TEXT NULL',
        'menu'             => 'TEXT NULL',
        'updated_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],
    'portal_design_sections' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'design_id'  => 'INT NOT NULL',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'layout'     => "VARCHAR(20) NOT NULL DEFAULT 'one'",
    ],
    'portal_design_widgets' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'section_id' => 'INT NOT NULL',
        'col'        => 'TINYINT NOT NULL DEFAULT 0',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'widget'     => 'VARCHAR(40) NOT NULL',
        'title'      => 'VARCHAR(60) NULL',
        'options'    => 'TEXT NULL',
    ],
    'major_incident_suggestions' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'signal_type'        => 'VARCHAR(20) NOT NULL',
        'status'             => "VARCHAR(10) NOT NULL DEFAULT 'open'",
        'ticket_id'          => 'INT NULL',
        'status_incident_id' => 'INT NULL',
        'cmdb_object_id'     => 'INT NULL',
        'ticket_count'       => 'INT NULL',
        'detail'             => 'VARCHAR(500) NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'decided_by'         => 'INT NULL',
        'decided_datetime'   => 'DATETIME NULL',
        'major_incident_id'  => 'INT NULL',
        'is_demo'            => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'major_incident_stage_checks' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'major_incident_id' => 'INT NOT NULL',
        'item_id'           => 'INT NULL',
        'stage_id'          => 'INT NULL',
        'item'              => 'VARCHAR(300) NOT NULL',
        'done_by'           => 'INT NULL',
        'done_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // News (wiki News-Design, stage 1) - see database/freeitsm.sql for what each column means.
    'news_topics' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(60) NOT NULL',
        'colour'        => "VARCHAR(7) NOT NULL DEFAULT '#2563eb'",
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_stories' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'title'              => 'VARCHAR(200) NOT NULL',
        'summary'            => 'VARCHAR(500) NULL',
        'topic_id'           => 'INT NULL',
        'status'             => "VARCHAR(12) NOT NULL DEFAULT 'draft'",
        'publish_at'         => 'DATETIME NULL',
        'expire_at'          => 'DATETIME NULL',
        'published_datetime' => 'DATETIME NULL',
        'is_everyone'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_pinned'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'confirm_required'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'confirm_by'         => 'DATE NULL',
        'template_id'        => 'INT NULL',
        'created_by'         => 'INT NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_by'         => 'INT NULL',
        'updated_datetime'   => 'DATETIME NULL',
        'published_by'       => 'INT NULL',
        'is_demo'            => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_blocks' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'story_id'      => 'INT NOT NULL',
        'block_type'    => 'VARCHAR(20) NOT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'content'       => 'MEDIUMTEXT NOT NULL',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_audiences' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'story_id'      => 'INT NOT NULL',
        'audience_type' => 'VARCHAR(10) NOT NULL',
        'audience_id'   => 'INT NOT NULL',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_reads' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'story_id'           => 'INT NOT NULL',
        'user_id'            => 'INT NOT NULL',
        'read_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'confirmed_datetime' => 'DATETIME NULL',
        'is_demo'            => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_templates' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(100) NOT NULL',
        'description'   => 'VARCHAR(300) NULL',
        'builtin_key'   => 'VARCHAR(30) NULL',
        'blocks'        => 'MEDIUMTEXT NOT NULL',
        'options'       => 'TEXT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'news_images' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'story_id'         => 'INT NULL',
        'stored_name'      => 'VARCHAR(100) NOT NULL',
        'original_name'    => 'VARCHAR(255) NULL',
        'mime'             => 'VARCHAR(50) NOT NULL',
        'size_bytes'       => 'INT NOT NULL DEFAULT 0',
        'alt_text'         => 'VARCHAR(300) NULL',
        'uploaded_by'      => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'problems' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'           => 'INT NULL',
        'problem_number'      => 'VARCHAR(20) NULL',
        'title'               => 'VARCHAR(255) NOT NULL',
        'description'         => 'LONGTEXT NULL',
        'status_id'           => 'INT NULL',
        'priority_id'         => 'INT NULL',
        'assigned_analyst_id' => 'INT NULL',
        'root_cause'          => 'LONGTEXT NULL',
        'workaround'          => 'LONGTEXT NULL',
        'is_known_error'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by_id'       => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'closed_datetime'     => 'DATETIME NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'problem_statuses' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'is_closed'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'colour'           => 'VARCHAR(20) NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'problem_priorities' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'colour'           => 'VARCHAR(20) NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The incident link: which tickets a problem explains. UNIQUE(problem_id,ticket_id).
    'problem_tickets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'problem_id'       => 'INT NOT NULL',
        'ticket_id'        => 'INT NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Ticket-to-ticket links (self-referential, typed): related / duplicate / parent.
    'ticket_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'source_ticket_id' => 'INT NOT NULL',
        'target_ticket_id' => 'INT NOT NULL',
        'relation_type'    => "VARCHAR(20) NOT NULL DEFAULT 'related'",
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Incidents (tickets) linked to a change — twin of problem_tickets.
    'change_tickets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'        => 'INT NOT NULL',
        'ticket_id'        => 'INT NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'problem_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'problem_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'action_type'      => 'VARCHAR(20) NOT NULL',
        'field_name'       => 'VARCHAR(100) NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Free-text journal notes on a problem (who / when / the note). Distinct from
    // problem_audit, which logs structured field changes.
    'problem_notes' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'problem_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'note'             => 'LONGTEXT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'calendar_categories' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(100) NOT NULL',
        'color'         => 'VARCHAR(7) NOT NULL DEFAULT \'#ef6c00\'',
        'description'   => 'VARCHAR(500) NULL',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_at'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'calendar_events' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'title'             => 'VARCHAR(255) NOT NULL',
        'description'       => 'LONGTEXT NULL',
        'category_id'       => 'INT NULL',
        'start_datetime'    => 'DATETIME NOT NULL',
        'end_datetime'      => 'DATETIME NULL',
        'all_day'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'location'          => 'VARCHAR(255) NULL',
        'contract_id'       => 'INT NULL',
        'created_by'        => 'INT NOT NULL',
        'source'            => 'VARCHAR(30) NULL',
        'created_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // ── Scheduled work -> the analyst's own calendar (GH #75) ────────────────
    // Admin-level connection, per-analyst enrolment, and the map of what we put
    // where. See database/freeitsm.sql for why the split is three tables.
    // ⚠️ $schema carries COLUMNS ONLY — the foreign keys and unique keys live in
    // freeitsm.sql; db_verify creates and adds columns, nothing else.
    'calendar_connections' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'name'                => 'VARCHAR(100) NOT NULL',
        'provider'            => "VARCHAR(20) NOT NULL DEFAULT 'microsoft'",
        'credentials'         => 'LONGTEXT NULL',
        'mailbox_id'          => 'INT NULL',
        'is_active'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'token_data'          => 'LONGTEXT NULL',
        'last_error'          => 'VARCHAR(500) NULL',
        'last_error_datetime' => 'DATETIME NULL',
        'created_by'          => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'calendar_enrolments' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'         => 'INT NOT NULL',
        // off | push | feed — ONE choice, or you see every ticket twice.
        'mode'               => "VARCHAR(10) NOT NULL DEFAULT 'off'",
        // What of a TASK reaches the calendar: off | work | due | both (#75).
        //
        // 🔑 SEPARATE FROM `mode`, which decides HOW things get there (a push,
        // a feed, or nothing). This decides WHAT. Folding them into one value
        // would need eight combinations to say two independent things, and
        // turning tickets off would silently take tasks with them.
        //
        // ⚠️ Defaults to 'off'. Existing analysts asked for their scheduled
        // ticket work; nobody asked for their task list to appear in Outlook
        // overnight, and a calendar that fills itself up is a calendar people
        // disconnect.
        'task_mode'          => "VARCHAR(10) NOT NULL DEFAULT 'off'",
        'connection_id'      => 'INT NULL',
        'calendar_address'   => 'VARCHAR(255) NULL',
        'credentials'        => 'LONGTEXT NULL',
        'subscription_id'      => 'VARCHAR(255) NULL',
        'subscription_expires' => 'DATETIME NULL',
        'subscription_secret'  => 'VARCHAR(128) NULL',
        'delta_token'        => 'TEXT NULL',
        'delta_synced_datetime' => 'DATETIME NULL',
        'last_sync_datetime' => 'DATETIME NULL',
        'last_error'         => 'VARCHAR(500) NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // One row per event we have written into somebody's calendar.
    //
    // ⚠️ ticket_id is NULLABLE — a row belongs to a ticket OR a task, never
    // both. It is declared NULL here so a fresh install is right; an install
    // that predates tasks is relaxed by the probed MODIFY in db_verify.php,
    // the same shape used for users.email.
    //
    // 🔑 `kind` exists because ONE TASK CAN PRODUCE TWO EVENTS: its scheduled
    // work window and its due date. Without it the second write would find the
    // first row and overwrite it, so an analyst who asked for both would get
    // whichever was reconciled last. Tickets only ever have a work window,
    // which is why 'work' is the default and existing rows need no migration.
    'calendar_sync_events' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NULL',
        'task_id'          => 'INT NULL',
        'kind'             => "VARCHAR(16) NOT NULL DEFAULT 'work'",   // work | due
        'analyst_id'       => 'INT NOT NULL',
        'connection_id'    => 'INT NULL',
        'remote_event_id'  => 'VARCHAR(500) NOT NULL',
        'remote_calendar'  => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Tasks had NO history at all until calendar sync could change one from
    // outside FreeITSM (#75). Mirrors ticket_audit exactly rather than
    // inventing a second shape for the same idea.
    'task_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',      // NULL = not a person: a sync, a cron
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(500) NULL',
        'new_value'        => 'VARCHAR(500) NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'app'",   // app | calendar
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // Optional grouping + routing for the morning round (discussion #64).
    // ⚠️ Assignment is guidance, never a lock — nothing in the save path reads
    // it, so anyone can still complete anyone's check.
    // Handover document templates (discussion #56).
    'asset_handover_templates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(120) NOT NULL',
        'blocks'           => 'LONGTEXT NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // In-app notifications (discussion #55).
    'notifications' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'event_type'       => 'VARCHAR(64) NOT NULL',
        'entity_type'      => 'VARCHAR(32) NOT NULL',
        'entity_id'        => 'INT NOT NULL',
        'entity_ref'       => 'VARCHAR(64) NULL',
        'title'            => 'VARCHAR(255) NULL',
        'body'             => 'VARCHAR(500) NULL',
        'actor_name'       => 'VARCHAR(100) NULL',
        // GH #365 (5.8.0): what really made the change - includes/notification_actor.php.
        'actor_kind'       => 'VARCHAR(16) NULL',
        'actor_analyst_id' => 'INT NULL',
        'source'           => 'VARCHAR(16) NULL',
        'workflow_id'      => 'INT NULL',
        'api_key_id'       => 'INT NULL',
        'reason'           => 'VARCHAR(24) NULL',   // why this person was told - the bell's "Why you"
        'event_count'      => 'INT NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'read_datetime'    => 'DATETIME NULL',
    ],

    // The self-service portal's bell (discussion #62) - `notifications` for portal
    // users. A sibling table rather than a column: see database/freeitsm.sql.
    // Feature Bingo: cards marked "Not for us" (the cards are code).
    'feature_bingo_dismissed' => [
        'card_id'                 => 'VARCHAR(100) NOT NULL',
        'dismissed_by_analyst_id' => 'INT NULL',
        'dismissed_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'portal_notifications' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'          => 'INT NOT NULL',
        'event_type'       => 'VARCHAR(64) NOT NULL',
        'entity_type'      => 'VARCHAR(32) NOT NULL',
        'entity_id'        => 'INT NOT NULL',
        'entity_ref'       => 'VARCHAR(64) NULL',
        'title'            => 'VARCHAR(255) NULL',
        'body'             => 'VARCHAR(500) NULL',
        'actor_name'       => 'VARCHAR(100) NULL',
        'event_count'      => 'INT NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'read_datetime'    => 'DATETIME NULL',
    ],

    'morningChecks_Groups' => [
        'GroupID'           => 'INT NOT NULL AUTO_INCREMENT',
        'GroupName'         => 'VARCHAR(255) NOT NULL',
        'GroupDescription'  => 'LONGTEXT NULL',
        'AssignedTeamID'    => 'INT NULL',
        'AssignedAnalystID' => 'INT NULL',
        'IsActive'          => 'TINYINT(1) NOT NULL DEFAULT 1',
        'SortOrder'         => 'INT NOT NULL DEFAULT 0',
        'CreatedDate'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ModifiedDate'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'morningChecks_Checks' => [
        'CheckID'           => 'INT NOT NULL AUTO_INCREMENT',
        'CheckName'         => 'VARCHAR(255) NOT NULL',
        'CheckDescription'  => 'LONGTEXT NULL',
        'IsActive'          => 'TINYINT(1) NOT NULL DEFAULT 1',
        'SortOrder'         => 'INT NOT NULL DEFAULT 0',
        // NULL group = ungrouped, where every existing check starts.
        'GroupID'           => 'INT NULL',
        'AssignedAnalystID' => 'INT NULL',
        'CreatedDate'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ModifiedDate'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        // GH #383: when the check falls due. ScheduleType NULL = every day (every check made
        // before schedules). includes/morning_check_schedule.php reads these - nothing else.
        'ScheduleType'      => 'VARCHAR(12) NULL',     // weekdays | weekly | monthly
        'ScheduleDays'      => 'VARCHAR(20) NULL',     // weekly: ISO days, "1,4" = Mon and Thu
        'ScheduleMonthWhen' => 'VARCHAR(16) NULL',     // monthly: day | first_weekday | last_weekday | last_day
        'ScheduleMonthDay'  => 'TINYINT NULL',         // monthly 'day': 1-31 (31 = last day of a short month)
    ],

    // Tickets/tasks raised from a check. A link table rather than columns on the
    // result, because one bad check can raise several things.
    'morningChecks_ResultLinks' => [
        'LinkID'        => 'INT NOT NULL AUTO_INCREMENT',
        'ResultID'      => 'INT NOT NULL',
        'EntityType'    => 'VARCHAR(20) NOT NULL',
        'EntityID'      => 'INT NOT NULL',
        'EntityRef'     => 'VARCHAR(100) NULL',
        'CreatedByID'   => 'INT NULL',
        'CreatedDate'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'morningChecks_Results' => [
        'ResultID'      => 'INT NOT NULL AUTO_INCREMENT',
        'CheckID'       => 'INT NOT NULL',
        'CheckDate'     => 'DATETIME NOT NULL',
        // Normalised reference to morningChecks_Statuses.StatusID. NULL
        // is allowed for two cases: (a) pre-#424 rows whose Status label
        // didn't match any seeded status (orphans the admin needs to
        // normalise via Settings); (b) rows whose status was later
        // deleted (FK is ON DELETE SET NULL, with delete_status.php
        // snapshotting the label into Status first so the orphan keeps
        // its label for the normalisation tool).
        'StatusID'      => 'INT NULL',
        // Label snapshot — nullable now that StatusID is the source of
        // truth. Holds the original label string for orphan rows so the
        // normalisation tool in Settings can show "you have N results
        // with label X, map them to ...".
        'Status'        => 'VARCHAR(50) NULL',
        'Notes'         => 'LONGTEXT NULL',
        'CreatedBy'     => 'VARCHAR(100) NULL',
        // Who last set the status (discussion #64) — see freeitsm.sql for why
        // this is not simply CreatedBy being reused.
        'ModifiedBy'    => 'VARCHAR(100) NULL',
        'CreatedDate'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ModifiedDate'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Configurable status options for morning checks. Drives the status
    // buttons on the dashboard (label + colour) and whether picking a
    // status pops the notes modal (RequiresNotes).
    'morningChecks_Statuses' => [
        'StatusID'        => 'INT NOT NULL AUTO_INCREMENT',
        'Label'           => 'VARCHAR(50) NOT NULL',
        'Colour'          => 'VARCHAR(20) NOT NULL',
        'RequiresNotes'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'SortOrder'       => 'INT NOT NULL DEFAULT 0',
        'IsActive'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'CreatedDate'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ModifiedDate'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'system_logs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'log_type'          => 'VARCHAR(50) NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'analyst_id'        => 'INT NULL',
        'details'           => 'LONGTEXT NOT NULL',
    ],

    'system_settings' => [
        'setting_key'       => 'VARCHAR(100) NOT NULL',
        'setting_value'     => 'LONGTEXT NULL',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'trusted_devices' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'         => 'INT NOT NULL',
        'device_token_hash'  => 'VARCHAR(255) NOT NULL',
        'user_agent'         => 'VARCHAR(500) NULL',
        'ip_address'         => 'VARCHAR(45) NULL',
        'created_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'expires_datetime'   => 'DATETIME NOT NULL',
    ],

    // "Keep me signed in" (GH #443) - includes/keep_signed_in.php
    'analyst_login_tokens' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'         => 'INT NOT NULL',
        'selector'           => 'CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        'validator_hash'     => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        'previous_hash'      => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL',
        'rotated_datetime'   => 'DATETIME NULL',
        'user_agent'         => 'VARCHAR(500) NULL',
        'ip_address'         => 'VARCHAR(45) NULL',
        'created_datetime'   => 'DATETIME NOT NULL',
        'last_used_datetime' => 'DATETIME NULL',
        'expires_datetime'   => 'DATETIME NOT NULL',
    ],

    // Signed-in devices (GH #443) - includes/analyst_sessions.php
    'analyst_sessions' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'         => 'INT NOT NULL',
        'ip_address'         => 'VARCHAR(45) NULL',
        'user_agent'         => 'VARCHAR(500) NULL',
        'signed_in_how'      => "VARCHAR(16) NOT NULL DEFAULT 'sign_in'",
        'kept_token_id'      => 'INT NULL',
        'signed_in_datetime' => 'DATETIME NOT NULL',
        'last_seen_datetime' => 'DATETIME NOT NULL',
        'revoked_datetime'   => 'DATETIME NULL',
    ],

    'password_reset_tokens' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'        => 'INT NOT NULL',
        'token_hash'        => 'VARCHAR(255) NOT NULL',
        'expires_datetime'  => 'DATETIME NOT NULL',
        'used'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Rate guard (5.12.0) - includes/rate_guard.php. One row per (scope, subject):
    // the analyst sign-in's IP ban ('login'), portal registration, password resets.
    'rate_guard' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'scope'             => 'VARCHAR(40) NOT NULL',
        'subject'           => 'VARCHAR(191) NOT NULL',
        'attempt_count'     => 'INT NOT NULL DEFAULT 0',
        'block_count'       => 'INT NOT NULL DEFAULT 0',
        'blocked_until'     => 'DATETIME NULL',
        'last_attempt'      => 'DATETIME NULL',
    ],

    // Portal registrations (5.12.0) - includes/portal_registration.php. Every
    // sign-up and password set from an unknown address that was decided, held or
    // refused: who tried, with which address, from where, and what happened.
    'portal_registration_attempts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'email'             => 'VARCHAR(255) NOT NULL',
        'display_name'      => 'VARCHAR(255) NULL',
        'domain'            => 'VARCHAR(255) NULL',
        'ip_address'        => 'VARCHAR(45) NULL',
        'user_agent'        => 'VARCHAR(255) NULL',
        'route'             => "VARCHAR(16) NOT NULL DEFAULT 'register'",
        'outcome'           => 'VARCHAR(16) NOT NULL',
        'reason'            => 'VARCHAR(32) NULL',
        'user_id'           => 'INT NULL',
        'decision'          => 'VARCHAR(16) NULL',
        'decided_by'        => 'INT NULL',
        'decided_at'        => 'DATETIME NULL',
        'created_at'        => 'DATETIME NOT NULL',
    ],

    // TRAP: retired in 5.12.0 - the sign-in's IP ban is the 'login' scope of
    // rate_guard now. Kept so Database Verification can copy a ban that is still
    // running across, once (api/system/db_verify.php); nothing reads it after that.
    'ip_login_bans' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'ip_address'        => 'VARCHAR(45) NOT NULL',
        'attempt_count'     => 'INT NOT NULL DEFAULT 0',
        'ban_count'         => 'INT NOT NULL DEFAULT 0',
        'banned_until'      => 'DATETIME NULL',
        'last_attempt'      => 'DATETIME NULL',
    ],

    'lms_courses' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(255) NOT NULL',
        'description'           => 'LONGTEXT NULL',
        // 'scorm' (uploaded package) or 'native' (authored here). Defaulting to
        // 'scorm' is what silently classifies every pre-existing course correctly.
        'content_type'          => "VARCHAR(10) NOT NULL DEFAULT 'scorm'",
        'pass_mark'             => 'INT NULL',
        'scorm_version'         => 'VARCHAR(20) NULL',
        'manifest_identifier'   => 'VARCHAR(255) NULL',
        'launch_url'            => 'VARCHAR(500) NULL',
        'original_filename'     => 'VARCHAR(255) NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'         => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        // A policy (content_type 'policy', Policies-Design): its Knowledge article, and the
        // lowest article version whose acceptance still counts.
        'policy_article_id'     => 'INT NULL',
        'policy_version'        => 'INT NULL',
    ],

    'lms_learning_groups' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'description'           => 'VARCHAR(500) NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'         => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'lms_learning_group_members' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'group_id'              => 'INT NOT NULL',
        'analyst_id'            => 'INT NOT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'lms_course_assignments' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'course_id'             => 'INT NOT NULL',
        // Which kind of thing group_id names: 'learning_group' (analyst groups,
        // the original and the default so existing rows are unchanged),
        // 'user_group' (the shared people groups), or 'all_users' (every active
        // portal user, group_id ignored).
        'target_type'           => "VARCHAR(20) NOT NULL DEFAULT 'learning_group'",
        'group_id'              => 'INT NOT NULL',
        'deadline'              => 'DATETIME NULL',
        'assigned_by_id'        => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        // A rule's text (Policies-Design stage 2): the department name for target_type
        // 'department'; group_id holds lmsDepartmentKey() of it. NULL otherwise.
        'target_value'          => 'VARCHAR(150) NULL',
        // Days a person reached LATER gets, from then; NULL = the assignment's deadline (stage 2).
        'joiner_days'           => 'INT NULL',
    ],

    // The fire-once record for training reminders. See freeitsm.sql — the unique
    // key on this table is what stops a nightly reminder becoming an hourly one.
    'lms_reminders_sent' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'learner_type'  => 'VARCHAR(10) NOT NULL',
        'learner_id'    => 'INT NOT NULL',
        'course_id'     => 'INT NOT NULL',
        'reminder_kind' => 'VARCHAR(10) NOT NULL',
        'fingerprint'   => 'VARCHAR(100) NOT NULL',
        'sent_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Who an assignment reached and when - a later joiner's own deadline (Policies-Design stage 2).
    'lms_assignment_reached' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'assignment_id' => 'INT NOT NULL',
        'learner_type'  => 'VARCHAR(10) NOT NULL',
        'learner_id'    => 'INT NOT NULL',
        'first_reached' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'deadline'      => 'DATETIME NULL',
    ],

    // Every acceptance of a policy (Policies-Design) - append-only, never updated or deleted,
    // no foreign keys: the record outlives the course, the article and the person.
    'lms_policy_acceptances' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'course_id'         => 'INT NOT NULL',
        'article_id'        => 'INT NOT NULL',
        'article_version'   => 'INT NOT NULL',
        'article_title'     => 'VARCHAR(255) NULL',
        'learner_type'      => 'VARCHAR(10) NOT NULL',
        'learner_id'        => 'INT NOT NULL',
        'learner_name'      => 'VARCHAR(255) NULL',
        'accepted_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'ip_address'        => 'VARCHAR(45) NULL',
        'user_agent'        => 'VARCHAR(255) NULL',
    ],

    'lms_progress' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        // ⚠️ LEGACY. The learner is (learner_type, learner_id) — see freeitsm.sql.
        // Kept in step for analyst rows, NULL for portal learners, dropped at the
        // next MAJOR. The NOT NULL -> NULL relaxation is done by the repair pass
        // in db_verify.php, since this array only ADDS missing columns.
        'analyst_id'            => 'INT NULL',
        'learner_type'          => "VARCHAR(10) NOT NULL DEFAULT 'analyst'",
        'learner_id'            => 'INT NOT NULL DEFAULT 0',
        'course_id'             => 'INT NOT NULL',
        'status'                => "VARCHAR(20) NOT NULL DEFAULT 'not_started'",
        'score_raw'             => 'DECIMAL(10,2) NULL',
        'score_min'             => 'DECIMAL(10,2) NULL',
        'score_max'             => 'DECIMAL(10,2) NULL',
        'total_time'            => 'VARCHAR(50) NULL',
        'bookmark'              => 'VARCHAR(500) NULL',
        'suspend_data'          => 'LONGTEXT NULL',
        'completion_datetime'   => 'DATETIME NULL',
        'first_access'          => 'DATETIME NULL',
        'last_access'           => 'DATETIME NULL',
        'attempt_count'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'lms_cmi_data' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'progress_id'           => 'INT NOT NULL',
        'element'               => 'VARCHAR(255) NOT NULL',
        'value'                 => 'LONGTEXT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Native course content. Lesson bodies are TinyMCE HTML (as knowledge
    // articles are); answers carry the key, which never leaves the server.
    'lms_lessons' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'course_id'             => 'INT NOT NULL',
        'title'                 => 'VARCHAR(255) NOT NULL',
        'body'                  => 'LONGTEXT NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'lms_questions' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'lesson_id'             => 'INT NOT NULL',
        'question_text'         => 'TEXT NOT NULL',
        'question_type'         => "VARCHAR(20) NOT NULL DEFAULT 'single'",
        'explanation'           => 'TEXT NULL',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'lms_answers' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'question_id'           => 'INT NOT NULL',
        'answer_text'           => 'VARCHAR(500) NOT NULL',
        'is_correct'            => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // ---- LMS competency tests (3.0.0) ----
    // The question bank. answers_json is [{"text":..., "marks":n}] - a choice
    // question has one answer worth 1, a graded one four worth e.g. 5/3/1/0.
    // status: draft (written, not yet checked) | approved | hidden.
    'lms_ct_questions' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'skill'                 => 'VARCHAR(120) NOT NULL',
        'difficulty'            => 'VARCHAR(20) NOT NULL',
        'format'                => 'VARCHAR(20) NOT NULL',
        'question_text'         => 'TEXT NOT NULL',
        'answers_json'          => 'TEXT NOT NULL',
        'explanation'           => 'TEXT NULL',
        'status'                => "VARCHAR(20) NOT NULL DEFAULT 'draft'",
        'source'                => "VARCHAR(20) NOT NULL DEFAULT 'ai'",
        'role_context'          => 'VARCHAR(255) NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
    ],
    'lms_ct_tests' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(200) NOT NULL',
        'role_description'      => 'TEXT NULL',
        'time_limit_minutes'    => 'INT NULL',
        'pass_mark'             => 'INT NULL',
        'is_archived'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
    ],
    'lms_ct_test_skills' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'test_id'        => 'INT NOT NULL',
        'skill'          => 'VARCHAR(120) NOT NULL',
        'difficulty'     => 'VARCHAR(20) NOT NULL',
        'format'         => 'VARCHAR(20) NOT NULL',
        'question_count' => 'INT NOT NULL DEFAULT 5',
        'sort_order'     => 'INT NOT NULL DEFAULT 0',
    ],
    'lms_ct_test_questions' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'test_id'     => 'INT NOT NULL',
        'question_id' => 'INT NOT NULL',
        'sort_order'  => 'INT NOT NULL DEFAULT 0',
    ],
    // One candidate's attempt. snapshot_json freezes exactly what they were
    // shown (questions, answers in their shuffled order, marks), so editing or
    // hiding a bank question later never changes a result. The link's token is
    // stored only as a SHA-256 hash.
    'lms_ct_sittings' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'test_id'               => 'INT NULL',
        'candidate_name'        => 'VARCHAR(200) NOT NULL',
        'candidate_email'       => 'VARCHAR(255) NULL',
        'token_hash'            => 'CHAR(64) NOT NULL',
        'snapshot_json'         => 'LONGTEXT NOT NULL',
        'responses_json'        => 'TEXT NULL',
        'time_limit_minutes'    => 'INT NULL',
        'expires_datetime'      => 'DATETIME NOT NULL',
        'started_datetime'      => 'DATETIME NULL',
        'submitted_datetime'    => 'DATETIME NULL',
        'finish_reason'         => 'VARCHAR(20) NULL',
        'score_percent'         => 'DECIMAL(5,1) NULL',
        'skills_json'           => 'TEXT NULL',
        'notes'                 => 'TEXT NULL',
        'is_cancelled'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'processes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'title'             => 'VARCHAR(255) NOT NULL',
        'description'       => 'TEXT NULL',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'process_steps' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'process_id'        => 'INT NOT NULL',
        'type'              => "VARCHAR(50) NOT NULL DEFAULT 'process'",
        'label'             => "VARCHAR(255) NOT NULL DEFAULT ''",
        'description'       => 'TEXT NULL',
        'url'               => 'VARCHAR(500) NULL',
        'x'                 => 'INT NOT NULL DEFAULT 0',
        'y'                 => 'INT NOT NULL DEFAULT 0',
        'width'             => 'INT NOT NULL DEFAULT 160',
        'height'            => 'INT NOT NULL DEFAULT 80',
        'color'             => "VARCHAR(20) NULL DEFAULT '#0078d4'",
        'color2'            => 'VARCHAR(20) NULL',
        'lane_id'           => 'INT NULL',
        'group_id'          => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'process_annotations' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'process_id'        => 'INT NOT NULL',
        'text'              => 'TEXT NULL',
        'x'                 => 'INT NOT NULL DEFAULT 0',
        'y'                 => 'INT NOT NULL DEFAULT 0',
        'width'             => 'INT NOT NULL DEFAULT 180',
        'height'            => 'INT NOT NULL DEFAULT 100',
        'color'             => "VARCHAR(20) NULL DEFAULT '#fff59d'",
        'color2'            => 'VARCHAR(20) NULL',
    ],

    'process_connectors' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'process_id'        => 'INT NOT NULL',
        'from_step_id'      => 'INT NOT NULL',
        'to_step_id'        => 'INT NOT NULL',
        'label'             => "VARCHAR(255) NULL DEFAULT ''",
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'process_groups' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'process_id'        => 'INT NOT NULL',
        'label'             => "VARCHAR(100) NULL DEFAULT ''",
        'color'             => "VARCHAR(20) NULL DEFAULT '#e3f2fd'",
        'color2'            => 'VARCHAR(20) NULL',
        'x'                 => 'INT NOT NULL DEFAULT 0',
        'y'                 => 'INT NOT NULL DEFAULT 0',
        'width'             => 'INT NOT NULL DEFAULT 240',
        'height'            => 'INT NOT NULL DEFAULT 160',
    ],

    'process_lanes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'process_id'        => 'INT NOT NULL',
        'label'             => "VARCHAR(100) NULL DEFAULT ''",
        'color'             => "VARCHAR(20) NULL DEFAULT '#f5f7fa'",
        'color2'            => 'VARCHAR(20) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'height'            => 'INT NOT NULL DEFAULT 180',
    ],

    'process_step_types' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'name'           => 'VARCHAR(100) NOT NULL',
        'slug'           => 'VARCHAR(50) NOT NULL',
        'shape'          => "VARCHAR(30) NOT NULL DEFAULT 'rounded'",
        'color'          => "VARCHAR(20) NOT NULL DEFAULT '#0078d4'",
        'display_order'  => 'INT NOT NULL DEFAULT 0',
        'is_active'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_builtin'     => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // Workflows module — automation engine with cross-module triggers.
    // conditions and actions are JSON-in-TEXT so the rule shape can evolve
    // without a schema migration each time the engine grows new operators
    // or action kinds.
    'workflows' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(255) NOT NULL',
        'description'       => 'TEXT NULL',
        'trigger_event'     => 'VARCHAR(100) NOT NULL',
        'conditions'        => 'TEXT NULL',
        'actions'           => 'TEXT NOT NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'last_run_datetime' => 'DATETIME NULL',
        'last_run_status'   => 'VARCHAR(20) NULL',
        'run_count'         => 'INT NOT NULL DEFAULT 0',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        'tenant_id'         => 'INT NULL',   // GH #209: NULL = shared (every company); set = that company only
        'run_order'         => 'INT NOT NULL DEFAULT 0',      // discussion #304: order on its trigger; 0 = not placed (runs after, oldest first)
        'stop_after'        => 'TINYINT(1) NOT NULL DEFAULT 0',   // discussion #304: when it runs, later workflows for the event do not
    ],

    'webhook_deliveries' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'workflow_id'        => 'INT NULL',
        'execution_id'       => 'INT NULL',
        'preset'             => 'VARCHAR(20) NULL',
        'url'                => 'VARCHAR(2000) NOT NULL',
        'method'             => "VARCHAR(10) NOT NULL DEFAULT 'POST'",
        'request_headers'    => 'TEXT NULL',
        'request_body'       => 'MEDIUMTEXT NULL',
        'payload_purged'     => 'TINYINT(1) NOT NULL DEFAULT 0',
        'status'             => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'attempts'           => 'INT NOT NULL DEFAULT 0',
        'max_attempts'       => 'INT NOT NULL DEFAULT 6',
        'next_attempt_at'    => 'DATETIME NULL',
        'last_status_code'   => 'INT NULL',
        'last_error'         => 'VARCHAR(500) NULL',
        'response_snippet'   => 'MEDIUMTEXT NULL',
        'created_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'delivered_datetime' => 'DATETIME NULL',
    ],

    'workflow_scheduled_emissions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'trigger_event'    => 'VARCHAR(100) NOT NULL',
        'entity_key'       => 'VARCHAR(120) NOT NULL',
        'fingerprint'      => 'VARCHAR(64) NOT NULL',
        'emitted_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'webhook_message_formats' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'format_key'       => 'VARCHAR(40) NOT NULL',
        'label'            => 'VARCHAR(100) NOT NULL',
        'body_template'    => 'TEXT NOT NULL',
        'url_pattern'      => 'VARCHAR(255) NULL',
        'markdown_hint'    => 'VARCHAR(255) NULL',
        'is_builtin'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    'workflow_executions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'workflow_id'       => 'INT NULL',
        'workflow_name'     => 'VARCHAR(255) NULL',
        'trigger_event'     => 'VARCHAR(100) NOT NULL',
        'trigger_payload'   => 'TEXT NULL',
        'status'            => 'VARCHAR(20) NOT NULL',
        'is_dry_run'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'started_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime' => 'DATETIME NULL',
        'step_log'          => 'TEXT NULL',
        'error_message'     => 'TEXT NULL',
        'tenant_id'         => 'INT NULL',   // GH #209: the EVENT's company; NULL = unknown, every-company viewers only
    ],

    'knowledge_articles' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(255) NOT NULL',
        'body'                  => 'LONGTEXT NULL',
        'author_id'             => 'INT NOT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_datetime'     => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_published'          => 'TINYINT(1) NULL DEFAULT 1',
        'view_count'            => 'INT NULL DEFAULT 0',
        'next_review_date'      => 'DATE NULL',
        'owner_id'              => 'INT NULL',
        'embedding'             => 'LONGTEXT NULL',
        'embedding_updated'     => 'DATETIME NULL',
        // GH #449: which model made `embedding` (aiEmbeddingModelId()) - only vectors of
        // the model configured now are compared. includes/knowledge/kb_embeddings.php.
        'embedding_model'       => 'VARCHAR(191) NULL',
        'is_archived'           => 'TINYINT(1) NULL DEFAULT 0',
        'archived_datetime'     => 'DATETIME NULL',
        'archived_by_id'        => 'INT NULL',
        'version'               => 'INT NOT NULL DEFAULT 1',
        // Which company OWNS the article. ⚠️ NULL = SHARED WITH EVERY COMPANY here,
        // NOT "belongs to Default" as it does for tickets/assets — Knowledge has its
        // own filter helper for exactly this reason (see includes/tenancy.php).
        // NULL is also the zero-migration default: existing articles stay shared,
        // which is precisely today's behaviour.
        'tenant_id'             => 'INT NULL',
        // WHO may read it: 'internal' | 'customer' | 'public'. Defaults to 'internal'
        // so running Database Verify can NEVER start disclosing existing articles to
        // anonymous web chat visitors — authors opt in per article.
        'audience'              => "VARCHAR(20) NOT NULL DEFAULT 'internal'",
        // GH #640: its information classification (knowledge_classifications) - a label, never a
        // permission. NULL = not classified, which is every existing article.
        'classification_id'     => 'INT NULL',
        // ── Folders and per-document permissions ────────────────────────────
        // Which folder the article lives in. NULL = the root, which is where
        // every existing article lands on upgrade: zero migration, and the
        // resulting state (root, inheriting, unrestricted) is indistinguishable
        // from how the module behaved before folders existed.
        'folder_id'             => 'INT NULL',
        // 0 = Open: readable unless a DENY names you.
        // 1 = Restricted: readable only if a GRANT names you.
        // The polarity lives on the OBJECT, never on the access rows, so an
        // allow and a deny cannot coexist and there is no precedence rule.
        'is_restricted'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        // 1 = take permissions from the parent folder and ignore my own rows.
        // Default 1 so an upgraded install inherits from a root that restricts
        // nothing — i.e. nothing changes.
        'inherit_permissions'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // ── Knowledge folders ───────────────────────────────────────────────────
    // A document lives in EXACTLY ONE folder. That is the load-bearing decision:
    // with several parents, "inherit from parent" has no answer — most-permissive
    // leaks, most-restrictive loses documents people filed themselves. Appearing
    // in two places is what knowledge_shortcuts is for.
    'knowledge_api_references' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id' => 'INT NOT NULL',
        'operation' => 'VARCHAR(16) NOT NULL',
        'parent_id' => 'INT NOT NULL DEFAULT 0',
        'client_reference' => 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
        'request_hash' => 'CHAR(64) NOT NULL',
        'object_id' => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_images' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'article_id' => 'INT NOT NULL',
        'stored_name' => 'VARCHAR(64) NOT NULL',
        'original_name' => 'VARCHAR(255) NOT NULL',
        'mime_type' => 'VARCHAR(100) NOT NULL',
        'size_bytes' => 'INT UNSIGNED NOT NULL',
        'sha256' => 'CHAR(64) NOT NULL',
        'created_by_id' => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_folders' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        // NULL = a top-level folder. The root itself is not a row.
        'parent_id'           => 'INT NULL',
        'name'                => 'VARCHAR(255) NOT NULL',
        // Same meaning as on an article — see above.
        'is_restricted'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'inherit_permissions' => 'TINYINT(1) NOT NULL DEFAULT 1',
        // GH #492: 1 = deleted from the tree, but the row stays so recycled
        // articles keep their path and access rules; restoring one revives it.
        'is_deleted'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Who to ask when a folder ends up unreachable. Not a permission by
        // itself: recovery is the knowledge.admin floor, which always passes.
        'owner_id'            => 'INT NULL',
        // ⚠️ NULL = shared with every company, exactly as on knowledge_articles,
        // and the OPPOSITE of tickets/assets. See includes/tenancy.php.
        'tenant_id'           => 'INT NULL',
        'created_by_id'       => 'INT NULL',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // ── The access list ─────────────────────────────────────────────────────
    // 🔑 THERE IS NO allow/deny COLUMN, AND ITS ABSENCE IS THE GUARANTEE. The
    // polarity comes from the object (is_restricted): rows on an Open object are
    // denies, rows on a Restricted object are grants. A contradictory pair
    // therefore cannot be stored, so there is no precedence rule to remember and
    // no effective-permissions dialog to explain. This is the same instinct as
    // the audience ladder — make the contradiction inexpressible rather than
    // adjudicating it.
    //
    // ⚠️ Flipping an object's polarity WIPES its rows. Keeping them dormant would
    // mean an invisible entry that springs back to life on the next flip, which
    // is the "an unloaded checkbox looks exactly like OFF" failure in a costume.
    'knowledge_acl' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        // 'folder' | 'article'
        'object_type'    => 'VARCHAR(10) NOT NULL',
        'object_id'      => 'INT NOT NULL',
        // 'analyst' | 'team' | 'user' | 'user_group'
        'principal_type' => 'VARCHAR(12) NOT NULL',
        'principal_id'   => 'INT NOT NULL',
        'created_by_id'  => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // ── Shortcuts ───────────────────────────────────────────────────────────
    // A pointer with NO permissions of its own — it resolves to the target and
    // the target's rules decide. That is what keeps the tree single-parent while
    // still letting a document appear in two places. Deliberately has no
    // polarity, no ACL, and no audience: a shortcut can never GRANT, and the
    // reader must filter shortcuts by target readability at list time or the
    // row leaks the target's title.
    'knowledge_shortcuts' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'folder_id'        => 'INT NULL',
        'article_id'       => 'INT NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // ── User groups ─────────────────────────────────────────────────────────
    // NOT lms_learning_groups. The driving case is ad hoc and short-lived —
    // three engineers on site for a week needing one folder — and routing that
    // through the LMS to grant a document permission would be daft. `users` has
    // no grouping of any kind today, so a table was needed regardless.
    'knowledge_user_groups' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_user_group_members' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'group_id'   => 'INT NOT NULL',
        // A member is an analyst OR a portal user, never both: 'analyst' | 'user'.
        'member_type'=> 'VARCHAR(10) NOT NULL',
        'member_id'  => 'INT NOT NULL',
        // ⚠️ The whole reason this table exists. "For the week" is the requirement
        // as stated, and an access list that quietly stays open after the
        // engineers go home is the failure worth designing out on day one.
        // NULL = no expiry.
        'expires_at' => 'DATETIME NULL',
        // Copied in from this directory group (people_group_directory_links); NULL = added by
        // hand. TRAP: the directory copy only ever removes rows that have it.
        'source_dir_group_id' => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // A People group that includes directory groups: their members are copied in after every
    // directory import (PeopleGroupDirectory::syncProvider()). #659 follow-up.
    'people_group_directory_links' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'group_id'            => 'INT NOT NULL',
        'directory_group_id'  => 'INT NOT NULL',
        'added_by_analyst_id' => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // ── Audit ───────────────────────────────────────────────────────────────
    // Modelled on document_access_log, which already does this job for attached
    // documents. ⚠️ VIEWS ARE A DIFFERENT VOLUME CLASS FROM EDITS: view_count
    // already increments on every read, and a row per view on a busy KB is
    // millions a year. Creates, edits, permission changes, deletes and
    // administrator-floor passes are rare and are what somebody actually comes
    // looking for — do not let view spam bury them.
    // GH #468: "Was this helpful?" votes and "Report as outdated" on articles.
    // kind 'vote' (helpful 1/0, one per reader) | 'outdated'. Comments: analysts only.
    // GH #467: the Knowledge articles a ticket used.
    'ticket_knowledge_articles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'article_id'       => 'INT NOT NULL',
        'source'           => "VARCHAR(10) NOT NULL DEFAULT 'manual'",
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_feedback' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'article_id'        => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',
        'user_id'           => 'INT NULL',
        'kind'              => 'VARCHAR(12) NOT NULL',
        'helpful'           => 'TINYINT(1) NULL',
        'comment'           => 'TEXT NULL',
        'resolved_datetime' => 'DATETIME NULL',
        'resolved_by_id'    => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #480: each analyst's pinned Knowledge articles, for the start page.
    'knowledge_pins' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'article_id'       => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        // 'folder' | 'article'
        'object_type'      => 'VARCHAR(10) NOT NULL',
        'object_id'        => 'INT NOT NULL',
        // create | edit | view | delete | restore | move | permissions | admin_override
        'action'           => 'VARCHAR(20) NOT NULL',
        'analyst_id'       => 'INT NULL',
        'user_id'          => 'INT NULL',
        // JSON. For a permission change: what the rows were and what they became.
        'detail'           => 'LONGTEXT NULL',
        'ip_address'       => 'VARCHAR(45) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'knowledge_article_versions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'article_id'        => 'INT NOT NULL',
        'version'           => 'INT NOT NULL',
        'title'             => 'VARCHAR(255) NOT NULL',
        'body'              => 'LONGTEXT NULL',
        'saved_by_id'       => 'INT NOT NULL',
        'saved_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #640: the classifications an article can carry (Knowledge -> Settings -> Classifications).
    // colour is one of KB_CLASS_COLOURS (includes/knowledge/classifications.php), never a typed value.
    'knowledge_classifications' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(60) NOT NULL',
        'colour'           => "VARCHAR(10) NOT NULL DEFAULT 'grey'",
        'sort_order'       => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #639: knowledge articles linked to configuration items (includes/knowledge/cmdb_links.php).
    'knowledge_cmdb_objects' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'article_id'           => 'INT NOT NULL',
        'cmdb_object_id'       => 'INT NOT NULL',
        'linked_by_analyst_id' => 'INT NULL',
        'linked_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'knowledge_tags' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'knowledge_article_tags' => [
        'article_id'    => 'INT NOT NULL',
        'tag_id'        => 'INT NOT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Knowledge gaps — the Knowledge assistant. One closed ticket says almost
    // nothing ("reset password, asked user to log in again" is not an article);
    // fourteen of them is a different statement. This is a CACHE — every row
    // can be dropped and rebuilt by re-running the analysis. It exists only
    // because embedding a ticket costs a paid API call.
    'knowledge_gap_tickets' => [
        'ticket_id'             => 'INT NOT NULL',
        'embedding'             => 'LONGTEXT NULL',
        'embedded_datetime'     => 'DATETIME NULL',
        // Similarity to the CLOSEST published article — low means nothing in
        // the KB answers this ticket, which is what makes it a gap candidate.
        'best_article_id'       => 'INT NULL',
        'best_similarity'       => 'FLOAT NULL',
        // 0-100: how much of an article could actually be written from this one
        // ticket. Picks which ticket in a cluster gets drafted from, and decides
        // whether the assistant has to interview the analyst instead.
        'richness'              => 'INT NOT NULL DEFAULT 0',
        'analysed_datetime'     => 'DATETIME NULL',
        'tenant_id'             => 'INT NULL',
    ],

    'knowledge_gap_clusters' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'label'                 => 'VARCHAR(255) NOT NULL',
        'seed_ticket_id'        => 'INT NULL',
        // The ticket the assistant drafts FROM — the richest in the cluster, not
        // the newest. A thin ticket counts towards the total but is never handed
        // to the model as the source.
        'best_ticket_id'        => 'INT NULL',
        'max_richness'          => 'INT NOT NULL DEFAULT 0',
        'ticket_count'          => 'INT NOT NULL DEFAULT 0',
        'first_ticket_datetime' => 'DATETIME NULL',
        'last_ticket_datetime'  => 'DATETIME NULL',
        // open | dismissed | written. 'dismissed' has to survive a re-analysis,
        // which is the whole reason clusters are stored rather than recomputed
        // on every view.
        'status'                => "VARCHAR(20) NOT NULL DEFAULT 'open'",
        'dismissed_by_id'       => 'INT NULL',
        'dismissed_datetime'    => 'DATETIME NULL',
        'article_id'            => 'INT NULL',
        'signature'             => 'VARCHAR(64) NULL',
        'tenant_id'             => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    'knowledge_gap_cluster_tickets' => [
        'cluster_id'    => 'INT NOT NULL',
        'ticket_id'     => 'INT NOT NULL',
        'similarity'    => 'FLOAT NULL',
    ],

    'software_inventory_apps' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'display_name'      => 'VARCHAR(512) NOT NULL',
        'publisher'         => 'VARCHAR(512) NULL',
        'first_detected'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // Manually added applications (#1549). 'agent' = discovered by the
        // inventory agent / system-info submit / Intune; 'manual' = typed in.
        // Cloud platforms have nothing to install, so nothing discovers them —
        // and that also made all of `software_licences` unreachable for SaaS,
        // since its app_id is NOT NULL.
        // ⚠️ The agent MAY adopt a manual row (its installs should attach to the
        // row somebody already curated) but must NEVER overwrite the name,
        // publisher, URL or notes a person chose, nor flip source back.
        'source'            => "VARCHAR(20) NOT NULL DEFAULT 'agent'",
        'app_url'           => 'VARCHAR(500) NULL',
        'notes'             => 'LONGTEXT NULL',
        'created_by'        => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'software_inventory_detail' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'host_id'           => 'INT NOT NULL',
        'app_id'            => 'INT NOT NULL',
        'display_version'   => 'VARCHAR(100) NULL',
        'install_date'      => 'VARCHAR(50) NULL',
        'uninstall_string'  => 'LONGTEXT NULL',
        'install_location'  => 'LONGTEXT NULL',
        'estimated_size'    => 'VARCHAR(100) NULL',
        'system_component'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_seen'         => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'source'            => "VARCHAR(64) NOT NULL DEFAULT 'agent'",
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        'observed_at'=>'DATETIME NULL',
        'imported_at'=>'DATETIME NULL',
    ],

    'software_licences' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'app_id'            => 'INT NOT NULL',
        'licence_type'      => 'VARCHAR(50) NOT NULL',
        'licence_term'      => 'VARCHAR(25) NULL',   // subscription | perpetual | perpetual_maintenance; NULL = not said (5.11.0)
        'licence_key'       => 'VARCHAR(500) NULL',
        'quantity'          => 'INT NULL',
        'renewal_date'      => 'DATE NULL',
        'notice_period_days'=> 'INT NULL',
        'portal_url'        => 'VARCHAR(500) NULL',
        'cost'              => 'DECIMAL(10,2) NULL',
        'currency'          => 'VARCHAR(10) NULL DEFAULT \'GBP\'',
        'purchase_date'     => 'DATE NULL',
        'vendor_contact'    => 'VARCHAR(500) NULL',
        'notes'             => 'LONGTEXT NULL',
        'status'            => 'VARCHAR(20) NOT NULL DEFAULT \'Active\'',
        'created_by'        => 'INT NULL',
        'created_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
        'contract_id'       => 'INT NULL',   // GH #577: the contract it is bought under; cleared by ContractsService::deleteContract()
    ],

    // Licence seats (GH #437) - a person or an asset using a seat of a licence. Kept when
    // removed (removed_datetime), so the licence's history says who had it.
    'software_licence_assignments' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'licence_id'             => 'INT NOT NULL',
        'user_id'                => 'INT NULL',
        'asset_id'               => 'INT NULL',
        'note'                   => 'VARCHAR(255) NULL',
        'assigned_by_analyst_id' => 'INT NULL',
        'assigned_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'removed_by_analyst_id'  => 'INT NULL',
        'removed_datetime'       => 'DATETIME NULL',
        // GH #578: the directory group this seat came from - NULL = given by hand, which the
        // group sync never touches. Given and removed by the sync have no analyst.
        'source_group_id'        => 'INT NULL',
    ],
    // GH #578: the directory groups whose members fill a licence's seats, kept in step after
    // every directory import (SoftwareSeatGroups::syncProvider()).
    'software_licence_groups' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'licence_id'            => 'INT NOT NULL',
        'group_id'              => 'INT NOT NULL',
        'added_by_analyst_id'   => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Ingest log for software-inventory agent submissions — the submit
    // endpoint always wrote here but the table was never defined (silent
    // try/catch), so logging never worked. Defined 2026-07-03.
    'software_inventory_log' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'host_id'          => 'INT NULL',
        'api_response'     => 'LONGTEXT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'apikeys' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'apikey'     => 'VARCHAR(50) NULL',
        'analyst_id' => 'INT NULL',
        'label'      => 'VARCHAR(100) NULL',
        'datestamp'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'active'     => 'TINYINT(1) NULL DEFAULT 1',
        // Multi-tenancy: the company an ingest key belongs to (NULL = Default).
        'tenant_id'  => 'INT NULL',
        // When an inventory agent / the browser extension last used the key. A key an agent
        // has used never opens the extension dashboard. includes/extension_keys.php.
        'agent_used_datetime'     => 'DATETIME NULL',
        'extension_used_datetime' => 'DATETIME NULL',
        // The key's SHA-256; `apikey` then holds only its first 8 characters (includes/agent_keys.php).
        'apikey_hash'             => 'CHAR(64) NULL',
    ],

    // The browser extension's personal keys (includes/extension_keys.php) - only the hash kept.
    'extension_keys' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'         => 'INT NOT NULL',
        'key_hash'           => 'CHAR(64) NOT NULL',
        'key_hint'           => 'VARCHAR(12) NULL',
        'label'              => 'VARCHAR(100) NULL',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_used_datetime' => 'DATETIME NULL',
        'active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        // The per-minute limit, counted here: api_rate_limits has a foreign key to apikeys.
        'rate_window'        => 'DATETIME NULL',
        'rate_count'         => 'INT NOT NULL DEFAULT 0',
    ],

    'api_rate_limits' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'apikey_id'     => 'INT NOT NULL',
        'request_count' => 'INT NOT NULL DEFAULT 0',
        'window_start'  => 'DATETIME NOT NULL',
    ],

    // REST API v1 keys (System > API) — distinct from the legacy `apikeys`
    // table above (api/external ingest): stored hashed, granular permission
    // map (JSON), optional company scope, acts as an analyst.
    // MCP sign-in with OAuth (MCP-OAuth-Design): apps, one-use codes, tokens (all hashed).
    'oauth_clients' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'client_id'        => 'VARCHAR(500) NOT NULL',
        'client_id_hash'   => 'CHAR(64) NOT NULL',
        'name'             => 'VARCHAR(200) NOT NULL',
        'redirect_uris'    => 'TEXT NOT NULL',
        'source'           => "VARCHAR(10) NOT NULL DEFAULT 'manual'",
        'is_approved'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_blocked'       => 'TINYINT(1) NOT NULL DEFAULT 0',   // System -> API: refused under every policy
        'fetched_datetime' => 'DATETIME NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'oauth_codes' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'code_hash'        => 'CHAR(64) NOT NULL',
        'client_id_hash'   => 'CHAR(64) NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'redirect_uri'     => 'VARCHAR(1000) NOT NULL',
        'code_challenge'   => 'VARCHAR(128) NOT NULL',
        'scopes'           => 'VARCHAR(255) NOT NULL',
        'resource'         => 'VARCHAR(500) NOT NULL',
        'expires_datetime' => 'DATETIME NOT NULL',
        'used'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'oauth_tokens' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'grant_id'           => 'CHAR(32) NOT NULL',
        'client_id_hash'     => 'CHAR(64) NOT NULL',
        'analyst_id'         => 'INT NOT NULL',
        'scopes'             => 'VARCHAR(255) NOT NULL',
        'resource'           => 'VARCHAR(500) NOT NULL',
        'access_hash'        => 'CHAR(64) NOT NULL',
        'access_expires'     => 'DATETIME NOT NULL',
        'refresh_hash'       => 'CHAR(64) NULL',
        'refresh_expires'    => 'DATETIME NULL',
        'replaced'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'revoked'            => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_used_datetime' => 'DATETIME NULL',
    ],
    'api_keys' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'key_prefix'            => 'VARCHAR(16) NOT NULL',
        'key_hash'              => 'CHAR(64) NOT NULL',
        'analyst_id'            => 'INT NOT NULL',
        'permissions'           => 'LONGTEXT NULL',
        'company_ids'           => 'TEXT NULL',
        'rate_limit_per_minute' => 'INT NULL',
        'active'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'expires_at'            => 'DATETIME NULL',
        'last_used_at'          => 'DATETIME NULL',
        'last_used_ip'          => 'VARCHAR(45) NULL',
        'created_by'            => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // GH #287: optional restrictions - NULL = any address / any time / the install's limits.
        'allowed_ips'           => 'TEXT NULL',
        'allowed_hours'         => 'TEXT NULL',
        'download_alert_files'  => 'INT NULL',
        'download_limit_files'  => 'INT NULL',
        'download_limit_mb'     => 'INT NULL',
        'suspended_reason'      => 'VARCHAR(255) NULL',
    ],

    // GH #287: the API activity log - one row per call, never the contents.
    'api_request_log' => [
        'id'               => 'BIGINT NOT NULL AUTO_INCREMENT',
        'api_key_id'       => 'INT NULL',
        'channel'          => "VARCHAR(8) NOT NULL DEFAULT 'rest'",
        'method'           => 'VARCHAR(8) NOT NULL',
        'path'             => 'VARCHAR(255) NOT NULL',
        'status'           => 'SMALLINT NOT NULL',
        'error_code'       => 'VARCHAR(50) NULL',
        'duration_ms'      => 'INT NULL',
        'bytes_out'        => 'BIGINT NULL',
        'ip_address'       => 'VARCHAR(45) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Ticket messages translated into an analyst's language (includes/ticket_ai.php).
    'ticket_message_translations' => [
        'email_id'         => 'INT NOT NULL',
        'lang'             => 'VARCHAR(12) NOT NULL',
        'source_lang'      => 'VARCHAR(12) NULL',
        'is_same'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'body'             => 'MEDIUMTEXT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The AI activity log (includes/ai_activity.php): one row per AI call, metadata only.
    'ai_activity_log' => [
        'id'               => 'BIGINT NOT NULL AUTO_INCREMENT',
        'feature'          => 'VARCHAR(40) NOT NULL',
        'kind'             => "VARCHAR(12) NOT NULL DEFAULT 'chat'",
        'provider'         => "VARCHAR(30) NOT NULL DEFAULT ''",
        'model'            => "VARCHAR(120) NOT NULL DEFAULT ''",
        'outcome'          => "VARCHAR(8) NOT NULL DEFAULT 'ok'",
        'error'            => 'VARCHAR(500) NULL',
        'tokens_in'        => 'INT NULL',
        'tokens_out'       => 'INT NULL',
        'duration_ms'      => 'INT NULL',
        'items'            => 'INT NULL',
        'actor_type'       => "VARCHAR(10) NOT NULL DEFAULT 'system'",
        'actor_id'         => 'INT NULL',
        'record_type'      => 'VARCHAR(40) NULL',
        'record_id'        => 'INT NULL',
        'endpoint'         => 'VARCHAR(190) NULL',
        'ip_address'       => 'VARCHAR(45) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // Prompts and responses - only while "Keep prompts and responses" is on.
    'ai_activity_text' => [
        'log_id'   => 'BIGINT NOT NULL',
        'prompt'   => 'MEDIUMTEXT NULL',
        'response' => 'MEDIUMTEXT NULL',
    ],

    // GH #287: the API security log (alerts and refusals), System -> API -> Threat protection.
    'api_key_events' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'api_key_id'       => 'INT NULL',
        'event'            => 'VARCHAR(30) NOT NULL',
        'ip_address'       => 'VARCHAR(45) NULL',
        'detail'           => 'VARCHAR(500) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'api_key_rate_limits' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'api_key_id'    => 'INT NOT NULL',
        'request_count' => 'INT NOT NULL DEFAULT 0',
        'window_start'  => 'DATETIME NOT NULL',
    ],

    // GH #416 / #417: files sent to the REST API in pieces, waiting for their hand-over.
    'api_uploads' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'upload_id'             => 'CHAR(34) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        'api_key_id'            => 'INT NOT NULL',
        'purpose'               => 'VARCHAR(32) NOT NULL',
        'filename'              => 'VARCHAR(255) NOT NULL',
        'size_bytes'            => 'BIGINT NOT NULL',
        'received_bytes'        => 'BIGINT NOT NULL DEFAULT 0',
        'expected_sha256'       => 'CHAR(64) NULL',
        'sha256'                => 'CHAR(64) NULL',
        'stored_name'           => 'VARCHAR(64) NOT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_datetime'    => 'DATETIME NULL',
        'expires_datetime'      => 'DATETIME NOT NULL',
        'used_datetime'         => 'DATETIME NULL',
        'used_parent_id'        => 'INT NULL',
        'used_object_id'        => 'INT NULL',
        'used_client_reference' => 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL',
    ],

    'task_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'is_closed'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'task_priorities' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'tasks' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'title'               => 'VARCHAR(255) NOT NULL',
        'description'         => 'LONGTEXT NULL',
        'status_id'           => 'INT NULL',
        'priority_id'         => 'INT NULL',
        'start_date'          => 'DATE NULL',
        'due_date'            => 'DATE NULL',
        'assigned_analyst_id' => 'INT NULL',
        'assigned_team_id'    => 'INT NULL',
        // Contractors (3.3.0) - includes/task_contractors.php.
        'assigned_supplier_id' => 'INT NULL',
        'assigned_contact_id' => 'INT NULL',
        'parent_task_id'      => 'INT NULL',
        'ticket_id'           => 'INT NULL',
        'source_submission_id' => 'INT NULL',   // GH #426: the request whose "What happens next" made this task
        'change_id'           => 'INT NULL',
        'contract_id'         => 'INT NULL',
        // SCOPED DATA, like tickets and assets: NULL = the Default company's,
        // NOT "shared". Existing tasks stay NULL and become Default-owned, which
        // is the same migration tickets and assets took.
        'tenant_id'           => 'INT NULL',
        'board_position'      => 'INT NOT NULL DEFAULT 0',
        'created_by_id'       => 'INT NOT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_datetime'  => 'DATETIME NULL',
        // WHEN THE WORK IS PLANNED FOR (GH #112). Deliberately the same three
        // columns, with the same names, that a ticket's scheduled work uses —
        // one convention for "this is booked in", not two.
        //
        // These are NAIVE wall-clock values, like every other scheduling field:
        // a 2pm slot means 2pm to whoever reads it. Never run them through
        // parseUTCDate/tzOpts. See the "Timezones and Time Handling" note.
        //
        // Separate from start_date/due_date, which are a plan and a deadline and
        // stay date-only. "Due by Friday" and "being done 09:00-11:00 on Tuesday"
        // are different statements and a task can carry both.
        'work_start_datetime' => 'DATETIME NULL',
        'work_end_datetime'   => 'DATETIME NULL',
        'work_all_day'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Recurring tasks (#94). A recurrence is a SERIES, not a template:
        // recurrence_id names the rule every occurrence was made by, and
        // recurrence_master_id points at the FIRST task of the series so any
        // occurrence can show a reader where it started. Both NULL on the vast
        // majority of tasks, which do not repeat.
        'recurrence_id'        => 'INT NULL',
        'recurrence_master_id' => 'INT NULL',
        // Repeating task evidence (#181) - see freeitsm.sql for each one.
        'scheduled_date'         => 'DATE NULL',
        // GH #190 phase 4: the period it checks, and the due date it was created with (set once).
        'period_start'           => 'DATE NULL',
        'period_end'             => 'DATE NULL',
        'original_due_date'      => 'DATE NULL',
        'previous_occurrence_id' => 'INT NULL',
        'created_via'            => 'VARCHAR(20) NULL',
        'completed_by_id'        => 'INT NULL',
        'skipped_datetime'       => 'DATETIME NULL',
        // GH #442: archived by hand / restored - includes/task_archive.php.
        'archived_datetime'      => 'DATETIME NULL',
        'restored_datetime'      => 'DATETIME NULL',
        // Projects (3.2.0): a project's work items ARE tasks, so a task names the
        // project and the stage/phase it belongs to. NULL on every other task.
        'project_id'          => 'INT NULL',
        'project_stage_id'    => 'INT NULL',
        // 3.3.0: how long the work is expected to take, in hours. Read by the
        // Projects capacity view and estimate-vs-logged; NULL = not estimated.
        'estimate_hours'      => 'DECIMAL(7,2) NULL',
        // GH #184: the task's place within its project stage (the Plan tab's
        // order). NOT board_position, which is the task's place in its Tasks-board
        // status column - sharing it meant moving a card on the board reshuffled the
        // plan. NULL = after the numbered ones, in board order; cleared whenever the
        // task changes stage, so it never arrives somewhere carrying another lane's number.
        'project_position'    => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Repeating task evidence (#181): the record that outlives what it describes.
    // No foreign keys, deliberately - see the block comment in freeitsm.sql.
    'task_events' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'recurrence_id'    => 'INT NULL',
        'event_type'       => 'VARCHAR(30) NOT NULL',
        'analyst_id'       => 'INT NULL',
        'actor_kind'       => "VARCHAR(12) NOT NULL DEFAULT 'analyst'",
        'actor_name'       => 'VARCHAR(150) NULL',
        'from_value'       => 'VARCHAR(255) NULL',
        'to_value'         => 'VARCHAR(255) NULL',
        'detail_json'      => 'TEXT NULL',
        'job_run_id'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    'task_recurrence_versions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'recurrence_id'    => 'INT NOT NULL',
        'version_no'       => 'INT NOT NULL',
        'change_kind'      => 'VARCHAR(20) NOT NULL',
        'rule_json'        => 'TEXT NOT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'title'            => 'VARCHAR(255) NULL',
        'master_task_id'   => 'INT NULL',
        'tenant_id'        => 'INT NULL',
        'analyst_id'       => 'INT NULL',
        'actor_name'       => 'VARCHAR(150) NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    'task_removed_records' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'                => 'INT NOT NULL',
        'recurrence_id'          => 'INT NULL',
        'previous_occurrence_id' => 'INT NULL',
        'tenant_id'              => 'INT NULL',
        'title'                  => 'VARCHAR(255) NULL',
        'scheduled_date'         => 'DATE NULL',
        'due_date'               => 'DATE NULL',
        'removed_by_id'          => 'INT NULL',
        'removed_by_name'        => 'VARCHAR(150) NULL',
        'removed_datetime'       => 'DATETIME NOT NULL',
        'snapshot_json'          => 'LONGTEXT NOT NULL',
    ],

    /**
     * The rule behind a repeating task (#94, dschipfel).
     *
     * One row per SERIES. Every task the series produces carries its id, and the
     * rule is read to work out the next date each time one is completed (mode
     * 'completion') or by the worker (mode 'schedule').
     *
     * The copy_* flags are the reporter's own list: description, subtasks,
     * assignees, tags, links and attachments, each optional because "carry the
     * attachments forward" is right for a checklist and wrong for an audit that
     * gathers fresh evidence every quarter.
     */
    'task_recurrences' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        // completion = count from the day it was finished (Planner's behaviour).
        // schedule   = fixed dates whether or not the last one was done.
        'mode'                => "VARCHAR(12) NOT NULL DEFAULT 'completion'",
        'freq'                => "VARCHAR(10) NOT NULL DEFAULT 'weekly'",
        'interval_n'          => 'INT NOT NULL DEFAULT 1',
        'weekdays'            => 'VARCHAR(20) NULL',      // weekly: ISO days, "1,4"
        'month_mode'          => "VARCHAR(4) NULL",       // dom | nth
        'day_of_month'        => 'INT NULL',              // 1..31, or -1 = last day
        'nth'                 => 'INT NULL',              // 1..5, or -1 = last
        'nth_weekday'         => 'INT NULL',              // ISO 1..7
        'month_of_year'       => 'INT NULL',              // yearly: 1..12
        'ends_mode'           => "VARCHAR(12) NOT NULL DEFAULT 'never'",
        'ends_on'             => 'DATE NULL',
        'max_occurrences'     => 'INT NULL',
        // Starts at 1: the task the series was created from is its first
        // occurrence, so "after 6" produces six tasks in total and not seven.
        'occurrences_created' => 'INT NOT NULL DEFAULT 1',
        'copy_description'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'copy_subtasks'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'copy_assignee'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'copy_tags'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'copy_links'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'copy_attachments'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        // GH #190 phase 4: the period each occurrence checks, and its due offset.
        'period_mode'         => "VARCHAR(16) NOT NULL DEFAULT 'none'",
        'due_offset_mode'     => "VARCHAR(16) NOT NULL DEFAULT 'same_day'",
        'due_offset_days'     => 'INT NOT NULL DEFAULT 0',
        // schedule mode only: the date the worker should next produce one for.
        'next_due_date'       => 'DATE NULL',
        'is_active'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'       => 'INT NULL',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL',
    ],

    // Time actually SPENT on a task, as many sessions as it took (GH #112).
    // Mirrors ticket_time_entries column for column, because it is the same idea
    // about a different record — a second, subtly different shape would be the
    // thing that later drifts.
    'task_time_entries' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'             => 'INT NOT NULL',
        'analyst_id'          => 'INT NOT NULL',
        'notes'               => 'LONGTEXT NULL',
        'time_spent_minutes'  => 'INT NOT NULL',
        'entry_datetime'      => 'DATETIME NOT NULL',
        'is_active'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    'task_tags' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'task_tag_map' => [
        'task_id' => 'INT NOT NULL',
        'tag_id'  => 'INT NOT NULL',
    ],

    // GH #430: every version of a task's description, so the history can show what it was
    // before and after each change. Kept only from the day this shipped - none are invented.
    'task_description_revisions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'before_text'      => 'LONGTEXT NULL',
        'after_text'       => 'LONGTEXT NULL',
        'analyst_id'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'task_comments' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'           => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',   // NULL = System: a workflow wrote it (GH #274)
        'comment'           => 'LONGTEXT NOT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // The other people on a task (GH #89) — shown as "Involved". Modelled on
    // change_cab_members: Changes already solved "several named people on one
    // record, each with their own state", so this is the same shape rather than
    // a new one. See includes/services/tasks.php for the rules.
    //
    // 🔴 THE OWNER IS NOT IN HERE. Accountability stays in
    // tasks.assigned_analyst_id and nowhere else — two homes would be two things
    // that can disagree. The consequence is that the existing column keeps its
    // exact meaning, so the REST contract, stored workflows and board grouping
    // are unchanged BY DEFINITION rather than by inspection.
    //
    // ⚠️ is_completed is only ever SHOWN when the `tasks_collaborator_completion`
    // setting is on, but it is recorded regardless — turning the setting off must
    // hide ticks, never destroy them, exactly as narrowing `tasks_time_scope`
    // hides hours somebody recorded rather than deleting them.
    'task_collaborators' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'            => 'INT NOT NULL',
        'analyst_id'         => 'INT NOT NULL',
        'is_completed'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'completed_datetime' => 'DATETIME NULL',
        'added_by_id'        => 'INT NULL',
        'added_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'            => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    /* A named exercise that several forms' submissions belong to - "Staff
       Survey 2026", "ISO 27001 evidence round". Optional: a laptop request
       form belongs to nothing.

       `closed_datetime` NULL = open. What closing DOES is an operator setting
       (`forms_collection_close_effect`), not a property of the row, because
       different organisations mean different things by it - and whatever it
       means, it is evaluated when asked and NEVER written onto the forms. If
       closing stamped is_portal_visible = 0 on three forms, reopening would
       turn all three back on, including one deliberately kept off the portal. */
    /* WHO may request a form from the self-service catalogue (GH #145).
       🔑 NO ROWS MEANS EVERYONE — the normal case and every pre-existing form,
       so this ships with no migration and nothing silently disappearing.
       ⚠️ It restricts the CATALOGUE, not the module: analysts reach forms
       through module access and are unaffected.
       🔴 Carried forward by createVersion(), or pressing Save would republish a
       restricted form to every customer. */
    // #598: catalogue items sharing a form (includes/services/catalogue_items.php).
    // #628: how the portal's request catalogue is grouped (includes/services/catalogue_categories.php).
    'catalogue_categories' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'sort_order'       => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'catalogue_items' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(150) NOT NULL',
        'form_id'          => 'INT NOT NULL',
        'summary'          => 'VARCHAR(255) NULL',
        'price'            => 'DECIMAL(18,2) NULL',
        'currency'         => 'VARCHAR(3) NULL',
        'price_period'     => 'VARCHAR(10) NULL',
        'image_path'       => 'VARCHAR(100) NULL',
        'fill_field_label' => 'VARCHAR(255) NULL',
        'fill_price_field_label' => 'VARCHAR(255) NULL',   // GH #647: the field filled with the item's price
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sort_order'       => 'INT NOT NULL DEFAULT 0',
        'category_id'      => 'INT NULL',   // #628
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],
    'catalogue_item_audiences' => [
        'item_id'        => 'INT NOT NULL',
        'principal_type' => 'VARCHAR(12) NOT NULL',
        'principal_id'   => 'INT NOT NULL',
    ],
    'form_audiences' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'form_id'        => 'INT NOT NULL',
        // 'user_group' today. A column rather than a form_user_groups table
        // because naming individuals is the obvious next ask, and the column
        // costs nothing now where a migration would cost something then.
        'principal_type' => 'VARCHAR(12) NOT NULL',
        'principal_id'   => 'INT NOT NULL',
    ],

    /* A form somebody started and did not finish.
       🔴 A SEPARATE TABLE, deliberately, not a status on form_submissions —
       that table is read by the submissions list, the collection view, the
       counts, the exports, the approval inbox, the workflow triggers and the
       REST API, and a draft appearing in any of them is a half-filled record
       presented as a real one. Here it is invisible to all of them.
       ⚠️ Pinned to the exact form VERSION: createVersion() renumbers every
       field, so answers keyed by old ids would attach to the wrong questions. */
    'form_drafts' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'form_id'       => 'INT NOT NULL',
        // 'analyst' | 'portal'. The kind is stored, not inferred: `analysts`
        // and `users` are separate id spaces. One pair rather than two nullable
        // ids because a UNIQUE key over nullable columns constrains nothing in
        // MySQL — NULLs compare as distinct and duplicates slip through.
        'owner_kind'    => "VARCHAR(10) NOT NULL",
        'owner_id'      => 'INT NOT NULL',
        'answers'       => 'LONGTEXT NULL',
        'created_date'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_date' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'form_collections' => [
        'id'              => 'INT NOT NULL AUTO_INCREMENT',
        'name'            => 'VARCHAR(255) NOT NULL',
        'description'     => 'TEXT NULL',
        'closed_datetime' => 'DATETIME NULL',
        'closed_by'       => 'INT NULL',
        'created_by'      => 'INT NULL',
        'created_date'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_date'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'         => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // Access services (GH #505, wiki Access-Services-Design): something people can have
    // access to, with an owner, a deputy and the group(s) that give it. Always one
    // company's, like cost centres. The removal and owner-change columns are read by the
    // portal pages (stage 3); their defaults are what @bigtrodat asked for.
    'access_services' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NOT NULL',
        'name'              => 'VARCHAR(150) NOT NULL',
        'description'       => 'VARCHAR(1000) NULL',
        'owner_user_id'     => 'INT NULL',   // a person...
        'owner_group_id'    => 'INT NULL',   // ...or a people group (knowledge_user_groups), never both
        'deputy_user_id'    => 'INT NULL',
        'removal_mode'      => "VARCHAR(10) NOT NULL DEFAULT 'owner'",       // none | owner | form
        'removal_form_id'   => 'INT NULL',
        'min_members'       => 'INT NULL',                                   // NULL = no minimum
        'owner_change_mode' => "VARCHAR(10) NOT NULL DEFAULT 'immediate'",   // immediate | manager
        // A catalogue item with NO approval step gives this service at once (a free
        // subscription), or never - access then only follows an approval. Off by default.
        'grant_without_approval' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer (Access-Module-Design)
        'review_months'     => 'INT NOT NULL DEFAULT 3',   // access reviews: every N months, 0 = never
        'sensitivity'       => "VARCHAR(10) NOT NULL DEFAULT 'medium'",   // low | medium | high (privileged) - Access-Module-Design stage 3
        'default_days'      => 'INT NULL',   // stage 4: access lasts this many days unless the giver chooses an end date; NULL = until removed
        'knowledge_article_id' => 'INT NULL',   // stage 4: a Knowledge article on how to use it, linked on My access
        'policy_course_id'  => 'INT NULL',   // stage 4: an LMS policy the person must accept before the access is given
        // GH #574: direct adds (the owner's Services I own -> Add, an analyst's Add) need an
        // approved request - the owner's wait for the service's access approvers, an analyst's
        // are refused except an audited emergency add. 0 = as before.
        'changes_need_request' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // GH #574: a service's ACCESS APPROVERS - the business people who authorise access to it
    // (a board for a finance application), separately from IT and from the owner. People
    // (users) or people groups; used by the "The access service's approvers" approval step
    // and by "Changes need an approved request". They approve and do nothing else.
    'access_service_approvers' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'service_id'       => 'INT NOT NULL',
        'member_type'      => 'VARCHAR(10) NOT NULL',   // user | group (knowledge_user_groups)
        'member_id'        => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // The group(s) a service gives, each with HOW its membership is changed:
    // entra (Graph) | manual (a task for a team) - and, from stage 2, ldap | workflow.
    // directory_group_id is NULL only for a manual group nobody imports (label says what).
    'access_service_groups' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'service_id'         => 'INT NOT NULL',
        'directory_group_id' => 'INT NULL',
        'method'             => 'VARCHAR(10) NOT NULL',
        'label'              => 'VARCHAR(255) NULL',
        'manual_team_id'     => 'INT NULL',
        'sort_order'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer (Access-Module-Design)
    ],
    // Who has what: one row per person per service per spell of access. A removed row is
    // kept - "who had the finance share in March?" - and a new grant is a new row.
    // state: adding | active | removing | removed | failed. source: request | analyst |
    // owner | directory (found in the group, never added by FreeITSM).
    'access_grants' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'service_id'            => 'INT NOT NULL',
        'user_id'               => 'INT NOT NULL',
        'state'                 => 'VARCHAR(10) NOT NULL',
        'source'                => 'VARCHAR(10) NOT NULL',
        'submission_id'         => 'INT NULL',
        'granted_by_analyst_id' => 'INT NULL',
        'granted_by_user_id'    => 'INT NULL',
        'granted_datetime'      => 'DATETIME NULL',
        'removed_datetime'      => 'DATETIME NULL',
        'removed_by_analyst_id' => 'INT NULL',
        'removed_by_user_id'    => 'INT NULL',
        'removal_source'        => 'VARCHAR(10) NULL',   // analyst | owner | request | directory
        'removed_reason'        => 'VARCHAR(500) NULL',
        'expires_at'            => 'DATETIME NULL',      // stage 4: the day the access ends (00:00 of that date), removed by the daily job
        'expiry_reminded_datetime' => 'DATETIME NULL',   // stage 4: the "your access ends soon" reminder was sent (claimed before sending)
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer (Access-Module-Design)
    ],
    // Every change FreeITSM made, or tried to make, to a group - the work queue and the
    // log in one (like email_send_log): who, which group, add or remove, why, the result
    // and the directory's OWN words. 🔴 THE ATTEMPT, NOT THE SUCCESS: a failure is a row.
    // state: pending | waiting (a task or another system has it) | done | failed | cancelled.
    'access_changes' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'grant_id'                => 'INT NOT NULL',
        'service_id'              => 'INT NOT NULL',
        'service_group_id'        => 'INT NULL',
        'user_id'                 => 'INT NOT NULL',
        'action'                  => 'VARCHAR(6) NOT NULL',    // add | remove
        'method'                  => 'VARCHAR(10) NOT NULL',
        'state'                   => 'VARCHAR(10) NOT NULL',
        'group_name'              => 'VARCHAR(255) NULL',      // denormalised: still readable after a delete
        'person_name'             => 'VARCHAR(255) NULL',
        'task_id'                 => 'INT NULL',
        'attempts'                => 'INT NOT NULL DEFAULT 0',
        'http_status'             => 'INT NULL',
        'server_response'         => 'TEXT NULL',
        'message'                 => 'VARCHAR(1000) NULL',
        'triggered_by_analyst_id' => 'INT NULL',
        'triggered_by_user_id'    => 'INT NULL',
        'submission_id'           => 'INT NULL',
        'created_datetime'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_datetime'      => 'DATETIME NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer (Access-Module-Design)
    ],

    // Named approval chains (GH #160 Part C): steps chosen on many forms.
    'form_approval_chains' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(100) NOT NULL',
        'description'   => 'TEXT NULL',
        'steps'         => 'LONGTEXT NOT NULL',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'    => 'INT NULL',
        'created_date'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_date' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'forms' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'title'          => 'VARCHAR(255) NOT NULL',
        'description'    => 'LONGTEXT NULL',
        'is_active'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by'     => 'INT NULL',
        'created_date'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'modified_by'    => 'INT NULL',
        'modified_date'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // Versioning (#442): a form's history is a chain of rows, each
        // pointing back at its predecessor via parent_form_id. The leaf
        // (no children) is the current editable version; older rows are
        // frozen snapshots. version_number is the position in the
        // chain — set on create / clone, NEVER incremented by an
        // in-place save (regular Save just updates modified_by/date).
        'parent_form_id' => 'INT NULL',
        'version_number' => 'INT NOT NULL DEFAULT 1',
        // Offer this form in the self-service portal's request catalogue.
        // Separate from is_active (the analyst-side on/off) and defaulting to 0,
        // so upgrading never exposes an existing internal form to customers.
        'is_portal_visible' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Catalogue-request approval (#928): gate a portal submission behind a
        // designated approver before a ticket is raised. FK on approver_id lives
        // in freeitsm.sql. requires_approval on + approver_id NULL = unconfigured.
        'requires_approval' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'approver_id'       => 'INT NULL',
        // Group approval (GH #220): approval_team_id set = a TEAM decides instead of
        // approver_id - approvals_required different members approve, and
        // rejections_required different members reject (1 = the first "no"
        // declines). NULL = the named-person approval above, exactly as before.
        // approval_exclude_requester: in named-person mode, refuse the requester
        // approving their own request (team mode always does). FK in freeitsm.sql.
        'approval_team_id'           => 'INT NULL',
        'approvals_required'         => 'INT NOT NULL DEFAULT 1',
        'rejections_required'        => 'INT NOT NULL DEFAULT 1',
        'approval_exclude_requester' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Approval steps (GH #160 Part C): an ordered JSON list of steps (a person or a
        // team, "Only when", a fallback). NULL = the single policy above, unchanged.
        // approval_chain_id picks a named chain instead. TRAP: copyApprovalPolicy()
        // carries both to a new version - a setting Save drops is a setting lost.
        'approval_steps'             => 'LONGTEXT NULL',
        'approval_chain_id'          => 'INT NULL',
        // What happens when this form is submitted, approved or rejected
        // (discussion #95). JSON: {"submitted":[…],"approved":[…],"rejected":[…]},
        // each a list of {type, args} in the same shape the workflow engine's
        // actions use — because they ARE workflow actions, run by the same
        // handlers. JSON-in-TEXT for the same reason workflows.actions is:
        // the schema must not need a migration every time the engine grows a
        // new action kind.
        //
        // 🔑 NULL is meaningful and is NOT the same as an empty list. NULL means
        // "never configured", and the pre-#95 behaviour applies — nothing on
        // submit, and an approval raises a ticket the hard-coded way. That is
        // what makes this upgrade safe WITHOUT a data migration: every existing
        // form keeps doing exactly what it did. An empty list means somebody
        // opened the panel and deliberately chose nothing.
        // Which collection NEW submissions of this form are stamped into.
        // NULL = none, and that is the normal case. ⚠️ Carried forward by
        // createVersion(): the catalogue lists leaves, so a new version that
        // dropped this would silently unpair the form the moment somebody
        // pressed Save - exactly how approval gating was lost before #95.
        'collection_id'      => 'INT NULL',
        // WHERE this form's questions go, as opposed to what they are. JSON:
        // {"type":"flow|grid","rows":[{"cells":[{"field":<id>,"width":1-12,"rowspan":n}]}]}.
        //
        // 🔑 NULL is meaningful and is the normal case. It means "never laid out",
        // and the layout is then DERIVED from sort_order plus each field's width —
        // which is exactly what the form already draws. That is what makes this
        // migration-free: every existing form stores NULL and renders unchanged.
        //
        // 🔑 'flow' and 'grid' are the same format. A grid cell may span rows and
        // may hold no question; a flow layout is one where every rowspan is 1. That
        // is deliberate — it is what lets a cell designer be added later as a UI
        // rather than as a rewrite. See docs/design/form-designer.md.
        //
        // ⚠️ Carried forward by createVersion(), like collection_id and the action
        // lists above it. A per-form setting left out of that INSERT is a setting
        // that pressing Save deletes.
        'layout'             => 'LONGTEXT NULL',
        'submission_actions' => 'TEXT NULL',
        // The item's card in the portal catalogue (GH #348) - includes/catalogue_card.php.
        // All NULL = the card as before. ⚠️ Carried forward by createVersion(), like
        // everything above: a setting left out of that copy is one Save deletes.
        'catalogue_summary'      => 'VARCHAR(255) NULL',
        'catalogue_price'        => 'DECIMAL(18,2) NULL',
        'catalogue_currency'     => 'VARCHAR(3) NULL',     // NULL = the install's, fixed on each request
        'catalogue_price_period' => 'VARCHAR(10) NULL',    // CataloguePricePeriod; NULL = once
        'catalogue_image_path'   => 'VARCHAR(100) NULL',   // "<formId>/<32 hex>.<ext>", as upload_image.php writes it
        // #598: once catalogue items use this form, show the form itself too. Carried by createVersion().
        'catalogue_show_with_items' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // #628: the portal catalogue's section and the card's place in it. Carried by createVersion().
        'catalogue_category_id'  => 'INT NULL',
        'catalogue_sort_order'   => 'INT NOT NULL DEFAULT 0',
        // GH #348 slice 3: who the ticket an APPROVED request raises goes to, and its type.
        // NULL = as before (the type rules, nobody assigned). includes/catalogue_card.php.
        'catalogue_ticket_team_id'    => 'INT NULL',
        'catalogue_ticket_analyst_id' => 'INT NULL',
        'catalogue_ticket_type_id'    => 'INT NULL',
        // GH #505: approving a request for this item gives the requester this access
        // service (includes/access_services.php). NULL = none. ⚠️ Carried forward by
        // createVersion() (accessFormCopy) - a setting left out of that copy is one Save deletes.
        'access_service_id'           => 'INT NULL',
        // GH #572: who gets that access - NULL = the requester (as before), or the LABEL of a
        // People question on the form (by label, like a step's cost-centre question: field
        // ids change with every version). Carried forward by createVersion() too.
        'access_recipient_question'   => 'VARCHAR(255) NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'form_fields' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'form_id'       => 'INT NOT NULL',
        // 'section' is a presentational item, not a question: it renders as a
        // heading, never produces submission data, and owns the fields below it
        // until the next 'section'. Kept in this table so one flat sort_order
        // still describes the whole form.
        'field_type'    => 'VARCHAR(50) NOT NULL',
        'label'         => 'VARCHAR(255) NOT NULL',
        'options'       => 'LONGTEXT NULL',
        'is_required'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'sort_order'    => 'INT NOT NULL DEFAULT 0',
        // Per-field JSON. Today: the conditional-visibility rule, whose `field`
        // key is a form_fields.id. NULL = always visible = every pre-existing
        // row, so an upgraded form renders exactly as it did.
        'config'        => 'LONGTEXT NULL',
        // Soft delete — form_submission_data.field_id points at this row, so a
        // hard delete destroyed past respondents' answers. See freeitsm.sql.
        'is_deleted'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'form_submissions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'form_id'           => 'INT NOT NULL',
        // The ANALYST submitter. Readers LEFT JOIN this to `analysts`, so a
        // requester's id must never land here — separate id spaces.
        'submitted_by'      => 'INT NULL',
        // The REQUESTER submitter (portal request catalogue). Exactly one of
        // the two is set.
        'submitted_by_user_id' => 'INT NULL',
        // The ticket an analyst raised from this submission; NULL = not yet
        // actioned, which is what the queue filters on.
        'ticket_id'         => 'INT NULL',
        'submitted_date'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        // Catalogue-request approval (#928). approval_status: not_required (default,
        // and every pre-#928 row) / pending / approved / rejected. approver_id is
        // snapshotted from the form at submit time. FKs live in freeitsm.sql.
        'approval_status'            => "VARCHAR(20) NOT NULL DEFAULT 'not_required'",
        'approver_id'                => 'INT NULL',
        'approval_decided_by_id'     => 'INT NULL',
        'approval_decided_datetime'  => 'DATETIME NULL',
        'approval_comment'           => 'TEXT NULL',
        // Group approval (GH #220), SNAPSHOTTED from the form at submit time like
        // approver_id, so editing the form never reroutes or lowers the bar for a
        // request already waiting. approval_round goes up each time an
        // administrator moves the request; only votes from the current round count.
        'approval_team_id'           => 'INT NULL',
        'approvals_required'         => 'INT NULL',
        'rejections_required'        => 'INT NULL',
        'approval_exclude_requester' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'approval_round'             => 'INT NOT NULL DEFAULT 1',
        // GH #160 Part C: the steps SNAPSHOTTED at submit time (each marked skipped or
        // not) and the step it is on. The columns above hold the CURRENT step.
        'approval_steps'             => 'LONGTEXT NULL',
        'approval_step_no'           => 'INT NULL',
        // GH #160 Part C2: a step decided by people in the portal (manager / cost
        // centre owner) - worked out at each decision, never stored - who decided,
        // when the step was reached and last reminded, and #348 slice 4.
        'approver_kind'               => 'VARCHAR(20) NULL',
        'approval_cost_centre_id'     => 'INT NULL',
        'approval_decided_by_user_id' => 'INT NULL',
        'approval_step_datetime'      => 'DATETIME NULL',
        'approval_reminded_datetime'  => 'DATETIME NULL',
        'requester_cost_centre_id'    => 'INT NULL',
        // Which collection this submission WAS part of, stamped at submit
        // time from forms.collection_id. 🔑 The two are allowed to disagree:
        // re-pairing a form must never rewrite what last year's responses
        // belonged to. Same snapshot rule as approver_id above.
        'collection_id'     => 'INT NULL',
        // GH #190: made inside a task occurrence - its task, that task's company,
        // the retry key, and the correction that replaced it.
        'task_id'           => 'INT NULL',
        'tenant_id'         => 'INT NULL',
        'client_reference'  => 'VARCHAR(64) NULL',
        'superseded_by_id'  => 'INT NULL',
        'for_ticket_id'     => 'INT NULL',   // GH #272: made for a ticket (ticket_forms) - not ticket_id, which is "raised from"
        // GH #348: the item's price AS REQUESTED. Snapshotted, never read live: a
        // later change of the price must not rewrite what was asked for and approved.
        'catalogue_price'        => 'DECIMAL(18,2) NULL',
        'catalogue_currency'     => 'VARCHAR(3) NULL',
        'catalogue_price_period' => 'VARCHAR(10) NULL',
        // #598: the catalogue item asked for, and its name as asked (a snapshot).
        'catalogue_item_id'      => 'INT NULL',
        'catalogue_item_name'    => 'VARCHAR(150) NULL',
        // GH #505: the access service the item granted WHEN IT WAS ASKED FOR - a snapshot,
        // like the price. Its owner decides a "service owner" step; approval grants it.
        'access_service_id'      => 'INT NULL',
        // GH #572: the person the access is FOR, chosen in the item's People question when it
        // was asked for (a snapshot). NULL = the requester. Neither of them decides a step.
        'access_recipient_user_id' => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Group approval votes (GH #220): one row per person per request per round -
    // the UNIQUE key is what makes a second click from the same person count once,
    // even when two clicks race. was_member: they were in the team when they voted.
    'form_submission_votes' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'submission_id'  => 'INT NOT NULL',
        'approval_round' => 'INT NOT NULL DEFAULT 1',
        'analyst_id'     => 'INT NULL',
        'decision'       => 'VARCHAR(20) NOT NULL',
        'comment'        => 'TEXT NULL',
        'was_member'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'voted_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The administrator's actions on a request (GH #220): an override decision or
    // a move to another team or person, each with its reason. Never a vote.
    'form_submission_approval_events' => [
        'id'              => 'INT NOT NULL AUTO_INCREMENT',
        'submission_id'   => 'INT NOT NULL',
        'analyst_id'      => 'INT NULL',
        'user_id'         => 'INT NULL',   // GH #160 C2: a person in the portal
        'action'          => 'VARCHAR(30) NOT NULL',
        'detail'          => 'TEXT NULL',
        'reason'          => 'TEXT NULL',
        'event_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'form_submission_data' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'submission_id' => 'INT NOT NULL',
        'field_id'      => 'INT NOT NULL',
        'field_value'   => 'LONGTEXT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'wiki_scan_runs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'started_at'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_at'      => 'DATETIME NULL',
        'status'            => 'VARCHAR(20) NOT NULL DEFAULT \'running\'',
        'files_scanned'     => 'INT NOT NULL DEFAULT 0',
        'functions_found'   => 'INT NOT NULL DEFAULT 0',
        'classes_found'     => 'INT NOT NULL DEFAULT 0',
        'error_message'     => 'LONGTEXT NULL',
        'scanned_by'        => 'VARCHAR(100) NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_files' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'scan_id'           => 'INT NOT NULL',
        'file_path'         => 'VARCHAR(500) NOT NULL',
        'file_name'         => 'VARCHAR(255) NOT NULL',
        'folder_path'       => 'VARCHAR(500) NOT NULL',
        'file_type'         => 'VARCHAR(10) NOT NULL',
        'file_size_bytes'   => 'BIGINT NOT NULL DEFAULT 0',
        'line_count'        => 'INT NOT NULL DEFAULT 0',
        'last_modified'     => 'DATETIME NULL',
        'description'       => 'LONGTEXT NULL',
        'created_date'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_functions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'           => 'INT NOT NULL',
        'function_name'     => 'VARCHAR(255) NOT NULL',
        'line_number'       => 'INT NOT NULL',
        'end_line_number'   => 'INT NULL',
        'parameters'        => 'LONGTEXT NULL',
        'class_name'        => 'VARCHAR(255) NULL',
        'visibility'        => 'VARCHAR(20) NULL',
        'is_static'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'description'       => 'LONGTEXT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_classes' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'                   => 'INT NOT NULL',
        'class_name'                => 'VARCHAR(255) NOT NULL',
        'line_number'               => 'INT NOT NULL',
        'extends_class'             => 'VARCHAR(255) NULL',
        'implements_interfaces'     => 'LONGTEXT NULL',
        'description'               => 'LONGTEXT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_dependencies' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'           => 'INT NOT NULL',
        'dependency_type'   => 'VARCHAR(50) NOT NULL',
        'target_path'       => 'VARCHAR(500) NOT NULL',
        'resolved_file_id'  => 'INT NULL',
        'line_number'       => 'INT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_function_calls' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'       => 'INT NOT NULL',
        'function_name' => 'VARCHAR(255) NOT NULL',
        'line_number'   => 'INT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_db_references' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'           => 'INT NOT NULL',
        'table_name'        => 'VARCHAR(255) NOT NULL',
        'reference_type'    => 'VARCHAR(50) NOT NULL',
        'line_number'       => 'INT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    'wiki_session_vars' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'file_id'       => 'INT NOT NULL',
        'variable_name' => 'VARCHAR(255) NOT NULL',
        'access_type'   => 'VARCHAR(10) NOT NULL',
        'line_number'   => 'INT NULL',
    ],

    // Contracts module
    'supplier_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'supplier_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'suppliers' => [
        'id'                            => 'INT NOT NULL AUTO_INCREMENT',
        'legal_name'                    => 'VARCHAR(255) NOT NULL',
        'trading_name'                  => 'VARCHAR(255) NULL',
        'reg_number'                    => 'VARCHAR(50) NULL',
        'vat_number'                    => 'VARCHAR(50) NULL',
        'ticket_email'                  => 'VARCHAR(255) NULL',   // GH #307: their service desk's address, suggested in a ticket's To / Cc
        'customer_number'               => 'VARCHAR(100) NULL',   // #601: the number this supplier knows us by (contracts, POs, the PO PDF, ticket emails)
        'supplier_type_id'              => 'INT NULL',
        'supplier_status_id'            => 'INT NULL',
        'address_line_1'                => 'VARCHAR(255) NULL',
        'address_line_2'                => 'VARCHAR(255) NULL',
        'city'                          => 'VARCHAR(100) NULL',
        'county'                        => 'VARCHAR(100) NULL',
        'postcode'                      => 'VARCHAR(20) NULL',
        'country'                       => 'VARCHAR(100) NULL',
        'questionnaire_date_issued'     => 'DATE NULL',
        'questionnaire_date_received'   => 'DATE NULL',
        'comments'                      => 'LONGTEXT NULL',
        'is_active'                     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'supplies_assets'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        // GH #569: data protection - see includes/contracts/data_protection.php.
        'dpa_required'       => "VARCHAR(12) NOT NULL DEFAULT 'not_assessed'",
        'dpa_status'         => 'VARCHAR(12) NULL',
        'dpa_signed_date'    => 'DATE NULL',
        'dpa_link'           => 'VARCHAR(500) NULL',
        'toms_status'        => "VARCHAR(16) NOT NULL DEFAULT 'not_assessed'",
        'toms_reviewed_date' => 'DATE NULL',
        'toms_link'          => 'VARCHAR(500) NULL',
        'created_datetime'              => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'contacts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'supplier_id'       => 'INT NULL',
        'first_name'        => 'VARCHAR(100) NOT NULL',
        'surname'           => 'VARCHAR(100) NOT NULL',
        'email'             => 'VARCHAR(255) NULL',
        'mobile'            => 'VARCHAR(50) NULL',
        'job_title'         => 'VARCHAR(100) NULL',
        'direct_dial'       => 'VARCHAR(50) NULL',
        'switchboard'       => 'VARCHAR(50) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Discussion #603: what a supplier's contact does for us (Contracts -> Settings -> Contact roles).
    'contact_roles' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(60) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'contact_role_links' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'contact_id'        => 'INT NOT NULL',
        'role_id'           => 'INT NOT NULL',
    ],

    'contract_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'payment_schedules' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'contract_term_tabs' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(255) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'contract_term_values' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'contract_id'       => 'INT NOT NULL',
        'term_tab_id'       => 'INT NOT NULL',
        'content'           => 'LONGTEXT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'contracts' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        // The company that OWNS the contract (3.5.0) - scoped data, like assets:
        // NULL = the Default company, never "shared". Who it is WITH is the
        // separate party below. See includes/contract_party.php.
        'tenant_id'                 => 'INT NULL',
        'location_id'     => 'INT NULL',   // GH #311: System -> Locations - see includes/record_locations.php
        'contract_number'           => 'VARCHAR(50) NOT NULL',
        'title'                     => 'VARCHAR(255) NOT NULL',
        'description'               => 'LONGTEXT NULL',
        'supplier_id'               => 'INT NULL',
        // Who the contract is WITH (#153). 'supplier' = we buy (supplier_id), as every
        // contract was before; 'customer' = we sell, to a company and/or a person.
        // Who may SEE a contract is decided by its owning company (tenant_id) since
        // 3.5.0; until then a customer contract was hidden by its customer's company.
        'party_type'                => "VARCHAR(10) NOT NULL DEFAULT 'supplier'",
        'customer_tenant_id'        => 'INT NULL',
        'customer_user_id'          => 'INT NULL',
        'contract_owner_id'         => 'INT NULL',
        'contract_status_id'        => 'INT NULL',
        'contract_start'            => 'DATE NULL',
        'contract_end'              => 'DATE NULL',
        'notice_period_days'        => 'INT NULL',
        'notice_date'               => 'DATE NULL',
        // GH #570: the term and notice the date is worked out from - includes/contracts/notice.php.
        // notice_date_override defaults to 1 (as typed), so every existing date stays put.
        'term_type'                 => 'VARCHAR(8) NULL',
        'renewal_months'            => 'INT NULL',
        'notice_amount'             => 'INT NULL',
        'notice_unit'               => 'VARCHAR(8) NULL',
        'notice_end_of'             => 'VARCHAR(8) NULL',
        'notice_date_override'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        // GH #570 stage 2: the renewal decision and notice sent, each with who and when.
        'notice_decision'           => 'VARCHAR(12) NULL',
        'notice_decided_by'         => 'INT NULL',
        'notice_decided_datetime'   => 'DATETIME NULL',
        'notice_sent_date'          => 'DATE NULL',
        'notice_sent_by'            => 'INT NULL',
        'contract_value'            => 'DECIMAL(19,3) NULL',
        'currency'                  => 'VARCHAR(3) NULL',
        'payment_schedule_id'       => 'INT NULL',
        'cost_centre'               => 'VARCHAR(100) NULL',
        // 'cost_centre' above is the free text from before 3.5.0, shown until a cost centre is chosen.
        'cost_centre_id'  => 'INT NULL',   // GH #160: the cost centre it is charged to - see includes/cost_centre_assign.php
        'dms_link'                  => 'VARCHAR(500) NULL',
        'terms_status'              => 'VARCHAR(20) NULL',
        'personal_data_transferred' => 'TINYINT(1) NULL',
        'dpia_required'             => 'TINYINT(1) NULL',
        'dpia_completed_date'       => 'DATE NULL',
        'dpia_dms_link'             => 'VARCHAR(500) NULL',
        // GH #569: the contract's own DPA / TOMs instead of its supplier's (the values
        // below are used only while the flag is set), and its third-country transfers.
        'dpa_own'                   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'toms_own'                  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'dpa_required'       => "VARCHAR(12) NOT NULL DEFAULT 'not_assessed'",
        'dpa_status'         => 'VARCHAR(12) NULL',
        'dpa_signed_date'    => 'DATE NULL',
        'dpa_link'           => 'VARCHAR(500) NULL',
        'toms_status'        => "VARCHAR(16) NOT NULL DEFAULT 'not_assessed'",
        'toms_reviewed_date' => 'DATE NULL',
        'toms_link'          => 'VARCHAR(500) NULL',
        'transfer_state'            => "VARCHAR(12) NOT NULL DEFAULT 'not_assessed'",
        'is_active'                 => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'          => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // GH #569: a contract's third-country transfers - one row per destination country.
    'contract_transfers' => [
        'id'           => 'INT NOT NULL AUTO_INCREMENT',
        'contract_id'  => 'INT NOT NULL',
        'country_code' => 'CHAR(2) NOT NULL',     // ISO 3166-1 alpha-2
        'mechanism'    => 'VARCHAR(12) NULL',     // adequacy | scc | bcr | derogation | other; NULL = not yet
        'link'         => 'VARCHAR(500) NULL',
        'sort_order'   => 'INT NOT NULL DEFAULT 1',
    ],

    // GH #570: a contract's earlier terms, kept when it rolls forward - see freeitsm.sql.
    'contract_notice_cycles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'contract_id'      => 'INT NOT NULL',
        'contract_end'     => 'DATE NULL',
        'notice_date'      => 'DATE NULL',
        'decision'         => 'VARCHAR(12) NULL',
        'decided_by'       => 'INT NULL',
        'decided_datetime' => 'DATETIME NULL',
        'notice_sent_date' => 'DATE NULL',
        'notice_sent_by'   => 'INT NULL',
        'new_contract_end' => 'DATE NULL',
        'rolled_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // RFP Builder (feature of the Contracts module)
    'rfps' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        // The company that owns the RFP (3.5.0) - scoped data, NULL = Default.
        // Everything below an RFP (documents, requirements, sections, scores)
        // follows its RFP. See includes/rfp_scope.php.
        'tenant_id'                => 'INT NULL',
        'name'                     => 'VARCHAR(200) NOT NULL',
        'status'                   => "VARCHAR(50) NOT NULL DEFAULT 'draft'",
        'contract_id'              => 'INT NULL',
        'chosen_supplier_id'       => 'INT NULL',
        'style_guide'              => 'LONGTEXT NULL',
        'framing_context_text'     => 'LONGTEXT NULL',
        'created_by_analyst_id'    => 'INT NULL',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_departments' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'colour'            => "VARCHAR(7) NOT NULL DEFAULT '#6c757d'",
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_categories' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'name'              => 'VARCHAR(200) NOT NULL',
        'description'       => 'LONGTEXT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_documents' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'department_id'     => 'INT NULL',
        'filename'          => 'VARCHAR(255) NOT NULL',
        'original_filename' => 'VARCHAR(255) NOT NULL',
        'file_path'         => 'VARCHAR(500) NOT NULL',
        'raw_text'          => 'LONGTEXT NULL',
        'status'            => "VARCHAR(50) NOT NULL DEFAULT 'uploaded'",
        'uploaded_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_extracted_requirements' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'document_id'       => 'INT NOT NULL',
        'requirement_text'  => 'LONGTEXT NOT NULL',
        'requirement_type'  => "VARCHAR(50) NOT NULL DEFAULT 'requirement'",
        'source_quote'      => 'LONGTEXT NULL',
        'ai_confidence'     => 'DECIMAL(3,2) NULL',
        'is_consolidated'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_consolidated_requirements' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'category_id'       => 'INT NULL',
        'requirement_text'  => 'LONGTEXT NOT NULL',
        'requirement_type'  => "VARCHAR(50) NOT NULL DEFAULT 'requirement'",
        'priority'          => "VARCHAR(20) NOT NULL DEFAULT 'medium'",
        'ai_rationale'      => 'LONGTEXT NULL',
        'is_locked'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_consolidated_sources' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'consolidated_id'   => 'INT NOT NULL',
        'extracted_id'      => 'INT NOT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_conflicts' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'                   => 'INT NOT NULL',
        'consolidated_id_a'        => 'INT NOT NULL',
        'consolidated_id_b'        => 'INT NOT NULL',
        'ai_explanation'           => 'LONGTEXT NULL',
        'resolution'               => "VARCHAR(50) NOT NULL DEFAULT 'open'",
        'resolution_notes'         => 'LONGTEXT NULL',
        'resolved_by_analyst_id'   => 'INT NULL',
        'resolved_datetime'        => 'DATETIME NULL',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_output_sections' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'              => 'INT NOT NULL',
        'category_id'         => 'INT NOT NULL',
        'section_title'       => 'VARCHAR(300) NOT NULL',
        'section_content'     => 'LONGTEXT NULL',
        'version'             => 'INT NOT NULL DEFAULT 1',
        'is_manually_edited'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'requirements_hash'   => 'VARCHAR(64) NULL',
        'generated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'edited_datetime'     => 'DATETIME NULL',
    ],

    'rfp_section_history' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'section_id'          => 'INT NOT NULL',
        'version'             => 'INT NOT NULL',
        'section_content'     => 'LONGTEXT NULL',
        'is_manually_edited'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'    => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_document_sections' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'              => 'INT NOT NULL',
        'section_key'         => 'VARCHAR(50) NOT NULL',
        'section_title'       => 'VARCHAR(200) NOT NULL',
        'section_content'     => 'LONGTEXT NULL',
        'sort_order'          => 'INT NOT NULL DEFAULT 0',
        'is_manually_edited'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'inputs_hash'         => 'VARCHAR(64) NULL',
        'generated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'edited_datetime'     => 'DATETIME NULL',
    ],

    'rfp_invited_suppliers' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'supplier_id'       => 'INT NOT NULL',
        'invited_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'demo_date'         => 'DATE NULL',
        'notes'             => 'LONGTEXT NULL',
    ],

    'rfp_scores' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'supplier_id'       => 'INT NOT NULL',
        'analyst_id'        => 'INT NOT NULL',
        'consolidated_id'   => 'INT NOT NULL',
        'score'             => 'INT NULL',
        'notes'             => 'LONGTEXT NULL',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'rfp_processing_log' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'rfp_id'            => 'INT NOT NULL',
        'document_id'       => 'INT NULL',
        'section_id'        => 'INT NULL',
        'action'            => 'VARCHAR(100) NOT NULL',
        'status'            => 'VARCHAR(50) NOT NULL',
        'details'           => 'LONGTEXT NULL',
        'tokens_in'         => 'INT NULL',
        'tokens_out'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Service Status module
    'status_services' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'service_incident_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'is_resolved'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'service_impact_levels' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(50) NOT NULL',
        'colour'            => 'VARCHAR(20) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'severity_order'    => 'INT NOT NULL DEFAULT 99',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Uptime: does time at this level count as downtime? Defaults to 1 so an
        // upgrade is conservative — an existing custom level counts until somebody
        // says otherwise, rather than quietly vanishing from the figures. The
        // catch-up migration below then clears it for Maintenance / Operational /
        // No Disruption, which are the shipped levels where it is plainly wrong.
        'counts_as_downtime' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Incident update log (discussion #59, phase 2). Each row is a moment; the
    // per-service impacts at that moment live in the table below. See
    // includes/services/service_uptime.php for how the two are read back.
    'status_incident_updates' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'incident_id'       => 'INT NOT NULL',
        'status_id'         => 'INT NULL',
        'comment'           => 'LONGTEXT NULL',
        // DEFAULT 1 (#99): rows written before this column existed become
        // internal, so Database Verification cannot publish old
        // troubleshooting notes to the portal.
        'is_internal'       => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'status_incident_update_services' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'update_id'         => 'INT NOT NULL',
        'service_id'        => 'INT NOT NULL',
        'impact_level_id'   => 'INT NULL',
    ],

    // Planned maintenance (3.2.0) - not an incident until it starts; see
    // includes/service_status_planned.php and database/freeitsm.sql.
    'status_planned' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'title'                  => 'VARCHAR(255) NOT NULL',
        'comment'                => 'TEXT NULL',
        'planned_start_datetime' => 'DATETIME NOT NULL',
        'planned_end_datetime'   => 'DATETIME NULL',
        'state'                  => "VARCHAR(12) NOT NULL DEFAULT 'scheduled'",
        'incident_id'            => 'INT NULL',
        'project_id'             => 'INT NULL',
        'change_id'              => 'INT NULL',   // the change that announced it
        'created_by_id'          => 'INT NULL',
        'created_datetime'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'       => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'                => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'status_planned_services' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'planned_id'        => 'INT NOT NULL',
        'service_id'        => 'INT NOT NULL',
        'impact_level_id'   => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    'status_incidents' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'title'                 => 'VARCHAR(255) NOT NULL',
        'status_id'             => 'INT NULL',
        'comment'               => 'LONGTEXT NULL',
        'created_by_id'         => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'resolved_datetime'     => 'DATETIME NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'status_incident_services' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'incident_id'       => 'INT NOT NULL',
        'service_id'        => 'INT NOT NULL',
        'impact_level_id'   => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // CMDB ----------------------------------------------------------
    'cmdb_icons' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'icon_key'          => 'VARCHAR(50) NOT NULL',
        'label'             => 'VARCHAR(100) NOT NULL',
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
    ],

    'cmdb_classes' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'class_key'         => 'VARCHAR(100) NOT NULL',
        'name'              => 'VARCHAR(150) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'icon_id'           => 'INT NULL',
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'cmdb_class_properties' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'class_id'          => 'INT NOT NULL',
        'property_key'      => 'VARCHAR(100) NOT NULL',
        'label'             => 'VARCHAR(150) NOT NULL',
        'property_type'     => 'VARCHAR(20) NOT NULL',
        'target_class_id'   => 'INT NULL',
        'is_required'       => 'TINYINT(1) NULL DEFAULT 0',
        // object_ref only: 1 = a failure of the referenced object affects the
        // object holding this field. Drives the blast-radius walk.
        'spreads_impact'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'cmdb_class_property_options' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'property_id'       => 'INT NOT NULL',
        'option_value'      => 'VARCHAR(255) NOT NULL',
        'colour'            => 'VARCHAR(7) NULL',
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'cmdb_objects' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'class_id'          => 'INT NOT NULL',
        'name'              => 'VARCHAR(255) NOT NULL',
        'parent_id'         => 'INT NULL',
        'is_planned'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'retired_datetime'  => 'DATETIME NULL',   // GH #510: left service (kept, out of lists, pickers and blast radius); NULL = in use
        'ai_summary'        => 'LONGTEXT NULL',
        'ai_summary_generated_at' => 'DATETIME NULL',
        // Multi-tenancy SCOPED DATA: the company this CI belongs to, NULL =
        // Default's. Only cmdb_objects carries it — classes/properties/relationship
        // types are install-wide config, and the child tables inherit from here.
        'tenant_id'         => 'INT NULL',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'cmdb_object_properties' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'object_id'         => 'INT NOT NULL',
        'property_id'       => 'INT NOT NULL',
        'value_text'        => 'TEXT NULL',
        'value_number'      => 'DECIMAL(20,4) NULL',
        'value_date'        => 'DATETIME NULL',
        'value_boolean'     => 'TINYINT(1) NULL',
        'value_object_id'   => 'INT NULL',
        // GH #312: the id for a person / analyst / team / location / company /
        // supplier / contract property (which table = the property's type). No FK.
        'value_ref_id'      => 'INT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'cmdb_relationship_types' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'verb'              => 'VARCHAR(100) NOT NULL',
        'inverse_verb'      => 'VARCHAR(100) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        // none | to_from | from_to — whether a failure travels along this
        // relationship and which way. Defaults to 'none' so an upgraded
        // install spreads nothing until someone says it should.
        'impact_direction'  => "VARCHAR(10) NOT NULL DEFAULT 'none'",
        // GH #199 Part C: none | membership | placement - see database/freeitsm.sql.
        'redundancy'        => "VARCHAR(20) NOT NULL DEFAULT 'none'",
        'display_order'     => 'INT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NULL DEFAULT 1',
        'created_datetime'  => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // GH #508: every change to a CI - who, when, which field, old and new, and where from.
    // No foreign key to cmdb_objects on purpose: a deleted CI's history outlives it.
    'cmdb_object_history' => [
        'id'               => 'BIGINT NOT NULL AUTO_INCREMENT',
        'object_id'        => 'INT NOT NULL',
        'field_kind'       => 'VARCHAR(16) NOT NULL',
        'field_key'        => 'VARCHAR(100) NULL',
        'old_value'        => 'TEXT NULL',
        'new_value'        => 'TEXT NULL',
        'value_ref_kind'   => 'VARCHAR(30) NULL',
        'ref_object_id'    => 'INT NULL',
        'analyst_id'       => 'INT NULL',
        'actor_kind'       => 'VARCHAR(16) NULL',
        'actor_name'       => 'VARCHAR(255) NULL',
        'source'           => 'VARCHAR(16) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'cmdb_object_relationships' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'from_object_id'        => 'INT NOT NULL',
        'to_object_id'          => 'INT NOT NULL',
        'relationship_type_id'  => 'INT NOT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'ticket_cmdb_objects' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'             => 'INT NOT NULL',
        'cmdb_object_id'        => 'INT NOT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'created_by_analyst_id' => 'INT NULL',
    ],

    // GH #313: the CMDB assistant (includes/cmdb/assistant.php) - a private conversation
    // per analyst per company, and what it has learned about each company (shared).
    'cmdb_ai_threads' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',   // always the real company id, never NULL for Default
        'analyst_id'       => 'INT NOT NULL',
        'summary'          => 'MEDIUMTEXT NULL',
        'summary_upto_id'  => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'cmdb_ai_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'thread_id'        => 'INT NOT NULL',
        'role'             => 'VARCHAR(10) NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'chat'",
        'content'          => 'MEDIUMTEXT NULL',
        'proposals'        => 'MEDIUMTEXT NULL',   // JSON: pending | applied | dismissed | failed, for the propose slices
        'looked_at'        => 'TEXT NULL',
        'learned'          => 'TEXT NULL',         // JSON: cmdb_ai_facts ids noted this turn
        'analyst_id'       => 'INT NULL',          // the thread's analyst (so leaving removes it without FKs)
        'model'            => 'VARCHAR(120) NULL',
        'tokens_in'        => 'INT NULL',
        'tokens_out'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'cmdb_ai_facts' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NOT NULL',
        'topic'                 => 'VARCHAR(20) NOT NULL',
        'subject'               => 'VARCHAR(200) NOT NULL',
        'statement'             => 'VARCHAR(1000) NOT NULL',
        'source'                => "VARCHAR(10) NOT NULL DEFAULT 'assistant'",
        'source_message_id'     => 'INT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'updated_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Tickets ↔ assets (discussion #57). Two nullable creator columns because a
    // link can be made by an analyst or by a portal user, and they are different
    // tables. See freeitsm.sql for the full reasoning.
    // Assets covered by a contract (#106). `reference` is the link's own text -
    // a phone number, a line ID - because it describes the asset's place in
    // THIS contract rather than the asset itself.
    'contract_assets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'contract_id'      => 'INT NOT NULL',
        'asset_id'         => 'INT NOT NULL',
        'reference'        => 'VARCHAR(190) NULL',
        'linked_by_id'     => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // Saved table views (#96). `config` is the data-table engine's own state as
    // JSON - columns, order, sort, filters. Opaque here on purpose: a column per
    // setting would need a migration every time the engine gained one.
    'table_views' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'table_key'          => 'VARCHAR(32) NOT NULL',
        'name'               => 'VARCHAR(120) NOT NULL',
        'description'        => 'VARCHAR(500) NULL',
        'owner_id'           => 'INT NULL',
        'visibility'         => "VARCHAR(10) NOT NULL DEFAULT 'private'",
        'team_id'            => 'INT NULL',
        'config'             => 'MEDIUMTEXT NOT NULL',
        'created_datetime'   => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'   => 'DATETIME NULL',
        'last_used_datetime' => 'DATETIME NULL',
    ],
    // Report Packs: a multi-page report designed in Reporting and exported as a PDF.
    // The whole design (page setup, theme, header/footer/cover, criteria and every
    // block with its options) is ONE JSON document, read and written whole by the
    // designer - see includes/report_packs/. NULL never occurs: a new pack is saved
    // with a starter design.
    'report_packs' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(200) NOT NULL',
        'description'      => 'VARCHAR(500) NULL',
        'owner_id'         => 'INT NULL',
        'design'           => 'LONGTEXT NOT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
        'updated_by'       => 'INT NULL',
    ],
    // Who else may open a pack. target_type is 'analyst' / 'team' (target_id) or
    // 'department' (target_value = the free-text analysts.department, which has no
    // table of its own). can_edit 0 = open and export, 1 = also change it.
    'report_pack_shares' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'pack_id'          => 'INT NOT NULL',
        'target_type'      => 'VARCHAR(20) NOT NULL',
        'target_id'        => 'INT NULL',
        'target_value'     => 'VARCHAR(255) NULL',
        'can_edit'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'ticket_assets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'             => 'INT NOT NULL',
        'asset_id'              => 'INT NOT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'created_by_analyst_id' => 'INT NULL',
        'created_by_user_id'    => 'INT NULL',
    ],

    // Network Mapper — visual diagrams over the CMDB graph (see freeitsm.sql header).
    'network_diagrams' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'parent_diagram_id'     => 'INT NULL',
        'title'                 => 'VARCHAR(255) NOT NULL',
        'description'           => 'TEXT NULL',
        'version_label'         => 'VARCHAR(50) NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        // Optional paper-size overlay (NULL = no overlay shown). Surfaces on
        // the editor canvas as a dashed outline so analysts can see what
        // will fit before exporting to PNG/PDF. Persisted per-diagram.
        'paper_size'            => 'VARCHAR(20) NULL',
        'paper_orientation'     => 'VARCHAR(20) NULL',
        // Per-diagram header/footer override slots. NULL = inherit the
        // org-wide default from system_settings (`branding_header_left` etc.);
        // non-NULL = explicit override. Renders only when paper_size is set.
        'header_left'           => 'VARCHAR(200) NULL',
        'header_center'         => 'VARCHAR(200) NULL',
        'header_right'          => 'VARCHAR(200) NULL',
        'footer_left'           => 'VARCHAR(200) NULL',
        'footer_center'         => 'VARCHAR(200) NULL',
        'footer_right'          => 'VARCHAR(200) NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'network_diagram_nodes' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'     => 'INT NOT NULL',
        'cmdb_object_id' => 'INT NOT NULL',
        'x'              => 'INT NOT NULL DEFAULT 0',
        'y'              => 'INT NOT NULL DEFAULT 0',
        'size'           => "VARCHAR(20) NOT NULL DEFAULT 'medium'",
        'icon_override'  => 'VARCHAR(100) NULL',
        'colour_override' => 'VARCHAR(20) NULL',   // GH #433: #rrggbb, NULL = normal look
        'w'              => 'INT NULL',            // GH #433: box size in canvas px, NULL = automatic
        'h'              => 'INT NULL',
        'style'          => 'TEXT NULL',           // GH #433: the node's own look, JSON (sanitiseStyle)
        'page_key'       => 'INT NOT NULL DEFAULT 0',   // GH #433: page (network_diagram_pages.page_key)
        'layer_key'      => 'INT NOT NULL DEFAULT 0',   // ...and layer on it
        'group_key'      => 'VARCHAR(40) NULL',         // GH #433: Group / Ungroup
        'article_id'     => 'INT NULL',                 // GH #433: a linked Knowledge article
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    'network_diagram_connectors' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'           => 'INT NOT NULL',
        'from_node_id'         => 'INT NULL',          // GH #433: NULL when that end is a shape
        'to_node_id'           => 'INT NULL',
        'from_shape_uid'       => 'VARCHAR(20) NULL',  // GH #433: network_diagram_shapes.uid
        'to_shape_uid'         => 'VARCHAR(20) NULL',
        'style'                => 'TEXT NULL',         // GH #433: colour, width, arrows, routing (JSON)
        'cmdb_relationship_id' => 'INT NULL',
        'label'                => 'VARCHAR(255) NULL',
        'line_style'           => "VARCHAR(20) NULL DEFAULT 'solid'",
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // GH #433: freestanding shapes (not CMDB objects) - see database/freeitsm.sql
    'network_diagram_shapes' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'     => 'INT NOT NULL',
        'shape_type'     => 'VARCHAR(40) NOT NULL',
        'x'              => 'INT NOT NULL DEFAULT 0',
        'y'              => 'INT NOT NULL DEFAULT 0',
        'w'              => 'INT NOT NULL DEFAULT 120',
        'h'              => 'INT NOT NULL DEFAULT 80',
        'rotation'       => 'INT NOT NULL DEFAULT 0',
        'text'           => 'TEXT NULL',
        'style'          => 'TEXT NULL',
        'layer'          => "VARCHAR(10) NOT NULL DEFAULT 'back'",
        'z'              => 'INT NOT NULL DEFAULT 0',
        'icon_id'        => 'INT NULL',            // an imported library icon (shape_type 'icon')
        'page_key'       => 'INT NOT NULL DEFAULT 0',
        'layer_key'      => 'INT NOT NULL DEFAULT 0',
        'group_key'      => 'VARCHAR(40) NULL',
        'uid'            => 'VARCHAR(20) NULL',    // GH #433: what connectors point at
        'article_id'     => 'INT NULL',            // GH #433: a linked Knowledge article
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // GH #433: Knowledge articles related to a diagram (includes/services/network_articles.php)
    'network_diagram_articles' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'            => 'INT NOT NULL',
        'article_id'            => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #433: pages (tabs) and their layers - see database/freeitsm.sql
    'network_diagram_pages' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'  => 'INT NOT NULL',
        'page_key'    => 'INT NOT NULL DEFAULT 0',
        'name'        => 'VARCHAR(100) NOT NULL',
        'sort'        => 'INT NOT NULL DEFAULT 0',
    ],
    'network_diagram_layers' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'diagram_id'  => 'INT NOT NULL',
        'page_key'    => 'INT NOT NULL DEFAULT 0',
        'layer_key'   => 'INT NOT NULL DEFAULT 0',
        'name'        => 'VARCHAR(100) NOT NULL',
        'sort'        => 'INT NOT NULL DEFAULT 0',
        'visible'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'locked'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_background' => 'TINYINT(1) NOT NULL DEFAULT 0',   // discussion #434: the page's background layer, kept at the bottom
    ],

    // Discussion #503: maps on the self-service portal (includes/services/network_portal.php)
    'network_diagram_portal_views' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'map_id'                => 'INT NOT NULL',
        'name'                  => 'VARCHAR(100) NOT NULL',
        'is_everyone'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'layers'                => 'TEXT NULL',
        'hover'                 => 'TEXT NULL',
        'sort'                  => 'INT NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NULL',
        'updated_datetime'      => 'DATETIME NULL',
    ],
    'network_diagram_portal_audiences' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'view_id'       => 'INT NOT NULL',
        'audience_type' => 'VARCHAR(10) NOT NULL',
        'audience_id'   => 'INT NOT NULL',
    ],

    // GH #433: icon libraries imported from icons.diagrams.net (includes/services/network_icons.php)
    'network_icon_libraries' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'slug'             => 'VARCHAR(120) NOT NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'licence'          => 'VARCHAR(255) NULL',
        'author'           => 'VARCHAR(255) NULL',
        'author_url'       => 'VARCHAR(500) NULL',
        'source'           => 'VARCHAR(500) NULL',
        'icon_total'       => 'INT NOT NULL DEFAULT 0',
        'icon_count'       => 'INT NOT NULL DEFAULT 0',
        'status'           => "VARCHAR(20) NOT NULL DEFAULT 'importing'",
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'network_icon_library_icons' => [
        'id'          => 'INT NOT NULL AUTO_INCREMENT',
        'library_id'  => 'INT NOT NULL',
        'sort'        => 'INT NOT NULL DEFAULT 0',
        'title'       => 'VARCHAR(255) NULL',
        'tags'        => 'VARCHAR(1000) NULL',
        'mime'        => 'VARCHAR(40) NOT NULL',
        'data'        => 'MEDIUMBLOB NOT NULL',
        'w'           => 'INT NOT NULL DEFAULT 64',
        'h'           => 'INT NOT NULL DEFAULT 64',
        'uploaded_by_analyst_id' => 'INT NULL',   // GH #433: who added a My images picture
    ],

    // Search corpus — one row per searchable unit (ticket subject, email body,
    // note, and later attachment text). Fully derived: every row is rebuildable
    // from its source, so losing this table costs a reindex and nothing else.
    // The full-text indexes are NOT here — indexes come from the generated
    // includes/db_verify_indexes.php, which understands 'fulltext' as of #991.
    // See database/freeitsm.sql for why tenant_scope exists rather than a
    // nullable tenant_id alone: NULL means "the default company" on a ticket and
    // "every company" on a knowledge article.
    'search_documents' => [
        'id'               => 'BIGINT NOT NULL AUTO_INCREMENT',
        'source_type'      => 'VARCHAR(32) NOT NULL',
        'source_id'        => 'INT NOT NULL',
        'ticket_id'        => 'INT NULL',
        'tenant_id'        => 'INT NULL',
        'tenant_scope'     => "VARCHAR(16) NOT NULL DEFAULT 'company'",
        'is_internal'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'title'            => 'VARCHAR(500) NULL',
        'body'             => 'MEDIUMTEXT NULL',
        'source_datetime'  => 'DATETIME NULL',
        'indexed_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // War room — the fallback chat analysts use when Teams/Slack is unavailable.
    //
    // Every conversation is a row here, of one of four KINDS, so that messages
    // need exactly one foreign key instead of a nullable column per kind:
    //   all    — the one all-hands room. Always exists, always first.
    //   team   — one per team. team_id is UNIQUE and CASCADEs, so a team channel
    //            cannot be orphaned, duplicated, or renamed into a lie: its name
    //            is READ FROM `teams` at display time and never stored here.
    //   custom — somebody made it. This kind, and only this kind, has a lifecycle.
    //   dm     — a pair of analysts. `dm_key` is "<lower id>:<higher id>" and is
    //            UNIQUE, which is what stops two people opening a DM with each
    //            other simultaneously and getting one conversation each.
    //
    // created_by is NULLABLE (FK SET NULL): a channel must outlive the person who
    // opened it, or deleting a leaver would take the incident room with them.
    'warroom_channels' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'kind'              => "VARCHAR(10) NOT NULL DEFAULT 'custom'",
        'team_id'           => 'INT NULL',
        'dm_key'            => 'VARCHAR(41) NULL',
        'name'              => 'VARCHAR(120) NULL',
        'topic'             => 'VARCHAR(255) NULL',
        'is_private'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'archived_datetime' => 'DATETIME NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Membership, for private custom channels and for DMs. Public custom channels
    // also carry rows for whoever joined, so a member count means the same thing
    // whichever kind it is. Team membership is NOT duplicated here — that lives in
    // `analyst_teams` and is read from there, so the two can never disagree.
    'warroom_channel_members' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // analyst_id is NULLABLE on purpose (FK is ON DELETE SET NULL, see
    // db_verify.php): deleting an analyst must not erase the conversation that
    // happened during an incident. Those rows render as "Former analyst".
    // channel_id is nullable ONLY so the column can be added to an installation
    // created before channels existed; db_verify backfills it immediately.
    //
    // edited/deleted are RECORDED, not hidden. This table is the record of what was
    // said during an incident, so a message that changed after the fact says so, and
    // a deleted one leaves a tombstone rather than a silent gap. The body and any
    // attachments really are destroyed on delete — the point is that somebody can
    // see a message was removed, not that its contents linger.
    'warroom_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'       => 'INT NULL',
        'analyst_id'       => 'INT NULL',
        'body'             => 'TEXT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_bot'           => 'TINYINT(1) NOT NULL DEFAULT 0',
        'reply_to_id'      => 'INT NULL',
        'edited_datetime'  => 'DATETIME NULL',
        'deleted_datetime' => 'DATETIME NULL',
        'deleted_by'       => 'INT NULL',
        'quote_of_id'      => 'INT NULL',        // 5.9.0: the message this one quotes
        'changed_datetime' => 'DATETIME NULL',   // 5.9.0: a reaction changed it - the poll re-sends it
        'lang'             => 'VARCHAR(16) NULL',  // 5.9.0: the language it is written in, detected once
        'thread_root_id'   => 'INT NULL',          // 5.9.0: the first message of the thread it is in
        'also_in_channel'  => 'TINYINT(1) NOT NULL DEFAULT 0',   // 5.9.0: a thread reply also sent to the conversation
        'forwarded_from_id' => 'INT NULL',         // 5.9.0: a forward - the original's id (no FK)
        'fwd_author'       => 'VARCHAR(150) NULL', // 5.9.0: the original's author, as forwarded
        'fwd_channel'      => 'VARCHAR(150) NULL', // 5.9.0: where it was, as the forwarder saw it
        'fwd_created'      => 'DATETIME NULL',     // 5.9.0: when the original was sent
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Files cards (5.9.0): links to Files items - latest version, viewer's own permissions.
    'warroom_file_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'message_id'       => 'INT NOT NULL',
        'file_item_id'     => 'INT NOT NULL',
        'name'             => 'VARCHAR(255) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    // Seen by (5.9.0): a row each time a read marker moves forward.
    'warroom_read_marks' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'channel_id'       => 'INT NOT NULL',
        'up_to_message_id' => 'INT NOT NULL',
        'read_datetime'    => 'DATETIME NOT NULL',
    ],

    // Translations (5.9.0): one per message per language, never per person.
    'warroom_translations' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'message_id'       => 'INT NOT NULL',
        'lang'             => 'VARCHAR(16) NOT NULL',
        'body'             => 'TEXT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    // Emoji reactions (5.9.0). TRAP: emoji is utf8mb4_bin - unicode_ci weighs many
    // emoji the same, so the unique key would refuse a different one.
    'warroom_reactions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'message_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'emoji'            => 'VARCHAR(32) COLLATE utf8mb4_bin NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Pinned for everyone in the conversation (5.9.0); one pin per message.
    'warroom_pins' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'channel_id'       => 'INT NOT NULL',
        'message_id'       => 'INT NOT NULL',
        'pinned_by'        => 'INT NULL',
        'pinned_datetime'  => 'DATETIME NOT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // A personal bookmark (5.9.0).
    'warroom_saved' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'message_id'       => 'INT NOT NULL',
        'saved_datetime'   => 'DATETIME NOT NULL',
    ],

    // ⚠️ THERE IS NO content_type COLUMN, AND THAT IS THE POINT. The type an
    // attachment is served as is derived from its extension against our own map
    // at serve time (attachmentServeRules, security finding F5). Storing what the
    // uploader claimed would create something for a future endpoint to trust by
    // mistake, so the temptation is removed rather than merely documented.
    // stored_name is the random name uploads.php generated; original_name is for
    // display and for the download filename only, and never touches the path.
    'warroom_attachments' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'message_id'       => 'INT NOT NULL',
        'stored_name'      => 'VARCHAR(100) NOT NULL',
        'original_name'    => 'VARCHAR(255) NOT NULL',
        'size_bytes'       => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Who was named in a message. One row PER RECIPIENT — `@everyone` is expanded
    // at send time rather than stored as a flag, which keeps every query that asks
    // "what has my name on it" a simple equality instead of a union. It also makes
    // the record point-in-time correct: you notified the people who were entitled
    // to that channel then, not whoever is entitled to it now.
    //
    // ⚠️ There is NO read column. A mention counts as unread when its message is
    // newer than your `warroom_reads` marker for that channel — reusing the state
    // that already exists rather than adding a second one that can disagree with it.
    'warroom_mentions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'message_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // How far each analyst has read in each channel, so the list can show what is
    // new. One row per analyst per channel, upserted, and the id only ever moves
    // forward — an out-of-order poll must not un-read a channel.
    'warroom_reads' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'           => 'INT NOT NULL',
        'channel_id'           => 'INT NOT NULL',
        'last_read_message_id' => 'INT NOT NULL DEFAULT 0',
        'updated_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // Who is currently in the war room. One row per analyst, upserted by the
    // same poll that fetches messages — so presence costs no extra request and
    // the table can never grow beyond the number of analysts. Shape deliberately
    // mirrors `ticket_presence` (surrogate id + UNIQUE on the natural key), which
    // is the pattern collision detection already established. channel_id records
    // WHERE they are, which is how the sidebar separates "here" from "around".
    'warroom_presence' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id' => 'INT NOT NULL',
        'channel_id' => 'INT NULL',
        'last_seen'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // The recent trail (#124): every record an analyst has opened, in order, so
    // the waffle drawer can draw an outline of how they got where they are.
    // See includes/recent_trail.php for what this is and why it takes this shape.
    //
    // 🔴 A LOG, NOT A "RECENTS" LIST — so deliberately NO unique key on
    // (analyst_id, entity_type, entity_id). The same ticket opened this morning
    // and again this afternoon MUST be two rows, under two different headings, or
    // the trail stops describing the navigation it exists to describe. The cap
    // and the age-out in recentTrailPrune() do the job the unique key would.
    //
    // ⚠️ entity_type is the ENTITY vocabulary of entityLinkTypes(), not a module
    // key — 'knowledge_article', not 'knowledge'. The module is derived from it
    // at render time by RECENT_TRAIL_MODULES, so re-homing a record type is one
    // edit in one file rather than a data migration.
    'analyst_recent_trail' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'entity_type'      => 'VARCHAR(40) NOT NULL',
        'entity_id'        => 'INT NOT NULL',
        'visited_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'checklist_categories' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    'checklist_roles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    'checklist_templates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT DEFAULT NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'description'      => 'TEXT DEFAULT NULL',
        'keywords'         => 'TEXT DEFAULT NULL',
        'category'         => "VARCHAR(100) DEFAULT 'General'",
        'suggested_role'   => 'VARCHAR(100) DEFAULT NULL',
        'scope'            => "ENUM('ticket','task','both') NOT NULL DEFAULT 'both'",
        'closure_mode'     => "ENUM('warn','block') NOT NULL DEFAULT 'warn'",
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_id'    => 'INT DEFAULT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'version_no'       => 'INT NOT NULL DEFAULT 0',          // #181: newest checklist_template_versions row
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    'checklist_template_items' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'       => 'INT NOT NULL',
        'title'             => 'VARCHAR(255) NOT NULL',
        'description'       => 'TEXT DEFAULT NULL',
        'is_mandatory'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        'suggested_role'    => 'VARCHAR(100) DEFAULT NULL',
        'sort_order'        => 'INT NOT NULL DEFAULT 1',
        'requires_input'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'input_placeholder' => 'VARCHAR(255) DEFAULT NULL',
        // Unused: arrived with the module (Sep 2026) but nothing has ever read or written it -
        // there is no editor field and no save path. Kept so existing installs still verify.
        'default_value'     => 'VARCHAR(255) DEFAULT NULL',
        'result_mode'       => "VARCHAR(10) NOT NULL DEFAULT 'none'",   // #181: 'pass_fail' asks for a result on tasks
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // GH #558: checklists on changes - every step asks Done / Failed / N/A.
    // TRAP: the steps table is change_checklist_STEPS, never change_checklist_items - that name
    // belongs to the older simple list on a change (above). This is one PHP array, so a second
    // key of the same name silently REPLACES the first, and Database Verification then grows
    // the old table with the new columns (it happened on the test install while building #558).
    'change_checklists' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'change_id'        => 'INT NOT NULL',
        'template_id'      => 'INT NULL',
        'template_version' => 'INT NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'change_checklist_steps' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'change_checklist_id' => 'INT NOT NULL',
        'title'               => 'VARCHAR(255) NOT NULL',
        'description'         => 'TEXT NULL',
        'is_mandatory'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'sort_order'          => 'INT NOT NULL DEFAULT 1',
        'result'              => 'VARCHAR(10) NULL',   // pass (Done) | fail | na; NULL = not answered
        'exception_note'      => 'TEXT NULL',          // the comment; required for fail
        'answered_by_id'      => 'INT NULL',
        'answered_by_name'    => 'VARCHAR(150) NULL',
        'answered_datetime'   => 'DATETIME NULL',
    ],
    'ticket_checklists' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'        => 'INT NOT NULL',
        'template_id'      => 'INT DEFAULT NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'closure_mode'     => "ENUM('warn','block') NOT NULL DEFAULT 'warn'",
        'created_by_id'    => 'INT DEFAULT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'template_version' => 'INT NULL',   // GH #271: which template version it was copied from (as tasks, #181)
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    'ticket_checklist_items' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_checklist_id' => 'INT NOT NULL',
        'title'               => 'VARCHAR(255) NOT NULL',
        'suggested_role'      => 'VARCHAR(100) DEFAULT NULL',
        'is_mandatory'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_completed'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'completed_by_id'     => 'INT DEFAULT NULL',
        'completed_by_name'   => 'VARCHAR(150) DEFAULT NULL',
        'completed_datetime'  => 'DATETIME DEFAULT NULL',
        'requires_input'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'input_placeholder'   => 'VARCHAR(255) DEFAULT NULL',
        'response_value'      => 'TEXT DEFAULT NULL',
        'sort_order'          => 'INT NOT NULL DEFAULT 1',
        'description'         => 'TEXT NULL',                             // GH #271: copied from the template step (as tasks, #190)
        'result_mode'         => "VARCHAR(10) NOT NULL DEFAULT 'none'",   // GH #271: 'pass_fail' asks for a result
        'result'              => 'VARCHAR(10) NULL',                      // pass, fail or na
        'exception_note'      => 'TEXT NULL',                             // required for fail
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],

    // Checklists on TASKS (discussion #138, round three) - the same shape as the
    // two ticket tables above, keyed on a task instead. Only used while
    // Tasks → Settings → Checklists is switched on.
    // GH #190: forms a task occurrence needs, with the shared draft and the
    // submission that met it. No foreign keys - it is evidence (see freeitsm.sql).
    // GH #272: forms a ticket needs - task_forms' ticket twin.
    'ticket_forms' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id' => 'INT NOT NULL',
        'form_id' => 'INT NOT NULL',
        'title' => 'VARCHAR(255) NOT NULL',
        'is_required' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'requirement_mode' => "ENUM('warn','block') NOT NULL DEFAULT 'block'",
        'submission_id' => 'INT NULL',
        'draft_json' => 'LONGTEXT NULL',
        'draft_by_id' => 'INT NULL',
        'draft_by_name' => 'VARCHAR(150) NULL',
        'draft_datetime' => 'DATETIME NULL',
        'revision' => 'INT NOT NULL DEFAULT 0',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'added_by_id' => 'INT NULL',
        'added_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    'task_forms' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'task_id' => 'INT NOT NULL',
        'form_id' => 'INT NOT NULL',
        'title' => 'VARCHAR(255) NOT NULL',
        'is_required' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'requirement_mode' => "ENUM('warn','block') NOT NULL DEFAULT 'block'",
        'submission_id' => 'INT NULL',
        'draft_json' => 'LONGTEXT NULL',
        'draft_by_id' => 'INT NULL',
        'draft_by_name' => 'VARCHAR(150) NULL',
        'draft_datetime' => 'DATETIME NULL',
        'revision' => 'INT NOT NULL DEFAULT 0',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'added_by_id' => 'INT NULL',
        'added_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // GH #190 phase 2: Knowledge procedures on a task occurrence, and the frozen
    // text each was completed against (deduplicated by hash). No foreign keys.
    'task_procedures' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'task_id' => 'INT NOT NULL',
        'article_id' => 'INT NOT NULL',
        'title' => 'VARCHAR(255) NOT NULL',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'added_by_id' => 'INT NULL',
        'added_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'snapshot_id' => 'INT NULL',
        'article_version' => 'INT NULL',
        'frozen_datetime' => 'DATETIME NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'task_procedure_snapshots' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'content_hash' => 'CHAR(64) NOT NULL',
        'article_id' => 'INT NOT NULL',
        'title' => 'VARCHAR(255) NOT NULL',
        'body' => 'LONGTEXT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],

    // GH #190 phase 3: tickets and tasks raised from, or linked to, an occurrence.
    'task_follow_ups' => [
        'id' => 'INT NOT NULL AUTO_INCREMENT',
        'task_id' => 'INT NOT NULL',
        'kind' => 'VARCHAR(10) NOT NULL',
        'record_id' => 'INT NOT NULL',
        'created_here' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'source_kind' => 'VARCHAR(10) NULL',
        'source_id' => 'INT NULL',
        'note' => 'TEXT NULL',
        'client_reference' => 'VARCHAR(64) NULL',
        'created_by_id' => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    'task_checklists' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'           => 'INT NOT NULL',
        'template_id'       => 'INT DEFAULT NULL',
        'title'             => 'VARCHAR(255) NOT NULL',
        'closure_mode'      => "ENUM('warn','block') NOT NULL DEFAULT 'warn'",
        'sort_order'        => 'INT NOT NULL DEFAULT 0',
        'created_by_id'     => 'INT DEFAULT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'template_version'  => 'INT NULL',                       // #181: which template version it was copied from
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'task_checklist_items' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'task_checklist_id'   => 'INT NOT NULL',
        'title'               => 'VARCHAR(255) NOT NULL',
        'description' => 'TEXT NULL',   // GH #190: the template step's description, copied
        'suggested_role'      => 'VARCHAR(100) DEFAULT NULL',
        'is_mandatory'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_completed'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'completed_by_id'     => 'INT DEFAULT NULL',
        'completed_by_name'   => 'VARCHAR(150) DEFAULT NULL',
        'completed_datetime'  => 'DATETIME DEFAULT NULL',
        'requires_input'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'input_placeholder'   => 'VARCHAR(255) DEFAULT NULL',
        'response_value'      => 'TEXT DEFAULT NULL',
        'sort_order'          => 'INT NOT NULL DEFAULT 1',
        // #181: Pass / Fail / Not applicable, opt-in per template step.
        'result_mode'         => "VARCHAR(10) NOT NULL DEFAULT 'none'",
        'result'              => 'VARCHAR(10) NULL',
        'exception_note'      => 'TEXT NULL',
        'is_demo'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // #181: the step history and the template versions - see freeitsm.sql. No FKs, on purpose.
    'task_checklist_item_events' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'           => 'INT NOT NULL',
        'task_checklist_id' => 'INT NOT NULL',
        'item_id'           => 'INT NOT NULL',
        'checklist_title'   => 'VARCHAR(255) NULL',
        'item_title'        => 'VARCHAR(255) NULL',
        'action'            => 'VARCHAR(20) NOT NULL',
        'before_json'       => 'TEXT NULL',
        'after_json'        => 'TEXT NULL',
        'after_completion'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'analyst_id'        => 'INT NULL',
        'actor_name'        => 'VARCHAR(150) NULL',
        'created_datetime'  => 'DATETIME NOT NULL',
    ],
    'checklist_template_versions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'      => 'INT NOT NULL',
        'version_no'       => 'INT NOT NULL',
        'snapshot_json'    => 'LONGTEXT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    // Domains module (GitHub #154) — see the matching block in freeitsm.sql for
    // what each table is for. FKs live in api/system/db_verify.php.
    'domain_statuses' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'colour'           => 'VARCHAR(7) NULL',
        'alerts_enabled'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'security_checks'  => 'TINYINT(1) NOT NULL DEFAULT 1',   // GH #551: 0 pauses the scheduled checks + watches
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],
    'domain_registrar_accounts' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NULL',
        'supplier_id'       => 'INT NULL',
        'account_name'      => 'VARCHAR(150) NOT NULL',
        'account_reference' => 'VARCHAR(150) NULL',
        'login_url'         => 'VARCHAR(500) NULL',
        'owner_analyst_id'  => 'INT NULL',
        'two_factor_holder' => 'VARCHAR(255) NULL',
        'notes'             => 'TEXT NULL',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'domains' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NULL',
        'domain_name'           => 'VARCHAR(253) NOT NULL',
        'display_name'          => 'VARCHAR(253) NULL',
        'status_id'             => 'INT NULL',
        'purpose'               => "VARCHAR(20) NOT NULL DEFAULT 'primary'",
        'registrar_supplier_id' => 'INT NULL',
        'registrar_account_id'  => 'INT NULL',
        'registrar_name'        => 'VARCHAR(255) NULL',
        'registration_date'     => 'DATE NULL',
        'expiry_date'           => 'DATE NULL',
        'last_renewed_date'     => 'DATE NULL',
        'registry_updated_date' => 'DATE NULL',
        'renewal_mode'          => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        'transfer_lock'         => 'TINYINT(1) NULL',
        'registry_lock'         => 'TINYINT(1) NULL',
        'dnssec'                => 'TINYINT(1) NULL',
        'registry_statuses'     => 'VARCHAR(500) NULL',
        'auth_code'             => 'TEXT NULL',
        'registrant_name'       => 'VARCHAR(255) NULL',
        // GH #551: the registrar's and the registry's expiry dates when they differ (the
        // renewal grace period: the registry auto-renews, the registrar says expired).
        // registrar_expiry_date is typed and never overwritten; while set, expiry_date -
        // the date every reminder uses - follows it. registry_expiry_date is the lookup's.
        'registrar_expiry_date' => 'DATE NULL',
        'registry_expiry_date'  => 'DATE NULL',
        'owner_analyst_id'      => 'INT NULL',
        'tech_contact_id'       => 'INT NULL',
        // The person at the customer this domain is for (#153/#154). The domain's own
        // company (tenant_id) stays its company - there is deliberately no second
        // "customer company" column beside it.
        'customer_user_id'      => 'INT NULL',
        // #162: the customer may instead be a supplier (an organisation), optionally
        // one of its contacts; and the technical contact may be one of your own
        // analysts rather than a supplier contact. One of each kind is set, never two.
        'customer_supplier_id'  => 'INT NULL',
        'customer_contact_id'   => 'INT NULL',
        'tech_analyst_id'       => 'INT NULL',
        'nameservers'           => 'TEXT NULL',
        'dns_provider'          => 'VARCHAR(255) NULL',
        'hosting_provider'      => 'VARCHAR(255) NULL',
        'ssl_hosts'             => 'VARCHAR(500) NULL',
        'dkim_selectors'        => 'VARCHAR(255) NULL',
        'cost'                  => 'DECIMAL(10,2) NULL',
        'currency'              => 'VARCHAR(3) NULL',
        'billing_years'         => 'TINYINT NOT NULL DEFAULT 1',
        'cost_centre'           => 'VARCHAR(100) NULL',
        // GH #188: the real cost centre (System -> Cost centres), as contracts and
        // assets have had since GH #160. 'cost_centre' above is the old free text,
        // linked to the matching CODE once by Database Verification and otherwise
        // shown as "previously recorded" until somebody chooses one.
        'cost_centre_id'        => 'INT NULL',
        'contract_id'           => 'INT NULL',
        'tags'                  => 'VARCHAR(500) NULL',
        'notes'                 => 'TEXT NULL',
        'monitoring_enabled'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'lookup_source'         => 'VARCHAR(10) NULL',
        'last_lookup_datetime'  => 'DATETIME NULL',
        'last_lookup_error'     => 'VARCHAR(255) NULL',
        'last_check_datetime'   => 'DATETIME NULL',
        'ssl_expiry_date'       => 'DATE NULL',
        'ssl_issuer'            => 'VARCHAR(255) NULL',
        'security_score'        => 'TINYINT NULL',
        'security_grade'        => 'VARCHAR(2) NULL',
        'check_results'         => 'LONGTEXT NULL',
        'watch_baseline'        => 'LONGTEXT NULL',
        'parent_domain_id'      => 'INT NULL',      // a subdomain's parent - see freeitsm.sql
        'scope'                 => "VARCHAR(10) NOT NULL DEFAULT 'public'",   // GH #203 - see freeitsm.sql
        'health_status'             => 'VARCHAR(10) NULL',
        'health_completed_datetime' => 'DATETIME NULL',
        'health_healthy_datetime'   => 'DATETIME NULL',
        'health_incomplete'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_by'            => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // GH #551: a finding on a domain accepted on purpose - see includes/domains/acceptances.php.
    'domain_finding_acceptances' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'                => 'INT NOT NULL',
        'finding_key'              => 'VARCHAR(80) NOT NULL',
        'match_hash'               => 'CHAR(40) NOT NULL',
        'finding_params'           => 'TEXT NULL',
        'reason'                   => 'TEXT NOT NULL',
        'review_date'              => 'DATE NULL',
        'accepted_by_id'           => 'INT NULL',
        'accepted_by_name'         => 'VARCHAR(150) NULL',
        'accepted_datetime'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'review_notified_datetime' => 'DATETIME NULL',
    ],
    'domain_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'        => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'app'",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'domain_alerts_sent' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'     => 'INT NOT NULL',
        'alert_kind'    => 'VARCHAR(30) NOT NULL',
        'fingerprint'   => 'VARCHAR(100) NOT NULL',
        'sent_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'domain_lookalikes' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'           => 'INT NOT NULL',
        'lookalike'           => 'VARCHAR(253) NOT NULL',
        'technique'           => 'VARCHAR(30) NOT NULL',
        'has_a'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        'has_mx'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'first_seen_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'last_seen_datetime'  => 'DATETIME NULL',
        'dismissed'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Domains joined to the rest of FreeITSM (3.0.0): four links and the record
    // of the status incidents a domain raised. Keys and FKs are in
    // db_verify_indexes.php and api/system/db_verify.php.
    'domain_cmdb_objects' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'             => 'INT NOT NULL',
        'cmdb_object_id'        => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'domain_status_services' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'             => 'INT NOT NULL',
        'service_id'            => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'ticket_domains' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'ticket_id'             => 'INT NOT NULL',
        'domain_id'             => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'domain_knowledge_articles' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'             => 'INT NOT NULL',
        'article_id'            => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'domain_status_incidents' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'         => 'INT NOT NULL',
        'incident_id'       => 'INT NOT NULL',
        'trigger_kind'      => 'VARCHAR(30) NOT NULL',
        'fingerprint'       => 'VARCHAR(100) NOT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'resolved_datetime' => 'DATETIME NULL',
    ],
    'domain_certificates' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'           => 'INT NOT NULL',
        'crtsh_id'            => 'BIGINT NOT NULL',
        'common_name'         => 'VARCHAR(255) NULL',
        'name_value'          => 'TEXT NULL',
        'issuer'              => 'VARCHAR(500) NULL',
        'not_before'          => 'DATETIME NULL',
        'not_after'           => 'DATETIME NULL',
        'first_seen_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'acknowledged'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'serial_number'       => 'VARCHAR(100) NULL',   // GH #551: one row per certificate, not per log entry
        'ct_kind'             => 'VARCHAR(12) NULL',    // GH #551: first | renewal | new_name | new_issuer | same
    ],

    // Certificates recorded by hand, and their types - see freeitsm.sql.
    'domain_manual_certificates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'        => 'INT NOT NULL',
        'purpose'          => 'VARCHAR(255) NOT NULL',
        'cert_type_id'     => 'INT NULL',
        'supplier_id'      => 'INT NULL',
        'provider_name'    => 'VARCHAR(255) NULL',
        'expiry_date'      => 'DATE NOT NULL',
        'url'              => 'VARCHAR(500) NULL',
        'notes'            => 'TEXT NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],
    'domain_certificate_types' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #203 slice 2: HTTPS endpoints on internal domains, and trust profiles for their CAs.
    'domain_endpoints' => [
        'id'                      => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'               => 'INT NOT NULL',
        'host'                    => 'VARCHAR(253) NOT NULL',
        'port'                    => 'INT NOT NULL DEFAULT 443',
        'warn_days'               => 'INT NOT NULL DEFAULT 21',
        'trust_profile_id'        => 'INT NULL',
        'http_path'               => 'VARCHAR(500) NULL',   // GH #243
        'http_expect'             => 'VARCHAR(100) NULL',
        'status'                  => 'VARCHAR(12) NULL',
        'incomplete'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'detail_key'              => 'VARCHAR(40) NULL',
        'detail_params'           => 'TEXT NULL',
        'address'                 => 'VARCHAR(45) NULL',
        'cert_json'               => 'TEXT NULL',
        'last_attempt_datetime'   => 'DATETIME NULL',
        'last_completed_datetime' => 'DATETIME NULL',
        'last_healthy_datetime'   => 'DATETIME NULL',
        'created_by'              => 'INT NULL',
        'created_datetime'        => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'        => 'DATETIME NULL',
    ],
    // GH #243: what each name of an internal domain should hold.
    'domain_expected_records' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'domain_id'        => 'INT NOT NULL',
        'host'             => 'VARCHAR(253) NOT NULL',
        'record_type'      => 'VARCHAR(5) NOT NULL',
        'expected_values'  => 'TEXT NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],
    'domain_trust_profiles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'ca_pem'           => 'MEDIUMTEXT NOT NULL',
        'summary'          => 'VARCHAR(1000) NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],

    // Cost centres (GH #160, stage 1). Always one company's (tenant_id NOT NULL);
    // the code is TEXT so "0010" stays "0010", unique per company ignoring case.
    'cost_centres' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'code'             => 'VARCHAR(50) NOT NULL',
        'name'             => 'VARCHAR(150) NOT NULL',
        'description'      => 'VARCHAR(500) NULL',
        'parent_id'        => 'INT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'owner_user_id'    => 'INT NULL',   // GH #160 Part B: the owner - a person...
        'owner_group_id'   => 'INT NULL',   // ...or a people group (knowledge_user_groups), never both
        'deputy_user_id'   => 'INT NULL',   // the deputy - a person
        'billing_name'     => 'VARCHAR(150) NULL',    // GH #614: Bill to on a PO - empty = the parent's
        'billing_address'  => 'VARCHAR(1000) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (#1297)
    ],

    // Chart of accounts (GH #282, slice 1) - built exactly like cost_centres, plus kind
    // (expense | fixed_asset | payroll | income). Code is TEXT, unique per company ignoring case.
    'accounts' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'code'             => 'VARCHAR(50) NOT NULL',
        'name'             => 'VARCHAR(150) NOT NULL',
        'kind'             => "VARCHAR(20) NOT NULL DEFAULT 'expense'",
        'description'      => 'VARCHAR(500) NULL',
        'parent_id'        => 'INT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        // 6.4.0: the second catalogue's account it rolls up to - includes/services/catalogue_accounts.php.
        'catalogue_account_id' => 'INT NULL',
    ],

    // 6.4.0 a second account catalogue - includes/services/catalogue_accounts.php.
    'catalogue_accounts' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NOT NULL',
        'code'             => 'VARCHAR(50) NOT NULL',
        'name'             => 'VARCHAR(150) NOT NULL',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],

    // ---- Preference templates (discussion #124) - includes/preference_templates.php ----
    'preference_templates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'description'      => 'VARCHAR(255) NULL',
        'settings'         => 'LONGTEXT NOT NULL',
        'for_new_analysts' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
    ],

    // ---- Leases (3.5.0) - Assets -> Leases; see includes/leases.php ----
    // What became of a leased asset (Assets -> Settings -> Leasing). kind:
    // 'active' = still on lease, counts towards Due back; 'closed' = finished.
    'lease_outcomes' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'active'",
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // The agreement. Scoped data like assets: NULL tenant = the Default company.
    'leases' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'name'             => 'VARCHAR(200) NOT NULL',
        'reference'        => 'VARCHAR(100) NULL',
        'supplier_id'      => 'INT NULL',
        'cost_centre_id'   => 'INT NULL',
        'contract_id'      => 'INT NULL',
        'notice_days'      => 'INT NULL',
        'notes'            => 'TEXT NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // A group of kit on one agreement with its own dates and cost.
    'lease_schedules' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'lease_id'         => 'INT NOT NULL',
        'name'             => 'VARCHAR(200) NULL',
        'reference'        => 'VARCHAR(100) NULL',
        'start_date'       => 'DATE NULL',
        'end_date'         => 'DATE NULL',
        'cost'             => 'DECIMAL(18,2) NULL',
        'cost_period'      => "VARCHAR(10) NOT NULL DEFAULT 'month'",
        'currency'         => 'VARCHAR(3) NULL',
        'order_number'     => 'VARCHAR(100) NULL',
        'notes'            => 'TEXT NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // An asset on a schedule; its own start/end when they differ from the schedule's.
    'lease_assets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'schedule_id'      => 'INT NOT NULL',
        'asset_id'         => 'INT NOT NULL',
        'outcome_id'       => 'INT NULL',
        'start_date'       => 'DATE NULL',
        'end_date'         => 'DATE NULL',
        'outcome_date'     => 'DATE NULL',
        'notes'            => 'VARCHAR(500) NULL',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // System -> Photo Album: webcam photos as ASCII art. Only the art is stored,
    // never the photo. Personal to each analyst.
    'photo_album' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'title'            => 'VARCHAR(150) NOT NULL',
        'style'            => "VARCHAR(20) NOT NULL DEFAULT 'braille'",
        'palette'          => "VARCHAR(20) NOT NULL DEFAULT 'green'",
        'width_chars'      => 'SMALLINT NOT NULL',
        'height_chars'     => 'SMALLINT NOT NULL',
        'art'              => 'MEDIUMTEXT NOT NULL',
        'colours'          => 'MEDIUMTEXT NULL',
        'thumbnail'        => 'MEDIUMTEXT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],

    // ---- Projects (3.2.0) - see docs/design/projects.md -------------------
    // A container over ordinary tasks (tasks.project_id), scoped like tickets.
    'projects' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'location_id'     => 'INT NULL',   // GH #311: System -> Locations - see includes/record_locations.php
        'name'             => 'VARCHAR(200) NOT NULL',
        'summary'          => 'TEXT NULL',
        'goal'             => 'VARCHAR(500) NULL',
        // A LENS, not a schema: switching method converts and deletes nothing.
        'methodology'      => "VARCHAR(20) NOT NULL DEFAULT 'simple'",
        'status'           => "VARCHAR(20) NOT NULL DEFAULT 'proposed'",
        'health'           => "VARCHAR(10) NOT NULL DEFAULT 'auto'",
        'health_note'      => 'VARCHAR(500) NULL',
        // 3.3.0: how much the project matters next to the others. The four keys
        // are fixed; the words shown for them are project_priority_labels.
        'priority'         => "VARCHAR(10) NOT NULL DEFAULT 'medium'",
        'owner_analyst_id' => 'INT NULL',
        'start_date'       => 'DATE NULL',
        'target_end_date'  => 'DATE NULL',
        'actual_end_date'  => 'DATE NULL',
        'colour'           => "VARCHAR(20) NOT NULL DEFAULT 'coral'",
        'icon'             => "VARCHAR(30) NOT NULL DEFAULT 'rocket'",
        'business_case'    => 'TEXT NULL',
        'tailoring'        => 'VARCHAR(500) NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'closed_datetime'  => 'DATETIME NULL',
        // What the alert scan last saw - see includes/projects/alerts.php.
        'alert_health'     => 'VARCHAR(10) NULL',
        'alert_exceptions' => 'VARCHAR(100) NULL',
        // Budget currency, stamped at creation - see includes/projects/budget.php.
        'currency'         => 'CHAR(3) NULL',
        // 6.4.0: the issued number (includes/projects/numbering.php) - NULL until issued, never changed.
        'number'                 => 'VARCHAR(80) NULL',
        'number_issued_datetime' => 'DATETIME NULL',
        // 6.4.0: the project this one sits inside - includes/projects/hierarchy.php (no FK: see freeitsm.sql).
        'parent_project_id'      => 'INT NULL',
        // #282: the project's default accounts (NULL = the install default by code).
        'labour_account_id' => 'INT NULL',
        'other_account_id'  => 'INT NULL',
        // Intake and approval (3.3.0) - includes/projects/intake.php.
        'estimated_cost'     => 'DECIMAL(18,2) NULL',
        'estimated_benefit'  => 'TEXT NULL',
        'approval_status'    => 'VARCHAR(10) NULL',
        'approval_by_id'     => 'INT NULL',
        'approval_datetime'  => 'DATETIME NULL',
        'approval_notes'     => 'TEXT NULL',
        'form_submission_id' => 'INT NULL',
        'proposed_by_name'   => 'VARCHAR(200) NULL',
        'proposed_by_email'  => 'VARCHAR(255) NULL',
        // Members-only projects (3.3.0) - includes/projects/visibility.php.
        'visibility'         => "VARCHAR(10) NOT NULL DEFAULT 'everyone'",
        // Scheduled report drafts (3.3.0) - ProjectReportsService::runSchedules().
        'report_schedule'      => "VARCHAR(12) NOT NULL DEFAULT 'off'",
        'report_schedule_kind' => "VARCHAR(20) NOT NULL DEFAULT 'highlight'",
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Phases, stages and sprints in ONE table - the same thing through different methods.
    'project_stages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'phase'",
        'name'             => 'VARCHAR(150) NOT NULL',
        'goal'             => 'VARCHAR(500) NULL',
        'start_date'       => 'DATE NULL',
        'end_date'         => 'DATE NULL',
        'position'         => 'INT NOT NULL DEFAULT 0',
        'status'           => "VARCHAR(10) NOT NULL DEFAULT 'planned'",
        'gate_decision'         => 'VARCHAR(20) NULL',
        'gate_notes'            => 'TEXT NULL',
        'gate_decided_by'       => 'INT NULL',
        'gate_decided_datetime' => 'DATETIME NULL',
        'gate_kind'        => "VARCHAR(10) NOT NULL DEFAULT 'standard'",   // 3.3.0 standard | golive
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'app'",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Projects joined to the rest of FreeITSM (3.2.0) - one join table per kind.
    'project_assets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'asset_id'              => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_changes' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'change_id'             => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_tickets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'ticket_id'             => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_contracts' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'contract_id'           => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_cmdb_objects' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'cmdb_object_id'        => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_knowledge_articles' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'article_id'            => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Projects 3.3.0: problems a project fixes.
    'project_problems' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'problem_id'            => 'INT NOT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Projects phase 2 (3.2.0): roles, members, scope, RACI, RAID, tolerances.
    // 6.4.0 project numbering - includes/projects/numbering.php.
    'project_number_lists' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(60) NOT NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'project_number_list_values' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'list_id'          => 'INT NOT NULL',
        'code'             => 'VARCHAR(20) NOT NULL',
        'label'            => 'VARCHAR(100) NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
    ],
    // ⚠️ Composite PK (project_id, list_id) - declared in db_verify.php's $primaryKeys.
    'project_number_values' => [
        'project_id'       => 'INT NOT NULL',
        'list_id'          => 'INT NOT NULL',
        'value_id'         => 'INT NOT NULL',
    ],
    // ⚠️ counter_key is the PK (db_verify.php's $primaryKeys): the claim is one statement.
    'project_number_counters' => [
        'counter_key'      => 'VARCHAR(190) NOT NULL',
        'next_value'       => 'BIGINT NOT NULL DEFAULT 1',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    // Purchase orders (7.0.0, discussion #559) - includes/services/purchase_orders.php.
    // Logistics (#554, wiki Asset-Logistics-Design)
    'logistics_services' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'supplier_id'      => 'INT NOT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'tracking_url'     => 'VARCHAR(500) NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer
    ],
    'logistics_purposes' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'direction'        => 'VARCHAR(10) NOT NULL',
        'needs_ack'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
    ],
    'logistics_states' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(60) NOT NULL',
        'meaning'          => 'VARCHAR(20) NOT NULL',
        'asset_status_id'  => 'INT NULL',
        'colour'           => 'VARCHAR(7) NULL',
        'is_default'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
    ],
    'logistics_shipments' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NULL',
        'direction'             => 'VARCHAR(10) NOT NULL',
        'purpose_id'            => 'INT NULL',
        'state_id'              => 'INT NULL',
        'mode'                  => 'VARCHAR(20) NULL',
        'title'                 => 'VARCHAR(200) NULL',
        'from_type'             => 'VARCHAR(10) NULL',
        'from_location_id'      => 'INT NULL',
        'from_user_id'          => 'INT NULL',
        'from_address'          => 'VARCHAR(1000) NULL',
        'to_type'               => 'VARCHAR(10) NULL',
        'to_location_id'        => 'INT NULL',
        'to_user_id'            => 'INT NULL',
        'to_address'            => 'VARCHAR(1000) NULL',
        'service_id'            => 'INT NULL',
        'supplier_id'           => 'INT NULL',
        'tracking_ref'          => 'VARCHAR(100) NULL',
        'dispatched_date'       => 'DATE NULL',
        'expected_date'         => 'DATE NULL',
        'delivered_date'        => 'DATE NULL',
        'received_date'         => 'DATE NULL',
        'acknowledged_datetime' => 'DATETIME NULL',
        'received_applied'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'notes'                 => 'TEXT NULL',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL',
        'updated_datetime'      => 'DATETIME NULL',
        'closed_datetime'       => 'DATETIME NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer
    ],
    'logistics_shipment_assets' => [
        'shipment_id'      => 'INT NOT NULL',
        'asset_id'         => 'INT NOT NULL',
        'added_datetime'   => 'DATETIME NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer
    ],
    'logistics_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'shipment_id'      => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'created_datetime' => 'DATETIME NOT NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer
    ],
    // A shipment linked to a ticket, a purchase order or a Starters & leavers case (22 Dec 2026).
    'logistics_shipment_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'shipment_id'      => 'INT NOT NULL',
        'entity_type'      => 'VARCHAR(30) NOT NULL',
        'entity_id'        => 'INT NOT NULL',
        'linked_by'        => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_statuses' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(60) NOT NULL',
        'stage'             => "VARCHAR(20) NOT NULL DEFAULT 'new'",
        'colour'            => 'VARCHAR(7) NULL',
        'is_default'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'tenant_id'         => 'INT NULL',   // discussion #603: NULL = shared; set = a company's own (hides shared ones via tenant_config_hidden 'po_status')
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Discussion #603: the roles another organisation can have on a PO.
    'purchase_order_org_roles' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'name'              => 'VARCHAR(60) NOT NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Discussion #603: the other organisations involved in a PO (no money - answer 1a).
    'purchase_order_parties' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'purchase_order_id' => 'INT NOT NULL',
        'role_id'           => 'INT NULL',
        'supplier_id'       => 'INT NULL',
        'name'              => 'VARCHAR(255) NULL',
        'contact_id'        => 'INT NULL',
        'contact_name'      => 'VARCHAR(150) NULL',
        'contact_email'     => 'VARCHAR(255) NULL',
        'contact_phone'     => 'VARCHAR(50) NULL',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_orders' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'                => 'INT NULL',
        'number'                   => 'VARCHAR(80) NULL',
        'number_issued_datetime'   => 'DATETIME NULL',
        'direction'                => "VARCHAR(10) NOT NULL DEFAULT 'received'",
        'party_type'               => "VARCHAR(10) NOT NULL DEFAULT 'supplier'",
        'supplier_id'              => 'INT NULL',
        'customer_tenant_id'       => 'INT NULL',
        'customer_user_id'         => 'INT NULL',
        'party_name'               => 'VARCHAR(255) NULL',   // a one-off organisation (party_type other, @acelr22)
        'their_reference'          => 'VARCHAR(100) NULL',
        'po_date'                  => 'DATE NULL',
        'title'                    => 'VARCHAR(255) NOT NULL',
        'notes'                    => 'TEXT NULL',
        'currency'                 => "VARCHAR(3) NOT NULL DEFAULT 'GBP'",
        'total'                    => 'DECIMAL(18,2) NULL',
        'status_id'                => 'INT NULL',
        'status_changed_datetime'  => 'DATETIME NULL',   // what Overdue counts from
        'cost_centre_id'           => 'INT NULL',
        'contract_id'              => 'INT NULL',
        'files_folder_id'          => 'INT NULL',
        'original_item_id'         => 'INT NULL',   // the original PO document, locked (@acelr22)
        'registered_by_analyst_id' => 'INT NULL',
        'requested_by_user_id'     => 'INT NULL',   // 7.0.0 stage 2: whose manager a manager step means
        'category_id'              => 'INT NULL',   // 7.0.0 stage 2
        'expected_delivery_date'   => 'DATE NULL',  // 7.0.0 stage 2: includes/po_delivery_calendar.php
        // 7.0.0 stage 3 - tax (includes/services/purchase_order_tax.php): `total` stays the gross.
        'tax_rate_id'              => 'INT NULL',
        'tax_percent'              => 'DECIMAL(7,3) NULL',
        'total_net'                => 'DECIMAL(18,2) NULL',
        'total_tax'                => 'DECIMAL(18,2) NULL',
        'prices_include_tax'       => 'TINYINT(1) NULL',
        'budget_id'                => 'INT NULL',   // 7.0.0 stage 3: includes/services/purchase_order_budgets.php
        'actual_cost'              => 'DECIMAL(18,2) NULL',   // 7.0.0 stage 3 (#533): gross...
        'actual_net'               => 'DECIMAL(18,2) NULL',   // ...and net
        'delivered_date'           => 'DATE NULL',            // stamped on reaching Delivered - budgets' "spent"
        'main_contact_id'          => 'INT NULL',             // discussion #603: the supplier's contact for this PO
        'created_datetime'         => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_lines' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'purchase_order_id' => 'INT NOT NULL',
        'line_no'           => 'INT NOT NULL DEFAULT 1',
        'description'       => 'VARCHAR(500) NOT NULL',
        'quantity'          => 'DECIMAL(12,2) NOT NULL DEFAULT 1',
        'unit_price'        => 'DECIMAL(18,2) NOT NULL DEFAULT 0',
        'line_total'        => 'DECIMAL(18,2) NOT NULL DEFAULT 0',
        'tax_rate_id'       => 'INT NULL',            // 7.0.0 stage 3
        'tax_percent'       => 'DECIMAL(7,3) NULL',
        'line_net'          => 'DECIMAL(18,2) NULL',
        'line_tax'          => 'DECIMAL(18,2) NULL',
        'received_qty'      => 'DECIMAL(12,2) NULL',   // 7.0.0 stage 3: Settings -> General, received quantity per line
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_audit' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'purchase_order_id' => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',
        'field_name'        => 'VARCHAR(100) NOT NULL',
        'old_value'         => 'VARCHAR(1000) NULL',
        'new_value'         => 'VARCHAR(1000) NULL',
        'source'            => "VARCHAR(20) NOT NULL DEFAULT 'app'",
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_links' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'purchase_order_id' => 'INT NOT NULL',
        'entity_type'       => 'VARCHAR(30) NOT NULL',
        'entity_id'         => 'INT NOT NULL',
        'linked_by'         => 'INT NULL',
        'line_id'           => 'INT NULL',             // 7.0.0 stage 3: the line an asset / a stock delivery came from
        'quantity'          => 'DECIMAL(12,2) NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_number_lists' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(60) NOT NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'purchase_order_number_list_values' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'list_id'          => 'INT NOT NULL',
        'code'             => 'VARCHAR(20) NOT NULL',
        'label'            => 'VARCHAR(100) NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
    ],
    // ⚠️ Composite PK (purchase_order_id, list_id) - declared in db_verify.php's $primaryKeys.
    'purchase_order_number_values' => [
        'purchase_order_id' => 'INT NOT NULL',
        'list_id'           => 'INT NOT NULL',
        'value_id'          => 'INT NOT NULL',
    ],
    // ⚠️ counter_key is the PK (db_verify.php's $primaryKeys): the claim is one statement.
    'purchase_order_number_counters' => [
        'counter_key'      => 'VARCHAR(190) NOT NULL',
        'next_value'       => 'BIGINT NOT NULL DEFAULT 1',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    // PO budgets (7.0.0 stage 3, #533) - includes/services/purchase_order_budgets.php.
    // Pools within a budget year, optionally tied to a cost centre (Ed, 19 Dec 2026).
    'purchase_order_budgets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'             => 'INT NULL',
        'code'                  => 'VARCHAR(80) NULL',   // the numbering builder, issued once
        'code_issued_datetime'  => 'DATETIME NULL',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'budget_year'           => 'INT NOT NULL',
        'starts_on'             => 'DATE NOT NULL',      // stamped when made: a later change of the
        'ends_on'               => 'DATE NOT NULL',      //   year's start never moves an old budget
        'amount'                => 'DECIMAL(18,2) NOT NULL DEFAULT 0',
        'currency'              => "VARCHAR(3) NOT NULL DEFAULT 'GBP'",
        'cost_centre_id'        => 'INT NULL',
        'owner_analyst_id'      => 'INT NULL',
        'notes'                 => 'TEXT NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_budget_number_lists' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(60) NOT NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'purchase_order_budget_number_list_values' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'list_id'          => 'INT NOT NULL',
        'code'             => 'VARCHAR(20) NOT NULL',
        'label'            => 'VARCHAR(100) NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
    ],
    // ⚠️ Composite PK (budget_id, list_id) - declared in db_verify.php's $primaryKeys.
    'purchase_order_budget_number_values' => [
        'budget_id'        => 'INT NOT NULL',
        'list_id'          => 'INT NOT NULL',
        'value_id'         => 'INT NOT NULL',
    ],
    // ⚠️ counter_key is the PK (db_verify.php's $primaryKeys).
    'purchase_order_budget_number_counters' => [
        'counter_key'      => 'VARCHAR(190) NOT NULL',
        'next_value'       => 'BIGINT NOT NULL DEFAULT 1',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    // Approvals (7.0.0, PO stage 2) - includes/approvals.php; the rules are in
    // includes/approval_rules.php. Keyed by subject_type + subject_id (wiki
    // Purchase-Orders-Design, "Stage 2 - how approvals are built").
    'approval_chains' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'subject_type'     => 'VARCHAR(40) NOT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'steps'            => 'MEDIUMTEXT NOT NULL',
        'applies_when'     => 'TEXT NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'approvals' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'subject_type'        => 'VARCHAR(40) NOT NULL',
        'subject_id'          => 'INT NOT NULL',
        'chain_id'            => 'INT NULL',
        'chain_name'          => 'VARCHAR(100) NULL',
        'steps'               => 'MEDIUMTEXT NOT NULL',
        'status'              => "VARCHAR(12) NOT NULL DEFAULT 'pending'",
        'step_no'             => 'INT NULL',
        'round'               => 'INT NOT NULL DEFAULT 1',
        'approver_id'         => 'INT NULL',
        'team_id'             => 'INT NULL',
        'approvals_required'  => 'INT NULL',
        'rejections_required' => 'INT NULL',
        'exclude_requester'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'approver_kind'       => 'VARCHAR(20) NULL',
        'cost_centre_id'      => 'INT NULL',
        'requester_user_id'   => 'INT NULL',
        'sent_by_analyst_id'  => 'INT NULL',
        'before_state'        => 'VARCHAR(40) NULL',
        'step_datetime'       => 'DATETIME NULL',
        'reminded_datetime'   => 'DATETIME NULL',
        'started_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'finished_datetime'   => 'DATETIME NULL',
        'record_data'         => 'MEDIUMTEXT NULL',   // slice 6: the signed record, written by the server, never changed
        'record_item_id'      => 'INT NULL',
        'record_sha256'       => 'CHAR(64) NULL',
        'pdf_item_id'         => 'INT NULL',
        'subject_snapshot'    => 'TEXT NULL',
        'is_demo'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'approval_signoffs' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'approval_id'      => 'INT NOT NULL',
        'round'            => 'INT NOT NULL',
        'step_no'          => 'INT NULL',
        'step_name'        => 'VARCHAR(100) NULL',
        'analyst_id'       => 'INT NULL',
        'user_id'          => 'INT NULL',
        'decision'         => 'VARCHAR(12) NOT NULL',
        'typed_name'       => 'VARCHAR(150) NOT NULL',
        'comment'          => 'TEXT NULL',
        'ip_address'       => 'VARCHAR(45) NULL',
        'is_override'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'decided_datetime' => 'DATETIME NOT NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'approval_events' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'approval_id'      => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'user_id'          => 'INT NULL',
        'action'           => 'VARCHAR(30) NOT NULL',
        'detail'           => 'VARCHAR(1000) NULL',
        'reason'           => 'TEXT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_categories' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(80) NOT NULL',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // 7.0.0 stage 3 (several companies): a rate kept to some companies - none = every company.
    // ⚠️ Composite PK (rate_id, tenant_id) - declared in db_verify.php's $primaryKeys.
    'purchase_order_tax_rate_companies' => [
        'rate_id'       => 'INT NOT NULL',
        'tenant_id'     => 'INT NOT NULL',
    ],
    // 7.0.0 stage 3 (several companies): a company's own mailbox and terms for a PO sent to a
    // supplier; NULL = the install's. ⚠️ tenant_id is the PK - db_verify.php's $primaryKeys.
    'purchase_order_company_settings' => [
        'tenant_id'        => 'INT NOT NULL',
        'send_mailbox_id'  => 'INT NULL',
        'send_terms'       => 'TEXT NULL',
        'dashboard_tiles'  => 'VARCHAR(500) NULL',   // discussion #603: tiles this company hides (JSON keys); NULL = the install's
        'updated_datetime' => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    // 7.0.0 stage 4: the PO assistant's conversations (includes/services/purchase_order_assistant.php).
    'purchase_order_ai_threads' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'purchase_order_id' => 'INT NOT NULL',
        'analyst_id'        => 'INT NULL',
        'summary'           => 'MEDIUMTEXT NULL',
        'summary_upto_id'   => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'purchase_order_ai_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'thread_id'        => 'INT NOT NULL',
        'role'             => 'VARCHAR(10) NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'chat'",
        'content'          => 'MEDIUMTEXT NULL',
        'proposals'        => 'MEDIUMTEXT NULL',
        'looked_at'        => 'TEXT NULL',
        'analyst_id'       => 'INT NULL',
        'model'            => 'VARCHAR(120) NULL',
        'tokens_in'        => 'INT NULL',
        'tokens_out'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // 7.0.0 stage 3: Purchase orders -> Settings -> Tax rates. No rows = no tax shown.
    'purchase_order_tax_rates' => [
        'id'            => 'INT NOT NULL AUTO_INCREMENT',
        'name'          => 'VARCHAR(80) NOT NULL',
        'percent'       => 'DECIMAL(7,3) NOT NULL DEFAULT 0',
        'is_default'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'     => 'TINYINT(1) NOT NULL DEFAULT 1',
        'is_demo'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_roles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'description'      => 'VARCHAR(255) NULL',
        'display_order'    => 'INT NOT NULL DEFAULT 0',
        'is_active'        => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_members' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'analyst_id'            => 'INT NULL',
        'team_id'               => 'INT NULL',
        'user_id'               => 'INT NULL',
        'role_id'               => 'INT NULL',
        // A contractor on the team (3.3.0): a supplier, and optionally one of its contacts.
        'supplier_id'           => 'INT NULL',
        'contact_id'            => 'INT NULL',
        'notes'                 => 'VARCHAR(255) NULL',
        // Stakeholder map (3.3.0).
        'power'                 => 'TINYINT NULL',
        'interest'              => 'TINYINT NULL',
        'stance'                => 'VARCHAR(10) NULL',
        'keep_informed'         => 'VARCHAR(255) NULL',
        'position'              => 'INT NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_items' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'          => 'INT NOT NULL',
        'parent_id'           => 'INT NULL',
        'title'               => 'VARCHAR(255) NOT NULL',
        'description'         => 'TEXT NULL',
        'acceptance_criteria' => 'TEXT NULL',
        'moscow'              => 'VARCHAR(10) NULL',
        'stage_id'            => 'INT NULL',
        'status'              => "VARCHAR(20) NOT NULL DEFAULT 'proposed'",
        'position'            => 'INT NOT NULL DEFAULT 0',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_raci' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'project_id' => 'INT NOT NULL',
        'item_id'    => 'INT NOT NULL',
        'member_id'  => 'INT NOT NULL',
        'letter'     => 'CHAR(1) NOT NULL',
        'is_demo'    => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_raid' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'type'             => 'VARCHAR(12) NOT NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'description'      => 'TEXT NULL',
        'probability'      => 'TINYINT NULL',
        'impact'           => 'TINYINT NULL',
        'response'         => 'VARCHAR(12) NULL',
        'response_plan'    => 'TEXT NULL',
        'owner_analyst_id' => 'INT NULL',
        'status'           => "VARCHAR(10) NOT NULL DEFAULT 'open'",
        'due_date'         => 'DATE NULL',
        'ticket_id'        => 'INT NULL',
        'knowledge_article_id' => 'INT NULL',
        // 3.3.0: escalation (any open entry) and the decision log.
        'escalated_datetime' => 'DATETIME NULL',
        'escalated_by_id'  => 'INT NULL',
        'escalation_note'  => 'VARCHAR(500) NULL',
        'decided_by'       => 'VARCHAR(150) NULL',
        'decided_date'     => 'DATE NULL',
        'rationale'        => 'TEXT NULL',
        'raised_by_id'     => 'INT NULL',
        'raised_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'closed_datetime'  => 'DATETIME NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Follow-up actions on a RAID entry (3.3.0) - project tasks, joined.
    // 7.1: People groups who observe a cost centre (CostCentresService::observers)
    'cost_centre_observers' => [
        'id'             => 'INT NOT NULL AUTO_INCREMENT',
        'cost_centre_id' => 'INT NOT NULL',
        'group_id'       => 'INT NOT NULL',
    ],
    // GH #591: the app launcher's Links tab (includes/app_links.php)
    'app_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'url'              => 'VARCHAR(500) NOT NULL',
        'icon'             => 'VARCHAR(30) NULL',
        'colour'           => "VARCHAR(20) NOT NULL DEFAULT 'slate'",
        'position'         => 'INT NOT NULL DEFAULT 0',
        'group_id'         => 'INT NULL',            // discussion #599
        'description'      => 'VARCHAR(255) NULL',   // discussion #599
        'audience'         => "VARCHAR(10) NOT NULL DEFAULT 'analysts'",   // discussion #599: analysts | portal | both
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // Discussion #599: groups of links, and who on the portal sees a portal link.
    'app_link_groups' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_by'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'app_link_targets' => [
        'id'           => 'INT NOT NULL AUTO_INCREMENT',
        'link_id'      => 'INT NOT NULL',
        'target_type'  => 'VARCHAR(12) NOT NULL',
        'target_value' => 'VARCHAR(150) NOT NULL',
    ],
    // Discussion #599 stage 2: My links, group editors, and the history of shared links.
    'app_link_personal' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NULL',
        'user_id'          => 'INT NULL',
        'name'             => 'VARCHAR(100) NOT NULL',
        'url'              => 'VARCHAR(500) NOT NULL',
        'colour'           => "VARCHAR(20) NOT NULL DEFAULT 'slate'",
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'app_link_group_editors' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'group_id'   => 'INT NOT NULL',
        'analyst_id' => 'INT NOT NULL',
    ],
    'app_link_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'        => 'INT NULL',
        'analyst_id'       => 'INT NULL',
        'action'           => 'VARCHAR(20) NOT NULL',
        'link_id'          => 'INT NULL',
        'group_id'         => 'INT NULL',
        'name'             => "VARCHAR(100) NOT NULL DEFAULT ''",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'app_link_roles' => [
        'id'      => 'INT NOT NULL AUTO_INCREMENT',
        'link_id' => 'INT NOT NULL',
        'role_id' => 'INT NOT NULL',
    ],
    // GH #592: a deliverable contributes to an objective in a project it sits inside
    'project_item_contributions' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'           => 'INT NOT NULL',
        'objective_item_id' => 'INT NOT NULL',
        'created_by'        => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'project_raid_tasks' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'raid_id'          => 'INT NOT NULL',
        'task_id'          => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_tolerances' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'project_id' => 'INT NOT NULL',
        'stage_id'   => 'INT NULL',
        'dimension'  => 'VARCHAR(12) NOT NULL',
        'value'      => 'INT NOT NULL',
        'is_demo'    => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Budget (3.2.0) - includes/projects/budget.php.
    'project_budget_lines' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'title'            => 'VARCHAR(200) NOT NULL',
        'category'         => "VARCHAR(20) NOT NULL DEFAULT 'other'",
        'planned_amount'   => 'DECIMAL(18,2) NULL',
        'actual_amount'    => 'DECIMAL(18,2) NULL',
        'contract_id'      => 'INT NULL',
        'cost_centre_id'   => 'INT NULL',
        'notes'            => 'VARCHAR(500) NULL',
        // 3.3.0: budget over time and the forecast.
        'planned_date'     => 'DATE NULL',
        'spent_date'       => 'DATE NULL',
        'forecast_amount'  => 'DECIMAL(18,2) NULL',
        'account_split'    => 'VARCHAR(10) NULL',   // #282: 'percent' | 'amount' - how the editor shows a split
        'task_id'          => 'INT NULL',           // a cost of one task of the project; NULL = the project as a whole
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // #282 slice 4: money a project brings in - beside the budget lines, never added to them.
    'project_income_lines' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'title'            => 'VARCHAR(200) NOT NULL',
        'planned_amount'   => 'DECIMAL(18,2) NULL',
        'received_amount'  => 'DECIMAL(18,2) NULL',
        'planned_date'     => 'DATE NULL',
        'received_date'    => 'DATE NULL',
        'account_id'       => 'INT NULL',
        'notes'            => 'VARCHAR(500) NULL',
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // #282 slice 3: the accounts the time on a task counts in, as dated versions.
    'task_account_versions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'effective_from'   => 'DATE NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'task_account_shares' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'version_id' => 'INT NOT NULL',
        'account_id' => 'INT NOT NULL',
        'percent'    => 'DECIMAL(9,6) NOT NULL',
        'position'   => 'INT NOT NULL DEFAULT 0',
    ],
    // #282 slice 2: the accounts a budget line counts in - percentages adding up to 100.
    'project_budget_line_accounts' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'line_id'    => 'INT NOT NULL',
        'account_id' => 'INT NOT NULL',
        'percent'    => 'DECIMAL(9,6) NOT NULL',
        'position'   => 'INT NOT NULL DEFAULT 0',
    ],
    // AI project manager (3.2.0): briefings and reports - see includes/projects/ai.php.
    'project_reports' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'        => 'INT NOT NULL',
        'kind'              => 'VARCHAR(20) NOT NULL',
        'title'             => 'VARCHAR(200) NOT NULL',
        'body'              => 'MEDIUMTEXT NULL',
        'status'            => "VARCHAR(10) NOT NULL DEFAULT 'draft'",
        'ai_drafted'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ai_edited'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ai_model'          => 'VARCHAR(120) NULL',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_by_id'     => 'INT NULL',
        'updated_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'approved_by_id'    => 'INT NULL',
        'approved_datetime' => 'DATETIME NULL',
        // 3.3.0: sending an approved report.
        'sent_datetime'     => 'DATETIME NULL',
        'sent_by_id'        => 'INT NULL',
        'sent_to'           => 'TEXT NULL',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_labour_rates' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'scope'            => 'VARCHAR(10) NOT NULL',
        'ref_id'           => 'INT NULL',
        'hourly_rate'      => 'DECIMAL(12,2) NOT NULL',
        'effective_from'   => 'DATE NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Asset targets (3.2.0): live progress measured from Assets.
    'project_asset_targets' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'scope'                 => "VARCHAR(10) NOT NULL DEFAULT 'filter'",
        'scope_type_id'         => 'INT NULL',
        'scope_field'           => 'VARCHAR(30) NULL',
        'scope_value'           => 'VARCHAR(100) NULL',
        'done_field'            => 'VARCHAR(30) NOT NULL',
        'done_op'               => 'VARCHAR(20) NOT NULL',
        'done_value'            => 'VARCHAR(100) NULL',
        'target_date'           => 'DATE NULL',
        'position'              => 'INT NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_asset_target_snapshots' => [
        'id'        => 'INT NOT NULL AUTO_INCREMENT',
        'target_id' => 'INT NOT NULL',
        'snap_date' => 'DATE NOT NULL',
        'done'      => 'INT NOT NULL DEFAULT 0',
        'total'     => 'INT NOT NULL DEFAULT 0',
        'is_demo'   => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Project templates saved from a project (3.2.0); built-ins live in code.
    'project_templates' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'description'           => 'VARCHAR(500) NULL',
        'content'               => 'MEDIUMTEXT NOT NULL',
        'is_active'             => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Milestones (3.3.0): the dates a project promises - includes/projects/milestones.php.
    'project_milestones' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'            => 'INT NOT NULL',
        'stage_id'              => 'INT NULL',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'due_date'              => 'DATE NOT NULL',
        'done_date'             => 'DATE NULL',
        'done_by_analyst_id'    => 'INT NULL',
        'notes'                 => 'VARCHAR(500) NULL',
        'position'              => 'INT NOT NULL DEFAULT 0',
        'created_by_analyst_id' => 'INT NULL',
        'created_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'      => 'DATETIME NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Change control (3.3.0) - includes/projects/control.php.
    'project_baselines' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'        => 'INT NOT NULL',
        'number'            => 'INT NOT NULL',
        'label'             => 'VARCHAR(150) NULL',
        'reason'            => "VARCHAR(12) NOT NULL DEFAULT 'manual'",
        'stage_id'          => 'INT NULL',
        'change_request_id' => 'INT NULL',
        'start_date'        => 'DATE NULL',
        'target_end_date'   => 'DATE NULL',
        'budget_planned'    => 'DECIMAL(14,2) NULL',
        'currency'          => 'CHAR(3) NULL',
        'task_count'        => 'INT NOT NULL DEFAULT 0',
        'estimate_hours'    => 'DECIMAL(9,2) NULL',
        'must_count'        => 'INT NOT NULL DEFAULT 0',
        'snapshot'          => 'MEDIUMTEXT NULL',
        'created_by_id'     => 'INT NULL',
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_change_requests' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'number'           => 'INT NOT NULL',
        'title'            => 'VARCHAR(200) NOT NULL',
        'description'      => 'TEXT NULL',
        'reason'           => 'TEXT NULL',
        'impact_days'      => 'INT NULL',
        'impact_cost'      => 'DECIMAL(14,2) NULL',
        'impact_scope'     => 'VARCHAR(1000) NULL',
        'status'           => "VARCHAR(12) NOT NULL DEFAULT 'proposed'",
        'raised_by_id'     => 'INT NULL',
        'raised_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'decided_by_id'    => 'INT NULL',
        'decided_datetime' => 'DATETIME NULL',
        'decision_notes'   => 'TEXT NULL',
        'applied'          => 'TEXT NULL',
        'baseline_id'      => 'INT NULL',
        'updated_datetime' => 'DATETIME NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Benefits realisation (3.3.0) - includes/projects/benefits.php.
    'project_benefits' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'title'            => 'VARCHAR(200) NOT NULL',
        'measure'          => 'VARCHAR(255) NULL',
        'unit'             => 'VARCHAR(30) NULL',
        'direction'        => "VARCHAR(4) NOT NULL DEFAULT 'up'",
        'baseline_value'   => 'DECIMAL(18,2) NULL',
        'target_value'     => 'DECIMAL(18,2) NULL',
        'target_date'      => 'DATE NULL',
        'owner_analyst_id' => 'INT NULL',
        'review_date'      => 'DATE NULL',
        'review_months'    => 'INT NULL',
        'status'           => "VARCHAR(10) NOT NULL DEFAULT 'open'",
        'notes'            => 'TEXT NULL',
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NULL',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Task flow (3.3.0) - includes/projects/flow.php.
    'project_task_flow' => [
        'project_id' => 'INT NOT NULL',
        'day'        => 'DATE NOT NULL',
        'status_id'  => 'INT NOT NULL',
        'task_count' => 'INT NOT NULL DEFAULT 0',
        // ⚠️ No id: the PK (project_id, day, status_id) is in db_verify.php's $primaryKeys.
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Task dependencies (3.3.0) - includes/projects/dependencies.php.
    'task_dependencies' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'depends_on_id'    => 'INT NOT NULL',
        'lag_days'         => 'INT NOT NULL DEFAULT 0',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Knowledge from web chats a person answered (Ed's idea): written up or dismissed.
    'webchat_learn' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'conversation_id'  => 'INT NOT NULL',
        'status'           => 'VARCHAR(10) NOT NULL',
        'article_id'       => 'INT NULL',
        'decided_by_id'    => 'INT NULL',
        'decided_datetime' => 'DATETIME NULL',
    ],
    // Talk (voice assistant stage 2): questions asked per person per day - the daily limit, and
    // what the AI cost. Never the questions themselves (Ed: no transcripts). includes/talk.php
    'talk_usage' => [
        'id'         => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id' => 'INT NOT NULL',
        'day'        => 'DATE NOT NULL',
        'questions'  => 'INT NOT NULL DEFAULT 0',
        'tokens_in'  => 'INT NOT NULL DEFAULT 0',
        'tokens_out' => 'INT NOT NULL DEFAULT 0',
        // Stage 2b: seconds of live voice (OpenAI, paid per minute) - the daily allowance.
        'live_seconds' => 'INT NOT NULL DEFAULT 0',
    ],
    // Voice assistant stage 2: each ticket whose text a door (an MCP key, or a person on the Talk
    // page) read for an AI - the reading limit and the record. includes/ai_untrusted.php
    'ai_text_reads' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'door'             => 'VARCHAR(10) NOT NULL',
        'api_key_id'       => 'INT NULL',
        'analyst_id'       => 'INT NOT NULL',
        'ticket_id'        => 'INT NOT NULL',
        'level'            => 'VARCHAR(10) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // Learning from web chats, stage 3: the articles web chat's AI was given per answer, closest
    // first - to count hand-offs an article from a chat has saved. includes/webchat/ai.php
    'webchat_ai_articles' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'conversation_id'  => 'INT NOT NULL',
        'article_id'       => 'INT NOT NULL',
        'article_rank'     => 'TINYINT NOT NULL',
        'similarity'       => 'DECIMAL(5,4) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #605: the Knowledge pictures a web chat conversation may be shown (includes/webchat/images.php).
    'webchat_answer_images' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'conversation_id'  => 'INT NOT NULL',
        'image_id'         => 'INT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #605 follow-up: the same for pictures embedded in an article (every picture added in the editor).
    // #605 follow-up: what the optional picture-description model saw in each public article's picture.
    'knowledge_picture_descriptions' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'picture_key'      => 'VARCHAR(60) NOT NULL',
        'description'      => 'VARCHAR(400) NULL',
        'model'            => 'VARCHAR(150) NULL',
        'error'            => 'VARCHAR(255) NULL',
        'attempts'         => 'TINYINT NOT NULL DEFAULT 0',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'webchat_answer_embedded_images' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'conversation_id'  => 'INT NOT NULL',
        'article_id'       => 'INT NOT NULL',
        'picture_hash'     => 'CHAR(40) NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #505 stage 3: a portal decision waiting on the owner, or the owner's line manager.
    'access_requests' => [
        'id'                   => 'INT NOT NULL AUTO_INCREMENT',
        'service_id'           => 'INT NOT NULL',
        'grant_id'             => 'INT NULL',
        'user_id'              => 'INT NOT NULL',
        'action'               => 'VARCHAR(10) NOT NULL',
        'requested_by_user_id' => 'INT NOT NULL',
        'reason'               => 'VARCHAR(500) NULL',
        'waits_for'            => 'VARCHAR(10) NOT NULL',
        'approver_user_id'     => 'INT NULL',
        'state'                => "VARCHAR(10) NOT NULL DEFAULT 'pending'",
        'decided_by_user_id'   => 'INT NULL',
        'decided_datetime'     => 'DATETIME NULL',
        'decision_note'        => 'VARCHAR(500) NULL',
        'created_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',   // the demo data importer (Access-Module-Design)
    ],
    // Access reviews (Access-Module-Design, stage 2) - see includes/services/access_reviews.php.
    'access_review_campaigns' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'name'                  => 'VARCHAR(150) NOT NULL',
        'due_date'              => 'DATE NOT NULL',
        'state'                 => "VARCHAR(10) NOT NULL DEFAULT 'open'",
        'is_auto'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        'started_by_analyst_id' => 'INT NULL',
        'started_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'closed_datetime'       => 'DATETIME NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'access_review_items' => [
        'id'                        => 'INT NOT NULL AUTO_INCREMENT',
        'campaign_id'               => 'INT NOT NULL',
        'service_id'                => 'INT NOT NULL',
        'reviewer_kind'             => 'VARCHAR(10) NOT NULL',
        'reviewer_user_id'          => 'INT NULL',
        'reviewer_group_id'         => 'INT NULL',
        'reviewer_rule'             => 'VARCHAR(20) NOT NULL',
        'trust'                     => 'VARCHAR(10) NOT NULL',
        'state'                     => "VARCHAR(10) NOT NULL DEFAULT 'open'",
        'completed_datetime'        => 'DATETIME NULL',
        'notified_datetime'         => 'DATETIME NULL',
        'reminded_datetime'         => 'DATETIME NULL',
        'chased_datetime'           => 'DATETIME NULL',
        'manager_notified_datetime' => 'DATETIME NULL',
        'reassigned_by_analyst_id'  => 'INT NULL',
        'is_demo'                   => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'access_review_decisions' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'               => 'INT NOT NULL',
        'campaign_id'           => 'INT NOT NULL',
        'service_id'            => 'INT NOT NULL',
        'grant_id'              => 'INT NOT NULL',
        'user_id'               => 'INT NOT NULL',
        'person_name'           => 'VARCHAR(255) NULL',
        'flags'                 => 'VARCHAR(100) NULL',
        'source_at_review'      => 'VARCHAR(10) NULL',
        'decision'              => "VARCHAR(10) NOT NULL DEFAULT 'pending'",
        'reason'                => 'VARCHAR(500) NULL',
        'via_keep_all'          => 'TINYINT(1) NOT NULL DEFAULT 0',
        'decided_by_user_id'    => 'INT NULL',
        'decided_by_analyst_id' => 'INT NULL',
        'decided_datetime'      => 'DATETIME NULL',
        'removal_state'         => 'VARCHAR(10) NULL',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // The Access module's audit trail: every change to a service's own settings, and to
    // Access -> Settings (service_id NULL). No foreign key - it outlives a deleted service.
    'access_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'service_id'       => 'INT NULL',
        'service_name'     => 'VARCHAR(150) NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(60) NOT NULL',
        'old_value'        => 'VARCHAR(500) NULL',
        'new_value'        => 'VARCHAR(500) NULL',
        'source'           => "VARCHAR(10) NOT NULL DEFAULT 'ui'",
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // GH #329: translations uploaded under System -> Translations (the master copy; pages
    // read a JSON cache file, never this table). includes/lang_overrides.php.
    'lang_overrides' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'locale'           => 'VARCHAR(10) NOT NULL',
        'namespace'        => 'VARCHAR(64) NOT NULL',
        'string_key'       => 'VARCHAR(255) NOT NULL',
        'value'            => 'TEXT NOT NULL',
        'updated_by_id'    => 'INT NULL',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #398: "May also raise requests for" - other companies a person may raise portal
    // requests for, besides their own. includes/user_acts_for.php.
    'user_acts_for' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'user_id'          => 'INT NOT NULL',
        'tenant_id'        => 'INT NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #530: the Delete records bin - a snapshot of each deleted record and every row its
    // delete removed or cleared, for Restore. includes/record_delete.php.
    'record_bin' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'record_type'       => 'VARCHAR(20) NOT NULL',
        'record_id'         => 'INT NOT NULL',
        'record_name'       => 'VARCHAR(255) NULL',
        'tenant_id'         => 'INT NULL',
        'snapshot'          => 'LONGTEXT NULL',
        'rows_touched'      => 'INT NOT NULL DEFAULT 0',
        'deleted_by_id'     => 'INT NULL',
        'deleted_datetime'  => 'DATETIME NOT NULL',
        'restored_by_id'    => 'INT NULL',
        'restored_datetime' => 'DATETIME NULL',
        'purged_datetime'   => 'DATETIME NULL',
    ],
    // GH #441 stage 2: saved boards - a name, which statuses are its columns, and its filter.
    'task_boards' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'name'             => 'VARCHAR(100) NOT NULL',
        'owner_id'         => 'INT NOT NULL',
        'visibility'       => "VARCHAR(10) NOT NULL DEFAULT 'private'",
        'team_id'          => 'INT NULL',
        'config'           => 'TEXT NOT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // GH #441: links between tasks - relates to, duplicates, cloned from, causes.
    // "Waits for / blocks" is task_dependencies above, "parent / child" is subtasks.
    'task_links' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'task_id'          => 'INT NOT NULL',
        'other_task_id'    => 'INT NOT NULL',
        'kind'             => 'VARCHAR(12) NOT NULL',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // Gate checklists (3.3.0) - includes/projects/gatecheck.php.
    'project_gate_items' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'stage_id'         => 'INT NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'check'",
        'title'            => 'VARCHAR(200) NOT NULL',
        'analyst_id'       => 'INT NULL',
        'change_id'        => 'INT NULL',
        'document_id'      => 'INT NULL',
        'done_by_id'       => 'INT NULL',
        'done_datetime'    => 'DATETIME NULL',
        'notes'            => 'VARCHAR(500) NULL',
        'position'         => 'INT NOT NULL DEFAULT 0',
        'created_by_id'    => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_benefit_measures' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'benefit_id'       => 'INT NOT NULL',
        'value'            => 'DECIMAL(18,2) NOT NULL',
        'measured_date'    => 'DATE NOT NULL',
        'note'             => 'VARCHAR(500) NULL',
        'recorded_by_id'   => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // The AI project assistant (3.3.0) - includes/projects/assistant_chat.php.
    'project_ai_threads' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'project_id'       => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'summary'          => 'MEDIUMTEXT NULL',
        'summary_upto_id'  => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'project_ai_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'thread_id'        => 'INT NOT NULL',
        'role'             => 'VARCHAR(10) NOT NULL',
        'kind'             => "VARCHAR(10) NOT NULL DEFAULT 'chat'",
        'content'          => 'MEDIUMTEXT NULL',
        'proposals'        => 'MEDIUMTEXT NULL',
        'looked_at'        => 'TEXT NULL',
        'analyst_id'       => 'INT NULL',
        'model'            => 'VARCHAR(120) NULL',
        'tokens_in'        => 'INT NULL',
        'tokens_out'       => 'INT NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],

    // ---- Files: secure file and folder sharing (files/) --------------------
    // PESSIMISTIC: nothing is visible until files_permissions grants it. Bytes
    // live on disk as <storage root>/yyyy/mm/dd/<random>.bin. See includes/files/.
    'files_folders' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'parent_id'           => 'INT NULL',
        'name'                => 'VARCHAR(255) NOT NULL',
        'inherit_permissions' => 'TINYINT(1) NOT NULL DEFAULT 1',
        // Viewer watermark: NULL = as the parent folder, 0 off, 1 on.
        'watermark'           => 'TINYINT(1) NULL',
        'created_by'          => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_by'          => 'INT NULL',
        'updated_datetime'    => 'DATETIME NULL',
        'deleted_by'          => 'INT NULL',
        'deleted_datetime'    => 'DATETIME NULL',
        // 7.0.0 (Purchase orders, discussion #559): a module-managed folder. Who may open
        // it comes from that module's permissions (FilesAcl::managedGrants()), never from
        // files_permissions, and it cannot be shared by hand.
        'managed_module'      => 'VARCHAR(40) NULL',
        'managed_record_id'   => 'INT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    'files_items' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'folder_id'           => 'INT NOT NULL',
        'name'                => 'VARCHAR(255) NOT NULL',
        'current_version_id'  => 'INT NULL',
        'size_bytes'          => 'BIGINT NOT NULL DEFAULT 0',
        'mime_type'           => 'VARCHAR(150) NULL',
        'created_by'          => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_by'          => 'INT NULL',
        'updated_datetime'    => 'DATETIME NULL',
        'deleted_by'          => 'INT NULL',
        'deleted_datetime'    => 'DATETIME NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // A copied file SHARES its source's storage_path - a purge must check
    // nothing else points at a .bin before deleting it.
    'files_versions' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'             => 'INT NOT NULL',
        'version_no'          => 'INT NOT NULL DEFAULT 1',
        'storage_path'        => 'VARCHAR(255) NOT NULL',
        'size_bytes'          => 'BIGINT NOT NULL DEFAULT 0',
        'mime_type'           => 'VARCHAR(150) NULL',
        'sha256'              => 'CHAR(64) NULL',
        'uploaded_by'         => 'INT NULL',
        'uploaded_datetime'   => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'note'                => 'VARCHAR(255) NULL',     // GH #303
        'restored_from_no'    => 'INT NULL',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // Grants only, no Deny. level 1 View .. 5 Full control (FilesAcl::LEVEL_*).
    'files_permissions' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'folder_id'           => 'INT NOT NULL',
        'principal_type'      => 'VARCHAR(10) NOT NULL',
        'principal_id'        => 'INT NOT NULL',
        'level'               => 'TINYINT NOT NULL DEFAULT 1',
        'granted_by'          => 'INT NULL',
        'granted_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // Every action, reads and refusals included. No FKs: it outlives what it names.
    'files_audit' => [
        'id'                  => 'BIGINT NOT NULL AUTO_INCREMENT',
        'analyst_id'          => 'INT NULL',
        'analyst_name'        => 'VARCHAR(150) NULL',
        'action'              => 'VARCHAR(40) NOT NULL',
        'folder_id'           => 'INT NULL',
        'item_id'             => 'INT NULL',
        'version_id'          => 'INT NULL',
        'target_path'         => 'VARCHAR(1000) NULL',
        'detail'              => 'TEXT NULL',
        'ip_address'          => 'VARCHAR(45) NULL',
        'user_agent'          => 'VARCHAR(255) NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer
    ],
    // A shortcut lives in a folder (folder_id) OR on one person's desktop
    // (analyst_id). It grants nothing - the target's permissions decide.
    'files_shortcuts' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'folder_id'           => 'INT NULL',
        'analyst_id'          => 'INT NULL',
        'target_type'         => 'VARCHAR(10) NOT NULL',
        'target_id'           => 'INT NOT NULL',
        'name'                => 'VARCHAR(255) NOT NULL',
        'created_by'          => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'files_uploads' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'token'               => 'CHAR(32) NOT NULL',
        'analyst_id'          => 'INT NOT NULL',
        'folder_id'           => 'INT NOT NULL',
        'item_id'             => 'INT NULL',
        'replace_mode'        => 'VARCHAR(10) NULL',      // GH #303
        'version_note'        => 'VARCHAR(255) NULL',
        'file_name'           => 'VARCHAR(255) NOT NULL',
        'size_bytes'          => 'BIGINT NOT NULL DEFAULT 0',
        'received_bytes'      => 'BIGINT NOT NULL DEFAULT 0',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL',
    ],
    // Moving stored bytes between storage locations - see freeitsm.sql.
    'storage_migration_items' => [
        'id'                  => 'BIGINT NOT NULL AUTO_INCREMENT',
        'store'               => 'VARCHAR(20) NOT NULL',
        'object_key'          => 'VARCHAR(255) NOT NULL',
        'size_bytes'          => 'BIGINT NOT NULL',
        'sha256'              => 'CHAR(64) NULL',
        'state'               => "VARCHAR(10) NOT NULL DEFAULT 'pending'",
        'attempts'            => 'INT NOT NULL DEFAULT 0',
        'last_error'          => 'VARCHAR(500) NULL',
        'updated_datetime'    => 'DATETIME NULL',
    ],
    // Files recycle bin: bytes whose deletion could not reach storage yet.
    'files_purge_pending' => [
        'id'                  => 'BIGINT NOT NULL AUTO_INCREMENT',
        'storage_path'        => 'VARCHAR(255) NOT NULL',
        'attempts'            => 'INT NOT NULL DEFAULT 0',
        'last_error'          => 'VARCHAR(500) NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'    => 'DATETIME NULL',
    ],
    // Files thumbnails (GH #424) - one per stored fingerprint; see freeitsm.sql.
    'files_thumbnails' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'sha256'              => 'CHAR(64) NOT NULL',
        'status'              => 'VARCHAR(16) NOT NULL',
        'mime_type'           => 'VARCHAR(30) NULL',
        'width'               => 'SMALLINT NULL',
        'height'              => 'SMALLINT NULL',
        'data'                => 'MEDIUMBLOB NULL',
        'made_by'             => 'VARCHAR(10) NULL',
        'made_by_id'          => 'INT NULL',
        'detail'              => 'VARCHAR(255) NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    // Discussion #545: one profile photo per person and per analyst - see freeitsm.sql.
    'person_photos' => [
        'id'                    => 'INT NOT NULL AUTO_INCREMENT',
        'owner_type'            => 'VARCHAR(10) NOT NULL',
        'owner_id'              => 'INT NOT NULL',
        'photo_96'              => 'MEDIUMBLOB NOT NULL',
        'photo_32'              => 'BLOB NOT NULL',
        'mime_type'             => 'VARCHAR(30) NOT NULL DEFAULT \'image/jpeg\'',
        'source'                => 'VARCHAR(10) NOT NULL',
        'source_provider_id'    => 'INT NULL',
        'source_etag'           => 'VARCHAR(100) NULL',
        'updated_by_analyst_id' => 'INT NULL',
        'updated_datetime'      => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'               => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // Files offline copies: what is kept on the server as well as in S3 - see freeitsm.sql.
    'files_offline' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'target_type'         => 'VARCHAR(10) NOT NULL',
        'target_id'           => 'INT NOT NULL',
        'excluded'            => 'TINYINT(1) NOT NULL DEFAULT 0',
        'marked_by'           => 'INT NULL',
        'marked_datetime'     => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'files_offline_copies' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'storage_path'        => 'VARCHAR(255) NOT NULL',
        'size_bytes'          => 'BIGINT NOT NULL DEFAULT 0',
        'state'               => 'VARCHAR(10) NOT NULL',
        'failed_datetime'     => 'DATETIME NULL',
        'updated_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'files_offline_folders' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'folder_id'           => 'INT NOT NULL',
        'state'               => 'TINYINT NOT NULL DEFAULT 2',
        'updated_datetime'    => 'DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)',
    ],
    // Starters & leavers (4.6.0) - see freeitsm.sql.
    'jml_templates' => [
        'id'                => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'         => 'INT NULL',
        'kind'              => 'VARCHAR(10) NOT NULL',
        'name'              => 'VARCHAR(150) NOT NULL',
        'description'       => 'VARCHAR(500) NULL',
        'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'     => 'INT NOT NULL DEFAULT 0',
        'form_id'           => 'INT NULL',
        'match_rule'        => 'TEXT NULL',
        'ticket_type_id'    => 'INT NULL',                       // GH #316: ticket steps' type
        'email_requester'   => 'TINYINT(1) NOT NULL DEFAULT 0',  // GH #316: their requester gets the automatic emails
        'auto_done'         => 'TINYINT(1) NOT NULL DEFAULT 0',  // discussion #548: mark the case done when every step is finished
        'created_datetime'  => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'           => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'jml_template_steps' => [
        'id'                     => 'INT NOT NULL AUTO_INCREMENT',
        'template_id'            => 'INT NOT NULL',
        'title'                  => 'VARCHAR(255) NOT NULL',
        'description'            => 'TEXT NULL',
        'assigned_team_id'       => 'INT NULL',
        'assigned_analyst_id'    => 'INT NULL',
        'due_offset_days'        => 'INT NOT NULL DEFAULT 0',
        'checklist_template_id'  => 'INT NULL',
        'condition_rule'         => 'TEXT NULL',
        'raise_as'               => "VARCHAR(10) NOT NULL DEFAULT 'task'",   // GH #316: task | ticket
        'ticket_name'            => 'VARCHAR(100) NULL',                      // GH #316: same name = one ticket
        'display_order'          => 'INT NOT NULL DEFAULT 0',
        'is_demo'                => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'jml_cases' => [
        'id'                  => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'           => 'INT NULL',
        'kind'                => 'VARCHAR(10) NOT NULL',
        'user_id'             => 'INT NULL',
        'person_name'         => 'VARCHAR(255) NOT NULL',
        'person_email'        => 'VARCHAR(255) NULL',
        'job_title'           => 'VARCHAR(150) NULL',
        'manager_user_id'     => 'INT NULL',
        'effective_date'      => 'DATE NOT NULL',
        'status'              => "VARCHAR(12) NOT NULL DEFAULT 'open'",
        'template_id'         => 'INT NULL',
        'parent_task_id'      => 'INT NULL',
        'form_submission_id'  => 'INT NULL',
        'steps_pending'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'notes'               => 'TEXT NULL',
        'owner_analyst_id'    => 'INT NULL',
        'created_by'          => 'INT NULL',
        'created_datetime'    => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'completed_datetime'  => 'DATETIME NULL',
        'steps_finished_datetime' => 'DATETIME NULL',   // discussion #548
        'is_demo'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // GH #316: the tickets a case raised - see freeitsm.sql.
    'jml_case_tickets' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'case_id'          => 'INT NOT NULL',
        'ticket_id'        => 'INT NOT NULL',
        'ticket_name'      => 'VARCHAR(100) NULL',
        'mute_requester'   => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'jml_audit' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'case_id'          => 'INT NOT NULL',
        'analyst_id'       => 'INT NULL',
        'field_name'       => 'VARCHAR(100) NOT NULL',
        'old_value'        => 'VARCHAR(1000) NULL',
        'new_value'        => 'VARCHAR(1000) NULL',
        'created_datetime' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'          => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    // The help assistant's index - only a cache of the help pages, one row per
    // section per language (includes/help_index.php, wiki Help-Assistant-Design).
    'help_sections' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'section_key'      => 'VARCHAR(191) NOT NULL',
        'locale'           => "VARCHAR(10) NOT NULL DEFAULT 'en'",
        'page'             => 'VARCHAR(150) NOT NULL',
        'anchor'           => 'VARCHAR(100) NOT NULL',
        'module'           => 'VARCHAR(50) NOT NULL',
        'cap'              => 'VARCHAR(80) NULL',
        'title'            => 'VARCHAR(255) NOT NULL',
        'body'             => 'MEDIUMTEXT NOT NULL',
        'text_hash'        => 'CHAR(64) NOT NULL',
        'built_datetime'   => 'DATETIME NOT NULL',
    ],
    // The help assistant's vectors, one per section per embedding model (wiki Help-Assistant-Design).
    'help_section_vectors' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'section_id'       => 'INT NOT NULL',
        'model'            => 'VARCHAR(120) NOT NULL',
        'text_hash'        => 'CHAR(64) NOT NULL',
        'vector'           => 'MEDIUMTEXT NOT NULL',
        'source'           => "VARCHAR(20) NOT NULL DEFAULT 'built'",
        'source_version'   => 'VARCHAR(20) NULL',
        'built_datetime'   => 'DATETIME NOT NULL',
    ],
    // Questions the help assistant could not answer, for admins (wiki Help-Assistant-Design).
    'help_assistant_unanswered' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'question'         => 'VARCHAR(500) NOT NULL',
        'locale'           => 'VARCHAR(10) NOT NULL',
        'module'           => 'VARCHAR(50) NULL',
        'kind'             => 'VARCHAR(20) NOT NULL',
        'best_title'       => 'VARCHAR(255) NULL',
        'analyst_id'       => 'INT NULL',
        'dealt_by'         => 'INT NULL',
        'dealt_datetime'   => 'DATETIME NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // The help assistant's conversation, per analyst, until they click Reset.
    'help_assistant_messages' => [
        'id'               => 'INT NOT NULL AUTO_INCREMENT',
        'analyst_id'       => 'INT NOT NULL',
        'role'             => 'VARCHAR(10) NOT NULL',
        'body'             => 'TEXT NOT NULL',
        'results'          => 'MEDIUMTEXT NULL',
        'created_datetime' => 'DATETIME NOT NULL',
    ],
    // Emailed reports sent as a download link (5.3.0, includes/report_downloads.php).
    'report_downloads' => [
        'id'                 => 'INT NOT NULL AUTO_INCREMENT',
        'token_hash'         => 'CHAR(64) NOT NULL',
        'analyst_id'         => 'INT NOT NULL',
        'filename'           => 'VARCHAR(255) NOT NULL',
        'mime'               => "VARCHAR(100) NOT NULL DEFAULT 'application/pdf'",
        'size_bytes'         => 'INT NOT NULL DEFAULT 0',
        'storage_path'       => 'VARCHAR(100) NOT NULL',
        'created_at'         => 'DATETIME NOT NULL',
        'expires_at'         => 'DATETIME NOT NULL',
        'revoked_at'         => 'DATETIME NULL',
        'revoked_by'         => 'INT NULL',
        'download_count'     => 'INT NOT NULL DEFAULT 0',
        'last_downloaded_at' => 'DATETIME NULL',
        'file_deleted_at'    => 'DATETIME NULL',
    ],

    // ---- Consumables (5.8.0) - Assets -> Consumables; wiki Consumables-Design ----
    'consumable_types' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'name'                     => 'VARCHAR(100) NOT NULL',
        'description'              => 'VARCHAR(255) NULL',
        'is_active'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'display_order'            => 'INT NOT NULL DEFAULT 0',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_stores' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'                => 'INT NULL',
        'name'                     => 'VARCHAR(150) NOT NULL',
        'location_id'              => 'INT NULL',
        'is_active'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
    ],
    'consumable_items' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'tenant_id'                => 'INT NULL',
        'type_id'                  => 'INT NULL',
        'name'                     => 'VARCHAR(200) NOT NULL',
        'part_number'              => 'VARCHAR(100) NULL',
        'unit'                     => 'VARCHAR(30) NULL',
        'supplier_id'              => 'INT NULL',
        'unit_cost'                => 'DECIMAL(12,2) NULL',
        'notes'                    => 'TEXT NULL',
        'is_active'                => 'TINYINT(1) NOT NULL DEFAULT 1',
        'created_by_analyst_id'    => 'INT NULL',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_datetime'         => 'DATETIME NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_stock' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'                  => 'INT NOT NULL',
        'store_id'                 => 'INT NOT NULL',
        'on_hand'                  => 'INT NOT NULL DEFAULT 0',
        'min_level'                => 'INT NULL',
        'reorder_point'            => 'INT NULL',
        'low_notified_datetime'    => 'DATETIME NULL',
        'updated_datetime'         => 'DATETIME NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_counts' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'store_id'                 => 'INT NOT NULL',
        'status'                   => 'VARCHAR(12) NOT NULL DEFAULT \'open\'',
        'note'                     => 'VARCHAR(500) NULL',
        'started_by_analyst_id'    => 'INT NULL',
        'started_datetime'         => 'DATETIME NULL',
        'finished_by_analyst_id'   => 'INT NULL',
        'finished_datetime'        => 'DATETIME NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_count_lines' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'count_id'                 => 'INT NOT NULL',
        'item_id'                  => 'INT NOT NULL',
        'expected'                 => 'INT NOT NULL',
        'counted'                  => 'INT NOT NULL',
        'difference'               => 'INT NOT NULL',
        'unit_cost'                => 'DECIMAL(12,2) NULL',
        'value_difference'         => 'DECIMAL(14,2) NULL',
        'counted_by_analyst_id'    => 'INT NULL',
        'counted_datetime'         => 'DATETIME NULL',
        'movement_id'              => 'INT NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_deliveries' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'store_id'                 => 'INT NOT NULL',
        'tenant_id'                => 'INT NULL',
        'supplier_id'              => 'INT NULL',
        'order_ref'                => 'VARCHAR(100) NULL',
        'invoice_ref'              => 'VARCHAR(100) NULL',
        'invoice_date'             => 'DATE NULL',
        'received_date'            => 'DATE NOT NULL',
        'note'                     => 'VARCHAR(500) NULL',
        'created_by_analyst_id'    => 'INT NULL',
        'created_datetime'         => 'DATETIME NOT NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_movements' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'                  => 'INT NOT NULL',
        'store_id'                 => 'INT NOT NULL',
        'kind'                     => 'VARCHAR(12) NOT NULL',
        'quantity'                 => 'INT NOT NULL',
        'balance_after'            => 'INT NOT NULL',
        'unit_cost'                => 'DECIMAL(12,2) NULL',
        'ticket_id'                => 'INT NULL',
        'recipient_user_id'        => 'INT NULL',
        'supplier_id'              => 'INT NULL',
        'invoice_ref'              => 'VARCHAR(100) NULL',
        'invoice_date'             => 'DATE NULL',
        'reason'                   => 'VARCHAR(500) NULL',
        'reverses_id'              => 'INT NULL',
        'count_id'                 => 'INT NULL',
        'delivery_id'              => 'INT NULL',
        'transfer_id'              => 'INT NULL',   // #594: a transfer's other half
        'analyst_id'               => 'INT NULL',
        'source'                   => 'VARCHAR(20) NOT NULL DEFAULT \'app\'',
        'created_datetime'         => 'DATETIME NOT NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_audit' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'                  => 'INT NULL',
        'type_id'                  => 'INT NULL',
        'count_id'                 => 'INT NULL',
        'delivery_id'              => 'INT NULL',
        'analyst_id'               => 'INT NULL',
        'field_name'               => 'VARCHAR(100) NOT NULL',
        'old_value'                => 'VARCHAR(1000) NULL',
        'new_value'                => 'VARCHAR(1000) NULL',
        'source'                   => 'VARCHAR(20) NOT NULL DEFAULT \'app\'',
        'created_datetime'         => 'DATETIME NOT NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_fields' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'field_key'                => 'VARCHAR(100) NOT NULL',
        'label'                    => 'VARCHAR(150) NOT NULL',
        'field_type'               => 'VARCHAR(20) NOT NULL',
        'config'                   => 'LONGTEXT NULL',
        'help_text'                => 'VARCHAR(500) NULL',
        'is_required'              => 'TINYINT(1) NOT NULL DEFAULT 0',
        'display_order'            => 'INT NOT NULL DEFAULT 0',
        'consumable_type_id'       => 'INT NULL',
        'is_deleted'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        'created_datetime'         => 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_field_options' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'field_id'                 => 'INT NOT NULL',
        'option_value'             => 'VARCHAR(255) NOT NULL',
        'display_order'            => 'INT NOT NULL DEFAULT 0',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
    'consumable_field_values' => [
        'id'                       => 'INT NOT NULL AUTO_INCREMENT',
        'item_id'                  => 'INT NOT NULL',
        'field_id'                 => 'INT NOT NULL',
        'seq'                      => 'INT NOT NULL DEFAULT 0',
        'value_text'               => 'TEXT NULL',
        'value_number'             => 'DECIMAL(20,4) NULL',
        'value_date'               => 'DATETIME NULL',
        'value_boolean'            => 'TINYINT(1) NULL',
        'value_ref_id'             => 'INT NULL',
        'is_demo'                  => 'TINYINT(1) NOT NULL DEFAULT 0',   // set by the demo data importer (5.8.0)
    ],
];
