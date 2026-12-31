-- ============================================================
-- FreeITSM Database Schema (MySQL 8.0+)
-- ============================================================
-- Run this script against a fresh MySQL database to create
-- all tables, constraints, defaults, and the seed admin user.
--
-- Requires: MySQL 8.0+ with InnoDB engine
-- Charset:  utf8mb4 / utf8mb4_unicode_ci
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------
-- Core: Analysts & Organisation
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `analysts` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `username`                  VARCHAR(50) NOT NULL,
    `password_hash`             VARCHAR(255) NOT NULL,
    `full_name`                 VARCHAR(100) NOT NULL,
    `email`                     VARCHAR(100) NOT NULL,
    `is_active`                 TINYINT(1) NULL DEFAULT 1,
    `job_title`                 VARCHAR(100) NULL,
    `department`                VARCHAR(100) NULL,
    `phone`                     VARCHAR(50) NULL,
    `mobile`                    VARCHAR(50) NULL,
    `created_datetime`          DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login_datetime`       DATETIME NULL,
    `last_modified_datetime`    DATETIME NULL,
    `totp_secret`               VARCHAR(500) NULL,
    `totp_enabled`              TINYINT(1) NOT NULL DEFAULT 0,
    `trust_device_enabled`      TINYINT(1) NOT NULL DEFAULT 0,
    `password_changed_datetime` DATETIME NULL,
    `failed_login_count`        INT NOT NULL DEFAULT 0,
    `locked_until`              DATETIME NULL,
    `auth_provider_id`          INT NULL,
    -- 1 = take the sign-in method from their teams (GH #41); auth_provider_id then
    -- holds the result, copied in by includes/analyst_signin.php.
    `auth_follow_team`          TINYINT(1) NOT NULL DEFAULT 0,
    `can_access_all_tenants`    TINYINT(1) NOT NULL DEFAULT 1,
    -- Only administrators may enter the System module (analyst/team/company mgmt,
    -- SSO, security, DB verify, etc.). New analysts default to non-admin.
    `is_admin`                  TINYINT(1) NOT NULL DEFAULT 0,
    -- Module access (issue #30). 1 = all modules; 0 = restricted to analyst_modules
    -- (+ team grants). New analysts default unrestricted.
    `can_access_all_modules`    TINYINT(1) NOT NULL DEFAULT 1,
    -- The help assistant (System -> Help assistant): on for this analyst. It also needs
    -- the install-wide switch; see includes/help_assistant.php.
    `help_assistant`            TINYINT(1) NOT NULL DEFAULT 0,
    -- Record this analyst's name with a question the help assistant could not answer
    -- (System -> Help assistant -> Record who asked). They are told in the window when it is on.
    `help_assistant_named`      TINYINT(1) NOT NULL DEFAULT 0,
    `talk_access`             TINYINT(1) NOT NULL DEFAULT 0,   -- Talk (voice assistant stage 2): on for this analyst
    `extension_access`        TINYINT(1) NOT NULL DEFAULT 0,   -- may connect the browser extension (when System -> Browser extension says 'only those allowed')
    -- Force a password change before this analyst can do anything else. Set on the
    -- seeded `admin` account, whose admin/freeitsm credentials were otherwise
    -- permanent — nothing forced, warned about or nagged on the change.
    `must_change_password`      TINYINT(1) NOT NULL DEFAULT 0,
    -- MFA code-step throttling. Kept SEPARATE from failed_login_count/locked_until
    -- above on purpose: a successful password step clears those two, so an attacker
    -- who already holds a valid password never trips them. Only a correct MFA code
    -- clears these. See includes/mfa_throttle.php.
    `mfa_failed_count`          INT NOT NULL DEFAULT 0,
    `mfa_locked_until`          DATETIME NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analysts_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Authentication providers (one row per configured sign-in method)
-- `protocol` selects the flavour:
--   'oidc' — OpenID Connect SSO (browser redirect to an IdP). Uses the
--            issuer_url / client_id / client_secret / scopes columns.
--   'ldap' — LDAP / Active Directory bind (user types their directory
--            password into our own login form; NOT single sign-on).
--            Uses the ldap_* columns below.
-- The two column groups are mutually exclusive; the unused group is left
-- empty. issuer_url/client_id stay NOT NULL by convention — LDAP rows store
-- '' in them rather than NULL, which reads unambiguously as "not applicable
-- to this protocol". (Not a limitation: db_verify can relax a column with a
-- probe-then-MODIFY block, as it does for users.email and emails.from_address.)
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `auth_providers` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `display_name`           VARCHAR(100) NOT NULL,
    `protocol`               VARCHAR(20) NOT NULL DEFAULT 'oidc',
    `issuer_url`             VARCHAR(500) NOT NULL,
    `client_id`              VARCHAR(255) NOT NULL,
    `client_secret`          VARCHAR(500) NULL,
    `scopes`                 VARCHAR(255) NOT NULL DEFAULT 'openid email profile',
    -- --- LDAP / Active Directory (protocol = 'ldap') ---
    `ldap_host`              VARCHAR(255) NULL,
    `ldap_port`              INT NULL,
    `ldap_encryption`        VARCHAR(10) NULL,
    `ldap_bind_dn`           VARCHAR(255) NULL,
    `ldap_bind_password`     VARCHAR(500) NULL,
    `ldap_base_dn`           VARCHAR(255) NULL,
    `ldap_user_filter`       VARCHAR(500) NULL,
    `ldap_attr_username`     VARCHAR(64) NULL,
    `ldap_attr_email`        VARCHAR(64) NULL,
    `ldap_attr_name`         VARCHAR(64) NULL,
    `ldap_attr_guid`         VARCHAR(64) NULL,
    `ldap_group_base_dn`     VARCHAR(255) NULL,
    `ldap_group_filter`      VARCHAR(500) NULL,
    `ldap_analyst_group`     VARCHAR(255) NULL,
    `ldap_user_group`        VARCHAR(255) NULL,

    -- ---------------------------------------------------------------------
    -- Directory SYNC (slice 2). Distinct from sign-in above: sign-in asks the
    -- directory about ONE person who is standing there; sync enumerates
    -- everybody so they exist before anyone signs in — which is the entire
    -- point, since the people who hold equipment are largely the people who
    -- never log in.
    -- ---------------------------------------------------------------------
    `sync_enabled`           TINYINT(1) NOT NULL DEFAULT 0,
    -- Where to enumerate from. NULL falls back to ldap_base_dn: the sign-in
    -- subtree is usually the right one, but not always — you may authenticate
    -- against the whole directory and only want to IMPORT one OU.
    `sync_base_dn`           VARCHAR(255) NULL,
    -- The OU browser writes these: the branches ticked, and the branches
    -- carved back out of them. One DN per line. A ticked branch means the
    -- whole branch INCLUDING anything created under it later, which is the
    -- behaviour that makes a new department import on its own.
    -- ⚠️ Both NULL means "use sync_base_dn", which is the only state an
    -- upgraded install can be in — the fallback is not a nicety, it is what
    -- stops an upgrade silently importing nobody.
    `sync_ou_includes`       TEXT NULL,
    `sync_ou_excludes`       TEXT NULL,
    `sync_filter`            VARCHAR(500) NULL,
    -- What to do when somebody already exists here. 'adopt' attaches the
    -- directory identity to the existing record; 'flag' leaves them alone and
    -- records a conflict. ⚠️ Adopting sets auth_provider_id, which means their
    -- local portal password STOPS WORKING — that is why this is a choice.
    `sync_on_conflict`       VARCHAR(20) NOT NULL DEFAULT 'adopt',
    -- Discussion #545: bring each person's photo across with the import (Entra: Graph's
    -- photo; LDAP: thumbnailPhoto / jpegPhoto). Off until ticked. includes/person_photos.php.
    `import_photos`          TINYINT(1) NOT NULL DEFAULT 0,
    -- Consecutive misses before somebody is marked as left. 0 disables
    -- deactivation entirely, for installs that would rather do it by hand.
    `sync_deactivate_after`  INT NOT NULL DEFAULT 3,
    -- THE SANITY BRAKE. If a run finds this many percent fewer people than the
    -- last good run, it stops and changes nothing. A typo in a base DN, a
    -- service account quietly losing read rights, or a directory being slow
    -- would otherwise deactivate an entire company in one pass. 0 disables it,
    -- which is a decision somebody should have to make deliberately.
    `sync_brake_percent`     INT NOT NULL DEFAULT 20,
    -- GH #658: when a manager was set by hand on one of this source's people -
    -- 'directory' (the directory's wins, the field is read-only) or 'keep_manual'.
    `sync_manager_mode`      VARCHAR(16) NOT NULL DEFAULT 'directory',
    -- Attribute names for the person fields. Defaults are Active Directory's;
    -- OpenLDAP and others differ, which is why these are configurable at all.
    `ldap_attr_job_title`    VARCHAR(64) NULL,
    `ldap_attr_department`   VARCHAR(64) NULL,
    `ldap_attr_office`       VARCHAR(64) NULL,
    `ldap_attr_phone`        VARCHAR(64) NULL,
    `ldap_attr_mobile`       VARCHAR(64) NULL,
    `ldap_attr_employee_id`  VARCHAR(64) NULL,
    -- The manager attribute holds a DN, not a name, so it is resolved to a
    -- person in a second pass once everybody exists.
    `ldap_attr_manager`      VARCHAR(64) NULL,

    -- ---------------------------------------------------------------------
    -- CardDAV address book (protocol = 'carddav').
    --
    -- A contact SOURCE, not a sign-in method. An address book cannot
    -- authenticate anybody, so a carddav provider has no "Signing in" tab and
    -- never appears on the login page. Asked for in GitHub issue #133.
    --
    -- The `sync_*` columns above are reused unchanged: on_conflict,
    -- deactivate_after and brake_percent are policy rather than transport, and
    -- that policy is the part that was expensive to get right. Only the
    -- LDAP-shaped ones do not carry over.
    -- ---------------------------------------------------------------------
    `carddav_url`            VARCHAR(500) NULL,
    `carddav_username`       VARCHAR(255) NULL,
    -- Encrypted with encryptValue(), like `ldap_bind_password`, and never
    -- returned by a GET endpoint.
    `carddav_password`       VARCHAR(500) NULL,
    -- Which address book to read. NULL = every book the account can see, which
    -- is rarely wanted: the whole request was to scope it to one group.
    `carddav_addressbook`    VARCHAR(500) NULL,
    -- 'auto' | 'digest' | 'basic'. ⚠️ Leave it on auto. A stock Baikal ships
    -- Digest, and Basic against it is a flat 401 that reads as a wrong
    -- password; the override is for a server that mis-advertises.
    `carddav_auth`           VARCHAR(10) NOT NULL DEFAULT 'auto',
    -- WHICH records to bring in, within the chosen address book. 'all' |
    -- 'group' | 'category'. "A specific contact group" means three different
    -- things in CardDAV and only the operator knows which their server uses:
    --   all       every ordinary card in the book
    --   group     the MEMBERs of a KIND:group card (how Apple Contacts does it)
    --   category  cards carrying a CATEGORIES value (Thunderbird, Android)
    `carddav_scope`          VARCHAR(10) NOT NULL DEFAULT 'all',
    -- The chosen groups' UIDs, or the chosen tag names — newline-separated, so
    -- AS MANY as the operator ticks rather than one. Same convention as
    -- `sync_ou_includes` above. NULL when scope = 'all'.
    `carddav_scope_value`    TEXT NULL,
    -- Whether edits made in FreeITSM are written back to the address book.
    -- DEFAULT 0 and it must stay 0: this is the switch between a provably
    -- read-only integration and one that can modify the operator's own contacts,
    -- and an upgrade that turned it on by itself would be the worst kind of
    -- surprise. Only set after the server has confirmed the account holds the
    -- write privilege.
    `carddav_write_back`     TINYINT(1) NOT NULL DEFAULT 0,
    -- May an analyst ADD a person to this address book (a new card)? Off by
    -- default and separate from write-back; only honoured while write-back is on.
    `carddav_allow_create`   TINYINT(1) NOT NULL DEFAULT 0,

    -- ---------------------------------------------------------------------
    -- Microsoft Entra ID directory sync (protocol = 'oidc', Entra issuer).
    --
    -- Not a protocol of its own: an OIDC provider pointing at Entra, with
    -- `sync_enabled` on, reads people and groups through Microsoft Graph. The
    -- `sync_*` policy columns above apply unchanged. See includes/entra_sync.php.
    -- ---------------------------------------------------------------------
    -- NULL = the tenant in issuer_url. Needed only for a multi-tenant issuer.
    `graph_tenant_id`        VARCHAR(64) NULL,
    -- NULL = the sign-in app registration (client_id / client_secret). Set for a
    -- separate registration that holds the Graph application permissions.
    `graph_client_id`        VARCHAR(255) NULL,
    -- Encrypted with encryptValue(); never returned by a GET endpoint.
    `graph_client_secret`    VARCHAR(500) NULL,
    -- WHO is imported: 'all' users, or the members of `graph_user_groups`.
    `graph_user_scope`       VARCHAR(10) NOT NULL DEFAULT 'all',
    -- Group object ids, one per line. Membership is transitive.
    `graph_user_groups`      TEXT NULL,
    -- Guests (userType = Guest) are left out unless this is on.
    `graph_include_guests`   TINYINT(1) NOT NULL DEFAULT 0,
    -- WHICH groups are imported into directory_groups: 'none' | 'selected' | 'all'.
    `graph_group_scope`      VARCHAR(10) NOT NULL DEFAULT 'none',
    -- Group object ids for 'selected', one per line.
    `graph_groups`           TEXT NULL,
    -- GH #505: changing group membership (access services). Off until turned on, and
    -- always its OWN app registration (GroupMember.ReadWrite.All) - the import keeps its
    -- read-only one. The secret is encrypted with encryptValue() and never returned.
    `graph_write_enabled`       TINYINT(1) NOT NULL DEFAULT 0,
    `graph_write_client_id`     VARCHAR(255) NULL,
    `graph_write_client_secret` VARCHAR(500) NULL,
    -- GH #505 stage 2: Active Directory. Import groups (a filter of their own under the
    -- group base DN), and change their membership - over LDAPS or StartTLS only, with
    -- the service account or a separate write account (password encrypted like the bind's).
    `ldap_import_groups`        TINYINT(1) NOT NULL DEFAULT 0,
    `ldap_import_group_filter`  VARCHAR(500) NULL,
    `ldap_write_enabled`        TINYINT(1) NOT NULL DEFAULT 0,
    `ldap_write_bind_dn`        VARCHAR(255) NULL,
    `ldap_write_bind_password`  VARCHAR(500) NULL,
    -- Which Entra attribute fills each person field (the ldap_attr_* idea for
    -- Graph). NULL = the default in ESYNC_ATTR_DEFAULTS, includes/entra_sync.php.
    `graph_attr_name`        VARCHAR(128) NULL,
    `graph_attr_username`    VARCHAR(128) NULL,
    `graph_attr_email`       VARCHAR(128) NULL,
    `graph_attr_job_title`   VARCHAR(128) NULL,
    `graph_attr_department`  VARCHAR(128) NULL,
    `graph_attr_office`      VARCHAR(128) NULL,
    `graph_attr_phone`       VARCHAR(128) NULL,
    `graph_attr_mobile`      VARCHAR(128) NULL,
    `graph_attr_employee_id` VARCHAR(128) NULL,

    `sync_last_run_datetime` DATETIME NULL,
    -- People found by the last SUCCESSFUL run. The number the brake compares
    -- against; NULL means "no baseline yet", so a first run is never braked.
    `sync_last_count`        INT NULL,

    `enabled`                TINYINT(1) NOT NULL DEFAULT 1,
    `auto_create_users`      TINYINT(1) NOT NULL DEFAULT 0,
    `auto_create_analysts`   TINYINT(1) NOT NULL DEFAULT 0,
    `analyst_fallback_mode`  ENUM('confirm','redirect','block') NOT NULL DEFAULT 'confirm',
    `require_verified_email` TINYINT(1) NOT NULL DEFAULT 0,
    `profile_sync_mode`      ENUM('always','initial','never') NOT NULL DEFAULT 'never',
    `default_modules`        VARCHAR(500) NULL,
    -- 3.5.0: which companies an analyst this provider auto-creates can see:
    -- all (as before) | provider (the provider's company; Default for a global one) | none.
    `jit_company_access`     VARCHAR(10) NOT NULL DEFAULT 'all',
    -- SSO claim mapping (3.5.0, OIDC only) - see includes/sso_claims.php.
    `oidc_group_claim`       VARCHAR(100) NULL,   -- the claim holding groups/roles, e.g. groups, realm_access.roles
    `oidc_analyst_group`     VARCHAR(255) NULL,   -- only members may sign in as analysts (as ldap_analyst_group)
    `oidc_admin_group`       VARCHAR(255) NULL,   -- members are administrators, non-members are not (3.5.0)
    `oidc_groups_last_seen`  TEXT NULL,           -- JSON: what the last sign-in sent, shown in System -> SSO
    `sort_order`             INT NOT NULL DEFAULT 0,
    `tenant_id`              INT NULL,
    -- Portal email-first routing (GH #147). Email domains, one per line,
    -- lowercase: an address on one of them goes straight to this provider from
    -- the portal's email box, even on a first visit. NULL = no domain routing.
    -- OIDC only, and a domain may belong to one provider.
    `portal_email_domains`   TEXT NULL,
    -- Whether the "Sign in with ..." button shows on the portal login. Off
    -- gives the email-box-only page; the analyst login is unaffected.
    `portal_show_button`     TINYINT(1) NOT NULL DEFAULT 1,
    -- Whether the button shows on the ANALYST login (5.11.0). Off keeps a
    -- provider a few analysts are trying off everyone else's page; the
    -- analysts assigned to it still reach it through the email box.
    `analyst_show_button`    TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`       DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `last_modified_datetime` DATETIME NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- auth_providers.tenant_id => which client company owns this IdP (NULL = a
-- global/MSP-internal provider, e.g. analyst SSO or a single-company install).
-- FK added after `tenants` is defined (further down).

-- Links an analyst to their identity at a given provider (the IdP `sub` claim).
CREATE TABLE IF NOT EXISTS `analyst_sso_identities` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `analyst_id`          INT NOT NULL,
    `provider_id`         INT NOT NULL,
    `subject`             VARCHAR(255) NOT NULL,
    `email`               VARCHAR(100) NULL,
    `linked_datetime`     DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sso_provider_subject` (`provider_id`, `subject`),
    UNIQUE KEY `uq_sso_provider_analyst` (`provider_id`, `analyst_id`),
    CONSTRAINT `fk_sso_identity_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sso_identity_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- analysts.auth_provider_id => the IdP a user is assigned to (NULL = local password).
-- Added here (not inline above) because `auth_providers` is defined after `analysts`.
ALTER TABLE `analysts`
    ADD CONSTRAINT `fk_analysts_auth_provider` FOREIGN KEY (`auth_provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS `departments` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `display_order`     INT NULL DEFAULT 0,
    -- 'confidential' = tickets in, or moved into, this department become confidential (#62).
    `default_sensitivity` VARCHAR(20) NOT NULL DEFAULT 'normal',
    -- GH #560: the team a workflow puts a ticket in with "Assign ticket to its department's default team".
    `default_team_id`   INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_departments_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_preferences` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `preference_key`    VARCHAR(100) NOT NULL,
    `preference_value`  TEXT NULL,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_pref` (`analyst_id`, `preference_key`),
    CONSTRAINT `fk_user_pref_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The same idea for SELF-SERVICE PORTAL users.
--
-- They have no analyst row, so `user_preferences` above cannot hold anything for
-- them. That gap was first patched by giving the portal's colour palette its own
-- column on `users`; this is the generic twin, so the next portal preference does
-- not become a third one-off column.
--
-- 🔒 COMPANY SCOPE: deliberately NONE, and that is the answer to the question
-- the Multi-Tenancy Developer Guide §1 says to ask before adding any table.
--
-- This is not a fourth meaning of NULL; there is no tenant_id to give one.
-- A row here is keyed to a PERSON, and `users.tenant_id` already records
-- which company that person belongs to - so the company is reachable through
-- the foreign key and duplicating it here would create a second copy that
-- could disagree with the first.
--
-- It is also the right shape on its own terms: how somebody likes their
-- knowledge base laid out is a fact about them, not about the company whose
-- tickets they are reading. `user_preferences` above, keyed by analyst_id,
-- is unscoped for the same reason.
--
-- ⚠️ Nothing here is readable across people: api/self-service/preference.php
-- only ever acts on the signed-in portal user's own id, so there is no list
-- read to scope in the first place.
--
-- ⚠️ A fresh install gets the unique key and the foreign key below. An EXISTING
-- install gains this table from Database Verification, which creates columns but
-- not indexes - so includes/portal_preferences.php deliberately does a
-- SELECT-then-UPDATE rather than ON DUPLICATE KEY, which would silently insert a
-- second row where no unique key exists.
CREATE TABLE IF NOT EXISTS `portal_user_preferences` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `user_id`           INT NOT NULL,
    `preference_key`    VARCHAR(100) NOT NULL,
    `preference_value`  TEXT NULL,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_portal_user_pref` (`user_id`, `preference_key`),
    CONSTRAINT `fk_portal_user_pref_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Handover document templates (discussion #56).
--
-- `blocks` is a JSON array describing which sections appear, in what order, and
-- what their editable text says. It is deliberately a document rather than a set
-- of columns: the shape is a LIST OF BLOCKS, and modelling that relationally
-- would mean a second table and a join to render one page.
--
-- ⚠️ The JSON is validated against a fixed block catalogue on save — see
-- HandoverTemplates::sanitiseBlocks(). Nothing arbitrary is ever stored, so
-- rendering never has to trust it.
CREATE TABLE IF NOT EXISTS `asset_handover_templates` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(120) NOT NULL,
    `blocks`           LONGTEXT NULL,          -- JSON, see above
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- The render path looks up the default template on every document produced.
    KEY `ix_aht_default` (`is_default`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- In-app notifications (discussion #55). One row per thing an analyst is told
-- about. Rows COALESCE while unread: three changes to the same ticket bump
-- event_count on one row rather than making three, which is what stops the bell
-- becoming unusable for anyone carrying a real ticket load.
CREATE TABLE IF NOT EXISTS `notifications` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `event_type`        VARCHAR(64) NOT NULL,     -- 'ticket.assigned', 'ticket.reply_received', …
    `entity_type`       VARCHAR(32) NOT NULL,     -- 'ticket'
    `entity_id`         INT NOT NULL,
    `entity_ref`        VARCHAR(64) NULL,         -- ticket number, for display and the deep link
    `title`             VARCHAR(255) NULL,        -- the ticket subject at the time
    `body`              VARCHAR(500) NULL,        -- 'Sam Cover replied'
    `actor_name`        VARCHAR(100) NULL,        -- who caused it, NULL for system events
    -- GH #365 (5.8.0): what really made the change, so a wrong name can be traced.
    -- Before this the bell kept only actor_name - the signed-in person's - even when a
    -- workflow running inside their request did it. See includes/notification_actor.php.
    `actor_kind`        VARCHAR(16) NULL,         -- analyst / portal_user / workflow / system / api
    `actor_analyst_id`  INT NULL,                 -- the analyst, when a person (or their API key) did it
    `source`            VARCHAR(16) NULL,         -- screen / portal / api / workflow / mail_import / scheduled
    `workflow_id`       INT NULL,                 -- which workflow, when one did it
    `api_key_id`        INT NULL,                 -- which API key, when it came through the REST API
    `reason`            VARCHAR(24) NULL,         -- why THIS person was told: team_member, watcher, ticket_owner... (the bell's "Why you")
    `event_count`       INT NOT NULL DEFAULT 1,   -- >1 once coalesced
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `read_datetime`     DATETIME NULL,            -- NULL = unread; the badge counts these
    PRIMARY KEY (`id`),
    -- The unread index serves the badge, which is polled by every open tab; the
    -- coalesce index is hit on every event written.
    KEY `ix_notif_unread` (`analyst_id`, `read_datetime`, `updated_datetime`),
    KEY `ix_notif_coalesce` (`analyst_id`, `entity_type`, `entity_id`, `read_datetime`),
    CONSTRAINT `fk_notif_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The bell in the SELF-SERVICE PORTAL (discussion #62): the same shape as
-- `notifications`, for portal users rather than analysts. A sibling table, not a
-- column on that one: its analyst_id is NOT NULL with a foreign key to analysts,
-- and one table keyed two ways would let an analyst and a portal user with the
-- same id read each other's bell. NotificationsService serves both.
-- Feature Bingo (System -> Feature Bingo): the cards an administrator has marked
-- "Not for us". The cards themselves are code (includes/feature_bingo/cards/);
-- only this choice is data.
CREATE TABLE IF NOT EXISTS `feature_bingo_dismissed` (
    `card_id`                 VARCHAR(100) NOT NULL,
    `dismissed_by_analyst_id` INT NULL,
    `dismissed_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`card_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portal_notifications` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `user_id`           INT NOT NULL,
    `event_type`        VARCHAR(64) NOT NULL,     -- 'ticket.created' (a team ticket, for a manager)
    `entity_type`       VARCHAR(32) NOT NULL,
    `entity_id`         INT NOT NULL,
    `entity_ref`        VARCHAR(64) NULL,
    `title`             VARCHAR(255) NULL,
    `body`              VARCHAR(500) NULL,
    `actor_name`        VARCHAR(100) NULL,
    `event_count`       INT NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `read_datetime`     DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_pnotif_unread` (`user_id`, `read_datetime`, `updated_datetime`),
    KEY `ix_pnotif_coalesce` (`user_id`, `entity_type`, `entity_id`, `read_datetime`),
    CONSTRAINT `fk_pnotif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `teams` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `display_order`     INT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    -- Team company access (multi-tenant). Team grants are ADDITIVE to an
    -- analyst's own access: an analyst can reach a company if their own grants
    -- OR any team they're in grants it. Unlike analysts (which default to
    -- all-access so N=1 installs stay invisible), a team defaults to granting
    -- NOTHING (0) — else every existing team would silently hand all-company
    -- access to its members on upgrade. When 0, team_tenant_access lists the
    -- specific companies the team grants; when 1, the team grants every company.
    `can_access_all_tenants` TINYINT(1) NOT NULL DEFAULT 0,
    -- Team module access (issue #30). Defaults to 0 (grants no modules) for the same
    -- reason — a team must be explicitly granted modules; team_modules lists them.
    `can_access_all_modules` TINYINT(1) NOT NULL DEFAULT 0,
    -- Default sign-in method for members set to "Follow team" (GH #41).
    -- NULL = not set, 'local' = password, 'provider' = auth_provider_id.
    `auth_method`       VARCHAR(10) NULL,
    `auth_provider_id`  INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analyst_teams` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `team_id`           INT NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_team` (`analyst_id`, `team_id`),
    CONSTRAINT `fk_analyst_teams_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_analyst_teams_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SSO groups -> FreeITSM teams (3.5.0). At every analyst sign-in through the
-- provider, membership of each MAPPED team follows the groups the identity
-- provider sends; teams with no mapping are never touched. The team decides
-- modules, companies and roles as it always has. See includes/sso_claims.php.
CREATE TABLE IF NOT EXISTS `sso_group_teams` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `provider_id`      INT NOT NULL,
    `group_name`       VARCHAR(255) NOT NULL,
    `team_id`          INT NOT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sso_group_teams` (`provider_id`, `group_name`, `team_id`),
    KEY `ix_sso_group_teams_team` (`team_id`),
    CONSTRAINT `fk_sso_group_teams_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sso_group_teams_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every group a provider has sent at sign-in (3.5.0), so the screens can offer
-- them in a dropdown instead of asking anyone to type a group name.
CREATE TABLE IF NOT EXISTS `sso_groups_seen` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `provider_id`         INT NOT NULL,
    `group_name`          VARCHAR(255) NOT NULL,
    `first_seen_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- The name an admin gives the group, shown in the dropdowns instead of the
    -- provider's code (Microsoft Entra sends object IDs). NULL = not named yet.
    `label`               VARCHAR(100) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sso_groups_seen` (`provider_id`, `group_name`),
    CONSTRAINT `fk_sso_groups_seen_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `department_teams` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `department_id`     INT NOT NULL,
    `team_id`           INT NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_department_team` (`department_id`, `team_id`),
    CONSTRAINT `fk_department_teams_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_department_teams_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analyst_modules` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `analyst_id`    INT NOT NULL,
    `module_key`    VARCHAR(50) NOT NULL,
    `access_level`  VARCHAR(10) NOT NULL DEFAULT 'full',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_module` (`analyst_id`, `module_key`),
    CONSTRAINT `fk_analyst_modules_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-team module grants (issue #30) — the team twin of analyst_modules.
CREATE TABLE IF NOT EXISTS `team_modules` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `team_id`       INT NOT NULL,
    `module_key`    VARCHAR(50) NOT NULL,
    `access_level`  VARCHAR(10) NOT NULL DEFAULT 'full',
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_team_module` (`team_id`, `module_key`),
    CONSTRAINT `fk_team_modules_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- RBAC (Layer 2): per-module SETTINGS permissions.
-- Module access (above) decides which modules you can ENTER. These tables decide
-- whether you can also ADMINISTER a module's settings once in. Deny by default;
-- System administrators (analysts.is_admin) bypass the whole layer. Capability
-- keys are '<module>.<action>' and validated against the code registry in
-- includes/rbac.php — the DB never holds a capability the code doesn't know.
-- See docs/design/rbac.md.
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `rbac_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- 3.5.0 (PR #174): set on the ONE role per analyst that the REST API owns
    -- (PATCH /api/v1/analysts/{id}/access). NULL = an ordinary role managed in
    -- System -> Roles. A managed role is read-only on that screen and goes with
    -- its analyst. See includes/services/analysts.php.
    `managed_for_analyst_id` INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rbac_roles_managed_analyst` (`managed_for_analyst_id`),
    CONSTRAINT `fk_rbac_roles_managed_analyst` FOREIGN KEY (`managed_for_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The capabilities a role grants. capability_key is '<module>.<action>'.
CREATE TABLE IF NOT EXISTS `rbac_role_capabilities` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `role_id`           INT NOT NULL,
    `capability_key`    VARCHAR(100) NOT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rrc_role_capability` (`role_id`, `capability_key`),
    CONSTRAINT `fk_rrc_role` FOREIGN KEY (`role_id`) REFERENCES `rbac_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Roles assigned to an analyst.
CREATE TABLE IF NOT EXISTS `rbac_analyst_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `role_id`           INT NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rar_analyst_role` (`analyst_id`, `role_id`),
    CONSTRAINT `fk_rar_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rar_role` FOREIGN KEY (`role_id`) REFERENCES `rbac_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Roles assigned to a team — every member inherits (mirrors team_modules).
CREATE TABLE IF NOT EXISTS `rbac_team_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `team_id`           INT NOT NULL,
    `role_id`           INT NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rtr_team_role` (`team_id`, `role_id`),
    CONSTRAINT `fk_rtr_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rtr_role` FOREIGN KEY (`role_id`) REFERENCES `rbac_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Tickets
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ticket_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `display_order`     INT NULL DEFAULT 0,
    -- Multi-tenancy: NULL = global default type (shared by every company); set =
    -- a type a company added for itself. Existing rows stay NULL, so a
    -- single-company install is unaffected. (Config meaning of tenant_id: NULL =
    -- global default — unlike scoped data tables where NULL means "unrouted".)
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- GH #653: tickets of this type show "Service interruption" on Time and SLA. Off by default.
    `records_service_interruption` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    -- Per-scope name uniqueness (a company may hold a type whose name matches a
    -- global default). Global-name dedup is enforced in the API, since NULL
    -- tenant_id rows aren't de-duped by a unique key.
    UNIQUE KEY `uq_ticket_types_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The type a new ticket gets when nobody chose one (GH #230) - see
-- includes/ticket_type_rules.php. Checked in order, first match wins; a company's
-- own rules (tenant_id set) before the shared ones (NULL). conditions_json holds
-- the criteria: channels, mailboxes, origins, departments, companies, subject
-- words and requester domains; every one given must match.
CREATE TABLE IF NOT EXISTS `ticket_type_rules` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NULL,
    `name`              VARCHAR(100) NOT NULL,
    `ticket_type_id`    INT NOT NULL,
    `conditions_json`   TEXT NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ttr_tenant_order` (`tenant_id`, `display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_origins` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `display_order`     INT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    -- Multi-tenancy: NULL = global default origin; set = a company's own.
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Ticket classification (#1540): categories + resolution codes
-- ----------------------------------------------------------
-- THREE fields, and they answer three different questions:
--
--   category            what the ticket was REPORTED as, set when it is raised
--   closure category    what it TURNED OUT to be, set when it closes
--   resolution code     HOW it ended, which is not the same as what it was
--
-- The first two share this one table and the same tree. Most of the time they
-- match and the analyst just confirms; they earn their keep on the ones where
-- the first guess was wrong ("37 raised as printer problems, 12 were actually
-- the network"). The resolution code is a separate flat list because "Training
-- given" is not a kind of thing, it is a kind of ending.
--
-- 🔑 ONE category per ticket, never many. Every ticket dashboard widget is a
-- COUNT(*) over a single LEFT JOIN, so a many-to-many would count one ticket
-- once per category: the pie would total more than 100% and every "X% of
-- tickets were printing" on the page would be wrong. Cross-cutting labels are
-- what tags are for, and tags must never feed a count-by chart.

CREATE TABLE IF NOT EXISTS `ticket_categories` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    -- Sub-categories. NULL = a root. Depth is capped at 3 in the API, not here:
    -- an unbounded tree is unreportable, and nobody has ever wanted a fourth level.
    -- ⚠️ The ticket stores the LEAF id ONLY — there is deliberately no
    -- `parent_category_id` on `tickets`. Storing both would let them disagree,
    -- which is exactly how `tickets` ended up holding the assignee twice.
    -- Ancestors are DERIVED for roll-up reporting.
    `parent_id`         INT NULL,
    -- Optional link to a ticket type: NULL = offered whatever the type is; set =
    -- only offered when that type is chosen.
    -- 🔑 ONLY MEANINGFUL ON A ROOT (parent_id IS NULL). A child inherits its
    -- root's type, and the API refuses to set this on a child — otherwise a
    -- sub-category could claim a different type from its parent and neither
    -- answer would be wrong.
    `ticket_type_id`    INT NULL,
    -- Whether a requester sees this one in the self-service portal. Analysts see
    -- every active category; customers should see a short list in plain English.
    `is_portal_visible` TINYINT(1) NOT NULL DEFAULT 1,
    -- Retire rather than delete: a category is switched off so five years of
    -- closed tickets keep their label. Deleting is only allowed while unused.
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `display_order`     INT NULL DEFAULT 0,
    -- Multi-tenancy: NULL = a global default category (shared by every company);
    -- set = one a company added for itself. (Config meaning of tenant_id — see
    -- ticket_types.) Existing installs have none of either, so nothing changes.
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    -- Sibling names are unique within a scope. ⚠️ NOT a complete guarantee:
    -- MySQL allows unlimited NULLs in a unique key, so two GLOBAL roots
    -- (tenant_id NULL, parent_id NULL) would both slip through. The API enforces
    -- the real rule — the same split ticket_types already lives with.
    UNIQUE KEY `uq_ticket_categories_scope` (`tenant_id`, `parent_id`, `name`),
    KEY `ix_ticket_categories_parent` (`parent_id`),
    KEY `ix_ticket_categories_type` (`ticket_type_id`),
    -- A parent cannot be deleted while it has children (the API blocks it first
    -- and says so); RESTRICT is what makes that a guarantee rather than a habit.
    CONSTRAINT `fk_ticket_categories_parent` FOREIGN KEY (`parent_id`) REFERENCES `ticket_categories` (`id`),
    -- SET NULL, not CASCADE: deleting a ticket type must not silently destroy
    -- the categories underneath it. They become "offered for every type", which
    -- is visible and fixable; vanishing is neither.
    CONSTRAINT `fk_ticket_categories_type` FOREIGN KEY (`ticket_type_id`) REFERENCES `ticket_types` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ticket_categories_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How a ticket ENDED, not what it was about. Flat on purpose: the moment this
-- grows a hierarchy it has become a second category tree and the two will drift.
CREATE TABLE IF NOT EXISTS `ticket_resolution_codes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `display_order`     INT NULL DEFAULT 0,
    -- Multi-tenancy: NULL = global default; set = a company's own. See ticket_types.
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    -- Same NULL-tenant caveat as ticket_categories: the API enforces global-name dedup.
    UNIQUE KEY `uq_ticket_resolution_codes_scope` (`tenant_id`, `name`),
    CONSTRAINT `fk_ticket_resolution_codes_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seeded, unlike categories. A resolution code list is near enough universal
-- across service desks, whereas a category tree is the one thing every
-- organisation has to own — a pre-seeded taxonomy is just someone else's
-- wrong answer that has to be deleted first.
INSERT IGNORE INTO `ticket_resolution_codes` (`name`, `description`, `display_order`) VALUES
    ('Fixed remotely',      'Resolved without visiting the user',                    10),
    ('Fixed on site',       'Resolved in person',                                    20),
    ('Hardware replaced',   'The faulty item was swapped out',                       30),
    ('Configuration change','Settings changed on a system, device or account',        40),
    ('Training given',      'Nothing was broken — the user was shown how',           50),
    ('Access granted',      'A permission, licence or account was provided',          60),
    ('No fault found',      'Investigated and working as expected',                  70),
    ('Duplicate',           'Already covered by another ticket',                     80),
    ('Withdrawn',           'The requester no longer needs it',                      90),
    ('Referred to supplier','Passed to a third party to resolve',                   100);

-- Watchtower settings. Two tables rather than flags on the status rows, because
-- "show this on my dashboard" is a fact about the DASHBOARD, not about the
-- status — the status's own facts (is_closed, is_default) are used by the SLA
-- engine and everything else, and must not be mixed up with one view's taste.
--
-- analyst_id 0 = the installation's setting. Real analyst ids are reserved for
-- per-person overrides later; storing it now means adding those needs no
-- migration. (0 rather than NULL so the unique key actually de-duplicates.)
CREATE TABLE IF NOT EXISTS `watchtower_items` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `analyst_id`    INT NOT NULL DEFAULT 0,
    -- 'card.tickets', 'tickets.by_status', 'tickets.high_priority', …
    `item_key`      VARCHAR(60) NOT NULL,
    `is_visible`    TINYINT(1) NOT NULL DEFAULT 1,
    -- 0 = follow the built-in default. Distinguishes "not configured" from
    -- "configured to nothing", which a bare list of members cannot express —
    -- and getting that wrong would make an empty selection silently mean "all".
    `is_customised` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_watchtower_items` (`analyst_id`, `item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which statuses / priorities feed one Watchtower item. Rows, not a flag on the
-- status, so an item can hold a SET (the "high priority tickets" line is one
-- number over several priorities) and so each member can carry its own severity
-- later without a schema change.
CREATE TABLE IF NOT EXISTS `watchtower_item_members` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `analyst_id`  INT NOT NULL DEFAULT 0,
    `item_key`    VARCHAR(60) NOT NULL,
    -- 'ticket_status' | 'ticket_priority' | 'task_status' | 'mc_status'.
    -- Deliberately no foreign key: the target table varies by row, so no FK
    -- could cover it. Reads join the real table, which drops members whose
    -- status has since been deleted rather than counting a ghost.
    `entity_type` VARCHAR(30) NOT NULL,
    `entity_id`   INT NOT NULL,
    -- Reserved: 'red' / 'amber' per member, for when one line becomes several.
    `severity`    VARCHAR(10) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_watchtower_members` (`analyst_id`, `item_key`, `entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_prefixes` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `prefix`        VARCHAR(3) NOT NULL,
    `description`   VARCHAR(100) NULL,
    `department_id` INT NULL,
    `is_default`    TINYINT(1) NULL DEFAULT 0,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_prefixes_prefix` (`prefix`),
    CONSTRAINT `fk_prefixes_departments` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id`              INT NOT NULL AUTO_INCREMENT,
    -- NULL because a directory (LDAP) user may genuinely have no mailbox —
    -- warehouse and shop-floor staff are never given one (GitHub #47). The
    -- UNIQUE index below still applies: MySQL permits many NULLs in a unique
    -- index, so any number of mailbox-less people coexist while real addresses
    -- stay unique.
    --
    -- ⚠️ An absent address MUST be stored as NULL, never ''. The analyst table
    -- gets away with '' because analysts.email is not unique; here the second
    -- empty string would collide.
    `email`           VARCHAR(255) NULL,
    -- What a directory user types to sign in when they have no email address.
    -- NULL for every local/registered account.
    `username`        VARCHAR(50) NULL,
    `display_name`    VARCHAR(255) NULL,
    `preferred_name`  VARCHAR(100) NULL,
    `password_hash`   VARCHAR(255) NULL,
    `totp_secret`     VARCHAR(500) NULL,
    `totp_enabled`    TINYINT(1) NOT NULL DEFAULT 0,
    -- The portal twin of the analyst MFA throttle: the portal offers the same
    -- second factor, so it had the same session-scoped counter and the same hole.
    -- See includes/mfa_throttle.php.
    `mfa_failed_count` INT NOT NULL DEFAULT 0,
    `mfa_locked_until` DATETIME NULL,
    `auth_provider_id` INT NULL,
    -- The portal user's chosen colour palette ('default' | 'dark'), matching the
    -- ids in Theme::THEMES. NULL = follow the install default. Analysts keep
    -- theirs in `user_preferences` (keyed by analyst_id), which portal users
    -- can't use — hence a column here rather than a row there.
    `theme_preference` VARCHAR(32) NULL,
    -- The company this requester belongs to. NULL = unknown, and a ticket they
    -- raise lands in triage for an analyst to route — the same meaning NULL has
    -- on `tickets`. Set explicitly (admin, or pre-filled from the email domain
    -- at registration); deliberately NOT re-derived at ticket time, so editing
    -- a company's domains never silently re-files an existing person.
    `tenant_id`       INT NULL,
    `cost_centre_id`  INT NULL,   -- GH #160: the cost centre this person is charged to (fk added by db_verify)
    `location_id`     INT NULL,   -- GH #311: System -> Locations, the record's company's or a shared one (fk added by db_verify)
    -- 5.12.0: NULL = nothing held; pending = waiting for an administrator; declined;
    -- approved = an administrator let them in (includes/portal_registration.php)
    `portal_approval` VARCHAR(16) NULL,
    `created_at`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,

    -- ---------------------------------------------------------------------
    -- The person, as opposed to the login (directory sync slice 1).
    --
    -- Everything above this line describes how somebody authenticates. These
    -- describe who they are, which is what an asset register, an approval chain
    -- and a service desk actually need. They are filled in by hand today and by
    -- a directory sync later, so none of them is required.
    -- ---------------------------------------------------------------------

    -- Has this person left? NEVER delete somebody who has: assets, tickets and
    -- handover documents all hang off users.id, and deleting the row takes the
    -- history of who had what with it. Defaults to 1 so every existing row —
    -- and every future self-registration — is active without a migration step.
    `is_active`       TINYINT(1) NOT NULL DEFAULT 1,
    -- When they were deactivated, so "who left this month, and what are they
    -- still holding" is answerable. NULL while active.
    `deactivated_datetime` DATETIME NULL,

    `job_title`       VARCHAR(150) NULL,
    `department`      VARCHAR(150) NULL,
    -- Where they sit. Worth more than it looks: the ticket asset-picker searches
    -- on an asset's location, and almost nobody fills that in by hand. A
    -- directory usually knows (physicalDeliveryOfficeName) and never forgets.
    `office`          VARCHAR(150) NULL,
    `phone`           VARCHAR(50) NULL,
    `mobile`          VARCHAR(50) NULL,
    -- Payroll/HR number. The join key when somebody reconciles against a system
    -- that has never heard of an email address.
    `employee_id`     VARCHAR(64) NULL,
    -- Self-referencing: this person's manager, as another row in this table.
    -- Wanted before sync existed — catalogue-request approvals need a chain to
    -- route along, and a directory hands you the org chart for free.
    `manager_id`      INT NULL,
    -- GH #160 C2: "I am away until" (the portal's Approvals page). A cost centre's
    -- deputy may decide while the owner is away, when Forms -> Settings says the
    -- deputy is only cover. NULL = here.
    `approvals_away_until` DATE NULL,
    -- Discussion #330 / GH #572: "Never appear in portal lookups" (People questions on the portal).
    `portal_lookup_hidden` TINYINT(1) NOT NULL DEFAULT 0,

    -- What the DIRECTORY calls them, which is not the same fact as what they
    -- type into the portal. sAMAccountName is unique only within one directory,
    -- while `username` above is unique across the whole install — so two
    -- companies can each legitimately have a `smithj`. Keeping them apart means
    -- sync stores the real directory name faithfully and never has to mangle it;
    -- `username` is only populated for people who actually sign in, which most
    -- mailbox-less asset holders never do.
    `directory_username` VARCHAR(255) NULL,
    -- Is this record maintained by a directory? Deliberately explicit rather
    -- than inferred from auth_provider_id: an account can be pinned to a
    -- provider for SIGN-IN without being owned by a sync, and the difference
    -- decides whether a field is editable in the UI.
    `is_managed`      TINYINT(1) NOT NULL DEFAULT 0,
    -- Last time a sync actually saw this person in the source. The basis for
    -- "missing for N runs" — a single absence is noise, three is a fact.
    `last_seen_in_source` DATETIME NULL,
    -- How many CONSECUTIVE sync runs have failed to find this person. Missing
    -- once is noise -- a slow directory, a filter being edited, a replica that
    -- had not caught up. Missing repeatedly is a fact. Nobody is deactivated
    -- until this passes the provider's threshold, and any sighting resets it.
    `sync_missed_count` INT NOT NULL DEFAULT 0,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    -- Same rationale as the email index: UNIQUE so two directory users can't
    -- share a sign-in name, nullable so the many local accounts that have no
    -- username don't fight over a single NULL.
    UNIQUE KEY `uq_users_username` (`username`),
    -- Per PROVIDER, not global — that is the whole point of the column. Two
    -- directories may each contain a `smithj`; the same directory may not.
    UNIQUE KEY `uq_users_dir_username` (`auth_provider_id`, `directory_username`),
    KEY `idx_users_tenant` (`tenant_id`),
    KEY `idx_users_cost_centre` (`cost_centre_id`),
    KEY `idx_users_location` (`location_id`),
    KEY `idx_users_manager` (`manager_id`),
    KEY `idx_users_active` (`is_active`),
    KEY `idx_users_department` (`department`),
    -- SET NULL, not CASCADE: deleting a manager must never delete their reports.
    CONSTRAINT `fk_users_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Links a self-service requester to their identity at a given provider (the IdP
-- `sub` claim). Mirrors analyst_sso_identities, one layer down for the portal.
CREATE TABLE IF NOT EXISTS `user_sso_identities` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `user_id`             INT NOT NULL,
    `provider_id`         INT NOT NULL,
    `subject`             VARCHAR(255) NOT NULL,
    `email`               VARCHAR(255) NULL,
    `linked_datetime`     DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login_datetime` DATETIME NULL,
    -- WHERE the record lives in the source, as opposed to what the source calls
    -- them (`subject`): an LDAP distinguished name, or the URL of a CardDAV
    -- .vcf. Required for CardDAV write-back, which would otherwise have to
    -- re-fetch a whole address book to locate one contact's card.
    `source_ref`          VARCHAR(1000) NULL,
    -- The source's version marker for that record (a CardDAV ETag). Sent back as
    -- If-Match on a write so the server refuses rather than overwrites when the
    -- card has changed since we read it. NULL for LDAP and OIDC.
    `source_etag`         VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_sso_provider_subject` (`provider_id`, `subject`),
    UNIQUE KEY `uq_user_sso_provider_user` (`provider_id`, `user_id`),
    KEY `idx_user_sso_source_ref` (`provider_id`, `source_ref`(64)),
    CONSTRAINT `fk_user_sso_identity_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_sso_identity_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending self-service registrations awaiting email confirmation. A row holds
-- the *pending* password hash; the users row's password is only set once the
-- emailed token is confirmed, so registering an email you don't control can
-- never take over an existing passwordless account. Token stored as a SHA-256
-- hash (the raw token only ever lives in the email link).
CREATE TABLE IF NOT EXISTS `user_verification_tokens` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email`         VARCHAR(255) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `display_name`  VARCHAR(255) NULL,
    `token_hash`    CHAR(64) NOT NULL,
    `expires_at`    DATETIME NOT NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_uvt_token` (`token_hash`),
    KEY `ix_uvt_email` (`email`),
    KEY `ix_uvt_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #308: a person's OTHER email addresses - mail from one belongs to them (a ticket raised
-- from a private address shows in their portal). Never used to sign in. One owner per address:
-- unique here, and never another person's users.email (includes/user_emails.php checks it).
CREATE TABLE IF NOT EXISTS `user_email_addresses` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `user_id`             INT NOT NULL,
    `email`               VARCHAR(255) NOT NULL,       -- lower case
    `added_via`           VARCHAR(20) NOT NULL DEFAULT 'analyst',   -- analyst | portal | merge | requester
    `added_by_analyst_id` INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_email_addresses_email` (`email`),
    KEY `idx_user_email_addresses_user` (`user_id`),
    CONSTRAINT `fk_uea_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_uea_analyst` FOREIGN KEY (`added_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #308: an address a person added in the portal, waiting for the confirmation link
-- emailed to it (24 hours, single use, stored hashed). Not unique by address: a claim
-- proves nothing until confirmed, so it must never block or reveal anything.
CREATE TABLE IF NOT EXISTS `user_email_claims` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `user_id`          INT NOT NULL,
    `email`            VARCHAR(255) NOT NULL,
    `token_hash`       CHAR(64) NOT NULL,
    `expires_at`       DATETIME NOT NULL,
    `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_email_claims_token` (`token_hash`),
    KEY `idx_user_email_claims_user` (`user_id`),
    CONSTRAINT `fk_uec_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #308: a person's history - addresses linked and removed, people merged into them,
-- a directory taking an address back. analyst_id NULL = the person in the portal, or the system.
CREATE TABLE IF NOT EXISTS `user_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `user_id`          INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_audit_user` (`user_id`, `created_datetime`),
    CONSTRAINT `fk_user_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_audit_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom fields on companies and people (GH #279, 5.4.0) - includes/services/record_fields.php,
-- on the shared TypedFields engine (includes/typed_fields.php) as ticket fields are.
-- Company fields are one list for the whole install; people fields are shared
-- (tenant_id NULL) or a company's own. Designed in System -> Custom fields.
-- ⚠️ SOFT delete on the definitions: values point at them.
CREATE TABLE IF NOT EXISTS `company_fields` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `field_key`        VARCHAR(100) NOT NULL,   -- stable, used by the REST API; never changes
    `label`            VARCHAR(150) NOT NULL,
    `field_type`       VARCHAR(20) NOT NULL,    -- TypedFields type except 'ref'; locked once answered
    `config`           LONGTEXT NULL,
    `help_text`        VARCHAR(500) NULL,
    `is_required`      TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `is_deleted`       TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_company_fields_key` (`field_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `company_field_options` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `field_id`      INT NOT NULL,
    `option_value`  VARCHAR(255) NOT NULL,
    `display_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_company_field_options_field` (`field_id`),
    CONSTRAINT `fk_company_field_options_field` FOREIGN KEY (`field_id`) REFERENCES `company_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `company_field_values` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `tenant_id`     INT NOT NULL,
    `field_id`      INT NOT NULL,
    `seq`           INT NOT NULL DEFAULT 0,
    `value_text`    TEXT NULL,
    `value_number`  DECIMAL(20,4) NULL,
    `value_date`    DATETIME NULL,
    `value_boolean` TINYINT(1) NULL,
    `value_ref_id`  INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_company_field_value` (`tenant_id`, `field_id`, `seq`),
    KEY `ix_cfv_field_text` (`field_id`, `value_text`(64)),
    CONSTRAINT `fk_cfv_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cfv_field` FOREIGN KEY (`field_id`) REFERENCES `company_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A company's history: its custom field changes (GH #279). People's go to user_audit.
CREATE TABLE IF NOT EXISTS `company_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `source`           VARCHAR(20) NOT NULL DEFAULT 'app',   -- app | api
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_company_audit_tenant` (`tenant_id`, `created_datetime`),
    CONSTRAINT `fk_company_audit_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `person_fields` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `field_key`        VARCHAR(100) NOT NULL,
    `label`            VARCHAR(150) NOT NULL,
    `field_type`       VARCHAR(20) NOT NULL,
    `config`           LONGTEXT NULL,
    `help_text`        VARCHAR(500) NULL,
    `is_required`      TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `tenant_id`        INT NULL,                -- NULL = every company's; set = that company's own
    `is_deleted`       TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_person_fields_tenant_key` (`tenant_id`, `field_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `person_field_options` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `field_id`      INT NOT NULL,
    `option_value`  VARCHAR(255) NOT NULL,
    `display_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_person_field_options_field` (`field_id`),
    CONSTRAINT `fk_person_field_options_field` FOREIGN KEY (`field_id`) REFERENCES `person_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `person_field_values` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `user_id`       INT NOT NULL,
    `field_id`      INT NOT NULL,
    `seq`           INT NOT NULL DEFAULT 0,
    `value_text`    TEXT NULL,
    `value_number`  DECIMAL(20,4) NULL,
    `value_date`    DATETIME NULL,
    `value_boolean` TINYINT(1) NULL,
    `value_ref_id`  INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_person_field_value` (`user_id`, `field_id`, `seq`),
    KEY `ix_pfv_field_text` (`field_id`, `value_text`(64)),
    CONSTRAINT `fk_pfv_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pfv_field` FOREIGN KEY (`field_id`) REFERENCES `person_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Password reset for SELF-SERVICE PORTAL users (GH #134).
--
-- Deliberately a SEPARATE table from `password_reset_tokens`, which is the
-- analyst one and is hard-wired to `analyst_id`. Widening that table would have
-- meant a nullable `analyst_id` and an "exactly one of two columns" rule that
-- nothing enforces - in the one part of the product where a mistake hands out
-- somebody else's account. Two tables cannot confuse a portal user with an
-- analyst, so they do not.
CREATE TABLE IF NOT EXISTS `user_password_reset_tokens` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`    INT NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used`       TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- NOT a performance index: it is what stops the same token existing twice.
    -- (This note used to sit in includes/db_verify_indexes.php, which is
    -- GENERATED from this file — so it was deleted the first time anybody
    -- regenerated it. Index rationale belongs here, where it survives.)
    UNIQUE KEY `uq_uprt_token` (`token_hash`),
    KEY `ix_uprt_user` (`user_id`),
    KEY `ix_uprt_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- users.auth_provider_id => the IdP a requester is assigned to (NULL = local
-- password). Added after auth_providers is defined.
ALTER TABLE `users`
    ADD CONSTRAINT `fk_users_auth_provider` FOREIGN KEY (`auth_provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS `ticket_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `is_closed`         TINYINT(1) NOT NULL DEFAULT 0,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `pauses_sla`        TINYINT(1) NOT NULL DEFAULT 0,
    -- GH #562: a ticket entering this status is snoozed. 'none' (default) | 'until_reply'.
    -- snooze_max_days: wake after this many days at most (NULL = only when the requester
    -- replies). wake_status_id: the status it moves to when the requester replies (NULL = leave it).
    `snooze_mode`       VARCHAR(20) NOT NULL DEFAULT 'none',
    `snooze_max_days`   INT NULL,
    `wake_status_id`    INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_statuses_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed defaults: On Hold and Awaiting Response pause the SLA clock by default.
INSERT IGNORE INTO `ticket_statuses` (`name`, `is_closed`, `colour`, `is_default`, `display_order`, `pauses_sla`) VALUES
    ('Open',              0, '#2563eb', 1, 10, 0),
    ('In Progress',       0, '#9333ea', 0, 20, 0),
    ('On Hold',           0, '#f59e0b', 0, 30, 1),
    ('Awaiting Response', 0, '#0891b2', 0, 40, 1),
    ('Closed',            1, '#6b7280', 0, 50, 0);

CREATE TABLE IF NOT EXISTS `ticket_priorities` (
    `id`                      INT NOT NULL AUTO_INCREMENT,
    `name`                    VARCHAR(50) NOT NULL,
    `colour`                  VARCHAR(20) NULL,
    `is_default`              TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`           INT NOT NULL DEFAULT 0,
    `is_active`               TINYINT(1) NOT NULL DEFAULT 1,
    `sla_response_minutes`    INT NULL,
    `sla_resolution_minutes`  INT NULL,
    `sla_calendar_id`         INT NULL,
    `tenant_id`               INT NULL,
    `created_datetime`        DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_priorities_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ticket_priorities` (`id`, `name`, `colour`, `is_default`, `display_order`) VALUES
    (1, 'Low',      '#16a34a', 0, 10),
    (2, 'Normal',   '#2563eb', 1, 20),
    (3, 'High',     '#f59e0b', 0, 30),
    (4, 'Critical', '#dc2626', 0, 40),
    (5, 'Urgent',   '#b91c1c', 0, 50);

-- ----------------------------------------------------------
-- SLA (Service Level Agreements) — see docs/sla.md for design
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `sla_calendars` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `timezone`          VARCHAR(50) NOT NULL DEFAULT 'Europe/London',
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sla_calendars_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weekly working-hours pattern for a calendar. One row per (calendar, weekday).
-- weekday: 1=Mon, 2=Tue, ..., 7=Sun (ISO 8601). Absence of a row = closed.
CREATE TABLE IF NOT EXISTS `sla_calendar_hours` (
    `id`           INT NOT NULL AUTO_INCREMENT,
    `calendar_id`  INT NOT NULL,
    `weekday`      TINYINT NOT NULL,
    `start_time`   TIME NOT NULL,
    `end_time`     TIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sla_calendar_hours` (`calendar_id`, `weekday`),
    CONSTRAINT `fk_sla_hours_calendar` FOREIGN KEY (`calendar_id`) REFERENCES `sla_calendars` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-calendar holiday list. Dates that override the weekly working pattern.
CREATE TABLE IF NOT EXISTS `sla_calendar_holidays` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `calendar_id`   INT NOT NULL,
    `holiday_date`  DATE NOT NULL,
    `name`          VARCHAR(100) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sla_holidays` (`calendar_id`, `holiday_date`),
    CONSTRAINT `fk_sla_holidays_calendar` FOREIGN KEY (`calendar_id`) REFERENCES `sla_calendars` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed a default Mon-Fri 09:00-17:00 calendar in Europe/London. db_verify.php
-- handles seeding for existing installs.
INSERT IGNORE INTO `sla_calendars` (`id`, `name`, `timezone`, `is_default`) VALUES
    (1, 'Default Business Hours', 'Europe/London', 1);

INSERT IGNORE INTO `sla_calendar_hours` (`calendar_id`, `weekday`, `start_time`, `end_time`) VALUES
    (1, 1, '09:00:00', '17:00:00'),
    (1, 2, '09:00:00', '17:00:00'),
    (1, 3, '09:00:00', '17:00:00'),
    (1, 4, '09:00:00', '17:00:00'),
    (1, 5, '09:00:00', '17:00:00');

-- SLA breach notification rules. department_id NULL = default rule applied when
-- no per-department rule matches for the same (trigger_type, target_type).
-- trigger_type 'warning' = approaching breach (>= sla_warning_threshold_percent),
-- 'breach' = target exceeded. target_type 'both' applies to response and resolution.
CREATE TABLE IF NOT EXISTS `sla_notification_rules` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `department_id`            INT NULL,
    `trigger_type`             ENUM('warning','breach') NOT NULL,
    `target_type`              ENUM('response','resolution','both') NOT NULL DEFAULT 'both',
    `notify_assignee`          TINYINT(1) NOT NULL DEFAULT 0,
    `notify_department_teams`  TINYINT(1) NOT NULL DEFAULT 0,
    `notify_analyst_id`        INT NULL,
    `notify_emails`            TEXT NULL,
    `is_active`                TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_sla_notif_rule_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sla_notif_rule_analyst` FOREIGN KEY (`notify_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dedup log so the cron worker doesn't re-send the same notification on every tick.
-- One row per (ticket, target, trigger) — once a warning fires for a ticket's
-- response SLA, the next warning for that ticket+target won't fire.
CREATE TABLE IF NOT EXISTS `sla_notifications_sent` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `ticket_id`      INT NOT NULL,
    `target_type`    ENUM('response','resolution') NOT NULL,
    `trigger_type`   ENUM('warning','breach') NOT NULL,
    `sent_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `recipients`     TEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sla_notif_sent` (`ticket_id`, `target_type`, `trigger_type`),
    CONSTRAINT `fk_sla_notif_sent_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SLA breach-check cron audit log. One row per invocation (CLI or HTTP),
-- including rejected ones (rate-limited / auth-failed) so the rate-limit
-- check and the security audit both have the same source of truth.
-- Pruned by the cron worker itself based on sla_cron_log_retention_days.
CREATE TABLE IF NOT EXISTS `sla_cron_runs` (
    `id`              INT NOT NULL AUTO_INCREMENT,
    `started_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ended_at`        DATETIME NULL,
    `duration_ms`     INT NULL,
    `invocation`      ENUM('cli','http') NOT NULL,
    `client_ip`       VARCHAR(45) NULL,
    `outcome`         ENUM('ok','auth_failed','rate_limited','error','config_missing') NOT NULL,
    `sent_count`      INT NULL DEFAULT 0,
    `skipped_count`   INT NULL DEFAULT 0,
    `error_count`     INT NULL DEFAULT 0,
    `notes`           TEXT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_sla_cron_started` (`started_at`),
    KEY `idx_sla_cron_ip_started` (`client_ip`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Background job health (#182). One row per run of ANY background job, written by
-- includes/job_runs.php and read by includes/job_health.php. trigger_kind says who
-- started it: cron (command line), web (its token address), page (run in passing by
-- a page load) or manual (Run now) - only cron and web prove the SCHEDULE is alive.
-- outcome: running | ok | partial | failed | skipped. Skipped runs did no work and
-- are never read when deciding whether a job is failing. Kept 13 months by default
-- (job_runs_retention_months) so #181's evidence report can read them; skipped, 30 days.
CREATE TABLE IF NOT EXISTS `job_runs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `job_key`           VARCHAR(40) NOT NULL,
    `trigger_kind`      VARCHAR(10) NOT NULL,
    `outcome`           VARCHAR(10) NOT NULL DEFAULT 'running',
    `started_datetime`  DATETIME NOT NULL,
    `finished_datetime` DATETIME NULL,
    `duration_ms`       INT NULL,
    `counts_json`       TEXT NULL,
    `summary`           VARCHAR(500) NULL,
    `analyst_id`        INT NULL,                -- who pressed Run now, or whose page load ran it
    PRIMARY KEY (`id`),
    KEY `idx_job_runs_job` (`job_key`, `outcome`, `started_datetime`),
    KEY `idx_job_runs_started` (`started_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #557: verbose import logs (Reporting -> Logs -> Imports), written only while
-- "Log every import in detail" is on (system_settings import_log_verbose = '1').
-- One row per upload to an import (Preview or Import), and its lines: the file, where
-- it was on the server, the workbook, the columns, every row, and the end. Kept for
-- import_log_keep_days (default 30). See includes/import_log.php.
CREATE TABLE IF NOT EXISTS `import_logs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `kind`              VARCHAR(30) NOT NULL,                     -- cost_centres | accounts
    `mode`              VARCHAR(10) NOT NULL,                     -- preview | import
    `outcome`           VARCHAR(10) NOT NULL,                     -- ok | refused | failed
    `tenant_id`         INT NULL,
    `analyst_id`        INT NULL,
    `started_datetime`  DATETIME NOT NULL,
    `finished_datetime` DATETIME NULL,
    `duration_ms`       INT NULL,
    `file_name`         VARCHAR(255) NULL,
    `file_type`         VARCHAR(100) NULL,                        -- as the browser said
    `file_size`         BIGINT NULL,
    `file_modified`     DATETIME NULL,                            -- last saved on their computer (UTC)
    `file_sha256`       CHAR(64) NULL,
    `row_count`         INT NULL,                                 -- rows under the headings
    `counts_json`       TEXT NULL,
    `summary`           VARCHAR(500) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_import_logs_started` (`started_datetime`),
    KEY `idx_import_logs_kind` (`kind`, `started_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `import_log_lines` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `log_id`      INT NOT NULL,
    `seq`         INT NOT NULL,
    `step`        VARCHAR(12) NOT NULL,                           -- file | server | workbook | columns | row | end
    `outcome`     VARCHAR(12) NOT NULL,                           -- info | ok | warn | error | create | update | unchanged | deactivate | refused | skipped
    `line_no`     INT NULL,                                       -- the spreadsheet line
    `message`     VARCHAR(1000) NOT NULL,
    `detail_json` TEXT NULL,
    `at_ms`       INT NULL,                                       -- milliseconds from the start
    PRIMARY KEY (`id`),
    KEY `idx_import_log_lines_log` (`log_id`, `seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per source a run worked through (a tracker connection, a directory, a
-- server, a part of a job), so one failing source makes the run PARTIAL and is
-- named. A source is failing until a later run processes THAT source successfully.
CREATE TABLE IF NOT EXISTS `job_run_sources` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `run_id`           INT NOT NULL,
    `job_key`          VARCHAR(40) NOT NULL,
    `source_key`       VARCHAR(80) NOT NULL,
    `source_label`     VARCHAR(190) NULL,
    `ok`               TINYINT(1) NOT NULL DEFAULT 1,
    `message`          VARCHAR(500) NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_job_run_sources_run` (`run_id`),
    KEY `idx_job_run_sources_src` (`job_key`, `source_key`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The built-in scheduler (#233): when cron/run.php should next start each job.
-- One row per key of jobRegistry(), added by run.php itself the first time it sees
-- a job, so a job new in a release runs with no change on the server.
-- mode: interval (every interval_minutes) | daily (at at_time, HH:MM in the install's
-- timezone) | off. next_due_at is UTC. A job is claimed by ONE atomic UPDATE that
-- moves next_due_at on - never a SELECT then an UPDATE - so two dispatchers started
-- in the same minute cannot both start it.
CREATE TABLE IF NOT EXISTS `job_schedules` (
    `job_key`          VARCHAR(40) NOT NULL,
    `mode`             VARCHAR(10) NOT NULL DEFAULT 'interval',
    `interval_minutes` INT NULL,
    `at_time`          CHAR(5) NULL,
    `next_due_at`      DATETIME NULL,
    `last_claimed_at`  DATETIME NULL,
    `updated_by`       INT NULL,                -- the analyst who last changed the schedule
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`job_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Ticket numbering (GH discussion #71).
--
-- The format an install issues is configurable, so two things have to be true
-- forever: a number must never be issued twice, and a number that has EVER been
-- issued must keep resolving to its ticket.
-- ============================================================================

-- One row per sequence. Which sequences exist depends on the settings: one
-- globally, or one per ticket type, or per company, and optionally a fresh one
-- each year or month.
--
-- 🔑 The reset period is part of the KEY rather than a stored date. A yearly
-- reset is simply a different counter each year, so nothing has to notice
-- midnight on 31 December and no job has to zero anything.
--
-- ⚠️ No AUTO_INCREMENT id, deliberately: `counter_key` is the primary key so
-- the INSERT … ON DUPLICATE KEY UPDATE … LAST_INSERT_ID(next_value + 1) trick
-- reads and increments in ONE statement. A SELECT followed by an UPDATE would
-- race, and the collision would only show up under load.
CREATE TABLE IF NOT EXISTS `ticket_number_counters` (
    `counter_key`       VARCHAR(64) NOT NULL,
    `next_value`        BIGINT NOT NULL DEFAULT 1,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`counter_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every number a ticket has ever had, other than its current one.
--
-- 🔴 THIS IS WHAT MAKES RENUMBERING SAFE, and it is not optional. Every
-- notification FreeITSM has ever sent carries [SDREF:<number>] in its subject,
-- and those emails sit in customers' inboxes forever. Renumber a ticket without
-- this and a reply to any older email matches nothing: it silently becomes a
-- new ticket. No error, no warning, across the whole estate at once.
--
-- Exactly the same principle the ticket MERGE code already relies on — an old
-- identifier keeps working because the emails quoting it do.
--
-- ⚠️ A retired number is also never handed to a DIFFERENT ticket: the uniqueness
-- check reads this table as well as `tickets`. Reusing one would route somebody's
-- reply onto a stranger's ticket, which is worse than not matching at all.
CREATE TABLE IF NOT EXISTS `ticket_number_history` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `ticket_id`         INT NOT NULL,
    `ticket_number`     VARCHAR(50) NOT NULL,
    -- Why it changed: 'renumber' today; a future migration tool can say its own.
    `reason`            VARCHAR(30) NOT NULL DEFAULT 'renumber',
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- The lookup that runs on every inbound email, and the guarantee that one
    -- retired number cannot be recorded twice.
    UNIQUE KEY `uq_tnh_number` (`ticket_number`),
    KEY `ix_tnh_ticket` (`ticket_id`)
    -- fk_tnh_ticket (ticket_id -> tickets.id, CASCADE) is added in db_verify.php:
    -- the `tickets` table is defined LATER in this file, so the FK cannot be
    -- inline here. Same reason as fk_assets_supplier.
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tickets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NULL,
    `ticket_number`         VARCHAR(50) NOT NULL,
    `subject`               VARCHAR(500) NOT NULL,
    `status_id`             INT NULL,
    `priority_id`           INT NULL,
    `department_id`         INT NULL,
    `ticket_type_id`        INT NULL,
    -- Ticket classification (#1540). Three different questions, three columns:
    --   category_id            what it was REPORTED as, set when the ticket is raised
    --   closure_category_id    what it TURNED OUT to be, set when it closes
    --   resolution_code_id     HOW it ended ("Training given" is not a kind of thing)
    -- Report on the first to see what users think is wrong, the second to see what
    -- actually is. All three are NULL on every existing ticket and NOTHING is
    -- backfilled — NULL means "never categorised", which readers show as
    -- "Not categorised" rather than guessing.
    -- ⚠️ closure_category_id points at the SAME tree as category_id, and is
    -- pre-filled from it at close so the analyst confirms rather than re-picks.
    -- 🔑 Each is the LEAF category id ONLY. The parent is DERIVED, never stored.
    `category_id`           INT NULL,
    `closure_category_id`   INT NULL,
    `resolution_code_id`    INT NULL,
    -- Which TEAM owns this ticket (#1566). NULL = none, which is every existing
    -- ticket and every install that does not use teams.
    --
    -- 🔑 A DIFFERENT FACT FROM `assigned_analyst_id`, and that is the only thing
    -- that makes a third assignment-ish column safe here:
    --
    --     assigned_team_id     WHICH QUEUE owns it   (Infrastructure)
    --     assigned_analyst_id  WHO is doing it       (Dave)
    --     owner_id             whose CALENDAR the scheduled work appears in
    --
    -- ⚠️ `tickets` already stores the assignee twice — assigned_analyst_id and
    -- owner_id — and on a real installation 93 of 110 rows disagree with
    -- themselves. That happened because those two mean the SAME thing, so
    -- nothing kept them honest. This one survives only while it keeps meaning
    -- something the others do not.
    --
    -- The rules, enforced in includes/services/tickets.php:
    --   * setting an analyst NEVER sets or clears the team, and vice versa —
    --     no side-effect writes, which is exactly how owner_id drifted;
    --   * clearing the analyst LEAVES the team, so a ticket falls back into the
    --     queue rather than into the void when somebody goes on holiday.
    --
    -- 🔴 ROUTING, NOT PERMISSION. This must never affect who can SEE a ticket —
    -- that stays with department_teams. Escalating a ticket must not hide it
    -- from somebody who could read it a moment earlier.
    `assigned_team_id`      INT NULL,
    `assigned_analyst_id`   INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_datetime`       DATETIME NULL,
    `origin_id`             INT NULL,
    `first_time_fix`        TINYINT(1) NULL,
    `it_training_provided`  TINYINT(1) NULL,
    `user_id`               INT NULL,
    `owner_id`              INT NULL,
    `work_start_datetime`   DATETIME NULL,
    -- When the scheduled work is expected to finish. NULL on rows scheduled before
    -- this existed, and on those a reader applies the one-hour default rather than
    -- treating the row as broken — nothing is backfilled.
    -- ⚠️ The UI asks for a DURATION, never an end time: an end that precedes its
    -- start is then not expressible, so there is no such error to validate or
    -- report. This column is the computed result, stored so consumers (the
    -- calendar, and Outlook via Graph) read two datetimes and do not care how it
    -- was entered. Mirrors `changes`, which has carried both since it shipped.
    `work_end_datetime`     DATETIME NULL,
    -- "Sometime on Tuesday" rather than a slot. Same convention as
    -- calendar_events.all_day: the DATE part is what matters, and a consumer that
    -- ignores this flag still sees a sane 00:00–23:59 block.
    `work_all_day`          TINYINT(1) NOT NULL DEFAULT 0,
    `deleted_datetime`      DATETIME NULL,
    `deleted_by`            INT NULL,
    -- Messaging channels (WhatsApp etc.): when the customer last messaged in. Drives
    -- the provider 24h service window — outside it, only template replies are allowed.
    `last_inbound_at`       DATETIME NULL,
    -- Set when this ticket has been merged AWAY into another. NULL = live.
    -- The banner, search redirect and inbound-email redirect key off this column,
    -- never off a status name (statuses are user-configurable).
    `merged_into_id`        INT NULL,
    -- Snooze (#933). "Asleep" is `snoozed_until > UTC_TIMESTAMP()` and nothing else,
    -- so a ticket returns to the queue on time with no cron involved; a past value
    -- just means it has already woken.
    `snoozed_until`         DATETIME NULL,
    `snoozed_at`            DATETIME NULL,
    -- GH #504: when the ticket entered its current status (NULL = since it was created,
    -- or before this column: its last Status audit row). Read by includes/ticket_waiting.php.
    `status_changed_datetime` DATETIME NULL,
    `snoozed_by`            INT NULL,
    `snooze_reason`         VARCHAR(255) NULL,
    -- 'normal' or 'confidential' (discussion #62); see includes/ticket_sensitivity.php.
    `sensitivity`           VARCHAR(20) NOT NULL DEFAULT 'normal',
    `is_workspace`          TINYINT NOT NULL DEFAULT 0,
    -- The company the reading pane's "requester looks like another company"
    -- warning suggested when an analyst pressed Dismiss (GH #228). Shown again
    -- only if it would suggest a DIFFERENT company. No FK: a deleted company
    -- just means the warning can never match it again.
    `company_warning_dismissed_tenant_id` INT NULL,
    `location_id`           INT NULL,   -- GH #311: System -> Locations, the record's company's or a shared one (fk added by db_verify)
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tickets_number` (`ticket_number`),
    KEY `ix_tickets_merged_into_id` (`merged_into_id`),
    KEY `ix_tickets_location` (`location_id`),
    KEY `ix_tickets_snoozed_until` (`snoozed_until`),
    KEY `ix_tickets_status_id` (`status_id`),
    KEY `ix_tickets_priority_id` (`priority_id`),
    KEY `ix_tickets_assigned_analyst_id` (`assigned_analyst_id`),
    KEY `ix_tickets_assigned_team_id` (`assigned_team_id`),
    KEY `ix_tickets_department_id` (`department_id`),
    KEY `ix_tickets_category_id` (`category_id`),
    KEY `ix_tickets_closure_category_id` (`closure_category_id`),
    KEY `ix_tickets_resolution_code_id` (`resolution_code_id`),
    KEY `ix_tickets_created_datetime` (`created_datetime`),
    KEY `ix_tickets_tenant_id` (`tenant_id`),
    KEY `ix_tickets_deleted_datetime` (`deleted_datetime`),
    -- GH #267: live updates read the newest change.
    KEY `ix_tickets_updated_datetime` (`updated_datetime`),
    CONSTRAINT `fk_tickets_analysts` FOREIGN KEY (`assigned_analyst_id`) REFERENCES `analysts` (`id`),
    -- SET NULL, never CASCADE: deleting a team must not take its tickets with it.
    -- The ticket returns to "no team", which is visible and fixable.
    CONSTRAINT `fk_tickets_team` FOREIGN KEY (`assigned_team_id`) REFERENCES `teams` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tickets_departments` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
    CONSTRAINT `fk_tickets_origin` FOREIGN KEY (`origin_id`) REFERENCES `ticket_origins` (`id`),
    CONSTRAINT `fk_tickets_ticket_types` FOREIGN KEY (`ticket_type_id`) REFERENCES `ticket_types` (`id`),
    -- Ticket classification (#1540). No ON DELETE action, so MySQL RESTRICTs:
    -- a category or resolution code that any ticket still references cannot be
    -- deleted at all. That is the point — a closed ticket must keep the label it
    -- was closed with, so lists are RETIRED (is_active = 0), not removed. The
    -- settings screen checks first and explains; this constraint is the backstop.
    CONSTRAINT `fk_tickets_category` FOREIGN KEY (`category_id`) REFERENCES `ticket_categories` (`id`),
    CONSTRAINT `fk_tickets_closure_category` FOREIGN KEY (`closure_category_id`) REFERENCES `ticket_categories` (`id`),
    CONSTRAINT `fk_tickets_resolution_code` FOREIGN KEY (`resolution_code_id`) REFERENCES `ticket_resolution_codes` (`id`),
    CONSTRAINT `fk_tickets_users` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_tickets_status` FOREIGN KEY (`status_id`) REFERENCES `ticket_statuses` (`id`),
    CONSTRAINT `fk_tickets_priority` FOREIGN KEY (`priority_id`) REFERENCES `ticket_priorities` (`id`),
    CONSTRAINT `fk_tickets_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`),
    -- Self-reference. ON DELETE SET NULL, not CASCADE: hard-deleting the surviving
    -- ticket must never take the merged-away ones with it — they would be the only
    -- remaining record of the conversation.
    CONSTRAINT `fk_tickets_merged_into` FOREIGN KEY (`merged_into_id`) REFERENCES `tickets` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom ticket fields (discussion #179): Tickets -> Settings -> Custom fields.
-- 🔑 A field is defined ONCE and linked to the ticket types that use it (or to
-- every type), so "Start date" on a New Starter and on a Contractor is one field
-- one report can span. Values run on the same engine as custom asset fields
-- (includes/typed_fields.php).
CREATE TABLE IF NOT EXISTS `ticket_fields` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    -- Stable machine key, used by the REST API. NEVER changes; the label may.
    `field_key`          VARCHAR(100) NOT NULL,
    `label`              VARCHAR(150) NOT NULL,
    -- One of TypedFields::TYPES, except 'ref'. ⚠️ Cannot change once values
    -- exist; text/long text and date/time are MODES in `config` for that reason.
    `field_type`         VARCHAR(20) NOT NULL,
    `config`             LONGTEXT NULL,
    `help_text`          VARCHAR(500) NULL,
    -- 1 = on every ticket type; 0 = only the types in ticket_field_types.
    `all_types`          TINYINT(1) NOT NULL DEFAULT 1,
    -- When the field must hold a value. Logging = the New ticket form, the portal
    -- (fields the requester is asked) and the REST API - the channels that can
    -- ask. Closing = the Mandatory fields rule, whatever channel raised it.
    `required_on_create` TINYINT(1) NOT NULL DEFAULT 0,
    `required_on_close`  TINYINT(1) NOT NULL DEFAULT 0,
    -- Shown to the requester on the self-service portal's New ticket form.
    `ask_requester`      TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`      INT NOT NULL DEFAULT 0,
    -- NULL = shared by every company; set = a company's own field.
    `tenant_id`          INT NULL,
    -- ⚠️ SOFT delete, never hard: ticket_field_values.field_id points here.
    `is_deleted`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- ⚠️ Does NOT dedupe shared (NULL tenant) keys; that is enforced in code.
    UNIQUE KEY `uq_ticket_fields_tenant_key` (`tenant_id`, `field_key`),
    CONSTRAINT `fk_ticket_fields_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The choices of a dropdown field. The answer stores the option's TEXT.
CREATE TABLE IF NOT EXISTS `ticket_field_options` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `field_id`          INT NOT NULL,
    `option_value`      VARCHAR(255) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_ticket_field_options_field` (`field_id`),
    CONSTRAINT `fk_ticket_field_options_field` FOREIGN KEY (`field_id`) REFERENCES `ticket_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which ticket types a field is on, when it is not on all of them.
CREATE TABLE IF NOT EXISTS `ticket_field_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `field_id`          INT NOT NULL,
    `ticket_type_id`    INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_field_type` (`field_id`, `ticket_type_id`),
    KEY `ix_tft_type` (`ticket_type_id`),
    CONSTRAINT `fk_tft_field` FOREIGN KEY (`field_id`) REFERENCES `ticket_fields` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tft_type` FOREIGN KEY (`ticket_type_id`) REFERENCES `ticket_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The answers. 🔑 No row = not answered. Changing a ticket's type HIDES the
-- answers of fields the new type does not have, and never deletes them, so
-- changing it back brings them back.
CREATE TABLE IF NOT EXISTS `ticket_field_values` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `ticket_id`     INT NOT NULL,
    `field_id`      INT NOT NULL,
    -- Always 0; reserved so multi-value fields need no index change later.
    `seq`           INT NOT NULL DEFAULT 0,
    `value_text`    TEXT NULL,
    `value_number`  DECIMAL(20,4) NULL,
    `value_date`    DATETIME NULL,
    `value_boolean` TINYINT(1) NULL,
    `value_ref_id`  INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_field_value` (`ticket_id`, `field_id`, `seq`),
    KEY `ix_tfv_field_text` (`field_id`, `value_text`(64)),
    KEY `ix_tfv_field_number` (`field_id`, `value_number`),
    KEY `ix_tfv_field_date` (`field_id`, `value_date`),
    CONSTRAINT `fk_tfv_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    -- RESTRICT: a field with answers can only ever be retired, never deleted.
    CONSTRAINT `fk_tfv_field` FOREIGN KEY (`field_id`) REFERENCES `ticket_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Collision detection (#934). Who has which ticket open right now, so two
-- analysts don't answer the same customer twice. Ephemeral: one row per
-- (ticket, analyst), refreshed by a heartbeat, ignored once `last_seen` goes
-- stale, and purged opportunistically. Nothing here is an audit trail — rows
-- are overwritten and deleted freely, so CASCADE on both parents is right.
-- Must follow `tickets` and `analysts`: it points at both.
CREATE TABLE IF NOT EXISTS `ticket_presence` (
    `id`           INT NOT NULL AUTO_INCREMENT,
    `ticket_id`    INT NOT NULL,
    `analyst_id`   INT NOT NULL,
    `last_seen`    DATETIME NULL,
    `is_composing` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    -- One row per person per ticket: the heartbeat is an upsert onto this key,
    -- so a long-open ticket can never accumulate rows.
    UNIQUE KEY `uq_ticket_presence` (`ticket_id`, `analyst_id`),
    KEY `ix_ticket_presence_last_seen` (`last_seen`),
    CONSTRAINT `fk_ticket_presence_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_presence_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One split: messages moved OUT of a ticket into a new one. The mirror of
-- ticket_merges. Note the asymmetry: a split creates a reference nobody has ever
-- seen, so unlike a merge there is nothing to redirect and both tickets stay live.
-- message_count is denormalised because it cannot be recomputed once those messages
-- move again.
CREATE TABLE IF NOT EXISTS `ticket_splits` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `source_ticket_id`     INT NOT NULL,
    `source_ticket_number` VARCHAR(50) NULL,
    `new_ticket_id`        INT NOT NULL,
    `new_ticket_number`    VARCHAR(50) NULL,
    `message_count`        INT NOT NULL DEFAULT 0,
    -- EXACTLY which messages moved (JSON array of email ids). A count alone cannot be
    -- undone — you would have to guess which rows to send back. Text rather than a
    -- child table: read whole, never joined, and an FK would CASCADE the record away
    -- exactly when you most want to know what happened.
    `moved_email_ids`      TEXT NULL,
    -- The marker left in the original thread, so an undo can remove it.
    `marker_email_id`      INT NULL,
    `undone_datetime`      DATETIME NULL,
    `undone_by_id`         INT NULL,
    `split_by_id`          INT NULL,
    `split_datetime`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_ticket_splits_source` (`source_ticket_id`),
    KEY `ix_ticket_splits_new` (`new_ticket_id`),
    CONSTRAINT `fk_ticket_splits_source` FOREIGN KEY (`source_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_splits_new` FOREIGN KEY (`new_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_splits_analyst` FOREIGN KEY (`split_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One merge: which ticket was folded away, and into what. Never deleted — this is
-- what answers "whatever happened to ABC?" and what redirects inbound email still
-- quoting the old [SDREF:ABC-...] from notifications sent before the merge.
-- source_ticket_number is a deliberate snapshot so the log reads without a join.
-- reference_mode/originals_mode record the policy AS IT WAS at the time.
CREATE TABLE IF NOT EXISTS `ticket_merges` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `source_ticket_id`     INT NOT NULL,
    `source_ticket_number` VARCHAR(50) NULL,
    `target_ticket_id`     INT NOT NULL,
    `reference_mode`       VARCHAR(20) NOT NULL DEFAULT 'survivor',
    `originals_mode`       VARCHAR(20) NOT NULL DEFAULT 'thread',
    -- Which messages moved (JSON array of email ids), so unmerge becomes possible.
    -- Merges done before this column existed cannot be reconstructed — which is
    -- exactly why it is being added before there are many of them.
    `moved_email_ids`      TEXT NULL,
    -- Everything else the merge moved, {table: [row ids]}. Messages alone are not a
    -- merge: without this an unmerge strands notes and logged time on the survivor.
    `moved_related`        TEXT NULL,
    -- The system message carrying the HTML snapshot (created, not moved), so an
    -- unmerge can delete it and its file.
    `snapshot_email_id`    INT NULL,
    -- What the source looked like before the merge closed it. Restoring to "Open"
    -- would be a guess, and wrong for anything already resolved when it was merged.
    `source_prev_status_id`       INT NULL,
    `source_prev_closed_datetime` DATETIME NULL,
    `undone_datetime`      DATETIME NULL,
    `undone_by_id`         INT NULL,
    `merged_by_id`         INT NULL,
    `merged_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_ticket_merges_source` (`source_ticket_id`),
    KEY `ix_ticket_merges_target` (`target_ticket_id`),
    CONSTRAINT `fk_ticket_merges_source` FOREIGN KEY (`source_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_merges_target` FOREIGN KEY (`target_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_merges_analyst` FOREIGN KEY (`merged_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ticket_ai_summaries: the AI-written summary of a ticket, kept as a HISTORY
-- rather than one row that gets overwritten (discussion #104, idea 7).
--
-- Versioned deliberately. A summary is a machine's reading of somebody's
-- conversation, and a later reading can be worse than an earlier one — a model
-- changes, a prompt changes, a long thread pushes something out of scope. If
-- the newest version were the only one, that loss would be silent and
-- unrecoverable. So nothing is ever overwritten: a refresh writes version n+1
-- and every earlier version stays readable.
--
-- last_email_id is the newest message the summary actually read. It is what
-- makes "this summary is out of date" a FACT rather than a guess about
-- timestamps, and it is how the optional auto-refresh knows how far behind it
-- has fallen.
--
-- generated_by NULL means FreeITSM refreshed it by itself; an analyst id means
-- somebody pressed the button.
CREATE TABLE IF NOT EXISTS `ticket_ai_summaries` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `ticket_id`     INT NOT NULL,
    -- 'summary' = the standing panel at the top of the ticket; 'read' = a
    -- "read it for me" briefing. One table because they want the same three
    -- things — a version history, a record of how much was read, and a way to
    -- know the conversation has moved on since. Two tables would be two sets
    -- of those rules, and they would drift.
    `kind`          VARCHAR(16) NOT NULL DEFAULT 'summary',
    -- Numbered per (ticket, kind), so a briefing and a summary count separately.
    `version`       INT NOT NULL DEFAULT 1,
    `summary`       MEDIUMTEXT NOT NULL,
    `provider`      VARCHAR(32) NULL,
    `model`         VARCHAR(120) NULL,
    -- What it was written from, so the panel can say "read 14 messages" and mean it.
    `message_count` INT NOT NULL DEFAULT 0,
    `note_count`    INT NOT NULL DEFAULT 0,
    `last_email_id` INT NULL,
    `generated_by`  INT NULL,
    -- Whether the model ran out of room before it finished. A summary cut off
    -- mid-sentence is the worst failure this feature has: it reads almost like
    -- a complete one. Recorded so the panel can say so out loud rather than
    -- presenting half an answer as the whole of one.
    `truncated`     TINYINT(1) NOT NULL DEFAULT 0,
    `tokens_in`     INT NOT NULL DEFAULT 0,
    `tokens_out`    INT NOT NULL DEFAULT 0,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_ticket_ai_summaries_ticket` (`ticket_id`, `kind`, `version`),
    CONSTRAINT `fk_ticket_ai_summaries_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_ai_summaries_analyst` FOREIGN KEY (`generated_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ticket_reply_cleanup_prompts (GH #396): every version of the Reply Cleanup
-- prompt, edited in Tickets -> Settings -> Reply Cleanup. The NEWEST row is the
-- one in use. Rows are never updated or deleted: Reset and Restore add a row,
-- so a broken prompt is always one Restore away.
CREATE TABLE IF NOT EXISTS `ticket_reply_cleanup_prompts` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    -- NULL = the built-in default.
    `prompt_text`      MEDIUMTEXT NULL,
    -- 'edit', 'reset' or 'restore'.
    `action`           VARCHAR(20) NOT NULL DEFAULT 'edit',
    `restored_from`    INT NULL,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_ticket_reply_cleanup_prompts_analyst` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `ticket_audit` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `ticket_id`         INT NOT NULL,
    -- NULL = nobody did this; the workflow engine did (GH #120). The
    -- `add_ticket_note` action has always written NULL here on purpose, to mark
    -- an entry as automation rather than a person, but the column was NOT NULL
    -- — so the action could never once have succeeded on any installation.
    -- Both readers already LEFT JOIN analysts, and a NULL never violates the
    -- foreign key below, so relaxing this is safe in the way tightening is not.
    `analyst_id`        INT NULL,
    `field_name`        VARCHAR(100) NOT NULL,
    `old_value`         VARCHAR(500) NULL,
    `new_value`         VARCHAR(500) NULL,
    -- GH #430: who did it when it was not a person, and the facts old/new cannot hold.
    `actor_kind`        VARCHAR(20) NULL,
    `actor_name`        VARCHAR(255) NULL,
    `detail_json`       TEXT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_ticket_audit_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`),
    CONSTRAINT `fk_ticket_audit_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Management lines (discussion #62, step 3): whose tickets a portal user may see
-- as a manager. Exclusions always win. See includes/managers.php.
CREATE TABLE IF NOT EXISTS `manager_grants` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `manager_user_id`       INT NOT NULL,
    `grant_type`            VARCHAR(20) NOT NULL,          -- everyone | user | group | department | reports
    `target_id`             INT NOT NULL DEFAULT 0,        -- users.id or knowledge_user_groups.id
    `target_value`          VARCHAR(150) NOT NULL DEFAULT '', -- department name, or 'all' for reports
    `is_exclusion`          TINYINT(1) NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_manager_grant` (`manager_user_id`, `grant_type`, `target_id`, `target_value`, `is_exclusion`),
    KEY `ix_manager_grants_manager` (`manager_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who has looked at a ticket (discussion #62, step 2): one row per viewer per UTC
-- day. Separate from ticket_audit, whose actor can only be an analyst.
CREATE TABLE IF NOT EXISTS `ticket_views` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `ticket_id`             INT NOT NULL,
    `viewer_type`           VARCHAR(10) NOT NULL,   -- 'analyst' or 'user' (portal)
    `viewer_id`             INT NOT NULL,
    `view_date`             DATE NOT NULL,
    `first_viewed_datetime` DATETIME NOT NULL,
    `last_viewed_datetime`  DATETIME NOT NULL,
    `view_count`            INT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_views_day` (`ticket_id`, `viewer_type`, `viewer_id`, `view_date`),
    KEY `ix_ticket_views_ticket` (`ticket_id`, `last_viewed_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_notes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `ticket_id`         INT NOT NULL,
    `analyst_id`        INT NULL,                        -- NULL = System: no person wrote it (an imported Jira / Azure DevOps comment) (#281)
    `note_text`         LONGTEXT NOT NULL,
    `is_internal`       TINYINT(1) NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- GH #626: the last edit and the delete, who and when (UTC). A deleted note keeps its
    -- row with the text blanked, so the ticket can say who removed it and when.
    `edited_datetime`        DATETIME NULL,
    `edited_by_analyst_id`   INT NULL,
    `deleted_datetime`       DATETIME NULL,
    `deleted_by_analyst_id`  INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_notes_tickets` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`),
    CONSTRAINT `fk_notes_analysts` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_time_entries` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `ticket_id`           INT NOT NULL,
    `analyst_id`          INT NOT NULL,
    `notes`               LONGTEXT NULL,
    `time_spent_minutes`  INT NOT NULL,
    `entry_datetime`      DATETIME NOT NULL,
    `is_active`           TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_time_entries_ticket_id` (`ticket_id`),
    KEY `ix_time_entries_analyst_date` (`analyst_id`, `entry_datetime`),
    CONSTRAINT `fk_time_entries_tickets` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`),
    CONSTRAINT `fk_time_entries_analysts` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #653: service interruptions on a ticket - when the impact started, when service was
-- restored and when the technical work was done, apart from the ticket's own age and effort.
-- One row per interruption (a genuine recurrence is another row). Each milestone keeps its
-- own value (UTC), the zone it was entered in, its note, and who recorded it and when - the
-- start and the restoration are often entered by different people hours apart. NULL = not
-- known yet; nothing is ever guessed. See includes/services/ticket_service_interruption.php.
CREATE TABLE IF NOT EXISTS `ticket_service_intervals` (
    `id`                          INT NOT NULL AUTO_INCREMENT,
    `ticket_id`                   INT NOT NULL,
    `seq`                         INT NOT NULL DEFAULT 1,
    `impact_started_utc`          DATETIME NULL,
    `impact_started_tz`           VARCHAR(64) NULL,
    `impact_started_note`         VARCHAR(500) NULL,
    `impact_started_by`           INT NULL,
    `impact_started_recorded`     DATETIME NULL,
    `restored_utc`                DATETIME NULL,
    `restored_tz`                 VARCHAR(64) NULL,
    `restored_note`               VARCHAR(500) NULL,
    `restored_by`                 INT NULL,
    `restored_recorded`           DATETIME NULL,
    `technical_done_utc`          DATETIME NULL,
    `technical_done_tz`           VARCHAR(64) NULL,
    `technical_done_note`         VARCHAR(500) NULL,
    `technical_done_by`           INT NULL,
    `technical_done_recorded`     DATETIME NULL,
    `created_by`                  INT NULL,
    `created_datetime`            DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_service_intervals_ticket` (`ticket_id`, `seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #653: every entry and correction of a milestone - the first entry too (old value NULL).
-- A correction of a recorded value needs a reason. Never updated, never deleted.
CREATE TABLE IF NOT EXISTS `ticket_service_interval_history` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `interval_id`       INT NOT NULL,
    `ticket_id`         INT NOT NULL,
    `milestone`         VARCHAR(20) NOT NULL,
    `old_utc`           DATETIME NULL,
    `new_utc`           DATETIME NULL,
    `old_note`          VARCHAR(500) NULL,
    `new_note`          VARCHAR(500) NULL,
    `tz`                VARCHAR(64) NULL,
    `reason`            VARCHAR(500) NULL,
    `changed_by`        INT NULL,
    `changed_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_service_history_interval` (`interval_id`),
    KEY `ix_service_history_ticket` (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Multi-tenancy (foundation)
-- A single FreeITSM install can host multiple client companies (tenants).
-- Single-company installs run entirely inside one silent "Default" tenant,
-- so multi-tenancy stays invisible until a second tenant is created.
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `tenants` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(150) NOT NULL,
    `slug`              VARCHAR(100) NULL,
    -- Short code standing in for this company in a ticket number ({COMPANY}).
    -- NULL means one is derived from the name.
    `ticket_code`       VARCHAR(12) NULL,
    -- The company's own logo (System -> Companies). Shown on the Files desktop for
    -- people working in this company; NULL falls back to the organisation logo.
    `logo_path`         VARCHAR(255) NULL,
    -- GH #279: the company's reference in your ERP / CRM (the key an outside system
    -- syncs by - POST /companies/upsert) and its tax ID (VAT number, AFM ...). Both
    -- optional, unique when set.
    `external_ref`      VARCHAR(100) NULL,
    `tax_id`            VARCHAR(50) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenants_external_ref` (`external_ref`),
    UNIQUE KEY `uq_tenants_tax_id` (`tax_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The silent default tenant that owns all data on a single-company install.
INSERT INTO `tenants` (`name`, `is_default`, `is_active`)
SELECT 'Default', 1, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tenants`);

-- auth_providers.tenant_id => the client company that owns this IdP (NULL =
-- global). Defined here because `tenants` is created after `auth_providers`.
ALTER TABLE `auth_providers`
    ADD CONSTRAINT `fk_auth_providers_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE;

-- Domains owned by a tenant (used by shared-intake email routing).
CREATE TABLE IF NOT EXISTS `tenant_domains` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `domain`            VARCHAR(255) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_domains_domain` (`domain`),
    CONSTRAINT `fk_tenant_domains_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin-added public/free-email domains. gmail.com etc. are built into the code
-- (freemailBuiltinDomains); this table holds extra domains an MSP wants treated
-- as public. Public domains are never mapped to a company — their mail is filed
-- by hand from the triage queue.
CREATE TABLE IF NOT EXISTS `freemail_domains` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `domain`            VARCHAR(255) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_freemail_domains_domain` (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Specific sender addresses mapped to a company (shared-intake routing). The
-- address-level twin of tenant_domains: matched before the domain, so a
-- personal/freemail address (jane@gmail.com) can route to a company even though
-- its domain can never be mapped. UNIQUE so one address routes exactly one way.
CREATE TABLE IF NOT EXISTS `tenant_sender_addresses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `email`             VARCHAR(255) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_sender_email` (`email`),
    CONSTRAINT `fk_tenant_sender_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Company B supports company A" (GH #228). One row per pair, set on company B
-- under System -> Companies. A requester still belongs to ONE company; this only
-- says what B expects from A's people:
--   quiet_warning - a ticket filed under B from somebody at A is expected, so the
--                   reading pane's "looks like company A" warning is not shown;
--   portal_raise  - A's portal users may choose B on New ticket ("Raise with").
-- Both off = no row. See includes/tenant_support.php.
CREATE TABLE IF NOT EXISTS `tenant_support_links` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `supporter_tenant_id`  INT NOT NULL,
    `supported_tenant_id`  INT NOT NULL,
    `quiet_warning`        TINYINT(1) NOT NULL DEFAULT 0,
    `portal_raise`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_support_pair` (`supporter_tenant_id`,`supported_tenant_id`),
    KEY `ix_tenant_support_supported` (`supported_tenant_id`),
    CONSTRAINT `fk_tenant_support_supporter` FOREIGN KEY (`supporter_tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tenant_support_supported` FOREIGN KEY (`supported_tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-company "hide" layer for global config (the add+hide override model, design
-- §7). A row = "this company doesn't want global <entity_type> #<entity_id> in its
-- lists". Generic so one table serves every overridable config type (ticket_type,
-- ticket_origin, department, …). The global row is never touched, so closed/historic
-- tickets still resolve it — hiding only removes it from that company's pickers.
CREATE TABLE IF NOT EXISTS `tenant_config_hidden` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `entity_type`       VARCHAR(50) NOT NULL,
    `entity_id`         INT NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_config_hidden` (`tenant_id`, `entity_type`, `entity_id`),
    CONSTRAINT `fk_tenant_config_hidden_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which analysts may access which tenants (only consulted when an analyst is
-- NOT flagged can_access_all_tenants).
CREATE TABLE IF NOT EXISTS `analyst_tenant_access` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `tenant_id`         INT NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_tenant` (`analyst_id`, `tenant_id`),
    CONSTRAINT `fk_ata_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ata_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which companies a TEAM grants its members (only consulted when the team is
-- NOT flagged can_access_all_tenants). Team grants are unioned with each
-- member's own analyst_tenant_access — see getAccessibleTenantIds().
CREATE TABLE IF NOT EXISTS `team_tenant_access` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `team_id`           INT NOT NULL,
    `tenant_id`         INT NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_team_tenant` (`team_id`, `tenant_id`),
    CONSTRAINT `fk_tta_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tta_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Email / Mailbox
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `target_mailboxes` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `provider`              VARCHAR(20) NOT NULL DEFAULT 'microsoft',
    `azure_tenant_id`       TEXT NOT NULL,
    `azure_client_id`       TEXT NOT NULL,
    `azure_client_secret`   TEXT NOT NULL,
    `oauth_redirect_uri`    TEXT NOT NULL,
    `oauth_scopes`          VARCHAR(500) NOT NULL DEFAULT 'openid email offline_access Mail.Read Mail.ReadWrite Mail.Send',
    `imap_server`           TEXT NOT NULL,
    `imap_port`             INT NOT NULL DEFAULT 993,
    `imap_encryption`       VARCHAR(10) NOT NULL DEFAULT 'ssl',
    -- Basic IMAP / SMTP mailboxes: username + password auth (no OAuth). Encrypted
    -- columns are NULL on Microsoft/Google mailboxes.
    `imap_username`         TEXT NULL,
    `imap_password`         TEXT NULL,
    `smtp_server`           TEXT NULL,
    `smtp_port`             INT NULL DEFAULT 587,
    `smtp_encryption`       VARCHAR(10) NULL DEFAULT 'tls',
    `smtp_auth_enabled`     TINYINT(1) NOT NULL DEFAULT 1,
    -- Sending credentials, when they differ from the reading ones. Plenty of
    -- providers issue a separate SMTP login, and a submission relay in front of
    -- an internal mail server often wants its own. BOTH BLANK = use the IMAP
    -- credentials, which is what every mailbox saved before these columns
    -- existed does, so nothing had to be migrated.
    `smtp_username`         TEXT NULL,
    `smtp_password`         TEXT NULL,
    `target_mailbox`        TEXT NOT NULL,
    -- 'delegated' = OAuth sign-in (acts as the signed-in user, Graph /me);
    -- 'app_only'  = client-credentials (the app reads the specific /users/<target_mailbox>).
    `auth_mode`             VARCHAR(20) NOT NULL DEFAULT 'delegated',
    -- Account actually authenticated in delegated mode (primary address, for display);
    -- compared to target_mailbox to catch "reading the wrong inbox".
    `authenticated_as`      VARCHAR(255) NULL,
    -- JSON array of every address the authenticated mailbox owns (primary + aliases);
    -- the target matches if it's any of these, so aliases aren't falsely flagged.
    `authenticated_addresses` TEXT NULL,
    `token_data`            LONGTEXT NULL,
    `email_folder`          VARCHAR(100) NOT NULL DEFAULT 'INBOX',
    `max_emails_per_check`  INT NOT NULL DEFAULT 10,
    `mark_as_read`          TINYINT(1) NOT NULL DEFAULT 0,
    `rejected_action`       VARCHAR(20) NOT NULL DEFAULT 'delete',
    `imported_action`       VARCHAR(20) NOT NULL DEFAULT 'delete',
    `imported_folder`       VARCHAR(100) NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `tenant_id`             INT NULL,
    -- The origin stamped on tickets this mailbox opens (#79). An ID, not a name,
    -- so renaming the origin can't break it. NULL = don't set one. Per mailbox
    -- rather than a single global "Email", because a helpdesk address and a
    -- monitoring alert address are genuinely different sources.
    `default_origin_id`     INT NULL,
    -- JSON array of mailbox-health warning keys the admin has acknowledged, so a
    -- deliberate choice (no origin wanted, receive-only IMAP) stops nagging. Only
    -- warnings can appear here; errors are never dismissible.
    `health_dismissed`      TEXT NULL,
    -- What the last check said when it did NOT work: the provider's own words,
    -- so a mailbox that has stopped collecting can say why rather than just
    -- going quiet. Cleared on the next clean check.
    `last_error`            TEXT NULL,
    `last_error_datetime`   DATETIME NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_checked_datetime` DATETIME NULL,
    -- 'confidential' = every ticket arriving here is confidential (#62).
    `default_sensitivity`   VARCHAR(20) NOT NULL DEFAULT 'normal',
    -- The department new tickets from this mailbox start in (#315). NULL = the
    -- company's default department, as before.
    `department_id`         INT NULL,
    -- This mailbox's own rules for emails over the attachment size limits (#170):
    -- JSON (includes/attachment_limits.php). NULL = the defaults in Tickets -> Settings.
    `oversize_policy`       TEXT NULL,
    -- Basic IMAP (#270): save a copy of each sent email over IMAP. Off by default;
    -- sent_folder NULL = the folder the server marks \Sent.
    `save_sent_copy`        TINYINT(1) NOT NULL DEFAULT 0,
    `sent_folder`           VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    KEY `ix_target_mailboxes_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_target_mailboxes_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_target_mailboxes_origin` FOREIGN KEY (`default_origin_id`) REFERENCES `ticket_origins` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_target_mailboxes_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emails` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `exchange_message_id`   VARCHAR(255) NULL,
    `subject`               VARCHAR(500) NULL,
    -- NULL = the sender genuinely has no email address. That happens when a
    -- self-service requester signs in through a directory and was never given a
    -- mailbox (GitHub #47 — warehouse and shop-floor staff). Every message that
    -- ARRIVED by email necessarily has one; this is only ever NULL for messages
    -- raised inside the portal.
    --
    -- Deliberately not a synthesised placeholder like `someone@company.local`:
    -- a fake address is indistinguishable from a real one, so an analyst would
    -- reply to it and the reply would bounce into nowhere. NULL is the truth and
    -- the UI can say so. `from_name` is what identifies these people.
    `from_address`          VARCHAR(255) NULL,
    `from_name`             VARCHAR(255) NULL,
    `to_recipients`         LONGTEXT NULL,
    `cc_recipients`         LONGTEXT NULL,
    `received_datetime`     DATETIME NULL,
    `body_preview`          LONGTEXT NULL,
    `body_content`          LONGTEXT NULL,
    `body_type`             VARCHAR(20) NULL,
    `has_attachments`       TINYINT(1) NULL DEFAULT 0,
    `importance`            VARCHAR(20) NULL,
    `is_read`               TINYINT(1) NULL DEFAULT 0,
    `processed_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `ticket_created`        TINYINT(1) NULL DEFAULT 0,
    `ticket_id`             INT NULL,
    `department_id`         INT NULL,
    `ticket_type_id`        INT NULL,
    `assigned_analyst_id`   INT NULL,
    `status`                VARCHAR(50) NULL DEFAULT 'New',
    `assigned_datetime`     DATETIME NULL,
    `is_initial`            TINYINT(1) NULL DEFAULT 0,
    `direction`             VARCHAR(20) NULL DEFAULT 'Inbound',
    `mailbox_id`            INT NULL,
    -- GH #120: the conversation this inbound message belongs to - Graph's conversationId,
    -- Gmail's threadId, or a Basic IMAP message's References root. A reply without
    -- [SDREF] can join the ticket its conversation already belongs to.
    `thread_key`            VARCHAR(255) NULL,
    -- GH #432: an automatic reply (out-of-office, auto-responder), recognised by its
    -- headers. Kept on the ticket, but it never reopens, wakes or notifies.
    `is_auto_reply`         TINYINT(1) NOT NULL DEFAULT 0,
    -- GH #452: the analyst who sent this outbound message from a ticket (email or chat).
    -- NULL for inbound mail and for what FreeITSM sends by itself.
    `sent_by_analyst_id`    INT NULL,
    -- Which channel this message arrived/left on. 'email' (default) keeps every
    -- existing row and the email pipeline unchanged; 'whatsapp' reuses this same
    -- table so the reading-pane thread, threading and attachments work for free.
    `channel`               VARCHAR(20) NOT NULL DEFAULT 'email',
    -- For channel messages: the messaging_channels row it belongs to (so an
    -- outbound reply knows which provider/number to send from). NULL for email.
    `channel_id`            INT NULL,
    -- GH #626: a reply sent from the ticket, edited or deleted afterwards - who and when (UTC).
    -- Only the ticket's record changes; the email or message already delivered cannot.
    `edited_datetime`        DATETIME NULL,
    `edited_by_analyst_id`   INT NULL,
    `deleted_datetime`       DATETIME NULL,
    `deleted_by_analyst_id`  INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    -- GH #280: every imported message is checked for a duplicate by its Message-ID, and every
    -- conversation is read by ticket - neither had an index, so both scanned the whole table
    -- and got slower as ticket history grew.
    KEY `idx_emails_exchange_message_id` (`exchange_message_id`),
    KEY `idx_emails_ticket` (`ticket_id`),
    -- GH #120: a reply without [SDREF] joins the ticket its conversation belongs to.
    KEY `idx_emails_thread` (`mailbox_id`, `thread_key`),
    CONSTRAINT `fk_emails_analysts` FOREIGN KEY (`assigned_analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_emails_departments` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
    CONSTRAINT `fk_emails_ticket_types` FOREIGN KEY (`ticket_type_id`) REFERENCES `ticket_types` (`id`),
    CONSTRAINT `fk_emails_mailbox` FOREIGN KEY (`mailbox_id`) REFERENCES `target_mailboxes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_attachments` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `email_id`                  INT NOT NULL,
    `exchange_attachment_id`    VARCHAR(255) NULL,
    `filename`                  VARCHAR(255) NOT NULL,
    `content_type`              VARCHAR(100) NOT NULL,
    `content_id`                VARCHAR(255) NULL,
    `file_path`                 VARCHAR(500) NOT NULL,
    `file_size`                 INT NOT NULL,
    `is_inline`                 TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_email_attachments_email` FOREIGN KEY (`email_id`) REFERENCES `emails` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Text pulled out of an attachment, so it can be searched (discussion #53).
--
-- ⚠️ THIS TABLE IS THE DURABLE RECORD, NOT THE INDEX. `search_documents` holds a
-- derived copy that can be rebuilt from here at any time; this holds the result
-- of actually opening the file. The distinction is what stops a future change of
-- search engine — or a corpus rebuild — from turning into a re-extraction of
-- every document ever received, which for PDFs and OCR would be hours of work
-- and, with an external extractor, a bill.
--
-- One row per attachment, keyed on the attachment itself, so re-indexing a busy
-- ticket does not re-open its files. `status` is carried as a FACT and shown in
-- the UI: a search that silently finds nothing because a file was never readable
-- is worse than one that admits the file could not be read.
--
--   extracted    text was read in full
--   truncated    read, but longer than the cap
--   too_large    the file itself is over the size limit; never opened
--   unsupported  no extractor handles this format (a PDF, until tier 2 exists)
--   failed       an extractor tried and could not
--   pending      queued for an extractor that runs off the request thread
CREATE TABLE IF NOT EXISTS `attachment_text` (
    `attachment_id`      INT NOT NULL,
    `status`             VARCHAR(16) NOT NULL,
    -- Which extractor produced it: 'builtin' for the dependency-free formats,
    -- later the name of an external service. Kept so a tier-2 install can find
    -- and redo everything the built-in tier could only mark unsupported.
    `extractor`          VARCHAR(20) NULL,
    `extracted_text`     LONGTEXT NULL,
    `chars`              INT NOT NULL DEFAULT 0,
    `extracted_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`attachment_id`),
    KEY `ix_attachment_text_status` (`status`),
    CONSTRAINT `fk_attachment_text_attachment` FOREIGN KEY (`attachment_id`)
        REFERENCES `email_attachments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Messaging channels (WhatsApp etc.)
-- ----------------------------------------------------------

-- A messaging "inbox" — the channel equivalent of a target_mailbox. Each row is one
-- WhatsApp number wired to a provider (Twilio or Meta Cloud). Like a mailbox it is
-- either pinned to a company (tenant_id set → that company owns every conversation,
-- sender ignored) or a shared intake (tenant_id NULL → routed by sender phone number,
-- else triage). `credentials` holds an encrypted JSON blob whose shape is per-provider
-- (Twilio: account_sid/auth_token; Meta: phone_number_id/access_token/app_secret).
CREATE TABLE IF NOT EXISTS `messaging_channels` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `channel_type`          VARCHAR(20) NOT NULL DEFAULT 'whatsapp',
    `provider`              VARCHAR(20) NOT NULL DEFAULT 'twilio',
    `phone_number`          VARCHAR(40) NULL,
    -- What this channel points at in the provider's own terms when that isn't a
    -- phone number: for Slack the workspace (team) id. NULL on phone channels.
    `channel_ref`           VARCHAR(190) NULL,
    `credentials`           LONGTEXT NULL,
    `verify_token`          VARCHAR(255) NULL,
    `ingress_mode`          VARCHAR(10) NOT NULL DEFAULT 'direct',
    `relay_secret`          VARCHAR(255) NULL,
    `tenant_id`             INT NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_inbound_datetime` DATETIME NULL,
    -- GH #452: whether a chat reply starts with the analyst's name: none / name / name_team.
    `reply_signature`       VARCHAR(10) NOT NULL DEFAULT 'none',
    PRIMARY KEY (`id`),
    KEY `ix_messaging_channels_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_messaging_channels_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Specific sender phone numbers mapped to a company (shared-intake channel routing).
-- The channel twin of tenant_sender_addresses: phone numbers have no domain, so for
-- shared channels an exact-number map is the only routing key (else triage). Stored
-- normalised (digits + leading +). UNIQUE so one number routes exactly one way.
CREATE TABLE IF NOT EXISTS `tenant_channel_senders` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `identifier`        VARCHAR(64) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_channel_sender_identifier` (`identifier`),
    CONSTRAINT `fk_tenant_channel_sender_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pre-approved provider message templates (the only way to message a customer after
-- the WhatsApp 24-hour window closes). FreeITSM stores the definition so an analyst
-- can pick one and fill its {{1}},{{2}} placeholders; the template itself must be
-- created and approved at the provider. `provider_ref` is the provider's identifier:
-- a Twilio Content SID (HX…) or a Meta template name. `language` is used by Meta.
CREATE TABLE IF NOT EXISTS `messaging_templates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `provider`          VARCHAR(20) NOT NULL DEFAULT 'twilio',
    `language`          VARCHAR(20) NOT NULL DEFAULT 'en',
    `provider_ref`      VARCHAR(255) NOT NULL,
    `body`              LONGTEXT NOT NULL,
    `tenant_id`         INT NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_messaging_templates_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_messaging_templates_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which requester a chat belongs to, on ONE channel. Telegram identifies a chat
-- by an opaque number rather than a phone number, so the first message from a
-- chat gets a placeholder requester (the ticket is never held up), the bot asks
-- once for the person's phone number, and if exactly one person in the
-- channel's company has that number the chat is linked to them. Every later
-- message from the chat then resolves straight to the same person.
--
-- Contributed in PR #159 and reworked at merge time (wiki:
-- Telegram-Channel-Developer-Guide). 🔑 Keyed per CHANNEL, not per chat id: a
-- Telegram chat id is the same on every bot, and company A's bot linking someone
-- must not decide who they are on company B's bot. Deleting the channel or the
-- person removes the link (CASCADE).
CREATE TABLE IF NOT EXISTS `messaging_identity_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `channel_id`       INT NOT NULL,
    `channel_type`     VARCHAR(20) NOT NULL,
    `external_id`      VARCHAR(190) NOT NULL,
    `user_id`          INT NOT NULL,
    -- The number the person shared (Telegram-verified), whatever it matched.
    `phone`            VARCHAR(40) NULL,
    -- The chat's own reported language (Telegram's language_code, normalised
    -- to one of I18n::SUPPORTED_LOCALES) — the bot's prompts and replies to
    -- this chat are sent in it. NULL on channels that don't report one.
    `locale`           VARCHAR(10) NULL,
    `linked_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_messaging_identity_link` (`channel_id`,`external_id`),
    KEY `ix_messaging_identity_links_user` (`user_id`),
    CONSTRAINT `fk_messaging_identity_links_channel` FOREIGN KEY (`channel_id`) REFERENCES `messaging_channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messaging_identity_links_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Proxmox VE servers (asset management). Several per install; one row each.
CREATE TABLE IF NOT EXISTS `proxmox_connections` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `host`                  VARCHAR(255) NOT NULL,
    `username`              VARCHAR(100) NOT NULL,
    `password_enc`          LONGTEXT NULL,
    `verify_ssl`            TINYINT(1) NOT NULL DEFAULT 1,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `sync_interval_minutes` INT NOT NULL DEFAULT 60,
    `last_sync_datetime`    DATETIME NULL,
    `last_sync_status`      VARCHAR(20) NULL,
    `last_sync_message`     TEXT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `proxmox_nodes` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `connection_id`      INT NOT NULL,
    `node_name`          VARCHAR(100) NOT NULL,
    `cluster_name`       VARCHAR(100) NULL,
    `status`             VARCHAR(20) NULL,
    `cpu_cores`          INT NULL,
    `memory_mb`          INT NULL,
    `last_seen_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_proxmox_node` (`connection_id`, `node_name`),
    CONSTRAINT `fk_proxmox_nodes_connection` FOREIGN KEY (`connection_id`) REFERENCES `proxmox_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `proxmox_vms` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `connection_id`      INT NOT NULL,
    `vmid`               INT NOT NULL,
    `vm_type`            VARCHAR(10) NOT NULL,
    `node_name`          VARCHAR(100) NULL,
    `cluster_name`       VARCHAR(100) NULL,
    `name`               VARCHAR(255) NULL,
    `status`             VARCHAR(20) NULL,
    `vcpus`              INT NULL,
    `memory_mb`          INT NULL,
    `disk_gb`            DECIMAL(10,2) NULL,
    `os_type`            VARCHAR(50) NULL,
    `ip_addresses`       TEXT NULL,
    `mac_addresses`      TEXT NULL,
    `details_json`       LONGTEXT NULL,
    `last_seen_datetime` DATETIME NULL,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_proxmox_vm` (`connection_id`, `vmid`),
    CONSTRAINT `fk_proxmox_vms_connection` FOREIGN KEY (`connection_id`) REFERENCES `proxmox_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- VMware Cloud Director servers (asset management). Several per install.
CREATE TABLE IF NOT EXISTS `vcloud_connections` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `host`                  VARCHAR(255) NOT NULL,
    `org`                   VARCHAR(100) NOT NULL,
    `username`              VARCHAR(100) NOT NULL,
    `password_enc`          LONGTEXT NULL,
    `api_version`           VARCHAR(10) NOT NULL DEFAULT '38.0',
    `verify_ssl`            TINYINT(1) NOT NULL DEFAULT 1,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `sync_interval_minutes` INT NOT NULL DEFAULT 60,
    `last_sync_datetime`    DATETIME NULL,
    `last_sync_status`      VARCHAR(20) NULL,
    `last_sync_message`     TEXT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vcloud_vms` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `connection_id`      INT NOT NULL,
    `vm_uuid`            VARCHAR(64) NOT NULL,
    `name`               VARCHAR(255) NULL,
    `org_vdc`            VARCHAR(255) NULL,
    `vapp_name`          VARCHAR(255) NULL,
    `status`             VARCHAR(20) NULL,
    `vcpus`              INT NULL,
    `memory_mb`          INT NULL,
    `disk_gb`            DECIMAL(10,2) NULL,
    `ip_addresses`       TEXT NULL,
    `mac_addresses`      TEXT NULL,
    `details_json`       LONGTEXT NULL,
    `last_seen_datetime` DATETIME NULL,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_vcloud_vm` (`connection_id`, `vm_uuid`),
    CONSTRAINT `fk_vcloud_vms_connection` FOREIGN KEY (`connection_id`) REFERENCES `vcloud_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vcloud_edge_gateways` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `connection_id`      INT NOT NULL,
    `gateway_id`         VARCHAR(64) NOT NULL,
    `name`               VARCHAR(255) NULL,
    `org_vdc`            VARCHAR(255) NULL,
    `status`             VARCHAR(20) NULL,
    `uplink_ips`         TEXT NULL,
    `details_json`       LONGTEXT NULL,
    `last_seen_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_vcloud_edge` (`connection_id`, `gateway_id`),
    CONSTRAINT `fk_vcloud_edge_gateways_connection` FOREIGN KEY (`connection_id`) REFERENCES `vcloud_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- The virtual estate (GH #199 Part A): hosts, clusters, roles and VMs reported by a
-- source. Hyper-V pushes. Removal is never deletion: an object missing from a complete
-- report is marked not_seen_since; one on an unreadable host, not_confirmed_since.
-- ----------------------------------------------------------

-- A source that reports a virtual estate. Hyper-V (pushed by scripts/Invoke-HyperVInventory.ps1) first;
-- vCenter, Proxmox and Cloud Director may move here later. One company per connection: every
-- object it reports belongs to that company. api_key_id is the ONE key allowed to post its reports.
CREATE TABLE IF NOT EXISTS `virt_connections` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `name`                      VARCHAR(150) NOT NULL,
    `source_kind`               VARCHAR(20) NOT NULL DEFAULT 'hyperv',
    `tenant_id`                 INT NULL,
    `expected_interval_minutes` INT NOT NULL DEFAULT 15,
    `grace_minutes`             INT NOT NULL DEFAULT 15,
    `retention_days`            INT NULL,
    `api_key_id`                INT NULL,
    `is_active`                 TINYINT(1) NOT NULL DEFAULT 1,
    `last_report_at`            DATETIME NULL,
    `last_observed_at`          DATETIME NULL,
    `last_outcome`              VARCHAR(20) NULL,
    `last_summary`              VARCHAR(1000) NULL,
    `collector_json`            TEXT NULL,
    `created_by_id`             INT NULL,
    `created_datetime`          DATETIME NULL,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    `stale_alerted_at`          DATETIME NULL,   -- the "stopped reporting" bell was sent (virt_watch job)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_connections_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A Failover Cluster. external_id is Get-Cluster Id (a GUID).
CREATE TABLE IF NOT EXISTS `virt_clusters` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `tenant_id`                 INT NULL,
    `external_id`               VARCHAR(100) NOT NULL,
    `name`                      VARCHAR(255) NULL,
    `quorum_type`               VARCHAR(100) NULL,
    `witness`                   VARCHAR(255) NULL,
    `storage_last_attempted_at` DATETIME NULL,
    `storage_last_observed_at`  DATETIME NULL,
    `storage_read_error`        VARCHAR(300) NULL,
    `storage_failing_since`     DATETIME NULL,
    `storage_failed_runs`       INT NOT NULL DEFAULT 0,
    `storage_alerted_at`        DATETIME NULL,
    `first_seen_at`             DATETIME NULL,
    `last_seen_observed_at`     DATETIME NULL,
    `not_seen_since`            DATETIME NULL,
    `not_confirmed_since`       DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_clusters_ext` (`connection_id`, `external_id`),
    CONSTRAINT `fk_virt_clusters_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared storage, once per cluster and partition (#296). Identity is derived from the
-- cluster, resource and volume identifiers, never the friendly name or coordinator.
-- Missing volumes are retained; capacity NULL means unknown, not zero.
CREATE TABLE IF NOT EXISTS `virt_storage_volumes` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `connection_id`            INT NOT NULL,
    `tenant_id`                INT NULL,
    `cluster_id`               INT NOT NULL,
    `external_id`              VARCHAR(100) NOT NULL,
    `resource_id`              VARCHAR(191) NOT NULL,
    `volume_id`                VARCHAR(191) NOT NULL,
    `name`                     VARCHAR(255) NULL,
    `path`                     VARCHAR(500) NULL,
    `filesystem`               VARCHAR(60) NULL,
    `state`                    VARCHAR(30) NULL,
    `coordinator_node`         VARCHAR(255) NULL,
    `total_bytes`              BIGINT NULL,
    `free_bytes`               BIGINT NULL,
    `used_bytes`               BIGINT NULL,
    `first_seen_at`            DATETIME NULL,
    `last_seen_observed_at`     DATETIME NULL,
    `not_seen_since`           DATETIME NULL,
    `not_confirmed_since`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_storage_ext` (`connection_id`, `external_id`),
    KEY `idx_virt_storage_cluster` (`cluster_id`),
    CONSTRAINT `fk_virt_storage_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A Hyper-V host, standalone or a cluster node. external_id is the hardware UUID
-- (Win32_ComputerSystemProduct); when that is missing or invalid it is name:<host> and
-- identity_kind says so, because then a rename cannot be told from a new machine.
CREATE TABLE IF NOT EXISTS `virt_hosts` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `tenant_id`                 INT NULL,
    `external_id`               VARCHAR(100) NOT NULL,
    `identity_kind`             VARCHAR(10) NOT NULL DEFAULT 'source',
    `name`                      VARCHAR(255) NULL,
    `cluster_id`                INT NULL,
    `node_state`                VARCHAR(30) NULL,
    `os_version`                VARCHAR(100) NULL,
    `cpu_count`                 INT NULL,
    `memory_bytes`              BIGINT NULL,
    `first_seen_at`             DATETIME NULL,
    `last_seen_observed_at`     DATETIME NULL,
    `not_seen_since`            DATETIME NULL,
    `not_confirmed_since`       DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_hosts_ext` (`connection_id`, `external_id`),
    KEY `idx_virt_hosts_cluster` (`cluster_id`),
    CONSTRAINT `fk_virt_hosts_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A cluster role (Get-ClusterGroup). external_id is its Id (a GUID).
CREATE TABLE IF NOT EXISTS `virt_cluster_roles` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `tenant_id`                 INT NULL,
    `external_id`               VARCHAR(100) NOT NULL,
    `name`                      VARCHAR(255) NULL,
    `cluster_id`                INT NULL,
    `role_type`                 VARCHAR(60) NULL,
    `owner_host_id`             INT NULL,
    `state`                     VARCHAR(30) NULL,
    `preferred_owners_json`     TEXT NULL,
    `first_seen_at`             DATETIME NULL,
    `last_seen_observed_at`     DATETIME NULL,
    `not_seen_since`            DATETIME NULL,
    `not_confirmed_since`       DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_roles_ext` (`connection_id`, `external_id`),
    CONSTRAINT `fk_virt_roles_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A virtual machine. external_id is Get-VM Id (a GUID): kept by register and restore
-- imports, NEW after a copy import - which is what virt_identity_reviews is for.
-- is_clustered NULL = not known. possible_owners_json: the nodes the cluster may run it on.
CREATE TABLE IF NOT EXISTS `virt_vms` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `tenant_id`                 INT NULL,
    `external_id`               VARCHAR(100) NOT NULL,
    `name`                      VARCHAR(255) NULL,
    `host_id`                   INT NULL,
    `cluster_id`                INT NULL,
    `state`                     VARCHAR(30) NULL,
    `is_clustered`              TINYINT(1) NULL,
    `cluster_role_id`           INT NULL,
    `possible_owners_json`      TEXT NULL,
    `generation`                INT NULL,
    `cpu_count`                 INT NULL,
    `memory_bytes`              BIGINT NULL,
    `guest_addresses`           VARCHAR(1000) NULL,
    `os_name`                   VARCHAR(255) NULL,
    `first_seen_at`             DATETIME NULL,
    `last_seen_observed_at`     DATETIME NULL,
    `not_seen_since`            DATETIME NULL,
    `not_confirmed_since`       DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_vms_ext` (`connection_id`, `external_id`),
    KEY `idx_virt_vms_host` (`host_id`),
    KEY `idx_virt_vms_name` (`connection_id`, `name`),
    CONSTRAINT `fk_virt_vms_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A VM's virtual disks, replaced as a set when its report section is complete.
CREATE TABLE IF NOT EXISTS `virt_vm_disks` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `vm_id`                     INT NOT NULL,
    `external_id`               VARCHAR(191) NOT NULL,
    `path`                      VARCHAR(500) NULL,
    `size_bytes`                BIGINT NULL,
    `used_bytes`                BIGINT NULL,
    `controller`                VARCHAR(60) NULL,
    `observed_at`               DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_vm_disks` (`vm_id`, `external_id`),
    CONSTRAINT `fk_virt_vm_disks_vm` FOREIGN KEY (`vm_id`) REFERENCES `virt_vms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A VM's network adapters.
CREATE TABLE IF NOT EXISTS `virt_vm_networks` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `vm_id`                     INT NOT NULL,
    `external_id`               VARCHAR(191) NOT NULL,
    `name`                      VARCHAR(255) NULL,
    `switch_name`               VARCHAR(255) NULL,
    `mac_address`               VARCHAR(20) NULL,
    `ip_addresses`              VARCHAR(1000) NULL,
    `vlan_id`                   INT NULL,
    `observed_at`               DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_virt_vm_networks` (`vm_id`, `external_id`),
    CONSTRAINT `fk_virt_vm_networks_vm` FOREIGN KEY (`vm_id`) REFERENCES `virt_vms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where a VM ran, and from when to when (by the reports' observed times): live migration
-- and failover history. One open row (to_observed_at NULL) per VM.
CREATE TABLE IF NOT EXISTS `virt_placements` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `vm_id`                     INT NOT NULL,
    `host_id`                   INT NULL,
    `cluster_id`                INT NULL,
    `from_observed_at`          DATETIME NOT NULL,
    `to_observed_at`            DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_virt_placements_vm` (`vm_id`, `to_observed_at`),
    CONSTRAINT `fk_virt_placements_vm` FOREIGN KEY (`vm_id`) REFERENCES `virt_vms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every report received, applied or not, and what each section came to.
-- scope_key identifies what the report covered (a cluster, the standalone hosts, everything):
-- the same scope, observed time and content again is a replay.
CREATE TABLE IF NOT EXISTS `virt_reports` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `scope_key`                 VARCHAR(191) NOT NULL,
    `observed_at`               DATETIME NOT NULL,
    `received_at`               DATETIME NOT NULL,
    `fingerprint`               CHAR(64) NOT NULL,
    `outcome`                   VARCHAR(20) NOT NULL,
    `sections_json`             TEXT NULL,
    `unreadable_json`           TEXT NULL,
    `collector_json`            TEXT NULL,
    `api_key_id`                INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_virt_reports_scope` (`connection_id`, `scope_key`, `observed_at`),
    CONSTRAINT `fk_virt_reports_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An object that came back with a new identity while one with the same name stopped being
-- seen (a copy-imported VM, a host with a new motherboard). A person decides: same machine
-- (the old record takes the new identity and keeps its history) or different machines.
-- Never decided by FreeITSM, never merged by name.
CREATE TABLE IF NOT EXISTS `virt_identity_reviews` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `connection_id`             INT NOT NULL,
    `tenant_id`                 INT NULL,
    `object_kind`               VARCHAR(10) NOT NULL,
    `old_object_id`             INT NOT NULL,
    `new_object_id`             INT NOT NULL,
    `name`                      VARCHAR(255) NULL,
    `old_external_id`           VARCHAR(100) NULL,
    `new_external_id`           VARCHAR(100) NULL,
    `status`                    VARCHAR(16) NOT NULL DEFAULT 'open',
    `raised_at`                 DATETIME NOT NULL,
    `decided_by_id`             INT NULL,
    `decided_at`                DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_virt_reviews_conn` (`connection_id`, `status`),
    CONSTRAINT `fk_virt_reviews_conn` FOREIGN KEY (`connection_id`) REFERENCES `virt_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #199 Part B: how one connection's estate becomes CIs - which of YOUR classes and relationship
-- types each kind maps to (NULL = that kind is not mapped), whether CI names follow the source,
-- and whether the sync is on. Off until an administrator previews and turns it on.
CREATE TABLE IF NOT EXISTS `virt_cmdb_mappings` (
    `connection_id`        INT NOT NULL,
    `enabled`              TINYINT(1) NOT NULL DEFAULT 0,
    `cluster_class_id`     INT NULL,
    `host_class_id`        INT NULL,
    `vm_class_id`          INT NULL,
    `role_class_id`        INT NULL,
    `member_type_id`       INT NULL,
    `runs_on_ha_type_id`   INT NULL,
    `runs_on_type_id`      INT NULL,
    `role_in_type_id`      INT NULL,
    `sync_names`           TINYINT(1) NOT NULL DEFAULT 1,
    `last_sync_at`         DATETIME NULL,
    `last_sync_summary`    VARCHAR(500) NULL,
    `updated_by_id`        INT NULL,
    `updated_at`           DATETIME NULL,
    PRIMARY KEY (`connection_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #199 Part B: a CI bound to ONE discovered object - "this CI is that VM". One row per PERIOD,
-- closed never deleted (the same shape as asset_ci_links, GH #201): one live binding per CI and per
-- object. virt_object_id is the virt_* row id, which a reviewed rebinding keeps.
CREATE TABLE IF NOT EXISTS `cmdb_object_sources` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `cmdb_object_id`       INT NOT NULL,
    `connection_id`        INT NOT NULL,
    `object_kind`          VARCHAR(10) NOT NULL,
    `virt_object_id`       INT NOT NULL,
    `started_at`           DATETIME NOT NULL,
    `started_by_id`        INT NULL,
    `start_source`         VARCHAR(80) NOT NULL,
    `ended_at`             DATETIME NULL,
    `ended_by_id`          INT NULL,
    `end_source`           VARCHAR(80) NULL,
    `end_reason`           VARCHAR(20) NULL,
    `ci_name`              VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_cmdb_object_sources_ci` (`cmdb_object_id`, `ended_at`),
    KEY `idx_cmdb_object_sources_obj` (`object_kind`, `virt_object_id`, `ended_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #199 Part B: the relationships a discovery sync created, and so may change or remove. Every
-- other relationship - everything a person drew - is never touched.
CREATE TABLE IF NOT EXISTS `cmdb_relationship_sources` (
    `relationship_id`      INT NOT NULL,
    `connection_id`        INT NOT NULL,
    `created_at`           DATETIME NOT NULL,
    PRIMARY KEY (`relationship_id`),
    KEY `idx_cmdb_relationship_sources_conn` (`connection_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #199 Part B: a person's decision about a discovered object that the sync must not decide
-- alone: create_new (despite a same-name CI), leave_unbound, or ci_deleted (its CI was deleted by
-- a person - never recreated until someone says so).
CREATE TABLE IF NOT EXISTS `virt_cmdb_decisions` (
    `object_kind`          VARCHAR(10) NOT NULL,
    `virt_object_id`       INT NOT NULL,
    `connection_id`        INT NOT NULL,
    `decision`             VARCHAR(20) NOT NULL,
    `decided_by_id`        INT NULL,
    `decided_at`           DATETIME NOT NULL,
    PRIMARY KEY (`object_kind`, `virt_object_id`),
    KEY `idx_virt_cmdb_decisions_conn` (`connection_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Web chat widgets (embeddable website chat → tickets)
-- ----------------------------------------------------------

-- The public/embed config for one website chat widget. A widget is the self-hosted
-- twin of a WhatsApp number: it drives exactly one `messaging_channels` row
-- (channel_type='webchat', provider='freeitsm'), so once a visitor's message is
-- ingested it flows through the same ticket membrane, inbox and reply pipeline as
-- every other channel. Company routing and the active flag live on that channel row;
-- this table holds only what the browser widget needs.
--
--   widget_key       the public id embedded in the customer's <script> snippet. NOT a
--                    secret (it ships in page source) — abuse is contained by the
--                    origin allowlist + rate limiting, not by keeping this hidden.
--   allowed_origins  newline-separated list of site origins permitted to embed this
--                    widget (e.g. https://acme.com). Empty = allow any (dev only).
--   require_email    pre-chat gate: when 1, the visitor must give a name + email before
--                    the conversation opens, so every ticket has a real requester.
CREATE TABLE IF NOT EXISTS `webchat_widgets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `channel_id`       INT NOT NULL,
    `widget_key`       VARCHAR(64) NOT NULL,
    `allowed_origins`  LONGTEXT NULL,
    `greeting`         VARCHAR(500) NULL,
    `accent_colour`    VARCHAR(20) NULL,
    `launcher_text`    VARCHAR(60) NULL,
    `offline_message`  VARCHAR(500) NULL,
    `require_email`    TINYINT(1) NOT NULL DEFAULT 1,
    -- Availability: an SLA business-hours calendar defines "open" vs "closed". NULL =
    -- always open. When closed the widget shows offline_message and still takes a ticket.
    `business_calendar_id` INT NULL,
    -- If a reply arrives while the visitor isn't watching the chat, email it to them.
    `email_when_away`  TINYINT(1) NOT NULL DEFAULT 0,
    -- AI answers from the Knowledge base. ai_mode: 'assist' always raises a ticket;
    -- 'deflect' only raises one if the visitor escalates. The two ai_offer_* flags
    -- control which escalation routes the AI presents.
    `ai_enabled`       TINYINT(1) NOT NULL DEFAULT 0,
    `ai_mode`          VARCHAR(10) NOT NULL DEFAULT 'assist',
    `ai_offer_agent`   TINYINT(1) NOT NULL DEFAULT 1,
    `ai_offer_email`   TINYINT(1) NOT NULL DEFAULT 1,
    -- GH #525: how many answers the AI gives before it offers a person instead; 0 = no limit.
    `ai_max_replies`   INT NOT NULL DEFAULT 0,
    -- GH #525: whose name an analyst's reply shows in the chat - their first name, their
    -- full name, or the widget's name (as before 5.20).
    `agent_name_mode`  VARCHAR(10) NOT NULL DEFAULT 'first',
    -- GH #605: may the visitor end the chat (an End chat button, and the AI offers it when
    -- the problem is solved), and the status the ticket takes when they do - only while no
    -- person has been asked for or has joined. NULL = leave the ticket as it is.
    `allow_end_chat`     TINYINT(1) NOT NULL DEFAULT 0,
    `end_chat_status_id` INT NULL,
    -- GH #605: the AI may show pictures from the PUBLIC articles its answer was built from
    -- (served only to that conversation - webchat_answer_images, api/webchat/image.php).
    `show_article_images` TINYINT(1) NOT NULL DEFAULT 0,
    -- Roadmap item 5 stage 2: tell visitors an answer came from AI - an "AI" tag on each AI
    -- answer and a line as the chat opens. ON by default, existing widgets included: people
    -- must be told they are talking to an AI (EU AI Act, article 50).
    `ai_label`           TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webchat_widget_key` (`widget_key`),
    UNIQUE KEY `uq_webchat_widget_channel` (`channel_id`),
    CONSTRAINT `fk_webchat_widget_channel` FOREIGN KEY (`channel_id`) REFERENCES `messaging_channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- External issue trackers (Jira first; GitHub/GitLab/DevOps behind the same contract)
-- ----------------------------------------------------------

-- One configured tracker instance: a Jira site, a GitHub org, an Azure DevOps
-- organisation.
--
-- ⚠️ TENANCY: this is a CONNECTION-shaped table, the same shape as
-- messaging_channels and mailboxes — NOT scoped data and NOT a config list.
--   tenant_id NULL = SHARED: serves every company (an MSP's own Jira).
--   tenant_id set  = PINNED to that one company (a client with their own Jira).
-- So the admin list is deliberately UNFILTERED; what is gated is WRITING (you may
-- only pin to a company you can reach). Do NOT scope reads with
-- activeTenantFilter() — it treats NULL as Default-owned and would hide every
-- shared connection from every client company. See the wiki,
-- Multi-Tenancy-Developer-Guide §1, for all three meanings of NULL.
--
-- ⚠️ A read that returns credentials is the exception to "capabilities guard
-- writes, not reads": the list endpoint must return a has_credentials boolean and
-- never the token itself, exactly as api/messaging/get_channels.php does.
CREATE TABLE IF NOT EXISTS `integration_connections` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `provider`              VARCHAR(20) NOT NULL DEFAULT 'jira',   -- jira | github | gitlab | devops
    `base_url`              VARCHAR(500) NOT NULL,
    `auth_type`             VARCHAR(20) NOT NULL DEFAULT 'api_token', -- api_token | pat | oauth
    -- Encrypted at rest (AES-256-GCM, ENC: prefix) like messaging_channels.credentials.
    `credentials`           LONGTEXT NULL,
    -- Inbound signature secret, also encrypted. NULL while ingress_mode='poll'.
    -- Note this is the OPPOSITE of webhook_deliveries, which deliberately does not
    -- persist its signing secret: outbound signs at enqueue and forgets, inbound
    -- must keep the secret in order to verify.
    `webhook_secret`        VARCHAR(2000) NULL,
    -- 'webhook' needs the provider to reach this install; 'poll' is the
    -- firewalled fallback. Both produce the same canonical events downstream.
    `ingress_mode`          VARCHAR(10) NOT NULL DEFAULT 'poll',
    `inbound_enabled`       TINYINT(1) NOT NULL DEFAULT 0,   -- master "accept updates" switch
    -- Push the ticket's attachments up with the issue. ON by default: on a bug
    -- report the screenshot usually IS the report. Inline images (signatures,
    -- tracking pixels) are never sent — see integrationsTicketAttachments().
    `send_attachments`      TINYINT(1) NOT NULL DEFAULT 1,
    `poll_interval_minutes` INT NOT NULL DEFAULT 5,
    -- The account our token authenticates as, captured at connection test.
    -- Half of echo suppression: an inbound event authored by this identity is our
    -- own write coming back. Populated from V1 even though nothing reads it until
    -- comment sync, because back-filling it later is miserable.
    `account_identity`      VARCHAR(255) NULL,
    `tenant_id`             INT NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `last_poll_datetime`    DATETIME NULL,
    `last_poll_watermark`   VARCHAR(100) NULL,   -- provider-native "changed since" cursor
    `created_by`            INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_integration_connections_tenant` (`tenant_id`),
    KEY `ix_integration_connections_active` (`is_active`),
    CONSTRAINT `fk_integration_connections_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The spine: one row per "our work item ↔ their issue".
--
-- `entity_type` is polymorphic from day one although V1 only ever writes 'ticket'
-- — Problems and Changes cost nothing now and a migration later.
--
-- `external_id` is the provider's STABLE id, not the key: PROJ-412 becomes
-- OPS-412 when a Jira project is renamed, so the key is display only.
--
-- `status_category` is one of todo|in_progress|done|cancelled and is what every
-- decision keys off; `status_name` is raw and for display only. Jira statuses are
-- per-project and freely renamed — branching on the name is the mistake
-- tickets.merged_into_id exists to avoid.
CREATE TABLE IF NOT EXISTS `integration_links` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `connection_id`        INT NOT NULL,
    `entity_type`          VARCHAR(20) NOT NULL DEFAULT 'ticket',  -- ticket | problem | change
    `entity_id`            INT NOT NULL,
    `external_id`          VARCHAR(100) NOT NULL,
    `external_key`         VARCHAR(100) NULL,
    `external_url`         VARCHAR(1000) NULL,
    `status_name`          VARCHAR(100) NULL,
    `status_category`      VARCHAR(20) NULL,
    `assignee_name`        VARCHAR(255) NULL,
    `last_synced_datetime` DATETIME NULL,
    `last_error`           VARCHAR(500) NULL,
    `created_by`           INT NULL,
    `created_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- One issue may legitimately link to two tickets; never twice to the same one.
    UNIQUE KEY `uq_integration_link` (`connection_id`, `external_id`, `entity_type`, `entity_id`),
    KEY `ix_integration_links_entity` (`entity_type`, `entity_id`),
    KEY `ix_integration_links_connection` (`connection_id`),
    CONSTRAINT `fk_integration_links_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What our values mean in the tracker's vocabulary. One row per mapping.
--
-- map_type is 'project' | 'issue_type' | 'priority' (and 'custom' later).
--
-- ⚠️ local_key is DELIBERATELY a string, not a foreign key, because what it points
-- at differs per map_type: a tenant or department for routing, a ticket type id,
-- a priority id. It is namespaced for project routing ('tenant:5', 'dept:3', '*')
-- so one map_type covers both routing dimensions plus the fallback, rather than
-- inventing a second column that is NULL most of the time.
--
-- ⚠️ Deliberately NOT keyed to a project for priorities. Jira priorities are
-- defined per project, but a per-project map would be unmaintainable across
-- dozens of projects, so the map is global and a rejected value falls back to
-- creating the issue WITHOUT that field. Losing a priority is cosmetic; losing
-- the escalation because somebody renamed a priority on one project is not.
CREATE TABLE IF NOT EXISTS `integration_field_maps` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `connection_id`    INT NOT NULL,
    `map_type`         VARCHAR(20) NOT NULL,               -- project | issue_type | priority | custom
    `local_key`        VARCHAR(100) NOT NULL,              -- 'tenant:5' | 'dept:3' | '*' | a local id
    `external_key`     VARCHAR(255) NOT NULL,              -- the tracker's value (project key, issue type name, priority name)
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_integration_field_map` (`connection_id`, `map_type`, `local_key`),
    CONSTRAINT `fk_integration_field_map_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every comment that has crossed between a ticket and its linked issue, in either
-- direction. This is echo suppression: without it, a comment we push to Jira comes
-- back on the next poll, becomes a note, and pushes again — forever.
--
-- ⚠️ uq_integration_comment is not an optimisation, it is THE guarantee that a
-- comment is imported exactly once. The service reads the map first, but that read
-- is check-then-act and two overlapping cron runs would both pass it; the unique
-- key is what makes the second writer lose. Never drop it "because we check first".
--
-- local_note_id is nullable: an outbound comment posted by a workflow has no note
-- behind it, only text.
CREATE TABLE IF NOT EXISTS `integration_comment_map` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `link_id`             INT NOT NULL,
    `direction`           VARCHAR(3) NOT NULL DEFAULT 'in',       -- in | out
    `external_comment_id` VARCHAR(100) NOT NULL,
    `local_note_id`       INT NULL,
    `author_identity`     VARCHAR(255) NULL,                      -- as the tracker names them; compared with connection.account_identity
    `author_name`         VARCHAR(255) NULL,                      -- display only
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_integration_comment` (`link_id`, `external_comment_id`),
    KEY `ix_integration_comment_note` (`local_note_id`),
    CONSTRAINT `fk_integration_comment_link` FOREIGN KEY (`link_id`) REFERENCES `integration_links` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every event Zabbix sent to api/external/zabbix/alert.php, and what was done with it
-- (includes/integrations/zabbix.php). problem_id is Zabbix's {EVENT.ID}: a recovery
-- carries its problem's, which is how it finds the ticket the problem opened.
-- action: created | updated | resolved | recovery_unmatched | error.
CREATE TABLE IF NOT EXISTS `zabbix_events` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `problem_id`        VARCHAR(64) NOT NULL,
    `event_value`       TINYINT NOT NULL DEFAULT 1,                  -- 1 problem, 0 recovery
    `host`              VARCHAR(255) NOT NULL,
    `trigger_name`      VARCHAR(500) NULL,
    `severity`          TINYINT NOT NULL DEFAULT 3,                  -- 0 Not classified .. 5 Disaster
    `ticket_id`         INT NULL,
    `action`            VARCHAR(30) NOT NULL,
    `detail`            VARCHAR(255) NULL,
    `received_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_zabbix_events_problem` (`problem_id`),
    KEY `ix_zabbix_events_received` (`received_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every call 3CX reported to api/external/3cx/crm.php, and what was done with it
-- (includes/integrations/threecx.php). 3CX gives a template no call id, so call_key
-- is a hash of number, start, agent, length and type - the same report twice is
-- recorded once. analyst_id is who the note was written as; user_id the caller.
-- action: noted | created | logged | error.
CREATE TABLE IF NOT EXISTS `threecx_calls` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `call_key`          VARCHAR(80) NOT NULL,
    `call_type`         VARCHAR(20) NOT NULL,                        -- Inbound | Outbound | Missed | Notanswered
    `number`            VARCHAR(50) NOT NULL,
    `agent`             VARCHAR(50) NULL,                            -- the 3CX extension
    `agent_email`       VARCHAR(255) NULL,
    `analyst_id`        INT NULL,
    `user_id`           INT NULL,
    `ticket_id`         INT NULL,
    `duration_seconds`  INT NULL,
    `started_datetime`  DATETIME NULL,                               -- UTC, from 3CX
    `action`            VARCHAR(30) NOT NULL,
    `detail`            VARCHAR(255) NULL,
    `received_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_threecx_calls_key` (`call_key`),
    KEY `ix_threecx_calls_received` (`received_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Microsoft Teams channel alerts (System → Integrations → Microsoft Teams;
-- includes/integrations/msteams.php). One row per Teams channel: its Workflows
-- webhook address (ENCRYPTED, so 2000 wide - see webhook_deliveries.url), which
-- alerts it gets (a JSON list of fixed keys, ticked on the page), the priority
-- an "urgent ticket" alert starts at, and the teams whose tickets it is sent.
-- Every ticked alert IS an ordinary workflow (send_webhook, Teams card format);
-- msteams_channel_workflows says which one, so the page can update or remove
-- exactly its own and never a workflow somebody wrote by hand.
CREATE TABLE IF NOT EXISTS `msteams_channels` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `webhook_url`           VARCHAR(2000) NULL,
    `alerts`                TEXT NULL,                     -- JSON list, e.g. ["every_new","sla_breached"]
    `priority_threshold_id` INT NULL,                      -- "at or above" this priority
    `team_ids`              TEXT NULL,                     -- JSON list of teams.id
    `display_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `msteams_channel_workflows` (
    `channel_id`   INT NOT NULL,
    `alert_key`    VARCHAR(40) NOT NULL,
    `workflow_id`  INT NOT NULL,
    PRIMARY KEY (`channel_id`, `alert_key`),
    KEY `ix_msteams_channel_workflows_workflow` (`workflow_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One website chat conversation. Created when a visitor opens the widget and (if the
-- widget asks for it) gives their name + email. `token` is the browser's capability
-- for THIS conversation — it is stored in the visitor's browser and presented on every
-- send/poll, so knowing it is the only thing that lets you read or post to the chat
-- (the widget key alone can't: it can only START a conversation). `ticket_id` is set
-- lazily on the first message, so one conversation maps to exactly one ticket. visitor_ip
-- is kept only for rate limiting. Rows are disposable once their ticket is closed.
CREATE TABLE IF NOT EXISTS `webchat_conversations` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `channel_id`             INT NOT NULL,
    `token`                  VARCHAR(64) NOT NULL,
    `ticket_id`              INT NULL,
    `visitor_name`           VARCHAR(150) NULL,
    `visitor_email`          VARCHAR(255) NULL,
    `visitor_ip`             VARCHAR(45) NULL,
    `created_datetime`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_activity_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- GH #525: the hand-off to a person - asked for (the AI stops answering), a person
    -- offered once the AI's limit is reached, and the first analyst reply.
    `handoff_datetime`         DATETIME NULL,
    `handoff_offered_datetime` DATETIME NULL,
    `agent_joined_datetime`    DATETIME NULL,
    -- GH #605: the AI offered to end the chat, and the visitor ended it (no more messages).
    `end_offered_datetime`     DATETIME NULL,
    `ended_datetime`           DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webchat_conversation_token` (`token`),
    KEY `ix_webchat_conversation_channel` (`channel_id`),
    KEY `ix_webchat_conversation_ticket` (`ticket_id`),
    CONSTRAINT `fk_webchat_conversation_channel` FOREIGN KEY (`channel_id`) REFERENCES `messaging_channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The chat transcript held BEFORE (and if) a conversation becomes a ticket — used in AI
-- 'deflect' mode, where the AI can answer without ever raising a ticket. `sender` is
-- 'visitor', 'ai', 'agent' or 'system'. When the visitor escalates, these rows are the
-- source for the ticket's opening message + the full-chat-log .txt attachment. Once a
-- ticket exists the ticket's own `emails` thread takes over (this table is not written
-- to for plain, AI-off widgets — those go straight to the ticket).
CREATE TABLE IF NOT EXISTS `webchat_messages` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `conversation_id`  INT NOT NULL,
    `sender`           VARCHAR(10) NOT NULL DEFAULT 'visitor',
    `body`             LONGTEXT NULL,
    -- When an agent reply (stored in `emails`) is mirrored into this transcript so the
    -- visitor's widget can show it, this holds the source emails.id (dedup key). NULL for
    -- native visitor/ai/system rows.
    `source_email_id`  INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_webchat_messages_conversation` (`conversation_id`),
    CONSTRAINT `fk_webchat_messages_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `webchat_conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_recordings` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `ticket_id`           INT NULL,
    -- Which message the recording came with. NULL = the ticket's opening
    -- message (how every recording behaved before replies could carry one).
    `email_id`            INT NULL,
    `recorded_by_user_id` INT NULL,
    `filename`            VARCHAR(255) NOT NULL,
    `original_filename`   VARCHAR(255) NULL,
    `content_type`        VARCHAR(100) NOT NULL,
    `file_path`           VARCHAR(500) NOT NULL,
    `file_size`           INT NOT NULL,
    `duration_seconds`    INT NULL,
    `has_audio`           TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_ticket_recordings_ticket_id` (`ticket_id`),
    KEY `ix_ticket_recordings_pending` (`ticket_id`, `created_at`),
    CONSTRAINT `fk_ticket_recordings_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    -- SET NULL, not CASCADE: if a message is ever removed the video should fall
    -- back to the ticket, not be destroyed with it.
    CONSTRAINT `fk_ticket_recordings_email` FOREIGN KEY (`email_id`) REFERENCES `emails` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ticket_recordings_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mailbox_email_whitelist` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `mailbox_id`        INT NOT NULL,
    `entry_type`        VARCHAR(10) NOT NULL,
    `entry_value`       VARCHAR(255) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_mew_mailbox` FOREIGN KEY (`mailbox_id`) REFERENCES `target_mailboxes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mailbox_activity_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `mailbox_id`        INT NOT NULL,
    `action`            VARCHAR(20) NOT NULL,
    `from_address`      VARCHAR(255) NOT NULL,
    `from_name`         VARCHAR(255) NULL,
    `subject`           VARCHAR(500) NULL,
    `reason`            VARCHAR(255) NULL,
    `ticket_id`         INT NULL,
    `processing_log`    TEXT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_mal_mailbox` FOREIGN KEY (`mailbox_id`) REFERENCES `target_mailboxes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per directory sync RUN. Follows email_send_log's principle: record the
-- attempt, not just the success, because a sync that did nothing and a sync that
-- never ran look identical afterwards otherwise.
--
-- `mode` distinguishes a preview from a real run. Previews are logged too — what
-- somebody was shown before they pressed the button is worth being able to check
-- when the result surprises them.
CREATE TABLE IF NOT EXISTS `directory_sync_runs` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `provider_id`        INT NOT NULL,
    `mode`               VARCHAR(10) NOT NULL DEFAULT 'live',      -- live | preview
    -- running | ok | stopped | failed.  'stopped' is the sanity brake: not an
    -- error, a refusal. Kept distinct so "we protected you" never reads as
    -- "something broke".
    `status`             VARCHAR(12) NOT NULL DEFAULT 'running',
    `started_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime`  DATETIME NULL,
    `seen_count`         INT NOT NULL DEFAULT 0,
    `created_count`      INT NOT NULL DEFAULT 0,
    `updated_count`      INT NOT NULL DEFAULT 0,
    `adopted_count`      INT NOT NULL DEFAULT 0,
    `deactivated_count`  INT NOT NULL DEFAULT 0,
    `conflict_count`     INT NOT NULL DEFAULT 0,
    `error_count`        INT NOT NULL DEFAULT 0,
    `message`            TEXT NULL,
    `triggered_by_analyst_id` INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_dsr_provider` (`provider_id`, `started_datetime`),
    KEY `idx_dsr_status` (`status`),
    CONSTRAINT `fk_dsr_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a run did to each PERSON. "47 updated" is a number; this is the answer to
-- "updated how, and who?", which is the only version anybody can act on.
CREATE TABLE IF NOT EXISTS `directory_sync_entries` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `run_id`             INT NOT NULL,
    -- create | update | adopt | deactivate | conflict | skip | error | unchanged
    `action`             VARCHAR(16) NOT NULL,
    -- NULL on a preview (nobody was created yet) and on a skip.
    `user_id`            INT NULL,
    `directory_username` VARCHAR(255) NULL,
    `display_name`       VARCHAR(255) NULL,
    -- Human-readable: which fields changed, or why nothing happened.
    `detail`             VARCHAR(1000) NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_dse_run` (`run_id`, `action`),
    KEY `idx_dse_user` (`user_id`),
    -- The run owns its entries; deleting the provider takes both with it.
    CONSTRAINT `fk_dse_run` FOREIGN KEY (`run_id`) REFERENCES `directory_sync_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Groups imported from a directory (Microsoft Entra ID today; see
-- includes/entra_sync.php). Never deleted: a group that leaves the import scope
-- is marked inactive and keeps its last known members, the same rule people get.
CREATE TABLE IF NOT EXISTS `directory_groups` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `provider_id`         INT NOT NULL,
    -- The source's own id for the group (an Entra object id). Survives renames.
    `external_id`         VARCHAR(255) NOT NULL,
    `display_name`        VARCHAR(255) NOT NULL,
    `description`         VARCHAR(1000) NULL,
    `mail`                VARCHAR(255) NULL,
    -- security | mail-security | microsoft365 | distribution
    `group_kind`          VARCHAR(20) NULL,
    `member_count`        INT NOT NULL DEFAULT 0,
    `is_active`           TINYINT(1) NOT NULL DEFAULT 1,
    -- GH #505: what Microsoft will refuse to change - a group synced from on-premises AD,
    -- and a role-assignable one. NULL = not read yet.
    `on_prem_synced`      TINYINT(1) NULL,
    `role_assignable`     TINYINT(1) NULL,
    -- GH #505 stage 2: an Active Directory group's distinguished name - where a write goes.
    `ldap_dn`             VARCHAR(1000) NULL,
    `last_seen_in_source` DATETIME NULL,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_directory_groups_ext` (`provider_id`, `external_id`),
    KEY `idx_directory_groups_name` (`display_name`),
    CONSTRAINT `fk_directory_groups_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who is in each imported group. Transitive: members of nested groups count.
-- Only people FreeITSM holds are linked; the group's own member_count may be higher.
CREATE TABLE IF NOT EXISTS `directory_group_members` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `group_id`         INT NOT NULL,
    `user_id`          INT NOT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_directory_group_member` (`group_id`, `user_id`),
    KEY `idx_directory_group_members_user` (`user_id`),
    CONSTRAINT `fk_dgm_group` FOREIGN KEY (`group_id`) REFERENCES `directory_groups` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dgm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every attempt to write a contact BACK to a CardDAV address book — succeeded,
-- refused, or failed.
--
-- The attempt, not the success. When an operator says "it isn't writing", the
-- difference between "we never tried", "the server said no" and "we refused on
-- purpose because their copy had changed" is the whole diagnosis, and none of it
-- is recoverable afterwards without this.
--
-- Not folded into directory_sync_runs: a write-back is one contact triggered by
-- one person saving one form, and a synthetic run per save would make the import
-- history unreadable.
CREATE TABLE IF NOT EXISTS `carddav_write_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `provider_id`       INT NOT NULL,
    -- NULL once the person is deleted; display_name is kept so the row still
    -- says who it was about.
    `user_id`           INT NULL,
    `display_name`      VARCHAR(255) NULL,
    -- ok | conflict | failed | skipped. `conflict` is distinct from `failed`
    -- for the same reason the import keeps 'stopped' apart: refusing to
    -- overwrite somebody is the feature working, not breaking.
    `outcome`           VARCHAR(12) NOT NULL,
    `fields`            VARCHAR(255) NULL,
    `http_status`       INT NULL,
    -- The server's own words, verbatim and truncated rather than summarised.
    `server_response`   TEXT NULL,
    `message`           VARCHAR(1000) NULL,
    `triggered_by_analyst_id` INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cdwl_provider` (`provider_id`, `created_datetime`),
    KEY `idx_cdwl_user` (`user_id`),
    CONSTRAINT `fk_cdwl_provider` FOREIGN KEY (`provider_id`) REFERENCES `auth_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Documents that can be attached to anything (GH discussion #76).
--
-- A document is EITHER a file FreeITSM holds OR a link to an external DMS, so the
-- two live in one table with a `kind` — a user sees one list either way, and
-- splitting a table later is mechanical where merging two is not.
--
-- ⚠️ There are deliberately NO permission columns. A document is visible if you
-- can see at least one thing it is attached to, resolved at query time from the
-- parent. Storing visibility here would go stale the moment a permission changed.
-- See includes/documents.php.
CREATE TABLE IF NOT EXISTS `documents` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `kind`              VARCHAR(8) NOT NULL DEFAULT 'file',
    `title`             VARCHAR(255) NOT NULL,
    `description`       TEXT NULL,
    `storage_key`       VARCHAR(255) NULL,
    `original_name`     VARCHAR(255) NULL,
    `mime_type`         VARCHAR(100) NULL,
    `size_bytes`        BIGINT NULL,
    `content_hash`      CHAR(64) NULL,
    `external_url`      VARCHAR(2048) NULL,
    `tenant_id`         INT NULL,
    `uploaded_by_id`    INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL,
    `deleted_datetime`  DATETIME NULL,
    -- GH #287: a REST client's own name for an upload, so a retry whose result was
    -- uncertain returns the same document instead of a second copy. Per uploader.
    `client_reference`  VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    -- GH #303: kind 'files' = a link to this Files item; opened through Files and its
    -- folder permissions (files/?item=ID), never served or sent from here.
    `files_item_id`     INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_documents_client_reference` (`uploaded_by_id`, `client_reference`),
    KEY `idx_documents_hash` (`content_hash`),
    KEY `idx_documents_tenant` (`tenant_id`),
    FULLTEXT KEY `ft_documents` (`title`,`description`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What each document is attached to. A ROW rather than a column on `documents`,
-- so one document can belong to several things without a migration — and so that
-- deleting a parent removes the LINK, never the file somebody else is still using.
CREATE TABLE IF NOT EXISTS `document_links` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `document_id`       INT NOT NULL,
    `parent_type`       VARCHAR(32) NOT NULL,
    `parent_id`         INT NOT NULL,
    `linked_by_id`      INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Knowledge articles only: downloadable from the portal's Help Centre (GH #177).
    `show_in_help_centre` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_document_links` (`document_id`,`parent_type`,`parent_id`),
    KEY `idx_document_links_parent` (`parent_type`,`parent_id`),
    KEY `idx_document_links_doc` (`document_id`),
    CONSTRAINT `fk_document_links_document` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-company answers to settings that otherwise live install-wide in
-- system_settings (discussion #72). A company with NO ROW here is not "off" — it
-- follows the install default, which is what keeps this invisible on a
-- single-company install. See includes/tenant_settings.php.
CREATE TABLE IF NOT EXISTS `tenant_settings` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `setting_key`       VARCHAR(100) NOT NULL,
    `setting_value`     TEXT NULL,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_setting` (`tenant_id`,`setting_key`),
    CONSTRAINT `fk_tenant_settings_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extracted text for an attached document, so its CONTENTS are searchable and
-- not merely its title. Separate from attachment_text because that table's key
-- is an email-attachment id; the shared part is the extractor, not the queue.
CREATE TABLE IF NOT EXISTS `document_text` (
    `document_id`        INT NOT NULL,
    `status`             VARCHAR(16) NOT NULL,
    `extractor`          VARCHAR(20) NULL,
    `extracted_text`     LONGTEXT NULL,
    `chars`              INT NOT NULL DEFAULT 0,
    `extracted_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`document_id`),
    KEY `ix_document_text_status` (`status`),
    CONSTRAINT `fk_document_text_document` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who fetched which document, and when. Written at the download endpoint, which
-- is the only way to obtain a document and therefore the only place that can
-- honestly claim to have seen every access.
CREATE TABLE IF NOT EXISTS `document_access_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    -- #627: NULL for a ticket message's file (email_attachment_id), which is not a document.
    `document_id`       INT NULL,
    `email_attachment_id` INT NULL,
    `analyst_id`        INT NULL,
    `action`            VARCHAR(12) NOT NULL DEFAULT 'download',
    `ip_address`        VARCHAR(45) NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- GH #287: which API key (NULL = in the app) and how many bytes went out - the
    -- download guard counts a key's last hour from these.
    `api_key_id`        INT NULL,
    `bytes`             BIGINT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_document_access_doc` (`document_id`),
    KEY `idx_document_access_key` (`api_key_id`, `created_datetime`),
    CONSTRAINT `fk_document_access_document` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbound counterpart to mailbox_activity_log: one row per send ATTEMPT, so a
-- failure is visible in the UI instead of only in the PHP error log. `route` says
-- which part of FreeITSM asked for the send; provider/auth_mode are recorded on the
-- row because they are what most sending faults turn out to hinge on.
CREATE TABLE IF NOT EXISTS `email_send_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `mailbox_id`        INT NULL,
    `ticket_id`         INT NULL,
    `route`             VARCHAR(30) NOT NULL,
    `provider`          VARCHAR(20) NULL,
    `auth_mode`         VARCHAR(20) NULL,
    `to_address`        VARCHAR(255) NOT NULL,
    `subject`           VARCHAR(500) NULL,
    `status`            VARCHAR(10) NOT NULL,
    `error_message`     TEXT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_esl_mailbox` (`mailbox_id`, `created_datetime`),
    KEY `idx_esl_status` (`status`, `created_datetime`),
    KEY `idx_esl_ticket` (`ticket_id`),
    CONSTRAINT `fk_esl_mailbox` FOREIGN KEY (`mailbox_id`) REFERENCES `target_mailboxes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_email_templates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `event_trigger`     VARCHAR(50) NOT NULL,
    `subject_template`  VARCHAR(500) NOT NULL,
    `body_template`     LONGTEXT NOT NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An analyst's email signatures (discussion #80). Per analyst always — there is no
-- shared signature, because a signature is a person signing their own name. Several
-- are allowed and exactly one is the default: the default is inserted without being
-- asked for, so an analyst who wants only one never has to choose.
CREATE TABLE IF NOT EXISTS `analyst_signatures` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `body`             LONGTEXT NOT NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sig_analyst` (`analyst_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which senders an email template applies to (discussion #80). A template with no
-- rows here applies to everyone, which is the state a new template starts in — so
-- there is always a catch-all unless one is deliberately removed. match_type is
-- 'address' or 'domain'; selection is by specificity, never by display_order.
CREATE TABLE IF NOT EXISTS `ticket_email_template_rules` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `template_id`       INT NOT NULL,
    `match_type`        VARCHAR(10) NOT NULL,
    `match_value`       VARCHAR(255) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_tmpl` (`template_id`),
    KEY `idx_match` (`match_type`, `match_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Canned responses an analyst inserts into a reply by hand. Distinct from
-- ticket_email_templates above (automated mail the system sends on an event).
-- analyst_id NULL = a shared team template; set = that analyst's private one.
-- tenant_id  NULL = a global default (the config meaning, as ticket_types).
CREATE TABLE IF NOT EXISTS `ticket_reply_templates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `body`              LONGTEXT NOT NULL,
    `analyst_id`        INT NULL,
    `tenant_id`         INT NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_reply_tpl_analyst` (`analyst_id`),
    KEY `idx_reply_tpl_tenant` (`tenant_id`),
    CONSTRAINT `fk_reply_tpl_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reply_tpl_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #565: which departments a SHARED reply template is shown on. No rows = every
-- ticket (today's behaviour). Rows = tickets in those departments come first in the
-- reply window; on other tickets it is folded under "Other departments", never hidden.
CREATE TABLE IF NOT EXISTS `ticket_reply_template_departments` (
    `template_id`       INT NOT NULL,
    `department_id`     INT NOT NULL,
    PRIMARY KEY (`template_id`, `department_id`),
    KEY `idx_reply_tpl_dept_department` (`department_id`),
    CONSTRAINT `fk_reply_tpl_dept_template` FOREIGN KEY (`template_id`) REFERENCES `ticket_reply_templates` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reply_tpl_dept_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #564: an analyst suggests one of their private reply templates for everyone.
-- name/body are a COPY taken when it was suggested, so editing or deleting the private
-- template afterwards changes nothing waiting for a decision. department_ids is a JSON
-- list (empty = every ticket). status: pending | accepted | declined.
CREATE TABLE IF NOT EXISTS `ticket_reply_template_suggestions` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `template_id`         INT NULL,
    `analyst_id`          INT NULL,
    `name`                VARCHAR(100) NOT NULL,
    `body`                LONGTEXT NOT NULL,
    `department_ids`      TEXT NULL,
    `note`                VARCHAR(500) NULL,
    `status`              VARCHAR(20) NOT NULL DEFAULT 'pending',
    `decided_by`          INT NULL,
    `decided_datetime`    DATETIME NULL,
    `decline_reason`      VARCHAR(500) NULL,
    `shared_template_id`  INT NULL,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_reply_tpl_sugg_status` (`status`),
    KEY `idx_reply_tpl_sugg_template` (`template_id`),
    KEY `idx_reply_tpl_sugg_analyst` (`analyst_id`),
    CONSTRAINT `fk_reply_tpl_sugg_template` FOREIGN KEY (`template_id`) REFERENCES `ticket_reply_templates` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_reply_tpl_sugg_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #563: a reply or forward an analyst started and has not sent yet - kept so they
-- can close the window, check something and carry on. One per analyst, ticket and
-- mode ('reply' | 'forward'); only its author ever reads it. Deleted when it is sent
-- or discarded. Attachments are not kept (Tickets -> Settings -> "Keep unsent replies
-- as drafts" switches the whole thing off).
CREATE TABLE IF NOT EXISTS `ticket_reply_drafts` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `ticket_id`         INT NOT NULL,
    `mode`              VARCHAR(10) NOT NULL,
    `to_addresses`      VARCHAR(2000) NULL,
    `cc_addresses`      VARCHAR(2000) NULL,
    `subject`           VARCHAR(255) NULL,
    `body`              LONGTEXT NULL,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_reply_drafts` (`analyst_id`, `ticket_id`, `mode`),
    KEY `idx_ticket_reply_drafts_ticket` (`ticket_id`),
    CONSTRAINT `fk_reply_drafts_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reply_drafts_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_csat_responses` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `ticket_id`          INT NOT NULL,
    `token`              VARCHAR(64) NOT NULL,
    `sent_datetime`      DATETIME NULL,
    `responded_datetime` DATETIME NULL,
    `rating`             TINYINT NULL,
    `comment`            TEXT NULL,
    `analyst_id`         INT NULL,
    `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- PR #166: a request asked IN A CHAT records which chat (channel + the
    -- customer's from_address), so a reply there can only ever answer a request
    -- sent to that customer on that channel. NULL = an emailed survey.
    `channel_id`         INT NULL,
    `channel_from`       VARCHAR(255) NULL,
    -- GH #301: the optional one reminder, and the site address the link used (for a reminder sent by a background job)
    `reminder_sent_datetime` DATETIME NULL,
    `link_base`          VARCHAR(255) NULL,
    `token_is_hash`      TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = `token` is the link token's SHA-256 (includes/csat.php)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_csat_token` (`token`),
    KEY `ix_ticket_csat_ticket_id` (`ticket_id`),
    KEY `ix_ticket_csat_responded` (`responded_datetime`),
    KEY `ix_ticket_csat_channel` (`channel_id`, `channel_from`),
    CONSTRAINT `fk_ticket_csat_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_csat_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #301: surveys held back by Tickets -> Settings -> CSAT -> "Delay before sending".
-- One row per ticket (a second close moves its due time); cron/csat_delayed.php sends
-- each once due, if the ticket is still closed, and removes it.
-- GH #277: analysts WATCHING a ticket - told about it as if it were theirs, through their
-- own preferences, for the events Tickets -> Settings -> General ticks. Put there by
-- hand (themselves, or a colleague with write access), never inferred from activity.
CREATE TABLE IF NOT EXISTS `ticket_watchers` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `ticket_id`        INT NOT NULL,
    `analyst_id`       INT NOT NULL,                    -- who watches
    `added_by_id`      INT NULL,                        -- who put them there (themselves, a colleague; NULL = the API with no analyst)
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_watchers` (`ticket_id`, `analyst_id`),
    KEY `ix_ticket_watchers_analyst` (`analyst_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #432: end users copied on a ticket's emails (PARTICIPANTS). Reply pre-fills them in
-- Cc; Tickets -> Settings -> General chooses which automatic emails copy them. Never the
-- requester, never on a confidential ticket. A person's participations go with them
-- when they are deleted (USER_DELETE_CASCADE in includes/users.php).
CREATE TABLE IF NOT EXISTS `ticket_participants` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `ticket_id`        INT NOT NULL,
    `user_id`          INT NOT NULL,
    -- who added them; NULL = the API with no analyst
    `added_by_id`      INT NULL,
    -- 'analyst' (the ticket page) | 'api' (REST)
    `source`           VARCHAR(20) NOT NULL DEFAULT 'analyst',
    `added_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_participants` (`ticket_id`, `user_id`),
    -- No foreign key, as ticket_watchers: Database Verification adds none, so an
    -- upgraded install would never have had it. A person's rows go with them through
    -- USER_DELETE_CASCADE (includes/users.php).
    KEY `ix_ticket_participants_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `csat_queue` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `ticket_id`        INT NOT NULL,
    `due_datetime`     DATETIME NOT NULL,               -- UTC
    `analyst_id`       INT NULL,                        -- who closed it; stored on the survey as for an immediate send
    `link_base`        VARCHAR(255) NULL,               -- the site address it was closed from, for the survey link when none is configured
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_csat_queue_ticket` (`ticket_id`),
    KEY `ix_csat_queue_due` (`due_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_rota_shifts` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `start_time`        TIME NOT NULL,
    `end_time`          TIME NOT NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rota_locations` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rota_locations_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `rota_locations` (`name`, `colour`, `is_default`, `display_order`) VALUES
    ('Office', '#1a73e8', 1, 10),
    ('WFH',    '#1e8e3e', 0, 20);

CREATE TABLE IF NOT EXISTS `ticket_rota_entries` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `rota_date`         DATE NOT NULL,
    `shift_id`          INT NOT NULL,
    `location_id`       INT NULL,
    `is_on_call`        TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_date` (`analyst_id`, `rota_date`),
    KEY `ix_rota_entries_location_id` (`location_id`),
    CONSTRAINT `fk_rota_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_rota_shift` FOREIGN KEY (`shift_id`) REFERENCES `ticket_rota_shifts` (`id`),
    CONSTRAINT `fk_rota_location` FOREIGN KEY (`location_id`) REFERENCES `rota_locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Assets
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `asset_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    -- Discussion #521: the {TYPE} code in generated asset tags (PC, SVR). NULL = the first
    -- three letters of the name. Types may share a code - then they share a counter.
    `tag_code`          VARCHAR(10) NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    -- The glyph shown beside every asset of this type (#1146). Points at the
    -- SAME library the CMDB's classes use (`cmdb_icons`) rather than a second
    -- one: a printer must not look different depending on which module you are
    -- in, and the 66 glyphs already there were paid for and half-unused.
    -- NULL = no icon, which is every type until somebody picks one.
    `icon_id`           INT NULL,
    -- GH #201: the CMDB class an asset of this type becomes through "Create linked CI".
    -- NULL = not mapped (no button). It never creates a CI by itself. No foreign key:
    -- a class deleted or deactivated later simply reads as no mapping.
    `cmdb_class_id`     INT NULL,
    -- Multi-tenancy: NULL = global default type (shared by every company); set =
    -- a type a company added for itself. Existing rows stay NULL, so a
    -- single-company install is unaffected. (Config meaning of tenant_id: NULL =
    -- global default — unlike scoped data tables where NULL means "unrouted".)
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    -- Per-scope name uniqueness (a company may hold a type whose name matches a
    -- global default). Global-name dedup is enforced in the API, since NULL
    -- tenant_id rows aren't de-duped by a unique key.
    UNIQUE KEY `uq_asset_types_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_status_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    -- 1 = an asset in this status has left the estate (retired, disposed,
    -- transferred): it leaves the default lists, counts and alerts, and the
    -- asset is stamped with retired_datetime. Off by default - nothing changes
    -- until somebody ticks it (includes/asset_retirement.php).
    `is_retired`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    -- Multi-tenancy: NULL = global default status; set = a company's own. See
    -- asset_types above for the tenant_id config convention.
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_status_types_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Arbitrary-depth physical location tree (adjacency list). A NULL parent_id is
-- a root; any node can have children, so each branch nests as deep as needed
-- (e.g. UK > London > Office 1). The self-referencing FK is RESTRICT, so a
-- parent can't be deleted while it still has children.
CREATE TABLE IF NOT EXISTS `asset_locations` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `parent_id`         INT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    -- Multi-tenancy: SCOPED DATA, not a config list. A company's physical sites
    -- are entirely its own — there is no such thing as a shared office — so this
    -- scopes like `assets` (activeTenantFilter): the Default company owns the
    -- pre-existing NULL rows, and a client company sees only its own. Deleting a
    -- company CASCADEs its locations away rather than promoting them to NULL,
    -- which would hand them to Default. Assets pointing at a deleted location
    -- fall back to none via fk_assets_location (ON DELETE SET NULL).
    `tenant_id`         INT NULL,
    -- 2.6.0: SHARED across companies, the one exception to the rule above (a
    -- data centre or head office several clients' kit sits in). A shared row
    -- has tenant_id NULL, so it belongs to no single company and survives any
    -- company being deleted. Its parent must be shared too. Only an analyst who
    -- can reach every company may change one. See includes/asset_locations.php.
    `is_shared`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_asset_locations_parent` (`parent_id`),
    CONSTRAINT `fk_asset_locations_parent` FOREIGN KEY (`parent_id`) REFERENCES `asset_locations` (`id`),
    CONSTRAINT `fk_asset_locations_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `assets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `hostname`          VARCHAR(50) NULL,
    `manufacturer`      VARCHAR(50) NULL,
    `model`             VARCHAR(50) NULL,
    `memory`            BIGINT NULL,
    `service_tag`       VARCHAR(50) NULL,
    `operating_system`  VARCHAR(50) NULL,
    `feature_release`   VARCHAR(10) NULL,
    `build_number`      VARCHAR(50) NULL,
    `cpu_name`          VARCHAR(250) NULL,
    `speed`             BIGINT NULL,
    `bios_version`      VARCHAR(20) NULL,
    `first_seen`        DATETIME NULL,
    `last_seen`         DATETIME NULL,
    `asset_type_id`     INT NULL,
    `asset_status_id`   INT NULL,
    `location_id`       INT NULL,
    `domain`            VARCHAR(100) NULL,
    `logged_in_user`    VARCHAR(100) NULL,
    `last_boot_utc`     DATETIME NULL,
    `tpm_version`       VARCHAR(50) NULL,
    `bitlocker_status`  VARCHAR(20) NULL,
    `gpu_name`          VARCHAR(250) NULL,
    -- Procurement & warranty (Snipe-IT-style lifecycle fields)
    `purchase_date`     DATE NULL,
    `purchase_cost`     DECIMAL(12,2) NULL,
    -- GH #403: whether purchase_cost includes tax. 'net' / 'gross'; NULL = not specified
    -- (every amount entered before 5.7.0 - its basis cannot be guessed).
    `purchase_cost_basis` VARCHAR(5) NULL,
    `supplier_id`       INT NULL,
    `cost_centre_id`    INT NULL,   -- GH #160: the cost centre it is charged to (fk added by db_verify)
    `order_number`      VARCHAR(100) NULL,
    `warranty_expiry`   DATE NULL,
    -- Leased kit. Ed's original lifecycle brief said "warranty/lease expiries"
    -- and only warranty was built; this is the other half. Kept as a plain
    -- date beside the warranty one rather than a lease RECORD (lessor, cost,
    -- schedule) because the question actually being asked is "what do I have
    -- to give back, and when" - and the warranty machinery already answers
    -- that shape of question on the dashboard and in the calendar.
    `lease_start`       DATE NULL,   -- when a leased asset's lease began (3.5.0)
    `lease_expiry`      DATE NULL,
    -- When the asset moved into a retired status (asset_status_types.is_retired)
    -- and why - "Transferred to the Ministry of Education". Set and cleared by
    -- AssetsService with the status, never typed on its own.
    `retired_datetime`  DATETIME NULL,
    `retired_reason`    VARCHAR(255) NULL,
    -- Multi-tenancy (SCOPED DATA, not config): the company this asset belongs to.
    -- NULL = the Default company (existing installs stay NULL, so a single-company
    -- install is unaffected). Agent ingest derives it from the API key's tenant_id;
    -- hostname uniqueness is enforced PER COMPANY in application code (two clients
    -- may each legitimately have a "LAPTOP-01").
    `tenant_id`         INT NULL,
    -- QR labels (#935). `asset_tag` is the human-readable number printed on the
    -- label ("LT0001") and is unique PER COMPANY — enforced in application code,
    -- exactly as hostname is, and for the same reason plus one more: a UNIQUE
    -- (tenant_id, asset_tag) index would NOT hold for the Default company,
    -- because MySQL treats NULLs as distinct in a unique index, so two default
    -- assets could both be LT0001 while the index looked like it was guarding
    -- them. A unique index that silently doesn't apply is worse than none.
    `asset_tag`         VARCHAR(64) NULL,
    -- What the QR actually encodes: an opaque token, install-wide unique, minted
    -- on first label print. Deliberately NOT the id (…/a/4711 invites 4712) and
    -- deliberately NOT the asset tag (two companies may both use LT0001).
    `qr_token`          VARCHAR(64) NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_assets_location` (`location_id`),
    KEY `idx_assets_supplier` (`supplier_id`),
    KEY `idx_assets_cost_centre` (`cost_centre_id`),
    KEY `idx_assets_tenant` (`tenant_id`),
    -- Lookup only. See the asset_tag comment for why this one is NOT unique.
    KEY `idx_assets_tag` (`tenant_id`, `asset_tag`),
    KEY `idx_assets_tenant_service_tag` (`tenant_id`, `service_tag`),
    -- This one IS safe to make unique: the token is install-wide and never NULL
    -- once minted, so there is no NULL-distinctness trap.
    UNIQUE KEY `uq_assets_qr_token` (`qr_token`),
    CONSTRAINT `fk_assets_location` FOREIGN KEY (`location_id`) REFERENCES `asset_locations` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_assets_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
    -- fk_assets_supplier (supplier_id -> suppliers.id) is added in db_verify.php:
    -- the suppliers table is defined later in this file, so the FK can't be inline here.
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Counters for generated asset tags (PR #164) - the same shape, and claimed the
-- same way, as ticket_number_counters: one atomic upsert, never read-then-write.
-- counter_key is 'asset' (counting once across companies) or 'asset:co<id>'
-- (each company on its own; 0 = the Default company, so the key is never NULL).
-- next_value holds the LAST number issued. See includes/services/asset_tags.php.
CREATE TABLE IF NOT EXISTS `asset_tag_counters` (
    `counter_key`       VARCHAR(64) NOT NULL,
    `next_value`        BIGINT NOT NULL DEFAULT 1,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`counter_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Asset label designs (GH #229). A design is what one label looks like (items
-- placed in mm, design_json) on a stock (stock_json): a tape or roll, one label
-- per page, or a sheet of labels in rows and columns. Printing makes a PDF at the
-- stock's exact size. Slice 1 designs come from a template whose items are worked
-- out from the company's label settings at print time; the designer (slice 2)
-- saves its own items. tenant_id is the company; NULL = every company. One
-- is_default per company: what Print label uses unless another is picked. version
-- moves on every save, so two people cannot silently overwrite each other.
-- See includes/asset_label_designs.php and wiki Asset-Label-Designer-Design.
CREATE TABLE IF NOT EXISTS `asset_label_designs` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `stock_json`       TEXT NOT NULL,
    `design_json`      MEDIUMTEXT NOT NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `version`          INT NOT NULL DEFAULT 1,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_by`       INT NULL,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ald_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonts uploaded for labels (GH #229): a brand font, or one for a language the
-- bundled Noto Sans does not cover. Checked to be a real TTF / OTF / WOFF / WOFF2
-- from its first bytes, stored under system/uploads/label-fonts with a name of
-- our making, and served only through api/assets/label_font.php (company-scoped).
-- A font in use by a design cannot be deleted.
CREATE TABLE IF NOT EXISTS `asset_label_fonts` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `original_name`    VARCHAR(255) NULL,
    `stored_name`      VARCHAR(100) NOT NULL,
    `format`           VARCHAR(10) NOT NULL,                -- ttf | otf | woff | woff2
    `size_bytes`       INT NOT NULL DEFAULT 0,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_alf_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who is holding an asset.
--
-- EITHER a requester (`user_id`) OR a member of the desk (`analyst_id`), never
-- both and never neither. AssetsService enforces that; the database cannot,
-- because a CHECK across two columns is not portable to every MySQL version
-- this product supports.
--
-- 🔴 `user_id` IS NULLABLE, AND WAS NOT. Assets could only be assigned to a
-- requester, and analysts are not requesters - on a real install most of the
-- desk had no `users` row at all, so an analyst holding a laptop simply could
-- not be recorded. Relaxing the rule cannot invalidate an existing row, because
-- every existing row already has a user.
--
-- ⚠️ TWO unique keys, one per kind of holder. MySQL permits repeated NULLs in a
-- unique key, so `uq_user_asset` no longer constrains analyst rows at all (their
-- user_id is NULL) and would have let the same analyst be given the same asset
-- any number of times. `uq_analyst_asset` is what actually stops that.
CREATE TABLE IF NOT EXISTS `users_assets` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `user_id`                   INT NULL,
    `analyst_id`                INT NULL,
    `asset_id`                  INT NOT NULL,
    `assigned_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `assigned_by_analyst_id`    INT NULL,
    `notes`                     VARCHAR(500) NULL,
    `expected_return_date`      DATE NULL,
    `assigned_source`           VARCHAR(16) NULL,   -- AssetAssignmentSource (GH #335); NULL = from before the column
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_asset` (`user_id`, `asset_id`),
    UNIQUE KEY `uq_analyst_asset` (`analyst_id`, `asset_id`),
    CONSTRAINT `fk_users_assets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_users_assets_holder_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_users_assets_analyst` FOREIGN KEY (`assigned_by_analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Check-in / check-out custody trail. One row per checkout (assign) and checkin
-- (unassign) event, with the user name snapshotted so history survives a user
-- being deleted. expected_return_date carries the due-back date at checkout.
CREATE TABLE IF NOT EXISTS `asset_checkout_log` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `asset_id`              INT NOT NULL,
    `user_id`               INT NULL,
    `user_name`             VARCHAR(150) NULL,
    `action`                VARCHAR(10) NOT NULL,
    `expected_return_date`  DATE NULL,
    `analyst_id`            INT NULL,
    `notes`                 VARCHAR(500) NULL,
    `action_datetime`       DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_acl_asset` (`asset_id`),
    CONSTRAINT `fk_acl_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_history` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_id`          INT NOT NULL,
    -- NULL = automated action (Intune sync, agent inventory, workflow) without a human analyst
    `analyst_id`        INT NULL,
    `field_name`        VARCHAR(100) NOT NULL,
    `old_value`         VARCHAR(500) NULL,
    `new_value`         VARCHAR(500) NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_asset_history_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`),
    CONSTRAINT `fk_asset_history_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- REST inventory (#194 Part B). The rows an external tool reports live in the
-- inventory tables themselves (source = 'rest:<source>'); these say who owns a
-- source name, which asset each of its devices is, and when each section was seen.
--
-- One analyst per (company, source name) - the integration's service account,
-- the first to write it. A rotated key acts as the same analyst.
CREATE TABLE IF NOT EXISTS `asset_inventory_source_owners` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    `source`           VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `owner_analyst_id` INT NOT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_inventory_source_owner` (`tenant_id`, `source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_inventory_sources` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_id`          INT NOT NULL,
    `tenant_id`         INT NOT NULL,
    `source`            VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `source_device_ref` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_inventory_device_ref` (`tenant_id`, `source`, `source_device_ref`),
    UNIQUE KEY `uq_inventory_asset_source` (`asset_id`, `source`),
    CONSTRAINT `fk_inventory_source_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #200 Part B: the last good data (observed_at, fingerprint - NULL until a section
-- has once succeeded) and, beside it, the last attempt and what came of it, so a
-- failed or skipped section never makes old data look new or throws it away.
-- imported_by_id is NULL for the agent, which is no analyst.
CREATE TABLE IF NOT EXISTS `asset_inventory_sections` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `inventory_source_id` INT NOT NULL,
    `section_name` VARCHAR(32) NOT NULL,
    `observed_at` DATETIME NULL,
    `imported_at` DATETIME NULL,
    `imported_by_id` INT NULL,
    `fingerprint` CHAR(64) NULL,
    `last_outcome` VARCHAR(16) NULL,
    `last_error` VARCHAR(500) NULL,
    `last_attempt_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_inventory_source_section` (`inventory_source_id`, `section_name`),
    CONSTRAINT `fk_inventory_section_source` FOREIGN KEY (`inventory_source_id`) REFERENCES `asset_inventory_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_disks` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `asset_id`      INT NOT NULL,
    `drive`         VARCHAR(10) NULL,
    `label`         VARCHAR(100) NULL,
    `file_system`   VARCHAR(20) NULL,
    `size_bytes`    BIGINT NULL,
    `free_bytes`    BIGINT NULL,
    `used_percent`  DECIMAL(5,1) NULL,
    `source`        VARCHAR(64) NOT NULL DEFAULT 'agent',
    `observed_at` DATETIME NULL,
    `imported_at` DATETIME NULL,
    `external_id` VARCHAR(128) COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_disks_source_item` (`asset_id`, `source`, `external_id`),
    CONSTRAINT `fk_asset_disks_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The physical drives, as opposed to the lettered volumes in asset_disks above.
-- One NVMe stick can carry C: and D:, and one volume can span two disks, so the
-- two are separate tables rather than half-NULL rows in one. The serial is the
-- reason it exists: warranty claims and disposal audits (discussion #97).
CREATE TABLE IF NOT EXISTS `asset_physical_disks` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `asset_id`       INT NOT NULL,
    `model`          VARCHAR(255) NULL,
    `serial`         VARCHAR(100) NULL,
    `size_bytes`     BIGINT NULL,
    `media_type`     VARCHAR(100) NULL,
    `interface_type` VARCHAR(50) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_asset_physical_disks_asset` (`asset_id`),
    -- "Also hide the other 49 drives like this" counts across the whole estate
    -- with `WHERE pd.model <=> ?` (assetDiskMatchCount), so this is a scan of
    -- every drive row on every asset screen that offers the option.
    KEY `idx_asset_physical_disks_model` (`model`(100)),
    CONSTRAINT `fk_asset_physical_disks_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drives you have told FreeITSM not to show (a 0 GB "Microsoft Virtual Disk",
-- say). A RULE, never a flag on the disk row: asset_physical_disks is cleared
-- and rewritten on every agent report, so a flag there would be gone by the
-- next scheduled run. Matched exactly on model AND size, both NULL-safe.
-- asset_id NULL = every asset; set = this one only.
CREATE TABLE IF NOT EXISTS `asset_disk_hide_rules` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NULL,
    `asset_id`              INT NULL,
    `model`                 VARCHAR(255) NULL,
    `size_bytes`            BIGINT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_adhr_asset` (`asset_id`),
    KEY `idx_adhr_model` (`model`(100)),
    CONSTRAINT `fk_adhr_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_network_adapters` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `asset_id`      INT NOT NULL,
    `name`          VARCHAR(255) NULL,
    `mac_address`   VARCHAR(17) NULL,
    `ip_address`    VARCHAR(45) NULL,
    `subnet_mask`   VARCHAR(45) NULL,
    `gateway`       VARCHAR(45) NULL,
    `dhcp_enabled`  TINYINT(1) NULL,
    `source` VARCHAR(64) NOT NULL DEFAULT 'agent',
    `observed_at` DATETIME NULL,
    `imported_at` DATETIME NULL,
    `external_id` VARCHAR(128) COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_network_adapters_source_item` (`asset_id`, `source`, `external_id`),
    CONSTRAINT `fk_asset_network_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_devices` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_id`          INT NOT NULL,
    `device_class`      VARCHAR(100) NULL,
    `device_name`       VARCHAR(255) NOT NULL,
    `status`            VARCHAR(20) NULL,
    `manufacturer`      VARCHAR(255) NULL,
    `driver_version`    VARCHAR(50) NULL,
    `driver_date`       DATE NULL,
    PRIMARY KEY (`id`),
    KEY `idx_asset_devices_asset` (`asset_id`),
    CONSTRAINT `fk_asset_devices_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Custom asset fields — recording things that are not Windows computers.
--
-- The `assets` columns above describe a PC, because that is what the agent
-- reports. A printer, a headset or a television needs different columns, and
-- which ones differs per customer, so they are user-defined rather than
-- hard-coded: a field is DECLARED here and its answers are stored one row per
-- asset per field, typed.
--
-- Typing, validation and storage rules are shared with the CMDB's property
-- system via includes/typed_fields.php. Only the definition and value tables
-- are separate — see docs/design/flexible-asset-fields.md §2.3 for why.
-- ============================================================================

-- The catalogue. 🔑 A field is defined ONCE, install-wide, and then attached to
-- as many asset types as want it — so a television's "IP address" is the SAME
-- field as a network device's and one report can span both. (The CMDB scopes
-- properties per class, which is right for 8 classes and wrong for "absolutely
-- anything".)
CREATE TABLE IF NOT EXISTS `asset_fields` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    -- Stable machine key. NEVER changes: import mappings and saved reports point
    -- at it, so renaming the LABEL from "Size" to "Screen size" must not break a
    -- nightly import.
    `field_key`         VARCHAR(100) NOT NULL,
    `label`             VARCHAR(150) NOT NULL,
    -- One of TypedFields::TYPES. ⚠️ Cannot be changed once values exist — a
    -- presentational variant is a MODE inside `config` (text/textarea is `text`
    -- + config.multiline; date/time/datetime is `date` + config.date_mode), so
    -- that flipping one keeps the field's identity and every answer given to it.
    `field_type`        VARCHAR(20) NOT NULL,
    -- Per-type JSON settings: multiline, decimals, unit, date_mode, ref_kind…
    `config`            LONGTEXT NULL,
    `help_text`         VARCHAR(500) NULL,
    `is_unique`         TINYINT(1) NOT NULL DEFAULT 0,
    `is_searchable`     TINYINT(1) NOT NULL DEFAULT 0,
    `show_in_list`      TINYINT(1) NOT NULL DEFAULT 0,
    -- Multi-tenancy: NULL = a global default field shared by every company; set
    -- = one a company added for itself. Same convention as asset_types.
    `tenant_id`         INT NULL,
    -- ⚠️ SOFT delete, never hard. asset_field_values.field_id points here, so
    -- dropping the row silently destroys every answer ever recorded against it.
    -- form_fields learned this the hard way; see its own comment.
    `is_deleted`        TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- ⚠️ Does NOT dedupe GLOBAL fields: MySQL treats NULLs as distinct, so two
    -- tenant_id-NULL rows may share a key as far as this index is concerned.
    -- Global-key dedup is enforced in application code, exactly as asset_types
    -- documents for the same reason.
    UNIQUE KEY `uq_asset_fields_tenant_key` (`tenant_id`, `field_key`),
    CONSTRAINT `fk_asset_fields_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Allowed values for a `dropdown` field. Mirrors cmdb_class_property_options,
-- colour included, so a coloured pill renders the same in both modules.
CREATE TABLE IF NOT EXISTS `asset_field_options` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `field_id`          INT NOT NULL,
    `option_value`      VARCHAR(255) NOT NULL,
    `colour`            VARCHAR(7) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_asset_field_options_field` (`field_id`),
    CONSTRAINT `fk_asset_field_options_field` FOREIGN KEY (`field_id`) REFERENCES `asset_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 🔑 A field SET is a bundle you ATTACH, not a copy you make. "Peripheral
-- basics" = Serial + Warranty end, attached to Headset, Webcam and Keyboard;
-- add a field to the set and all three gain it at once. Without sets the same
-- two fields get re-declared fourteen times and adding a fifteenth means
-- editing fourteen types.
CREATE TABLE IF NOT EXISTS `asset_field_sets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(150) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `tenant_id`         INT NULL,
    `is_deleted`        TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_asset_field_sets_tenant` (`tenant_id`),
    CONSTRAINT `fk_asset_field_sets_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What is in a set. 🔑 `is_required` lives HERE, not on the field: a serial
-- number may be required for laptops and optional for keyboards — same field,
-- different obligation.
CREATE TABLE IF NOT EXISTS `asset_field_set_fields` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `set_id`            INT NOT NULL,
    `field_id`          INT NOT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    `is_required`       TINYINT(1) NOT NULL DEFAULT 0,
    `default_value`     VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_field_set_field` (`set_id`, `field_id`),
    KEY `ix_afsf_field` (`field_id`),
    CONSTRAINT `fk_afsf_set` FOREIGN KEY (`set_id`) REFERENCES `asset_field_sets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_afsf_field` FOREIGN KEY (`field_id`) REFERENCES `asset_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A set attached to an asset TYPE — every Television gets these fields.
CREATE TABLE IF NOT EXISTS `asset_type_field_sets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_type_id`     INT NOT NULL,
    `set_id`            INT NOT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_type_field_set` (`asset_type_id`, `set_id`),
    KEY `ix_atfs_set` (`set_id`),
    CONSTRAINT `fk_atfs_type` FOREIGN KEY (`asset_type_id`) REFERENCES `asset_types` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_atfs_set` FOREIGN KEY (`set_id`) REFERENCES `asset_field_sets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which built-in Key info sections and tabs an asset TYPE shows (GH #200). Presentation only:
-- never what is stored or required. No row = shown, in the default place.
CREATE TABLE IF NOT EXISTS `asset_type_layout` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_type_id`     INT NOT NULL,
    `item_kind`         VARCHAR(10) NOT NULL,
    `item_key`          VARCHAR(32) NOT NULL,
    `is_shown`          TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order`        INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_type_layout_item` (`asset_type_id`, `item_kind`, `item_key`),
    CONSTRAINT `fk_atl_type` FOREIGN KEY (`asset_type_id`) REFERENCES `asset_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Connected assets (GH #200 part C): a monitor plugged into a computer, a phone in
-- a dock. A PHYSICAL attachment - not custody (users_assets), not a CMDB dependency.
-- One row per source: the same monitor confirmed by a person and observed by a tool
-- is two rows, and each source only ever opens or closes its own. asset_id is the
-- side that reported it (the asset a REST report was about, or the one a person was
-- on); the page shows a connection from both ends. disconnected_at NULL = connected.
-- GH #404: what each asset type is expected to have filled in eventually. Flags, never
-- refuses (includes/services/asset_completeness.php). field_key is a built-in key
-- ('purchase_date', 'supplier_id', ...) or 'custom:<asset_fields.id>'. No row: nothing expected.
CREATE TABLE IF NOT EXISTS `asset_type_expected_fields` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_type_id`     INT NOT NULL,
    `field_key`         VARCHAR(40) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_type_expected` (`asset_type_id`, `field_key`),
    CONSTRAINT `fk_ate_type` FOREIGN KEY (`asset_type_id`) REFERENCES `asset_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #404: an expected field marked Not applicable for one asset - an explicit, reversible
-- exception, never a placeholder written into the field.
CREATE TABLE IF NOT EXISTS `asset_field_not_applicable` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `asset_id`          INT NOT NULL,
    `field_key`         VARCHAR(40) NOT NULL,
    `set_by_analyst_id` INT NULL,
    `set_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_field_na` (`asset_id`, `field_key`),
    CONSTRAINT `fk_afna_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `asset_connections` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `asset_id`            INT NOT NULL,
    `connected_asset_id`  INT NOT NULL,
    `source`              VARCHAR(64) NOT NULL,
    `connected_at`        DATETIME NOT NULL,
    `first_observed_at`   DATETIME NULL,
    `last_observed_at`    DATETIME NULL,
    `disconnected_at`     DATETIME NULL,
    `confirmed_by_id`     INT NULL,
    `disconnected_by_id`  INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_asset_connections_asset` (`asset_id`, `disconnected_at`),
    KEY `idx_asset_connections_other` (`connected_asset_id`, `disconnected_at`),
    CONSTRAINT `fk_asset_connections_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_connections_other` FOREIGN KEY (`connected_asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The asset <-> configuration item link (GH #201): "these two records are the same piece of
-- equipment". One row per PERIOD of being linked, closed (unlinked_at) and never deleted, so
-- the table is also the history - the CMDB has none of its own. At most one live row per asset
-- and per CI, enforced by AssetCiLinkService under a lock. asset_id follows a merge;
-- original_asset_id and asset_name are the record it was made on, and never change. No foreign
-- key on cmdb_object_id: a deleted CI's row stays, with its name and class kept in ci_name.
CREATE TABLE IF NOT EXISTS `asset_ci_links` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `asset_id`           INT NOT NULL,
    `original_asset_id`  INT NOT NULL,
    `asset_name`         VARCHAR(255) NULL,
    `cmdb_object_id`     INT NOT NULL,
    `linked_at`          DATETIME NOT NULL,
    `linked_by_id`       INT NULL,
    `link_source`        VARCHAR(80) NOT NULL DEFAULT 'ui',
    `unlinked_at`        DATETIME NULL,
    `unlinked_by_id`     INT NULL,
    `unlink_source`      VARCHAR(80) NULL,
    `unlink_reason`      VARCHAR(20) NULL,
    `ci_name`            VARCHAR(255) NULL,
    `ci_class_name`      VARCHAR(150) NULL,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`),
    KEY `idx_asset_ci_links_asset` (`asset_id`, `unlinked_at`),
    KEY `idx_asset_ci_links_ci` (`cmdb_object_id`, `unlinked_at`),
    CONSTRAINT `fk_asset_ci_links_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Virtual machines turned into assets (#607), from Assets -> Servers or, when the
-- setting is on, after each sync. One VM, one asset, both ways (the two UNIQUE keys).
-- vm_key is the Servers page's own vm_id for the row, unique across every source:
-- vCenter's VM id (vm-123), proxmox-<connection>-<vmid>, vcloud-<connection>-<uuid>,
-- hyperv-<connection>-<VM Id>. vm_name is the VM's name when it was linked, kept so
-- the asset can still say which VM it was after the source stops reporting it.
-- linked_how: created (a person made the asset) | matched (a person's run found an
-- asset of the same name and linked it) | auto (the after-sync setting).
-- Facts about the VM are NEVER copied here: the asset page reads them live.
CREATE TABLE IF NOT EXISTS `asset_vm_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `asset_id`         INT NOT NULL,
    `vm_key`           VARCHAR(191) NOT NULL,
    `source`           VARCHAR(20) NOT NULL,
    `vm_name`          VARCHAR(255) NULL,
    `linked_how`       VARCHAR(10) NOT NULL DEFAULT 'created',
    `linked_by_id`     INT NULL,
    `linked_datetime`  DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_vm_links_vm` (`vm_key`),
    UNIQUE KEY `uq_asset_vm_links_asset` (`asset_id`),
    CONSTRAINT `fk_asset_vm_links_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reconciliation you can review (GH #200 part D): the cases matching already refuses
-- to guess about - two assets sharing a serial, a reused hostname, an ambiguous match,
-- a peripheral a tool reported that matches no asset - kept for a person to decide.
-- match_key makes the same case one row however often it is seen again.
-- status: open | merged | different | ignored | resolved (it sorted itself out).
CREATE TABLE IF NOT EXISTS `asset_review_items` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    `kind`             VARCHAR(32) NOT NULL,
    `match_key`        VARCHAR(191) NOT NULL,
    `asset_id`         INT NULL,
    `other_asset_id`   INT NULL,
    `source`           VARCHAR(64) NULL,
    `detail`           VARCHAR(1000) NULL,
    `first_seen_at`    DATETIME NOT NULL,
    `last_seen_at`     DATETIME NOT NULL,
    `status`           VARCHAR(16) NOT NULL DEFAULT 'open',
    `resolved_by_id`   INT NULL,
    `resolved_at`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_review_key` (`tenant_id`, `match_key`),
    KEY `idx_asset_review_status` (`tenant_id`, `status`),
    CONSTRAINT `fk_asset_review_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_review_other` FOREIGN KEY (`other_asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Manufacturer and model names (GH #200 part D): "HP Inc." and "Hewlett-Packard" shown
-- and filtered as "HP". Applied when values are SHOWN; assets keep what was reported.
-- Install-wide - a vendor's name is not a company's choice. from_value matches without
-- regard to case (the column's collation).
CREATE TABLE IF NOT EXISTS `asset_name_mappings` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `field`          VARCHAR(16) NOT NULL,
    `from_value`     VARCHAR(100) NOT NULL,
    `to_value`       VARCHAR(100) NOT NULL,
    `created_by_id`  INT NULL,
    `created_at`     DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_name_mapping` (`field`, `from_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protected values (GH #200 part D): a name, manufacturer or model a person set that
-- no reporting tool may overwrite. What the tool reports instead is kept beside it
-- (reported_*), so the page can show the disagreement; Release lets the tool win again.
CREATE TABLE IF NOT EXISTS `asset_protected_fields` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `asset_id`         INT NOT NULL,
    `field_name`       VARCHAR(32) NOT NULL,
    `protected_by_id`  INT NULL,
    `protected_at`     DATETIME NOT NULL,
    `reported_value`   VARCHAR(255) NULL,
    `reported_source`  VARCHAR(64) NULL,
    `reported_at`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_protected_field` (`asset_id`, `field_name`),
    CONSTRAINT `fk_asset_protected_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #658: a person's field set by hand that the directory import must keep (today
-- only manager_id, under sync_manager_mode = 'keep_manual'), and what the directory said.
CREATE TABLE IF NOT EXISTS `user_protected_fields` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `user_id`          INT NOT NULL,
    `field_name`       VARCHAR(32) NOT NULL,
    `protected_by_id`  INT NULL,
    `protected_at`     DATETIME NOT NULL,
    `reported_value`   VARCHAR(255) NULL,
    `reported_at`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_protected_field` (`user_id`, `field_name`),
    CONSTRAINT `fk_user_protected_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Two assets merged into one by a person from the review list (GH #200 part D).
-- The merged asset is gone, so this is what still finds the one that was kept:
-- its QR label (merged_qr_token) and a REST tool still reporting to its id.
-- No FK on merged_asset_id: that asset no longer exists.
CREATE TABLE IF NOT EXISTS `asset_merges` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `merged_asset_id`    INT NOT NULL,
    `into_asset_id`      INT NOT NULL,
    `tenant_id`          INT NULL,
    `merged_hostname`    VARCHAR(50) NULL,
    `merged_service_tag` VARCHAR(50) NULL,
    `merged_asset_tag`   VARCHAR(64) NULL,
    `merged_qr_token`    VARCHAR(64) NULL,
    `merged_by_id`       INT NULL,
    `merged_at`          DATETIME NOT NULL,
    `summary`            TEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_merges_merged` (`merged_asset_id`),
    KEY `idx_asset_merges_into` (`into_asset_id`),
    KEY `idx_asset_merges_qr` (`merged_qr_token`),
    CONSTRAINT `fk_asset_merges_into` FOREIGN KEY (`into_asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A set attached to ONE asset — the pilot case. Ten televisions, three of them
-- trialled as smart TVs: tick "Smart TV" on those three and only those three
-- show IP address, MAC address and Netflix enabled. The other seven do not
-- carry empty fields, they carry no fields.
--
-- 🔑 It attaches a SET, never a loose field. If any asset could invent its own
-- field, no two assets would be comparable and "list every smart TV's IP
-- address" becomes unanswerable. The constraint is the feature.
CREATE TABLE IF NOT EXISTS `asset_field_set_assets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `asset_id`              INT NOT NULL,
    `set_id`                INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_field_set_asset` (`asset_id`, `set_id`),
    KEY `ix_afsa_set` (`set_id`),
    CONSTRAINT `fk_afsa_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_afsa_set` FOREIGN KEY (`set_id`) REFERENCES `asset_field_sets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_afsa_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The answers. One row per asset per field. 🔑 NO ROW MEANS NOT SET — which is
-- exactly what a wide table cannot express: a `smart_tv_ip` column would sit
-- empty on every laptop in the estate forever.
--
-- No tenant_id: inherited from the asset, as cmdb_object_properties and
-- ticket_assets inherit theirs.
CREATE TABLE IF NOT EXISTS `asset_field_values` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `asset_id`      INT NOT NULL,
    `field_id`      INT NOT NULL,
    -- Always 0 today. Reserved so that multi-value fields can be added later
    -- without surgery on the unique key: Database Verification restores columns
    -- and primary keys, not changes to an existing UNIQUE index.
    `seq`           INT NOT NULL DEFAULT 0,
    `value_text`    TEXT NULL,
    `value_number`  DECIMAL(20,4) NULL,
    `value_date`    DATETIME NULL,
    `value_boolean` TINYINT(1) NULL,
    -- ⚠️ Polymorphic — which table this points at is decided by the field's
    -- `config.ref_kind` and the registry in includes/typed_fields.php. No FK is
    -- possible, so a dangling reference is caught by a sweep, never by a hook.
    -- Same rule as the `documents` block.
    `value_ref_id`  INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_field_value` (`asset_id`, `field_id`, `seq`),
    -- The filter indexes cmdb_object_properties never got. Without these,
    -- "every asset whose Warranty Provider is X" scans every value in the table.
    KEY `ix_afv_field_text` (`field_id`, `value_text`(64)),
    KEY `ix_afv_field_number` (`field_id`, `value_number`),
    KEY `ix_afv_field_date` (`field_id`, `value_date`),
    CONSTRAINT `fk_afv_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_afv_field` FOREIGN KEY (`field_id`) REFERENCES `asset_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Asset import — CSV now, an API source later.
--
-- 🔑 CSV and API are the SAME feature. A source produces rows of key => value;
-- everything after that — map, reconcile, validate, apply, log — is shared, and
-- only the front half differs (parse a file vs fetch and walk a JSON path).
-- The schema is therefore written for both, and `source_kind` is the only
-- column that knows the difference.
--
-- See docs/design/flexible-asset-fields.md §6.
-- ============================================================================

-- A saved, re-runnable import. The mapping is worth keeping precisely because
-- the same spreadsheet arrives again next month.
CREATE TABLE IF NOT EXISTS `asset_import_profiles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(150) NOT NULL,
    -- What is being imported INTO. Only 'asset' is built; the column exists from
    -- day one so a CMDB import is a later commit rather than a new project —
    -- which is also the parked "how does an estate get into the CMDB?" question.
    `target`            VARCHAR(20) NOT NULL DEFAULT 'asset',
    `source_kind`       VARCHAR(10) NOT NULL DEFAULT 'csv',   -- csv | api
    -- JSON. csv: delimiter, encoding, has_header. api: url, auth, root path…
    `source_config`     LONGTEXT NULL,
    -- 🔑 ORDERED JSON list of the columns that identify a row — the single most
    -- important setting here. See asset_import_run_entries for what happens on
    -- 0 / 1 / many matches.
    `match_keys`        LONGTEXT NULL,
    -- What to do with a row that was in the source last time and is gone now.
    -- Never a default guess: ignore | flag | deactivate.
    `on_missing`        VARCHAR(20) NOT NULL DEFAULT 'ignore',
    -- A dropdown value the field's option list does not have: reject | add.
    `on_unknown_option` VARCHAR(10) NOT NULL DEFAULT 'reject',
    -- fill = only populate blanks; overwrite = the source wins. The blunt
    -- version of source precedence; per-field precedence is a later job.
    `write_mode`        VARCHAR(10) NOT NULL DEFAULT 'fill',
    -- Applied to rows that do not name their own.
    `default_asset_type_id`   INT NULL,
    `default_status_id`       INT NULL,
    -- A field set attached to every asset this profile touches — how a CSV of
    -- pilot smart TVs carries its own extra fields.
    `apply_field_set_id`      INT NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `tenant_id`         INT NULL,
    `created_by_analyst_id`   INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_aip_tenant` (`tenant_id`),
    CONSTRAINT `fk_aip_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_aip_type` FOREIGN KEY (`default_asset_type_id`) REFERENCES `asset_types` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_aip_status` FOREIGN KEY (`default_status_id`) REFERENCES `asset_status_types` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_aip_set` FOREIGN KEY (`apply_field_set_id`) REFERENCES `asset_field_sets` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Source column -> where it lands. `target_kind` says which side of the fence:
-- a built-in `assets` column, or a custom field by its stable field_key.
CREATE TABLE IF NOT EXISTS `asset_import_mappings` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `profile_id`        INT NOT NULL,
    -- A CSV header, or (later) a JSON path.
    `source_key`        VARCHAR(255) NOT NULL,
    `target_kind`       VARCHAR(10) NOT NULL,      -- core | field
    -- 'hostname' for core; a field_key for field. ⚠️ The KEY, never the label —
    -- renaming a field's label must not break a nightly import.
    `target_key`        VARCHAR(100) NOT NULL,
    -- JSON: trim, case, date format, value substitutions.
    `transform`         LONGTEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_aim_profile_source` (`profile_id`, `source_key`),
    CONSTRAINT `fk_aim_profile` FOREIGN KEY (`profile_id`) REFERENCES `asset_import_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One run. Mirrors directory_sync_runs, including `mode`, because that design
-- already answers "what did it do, and can I see it before it does it?".
CREATE TABLE IF NOT EXISTS `asset_import_runs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `profile_id`        INT NULL,
    -- 🔑 preview is not a lesser run — it is the SAME run that stops before
    -- writing. Anything a preview cannot tell you, a live run would surprise
    -- you with.
    `mode`              VARCHAR(10) NOT NULL DEFAULT 'live',   -- live | preview
    `status`            VARCHAR(12) NOT NULL DEFAULT 'running',-- running | ok | stopped | failed
    `source_name`       VARCHAR(255) NULL,     -- the uploaded file's own name, for the log
    `stored_file`       VARCHAR(255) NULL,     -- our generated name; a preview keeps it so
                                               -- committing does not need a re-upload
    `started_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime` DATETIME NULL,
    `seen_count`        INT NOT NULL DEFAULT 0,
    `created_count`     INT NOT NULL DEFAULT 0,
    `updated_count`     INT NOT NULL DEFAULT 0,
    `unchanged_count`   INT NOT NULL DEFAULT 0,
    `conflict_count`    INT NOT NULL DEFAULT 0,
    `skipped_count`     INT NOT NULL DEFAULT 0,
    `error_count`       INT NOT NULL DEFAULT 0,
    `message`           TEXT NULL,
    `triggered_by_analyst_id` INT NULL,
    `tenant_id`         INT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_air_profile` (`profile_id`, `started_datetime`),
    KEY `ix_air_status` (`status`),
    CONSTRAINT `fk_air_profile` FOREIGN KEY (`profile_id`) REFERENCES `asset_import_profiles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the run did to each ROW. "47 updated" is a number; this is the answer to
-- "updated how, and which?", which is the only version anybody can act on.
--
-- 🔑 THIS IS ALSO THE HOLDING AREA. A row that could not be imported is kept
-- here with `action = 'error'` and its source line verbatim in `raw_row`, to be
-- reviewed, corrected and retried — rather than silently dropped (the data and
-- the reason are both lost) or silently auto-created (which invents an asset
-- type called "Televsion" the first time somebody typos a spreadsheet).
CREATE TABLE IF NOT EXISTS `asset_import_run_entries` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `run_id`            INT NOT NULL,
    `row_number`        INT NULL,              -- line in the source, for "row 14 is wrong"
    -- create | update | unchanged | conflict | skip | error | deactivate
    `action`            VARCHAR(16) NOT NULL,
    `asset_id`          INT NULL,              -- NULL on a preview, a skip or an error
    `source_ref`        VARCHAR(255) NULL,     -- the value the match key was tried on
    `display_name`      VARCHAR(255) NULL,
    -- Human-readable: which fields changed, or exactly why nothing happened.
    `detail`            VARCHAR(1000) NULL,
    -- ⚠️ The ONE place JSON belongs in this design: the source row verbatim, so
    -- a run is diffable and a parked row can be retried without re-fetching.
    `raw_row`           LONGTEXT NULL,
    -- Set when a parked row has been dealt with, so the holding area empties.
    `resolved_datetime` DATETIME NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_aire_run` (`run_id`, `action`),
    KEY `ix_aire_asset` (`asset_id`),
    -- The holding area's own query: everything still needing attention.
    KEY `ix_aire_unresolved` (`action`, `resolved_datetime`),
    CONSTRAINT `fk_aire_run` FOREIGN KEY (`run_id`) REFERENCES `asset_import_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_dashboard_widgets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(100) NOT NULL,
    `description`           VARCHAR(255) NULL,
    `chart_type`            VARCHAR(20) NOT NULL DEFAULT 'bar',
    `aggregate_property`    VARCHAR(50) NOT NULL,
    `is_status_filterable`  TINYINT(1) NOT NULL DEFAULT 1,
    `default_status_id`     INT NULL,
    `display_order`         INT NOT NULL DEFAULT 0,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analyst_dashboard_widgets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `widget_id`         INT NOT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    `status_filter_id`  INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_widget` (`analyst_id`, `widget_id`),
    CONSTRAINT `fk_adw_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_adw_widget` FOREIGN KEY (`widget_id`) REFERENCES `asset_dashboard_widgets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: Asset Dashboard Widgets
INSERT IGNORE INTO `asset_dashboard_widgets` (`id`, `title`, `description`, `chart_type`, `aggregate_property`, `is_status_filterable`, `default_status_id`, `display_order`) VALUES
(1,  'OS Distribution',   'Distribution of operating systems across assets',       'doughnut', 'operating_system',  1, NULL, 1),
(2,  'Manufacturer',      'Asset count by manufacturer',                           'bar',      'manufacturer',      1, NULL, 2),
(3,  'Model',             'Asset count by model',                                  'bar',      'model',             1, NULL, 3),
(4,  'Asset Type',        'Breakdown by asset type',                               'doughnut', 'asset_type_id',     1, NULL, 4),
(5,  'Asset Status',      'Current status of all assets',                          'doughnut', 'asset_status_id',   0, NULL, 5),
(6,  'Feature Release',   'Windows feature release versions',                      'bar',      'feature_release',   1, NULL, 6),
(7,  'Domain',            'Assets grouped by domain',                              'doughnut', 'domain',            1, NULL, 7),
(8,  'CPU',               'Processor models across the estate',                    'bar',      'cpu_name',          1, NULL, 8),
(9,  'Memory',            'RAM distribution across assets',                        'bar',      'memory',            1, NULL, 9),
(10, 'GPU',               'Graphics adapters across the estate',                   'bar',      'gpu_name',          1, NULL, 10),
(11, 'TPM Version',       'TPM module versions',                                   'doughnut', 'tpm_version',       1, NULL, 11),
(12, 'BitLocker Status',  'BitLocker encryption status',                           'doughnut', 'bitlocker_status',  1, NULL, 12),
(13, 'BIOS Version',      'BIOS versions across the estate',                       'bar',      'bios_version',      1, NULL, 13);

-- =====================================================
-- Ticket Dashboard Widgets
-- =====================================================

CREATE TABLE IF NOT EXISTS `ticket_dashboard_widgets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(100) NOT NULL,
    `description`           VARCHAR(255) NULL,
    `chart_type`            VARCHAR(20) NOT NULL DEFAULT 'bar',
    `aggregate_property`    VARCHAR(50) NOT NULL,
    `series_property`       VARCHAR(20) NULL DEFAULT NULL,
    `is_status_filterable`  TINYINT(1) NOT NULL DEFAULT 1,
    `default_status`        VARCHAR(50) NULL,
    `date_range`            VARCHAR(20) NULL DEFAULT NULL,
    `department_filter`     JSON NULL DEFAULT NULL,
    `time_grouping`         VARCHAR(10) NULL DEFAULT NULL,
    `display_order`         INT NOT NULL DEFAULT 0,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analyst_ticket_dashboard_widgets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `widget_id`         INT NOT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    `status_filter`     VARCHAR(50) NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_ticket_widget` (`analyst_id`, `widget_id`),
    CONSTRAINT `fk_atdw_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_atdw_widget` FOREIGN KEY (`widget_id`) REFERENCES `ticket_dashboard_widgets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: Ticket Dashboard Widgets
INSERT IGNORE INTO `ticket_dashboard_widgets` (`id`, `title`, `description`, `chart_type`, `aggregate_property`, `series_property`, `is_status_filterable`, `default_status`, `date_range`, `department_filter`, `time_grouping`, `display_order`) VALUES
(1,  'Tickets by status',             'Distribution of tickets by current status',                 'doughnut', 'status',            NULL,       0, NULL, NULL,         NULL, NULL,    1),
(2,  'Tickets by priority',           'Breakdown of tickets by priority level',                    'doughnut', 'priority',          NULL,       1, NULL, NULL,         NULL, NULL,    2),
(3,  'Tickets by department',         'Ticket volume per department',                              'bar',      'department',        NULL,       1, NULL, NULL,         NULL, NULL,    3),
(4,  'Tickets by type',               'Incidents, service requests, problems and tasks',           'doughnut', 'ticket_type',       NULL,       1, NULL, NULL,         NULL, NULL,    4),
(5,  'Tickets by analyst',            'Ticket count per assigned analyst',                         'bar',      'analyst',           NULL,       1, NULL, NULL,         NULL, NULL,    5),
(6,  'Tickets by origin',             'How tickets are being raised',                              'doughnut', 'origin',            NULL,       1, NULL, NULL,         NULL, NULL,    6),
(7,  'First time fix rate',           'Proportion of tickets resolved on first contact',           'doughnut', 'first_time_fix',    NULL,       1, NULL, NULL,         NULL, NULL,    7),
(8,  'Created per day',               'Tickets created each day this month',                       'bar',      'created',           NULL,       0, NULL, 'this_month', NULL, 'day',   8),
(9,  'Closed per day',                'Tickets closed each day this month',                        'bar',      'closed',            NULL,       0, NULL, 'this_month', NULL, 'day',   9),
(10, 'Created per month',             'Monthly ticket creation over the last 12 months',           'bar',      'created',           NULL,       0, NULL, '12m',        NULL, 'month', 10),
(11, 'Closed per month',              'Monthly ticket closures over the last 12 months',           'bar',      'closed',            NULL,       0, NULL, '12m',        NULL, 'month', 11),
(12, 'Created vs closed (monthly)',   'Compare ticket creation and closure rates by month',        'line',     'created_vs_closed', NULL,       0, NULL, '12m',        NULL, 'month', 12),
(13, 'Monthly created by status',     'Monthly ticket creation broken down by current status',     'bar',      'created',           'status',   0, NULL, '12m',        NULL, 'month', 13),
(14, 'Monthly created by priority',   'Monthly ticket creation broken down by priority',           'bar',      'created',           'priority', 0, NULL, '12m',        NULL, 'month', 14),
(15, 'Dept breakdown by priority',    'Tickets per department broken down by priority level',      'bar',      'department',        'priority', 1, NULL, NULL,         NULL, NULL,    15),
(16, 'SLA compliance by priority',    '% of response and resolution targets met, tickets closed in the last 30 days', 'bar', 'sla_compliance', NULL, 0, NULL, '30d', NULL, NULL, 16);   -- roadmap item 6

CREATE TABLE IF NOT EXISTS `software_dashboard_widgets` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `title`                     VARCHAR(100) NOT NULL,
    `description`               VARCHAR(255) NULL,
    `chart_type`                VARCHAR(20) NOT NULL DEFAULT 'bar',
    `aggregate_property`        VARCHAR(50) NOT NULL DEFAULT 'version_distribution',
    `app_id`                    INT NULL,
    `exclude_system_components` TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`             INT NOT NULL DEFAULT 0,
    `is_active`                 TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`          DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_sdw_app` FOREIGN KEY (`app_id`) REFERENCES `software_inventory_apps` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analyst_software_dashboard_widgets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `widget_id`         INT NOT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_software_widget` (`analyst_id`, `widget_id`),
    CONSTRAINT `fk_asdw_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_asdw_widget` FOREIGN KEY (`widget_id`) REFERENCES `software_dashboard_widgets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: Software Dashboard Widgets
INSERT IGNORE INTO `software_dashboard_widgets` (`id`, `title`, `description`, `chart_type`, `aggregate_property`, `app_id`, `exclude_system_components`, `display_order`) VALUES
(1, 'Top Installed Applications', 'Most installed applications across all machines', 'bar', 'top_installed', NULL, 1, 1),
(2, 'Publisher Distribution', 'Software distribution by publisher', 'doughnut', 'publisher_distribution', NULL, 1, 2);

CREATE TABLE IF NOT EXISTS `servers` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `vm_id`             VARCHAR(100) NOT NULL,
    `name`              VARCHAR(255) NULL,
    `power_state`       VARCHAR(20) NULL,
    `memory_gb`         DECIMAL(10,2) NULL,
    `num_cpu`           INT NULL,
    `ip_address`        VARCHAR(50) NULL,
    `hard_disk_size_gb` DECIMAL(10,2) NULL,
    `host`              VARCHAR(255) NULL,
    `cluster`           VARCHAR(255) NULL,
    `guest_os`          VARCHAR(255) NULL,
    `last_synced`       DATETIME NULL,
    `raw_data`          LONGTEXT NULL,
    `is_demo`                    TINYINT(1) NOT NULL DEFAULT 0,   -- set by the Virtualisation demo (System -> Demo Data)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Microsoft InTune Integration
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `intune_devices` (
    `id`                            INT NOT NULL AUTO_INCREMENT,
    `intune_id`                     VARCHAR(64) NOT NULL,
    `asset_id`                      INT NULL,
    `device_name`                   VARCHAR(256) NULL,
    `user_principal_name`           VARCHAR(256) NULL,
    `user_display_name`             VARCHAR(256) NULL,
    `user_id`                       VARCHAR(64) NULL,
    `operating_system`              VARCHAR(64) NULL,
    `os_version`                    VARCHAR(64) NULL,
    `compliance_state`              VARCHAR(32) NULL,
    `management_state`              VARCHAR(32) NULL,
    `managed_device_owner_type`     VARCHAR(32) NULL,
    `device_enrollment_type`        VARCHAR(64) NULL,
    `device_registration_state`     VARCHAR(32) NULL,
    `chassis_type`                  VARCHAR(32) NULL,   -- Graph's chassisType (GH #336)
    `enrolled_datetime`             DATETIME NULL,
    `last_sync_datetime`            DATETIME NULL,
    `model`                         VARCHAR(128) NULL,
    `manufacturer`                  VARCHAR(128) NULL,
    `serial_number`                 VARCHAR(128) NULL,
    `imei`                          VARCHAR(64) NULL,
    `meid`                          VARCHAR(64) NULL,
    `wifi_mac_address`              VARCHAR(64) NULL,
    `ethernet_mac_address`          VARCHAR(64) NULL,
    `azure_ad_device_id`            VARCHAR(64) NULL,
    `is_encrypted`                  TINYINT(1) NULL,
    `is_supervised`                 TINYINT(1) NULL,
    `jail_broken`                   VARCHAR(16) NULL,
    `total_storage_bytes`           BIGINT NULL,
    `free_storage_bytes`            BIGINT NULL,
    `raw_json`                      LONGTEXT NULL,
    `last_seen_local`               DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `excluded_datetime`             DATETIME NULL,                -- GH #512: when the import filter first left this device out; NULL = imported
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_intune_devices_intune_id` (`intune_id`),
    KEY `ix_intune_devices_asset_id` (`asset_id`),
    KEY `ix_intune_devices_device_name` (`device_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every primary user a device has had in Intune, as the sync saw it (GH #335):
-- one row when a device is first seen, then one per change.
CREATE TABLE IF NOT EXISTS `intune_device_user_history` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `intune_device_id`  INT NOT NULL,
    `asset_id`          INT NULL,
    `old_user_id`       VARCHAR(64) NULL,
    `old_upn`           VARCHAR(256) NULL,
    `old_name`          VARCHAR(256) NULL,
    `old_person_id`     INT NULL,
    `new_user_id`       VARCHAR(64) NULL,
    `new_upn`           VARCHAR(256) NULL,
    `new_name`          VARCHAR(256) NULL,
    `new_person_id`     INT NULL,
    `outcome`           VARCHAR(20) NULL,
    `seen_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_idush_device` (`intune_device_id`, `id`),
    KEY `ix_idush_asset` (`asset_id`),
    KEY `ix_idush_outcome` (`outcome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `intune_sync_jobs` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `started_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime`     DATETIME NULL,
    `status`                VARCHAR(16) NOT NULL DEFAULT 'running',
    `total`                 INT NOT NULL DEFAULT 0,
    `processed`             INT NOT NULL DEFAULT 0,
    `message`               LONGTEXT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `intune_app_sync_jobs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `started_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime` DATETIME NULL,
    `status`            VARCHAR(16) NOT NULL DEFAULT 'pending',
    `total`             INT NOT NULL DEFAULT 0,
    `processed`         INT NOT NULL DEFAULT 0,
    `failed`            INT NOT NULL DEFAULT 0,
    `message`           LONGTEXT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_intune_app_sync_jobs_status` (`status`),
    KEY `ix_intune_app_sync_jobs_started` (`started_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `intune_app_sync_job_assets` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `job_id`            INT NOT NULL,
    `asset_id`          INT NOT NULL,
    `status`            VARCHAR(16) NOT NULL DEFAULT 'pending',
    `error_message`     LONGTEXT NULL,
    `synced_datetime`   DATETIME NULL,
    `app_count`         INT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_intune_app_sync_job_assets_job` (`job_id`),
    KEY `ix_intune_app_sync_job_assets_status` (`status`),
    KEY `ix_intune_app_sync_job_assets_asset` (`asset_id`, `job_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Change Management
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `change_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `approval_route`    VARCHAR(20) NOT NULL DEFAULT 'review',
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- GH #652: completion checks for this type, JSON {item: warn|required}; NULL = all Off.
    `completion_checks` TEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_types_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_types` (`name`, `colour`, `is_default`, `display_order`) VALUES
    ('Standard',  '#16a34a', 0, 10),
    ('Normal',    '#2563eb', 1, 20),
    ('Emergency', '#dc2626', 0, 30);

CREATE TABLE IF NOT EXISTS `change_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `stage`             VARCHAR(20) NULL,
    `is_closed`         TINYINT(1) NOT NULL DEFAULT 0,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_statuses_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_statuses` (`name`, `stage`, `is_closed`, `colour`, `is_default`, `display_order`) VALUES
    ('Draft',            'draft',        0, '#9e9e9e', 1, 10),
    ('Submitted',        'draft',        0, '#2563eb', 0, 20),
    ('Pending Approval', 'awaiting',     0, '#e65100', 0, 30),
    ('Approved',         'approved',     0, '#2e7d32', 0, 40),
    ('Rejected',         'stopped',      1, '#c62828', 0, 50),
    ('Scheduled',        'implementing', 0, '#9333ea', 0, 60),
    ('In Progress',      'implementing', 0, '#1565c0', 0, 70),
    ('Completed',        'done',         1, '#1b5e20', 0, 80),
    ('Failed',           'done',         1, '#c62828', 0, 90),
    ('Cancelled',        'stopped',      1, '#bdbdbd', 0, 100);

CREATE TABLE IF NOT EXISTS `change_priorities` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_priorities_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_priorities` (`name`, `colour`, `is_default`, `display_order`) VALUES
    ('Low',      '#16a34a', 0, 10),
    ('Medium',   '#2563eb', 1, 20),
    ('High',     '#f59e0b', 0, 30),
    ('Critical', '#dc2626', 0, 40);

CREATE TABLE IF NOT EXISTS `change_impacts` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_impacts_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_impacts` (`name`, `colour`, `is_default`, `display_order`) VALUES
    ('Low',    '#16a34a', 0, 10),
    ('Medium', '#2563eb', 1, 20),
    ('High',   '#f59e0b', 0, 30);

-- Change form layout tables — admin-editable sections + per-field placement.
CREATE TABLE IF NOT EXISTS `change_field_sections` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_field_sections` (`id`, `name`, `display_order`) VALUES
    (1, 'General information', 10),
    (2, 'People',              20),
    (3, 'Schedule',            30),
    (4, 'Details',             40),
    (5, 'Attachments',         50);

CREATE TABLE IF NOT EXISTS `change_field_layout` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `field_key`      VARCHAR(50) NOT NULL,
    `section_id`     INT NOT NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_visible`     TINYINT(1) NOT NULL DEFAULT 1,
    -- GH #435: the field's own name, shown everywhere instead of the standard one; NULL = standard
    `label`          VARCHAR(100) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cfl_field_key` (`field_key`),
    CONSTRAINT `fk_cfl_section` FOREIGN KEY (`section_id`) REFERENCES `change_field_sections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `change_field_layout` (`field_key`, `section_id`, `display_order`, `is_visible`) VALUES
    ('title',        1, 10, 1),
    ('change_type',  1, 20, 1),
    ('status',       1, 30, 1),
    ('priority',     1, 40, 1),
    ('impact',       1, 50, 1),
    ('category',     1, 60, 1),
    ('requester',    2, 10, 1),
    ('assigned_to',  2, 20, 1),
    ('approver',     2, 30, 1),
    ('cab',          2, 40, 1),
    ('work_start',   3, 10, 1),
    ('work_end',     3, 20, 1),
    ('outage_start', 3, 30, 1),
    ('outage_end',   3, 40, 1),
    ('description',  4, 10, 1),
    ('reason',       4, 20, 1),
    ('risk',         4, 30, 1),
    ('testplan',     4, 40, 1),
    ('rollback',     4, 50, 1),
    ('pir',          4, 60, 1),
    ('attachments',  5, 10, 1);

CREATE TABLE IF NOT EXISTS `changes` (
    `id`                            INT NOT NULL AUTO_INCREMENT,
    `tenant_id`                     INT NULL,
    `title`                         VARCHAR(255) NOT NULL,
    `change_type_id`                INT NULL,
    `status_id`                     INT NULL,
    `priority_id`                   INT NULL,
    `impact_id`                     INT NULL,
    `category`                      VARCHAR(100) NULL,
    `requester_id`                  INT NULL,
    `assigned_to_id`                INT NULL,
    `approver_id`                   INT NULL,
    `approval_datetime`             DATETIME NULL,
    `approval_id`                   INT NULL,
    `template_version_id`           INT NULL,
    `work_start_datetime`           DATETIME NULL,
    `work_end_datetime`             DATETIME NULL,
    `outage_start_datetime`         DATETIME NULL,
    `outage_end_datetime`           DATETIME NULL,
    `description`                   LONGTEXT NULL,
    `reason_for_change`             LONGTEXT NULL,
    `risk_evaluation`               LONGTEXT NULL,
    `test_plan`                     LONGTEXT NULL,
    `rollback_plan`                 LONGTEXT NULL,
    `post_implementation_review`    LONGTEXT NULL,
    `risk_likelihood`               TINYINT NULL,
    `risk_impact_score`             TINYINT NULL,
    `risk_score`                    TINYINT NULL,
    `risk_level`                    VARCHAR(50) NULL,
    `risk_policy_version_id`        INT NULL,   -- #246: NULL = the built-in 5 x 5
    `pir_was_successful`            TINYINT(1) NULL,
    `pir_actual_start`              DATETIME NULL,
    `pir_actual_end`                DATETIME NULL,
    `pir_lessons_learned`           LONGTEXT NULL,
    `pir_follow_up`                 LONGTEXT NULL,
    `category_id`                   INT NULL,
    `template_id`                   INT NULL,
    `cab_required`                  TINYINT(1) NOT NULL DEFAULT 0,
    `cab_approval_type`             VARCHAR(20) NOT NULL DEFAULT 'all',
    `created_by_id`                 INT NULL,
    `created_datetime`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_datetime`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_changes_status_id` (`status_id`),
    KEY `ix_changes_priority_id` (`priority_id`),
    KEY `ix_changes_change_type_id` (`change_type_id`),
    KEY `ix_changes_impact_id` (`impact_id`),
    KEY `ix_changes_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_changes_requester` FOREIGN KEY (`requester_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_changes_assigned_to` FOREIGN KEY (`assigned_to_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_changes_approver` FOREIGN KEY (`approver_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_changes_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_changes_status` FOREIGN KEY (`status_id`) REFERENCES `change_statuses` (`id`),
    CONSTRAINT `fk_changes_priority` FOREIGN KEY (`priority_id`) REFERENCES `change_priorities` (`id`),
    CONSTRAINT `fk_changes_change_type` FOREIGN KEY (`change_type_id`) REFERENCES `change_types` (`id`),
    CONSTRAINT `fk_changes_impact` FOREIGN KEY (`impact_id`) REFERENCES `change_impacts` (`id`),
    CONSTRAINT `fk_changes_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_attachments` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `file_name`         VARCHAR(255) NOT NULL,
    `file_path`         VARCHAR(500) NOT NULL,
    `file_size`         INT NULL,
    `file_type`         VARCHAR(100) NULL,
    `uploaded_by_id`    INT NULL,
    `uploaded_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `sha256`            CHAR(64) NULL,
    `client_reference` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_attachment_reference` (`change_id`, `uploaded_by_id`, `client_reference`),
    CONSTRAINT `fk_change_attachments_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_change_attachments_uploaded_by` FOREIGN KEY (`uploaded_by_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_audit` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `analyst_id`        INT NOT NULL,
    `action_type`       VARCHAR(50) NOT NULL,
    `field_name`        VARCHAR(100) NULL,
    `old_value`         VARCHAR(1000) NULL,
    `new_value`         VARCHAR(1000) NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    INDEX `idx_change_audit_change` (`change_id`),
    CONSTRAINT `fk_change_audit_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_change_audit_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per approval round (#180 Part 1); see includes/changes/approvals.php.
-- fk_change_approvals_change is RESTRICT, NOT CASCADE, on purpose: a change that has
-- approval records is evidence, and a stray DELETE must fail rather than wipe them.
-- ChangesService::deleteChange() removes the rounds itself when the settings allow it.
CREATE TABLE IF NOT EXISTS `change_approvals` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `round_no`          INT NOT NULL,
    `route`             VARCHAR(20) NOT NULL,
    `state`             VARCHAR(20) NOT NULL,
    `is_independent`    TINYINT(1) NULL,
    `content_hash`      CHAR(64) NULL,
    `snapshot`          LONGTEXT NULL,
    `opened_by_id`      INT NULL,
    `opened_datetime`   DATETIME NOT NULL,
    `decided_by_id`     INT NULL,
    `decided_datetime`  DATETIME NULL,
    `decision_note`     TEXT NULL,
    `closed_reason`     VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_approvals_round` (`change_id`, `round_no`),
    CONSTRAINT `fk_change_approvals_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`),
    CONSTRAINT `fk_change_approvals_opened_by` FOREIGN KEY (`opened_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_change_approvals_decided_by` FOREIGN KEY (`decided_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every vote ever cast, never updated (#180 Part 1).
CREATE TABLE IF NOT EXISTS `change_approval_votes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `approval_id`       INT NOT NULL,
    `analyst_id`        INT NULL,
    `is_required`       TINYINT(1) NOT NULL,
    `is_counted`        TINYINT(1) NOT NULL,
    `vote`              VARCHAR(20) NOT NULL,
    `comment`           TEXT NULL,
    `content_hash`      CHAR(64) NULL,
    `was_current`       TINYINT(1) NULL,
    `voted_datetime`    DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_cav_approval` (`approval_id`),
    CONSTRAINT `fk_cav_approval` FOREIGN KEY (`approval_id`) REFERENCES `change_approvals` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cav_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every saved version of a change's long-text fields, in full (#180 Part 2).
-- Written only by ChangesService, in the same transaction as the save; never
-- updated or deleted by any endpoint. See includes/changes/revisions.php.
CREATE TABLE IF NOT EXISTS `change_text_revisions` (
    `id`                BIGINT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `field_key`         VARCHAR(40) NOT NULL,
    `content`           LONGTEXT NULL,
    `content_format`    VARCHAR(10) NOT NULL,
    `content_hash`      CHAR(64) NOT NULL,
    `is_baseline`       TINYINT(1) NOT NULL DEFAULT 0,
    `editor_id`         INT NULL,
    `source`            VARCHAR(10) NOT NULL,
    `created_datetime`  DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_ctr_change_field` (`change_id`, `field_key`, `id`),
    CONSTRAINT `fk_ctr_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ctr_editor` FOREIGN KEY (`editor_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_comments` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `analyst_id`        INT NOT NULL,
    `comment_text`      LONGTEXT NOT NULL,
    `is_internal`       TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    INDEX `idx_change_comments_change` (`change_id`),
    CONSTRAINT `fk_change_comments_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_change_comments_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_cab_members` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `analyst_id`        INT NOT NULL,
    `is_required`       TINYINT(1) NOT NULL DEFAULT 1,
    `vote`              VARCHAR(20) NULL,
    `vote_comment`      TEXT NULL,
    `vote_datetime`     DATETIME NULL,
    `added_by_id`       INT NULL,
    `added_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cab_change_analyst` (`change_id`, `analyst_id`),
    CONSTRAINT `fk_cab_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cab_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_cab_added_by` FOREIGN KEY (`added_by_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_checklist_items` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `change_id`             INT NOT NULL,
    `description`           VARCHAR(500) NOT NULL,
    `is_completed`          TINYINT(1) NOT NULL DEFAULT 0,
    `completed_by_id`       INT NULL,
    `completed_datetime`    DATETIME NULL,
    `display_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_checklist_change` (`change_id`),
    CONSTRAINT `fk_checklist_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_checklist_completed_by` FOREIGN KEY (`completed_by_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #509: the configuration items a change touches - its blast radius is shown on
-- the change, and the CI lists its changes. One company: the link rule (ChangesService::linkCi).
CREATE TABLE IF NOT EXISTS `change_cmdb_objects` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `change_id`        INT NOT NULL,
    `cmdb_object_id`   INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_cmdb_objects` (`change_id`, `cmdb_object_id`),
    KEY `idx_change_cmdb_objects_ci` (`cmdb_object_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_relations` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `change_id`         INT NOT NULL,
    `related_type`      VARCHAR(20) NOT NULL,
    `related_id`        INT NOT NULL,
    `relation_type`     VARCHAR(30) NOT NULL,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_relations_change` (`change_id`),
    INDEX `idx_relations_related` (`related_type`, `related_id`),
    CONSTRAINT `fk_relations_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_relations_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Incidents (tickets) linked to a change — the Change Management twin of
-- problem_tickets. Right-click a ticket → "Link to change".
CREATE TABLE IF NOT EXISTS `change_tickets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `change_id`        INT NOT NULL,
    `ticket_id`        INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_ticket` (`change_id`, `ticket_id`),
    KEY `ix_ctickets_ticket` (`ticket_id`),
    CONSTRAINT `fk_ctickets_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ctickets_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_categories` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_templates` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `name`                      VARCHAR(200) NOT NULL,
    `description`               VARCHAR(500) NULL,
    `change_type_id`            INT NULL,
    `priority_id`               INT NULL,
    `impact_id`                 INT NULL,
    `category_id`               INT NULL,
    `risk_likelihood`           TINYINT NULL,
    `risk_impact_score`         TINYINT NULL,
    `description_template`      LONGTEXT NULL,
    `reason_template`           LONGTEXT NULL,
    `risk_template`             LONGTEXT NULL,
    `test_plan_template`        LONGTEXT NULL,
    `rollback_plan_template`    LONGTEXT NULL,
    `is_active`                 TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`             INT NOT NULL DEFAULT 0,
    `created_by_id`             INT NULL,
    `created_datetime`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `scope_use`                 TEXT NULL,
    `scope_not`                 TEXT NULL,
    `open_fields`               VARCHAR(255) NOT NULL DEFAULT 'description',
    `current_version_id`        INT NULL,
    `retired_datetime`          DATETIME NULL,
    `risk_policy_version_id`    INT NULL,   -- #246: the risk policy its ratings were given under
    `checklist_template_id`     INT NULL,   -- GH #558: the checklist a change raised from it gets (working draft; frozen into each version)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_template_category` FOREIGN KEY (`category_id`) REFERENCES `change_categories` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_template_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_template_change_type` FOREIGN KEY (`change_type_id`) REFERENCES `change_types` (`id`),
    CONSTRAINT `fk_template_priority` FOREIGN KEY (`priority_id`) REFERENCES `change_priorities` (`id`),
    CONSTRAINT `fk_template_impact` FOREIGN KEY (`impact_id`) REFERENCES `change_impacts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every version of a template submitted for approval (#180 §8); immutable once approved.
-- RESTRICT on the template: a template with versions is evidence for every change it approved.
CREATE TABLE IF NOT EXISTS `change_template_versions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `template_id`       INT NOT NULL,
    `version_no`        INT NOT NULL,
    `state`             VARCHAR(20) NOT NULL,
    `content`           LONGTEXT NOT NULL,
    `content_hash`      CHAR(64) NOT NULL,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL,
    `approved_by_id`    INT NULL,
    `approved_datetime` DATETIME NULL,
    `approval_note`     TEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ctv_template_version` (`template_id`, `version_no`),
    CONSTRAINT `fk_ctv_template` FOREIGN KEY (`template_id`) REFERENCES `change_templates` (`id`),
    CONSTRAINT `fk_ctv_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ctv_approved_by` FOREIGN KEY (`approved_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Change risk policies (#246): one row per install (tenant_id NULL) today, a company's own later.
-- current_version_id NULL = the built-in 5 x 5. See includes/changes/risk_policy.php.
CREATE TABLE IF NOT EXISTS `change_risk_policies` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `tenant_id`          INT NULL,
    `current_version_id` INT NULL,
    `updated_by_id`      INT NULL,
    `updated_datetime`   DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_crp_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every saved version of a risk policy; never updated, so a change always shows the scale it was rated on.
CREATE TABLE IF NOT EXISTS `change_risk_policy_versions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `policy_id`        INT NOT NULL,
    `version_no`       INT NOT NULL,
    `content`          LONGTEXT NOT NULL,
    `content_hash`     CHAR(64) NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_crpv_policy_version` (`policy_id`, `version_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who may use a template (#180 §8): no rows = everyone with Change Management.
CREATE TABLE IF NOT EXISTS `change_template_teams` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `template_id` INT NOT NULL,
    `team_id`     INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ctt_template_team` (`template_id`, `team_id`),
    CONSTRAINT `fk_ctt_template` FOREIGN KEY (`template_id`) REFERENCES `change_templates` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ctt_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `change_notifications` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `change_id`         INT NOT NULL,
    `notification_type` VARCHAR(50) NOT NULL,
    `message`           VARCHAR(500) NOT NULL,
    `is_read`           TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_notifications_analyst` (`analyst_id`, `is_read`),
    CONSTRAINT `fk_notification_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_notification_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Problem Management
-- ----------------------------------------------------------
-- A Problem is the root cause behind one or more incidents (tickets). Company-scoped
-- via tenant_id like tickets (NULL = Default/triage); invisible at N=1.
CREATE TABLE IF NOT EXISTS `problems` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `tenant_id`           INT NULL,
    `problem_number`      VARCHAR(20) NULL,
    `title`               VARCHAR(255) NOT NULL,
    `description`         LONGTEXT NULL,
    `status_id`           INT NULL,
    `priority_id`         INT NULL,
    `assigned_analyst_id` INT NULL,
    `root_cause`          LONGTEXT NULL,
    `workaround`          LONGTEXT NULL,
    `is_known_error`      TINYINT(1) NOT NULL DEFAULT 0,
    `created_by_id`       INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_datetime`     DATETIME NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_problems_status_id` (`status_id`),
    KEY `ix_problems_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_problems_status` FOREIGN KEY (`status_id`) REFERENCES `problem_statuses` (`id`),
    CONSTRAINT `fk_problems_priority` FOREIGN KEY (`priority_id`) REFERENCES `problem_priorities` (`id`),
    CONSTRAINT `fk_problems_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Major incidents (wiki Major-Incidents-Design, stage 1). A major incident is a MODULE ON TOP
-- OF A TICKET: the incident itself stays the ticket (SLAs, emails, permissions, reporting); these
-- tables hold the procedure around it - who declared it and why, its roles, its timeline.
CREATE TABLE IF NOT EXISTS `major_incidents` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `tenant_id`          INT NULL,            -- the ticket's company, copied when declared
    `ticket_id`          INT NOT NULL,        -- THE incident; one active major incident per ticket
    `status`             VARCHAR(12) NOT NULL DEFAULT 'active',   -- active | resolved | stood_down
    `summary`            VARCHAR(1000) NULL,  -- what is happening and who is affected, in a line or two
    `bridge_url`         VARCHAR(500) NULL,   -- the Teams / Zoom meeting link (FreeITSM hosts no calls)
    `declared_by`        INT NULL,
    `declared_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_by`        INT NULL,
    `resolved_datetime`  DATETIME NULL,
    `stood_down_reason`  VARCHAR(1000) NULL,  -- why a declaration made in error was withdrawn
    -- Stage 3, communication:
    `status_incident_id` INT NULL,            -- the Service Status incident linked to it (status_incidents.id)
    `warroom_channel_id` INT NULL,            -- the War Room channel linked to it
    `update_every_minutes` INT NULL,          -- its own update interval; NULL = Settings -> General's, 0 = none
    `last_comms_datetime` DATETIME NULL,      -- when the last update went out (the update clock starts again)
    `update_due_told_datetime` DATETIME NULL, -- when the "update due" bell last rang - once per due time
    `stakeholder_emails` VARCHAR(2000) NULL,  -- who outside the team is told, one address per line
    -- Stage 5, playbooks:
    `playbook_id`        INT NULL,            -- the playbook it runs under (NULL = from before playbooks: the default)
    `stage_id`           INT NULL,            -- where it is in it
    `stage_datetime`     DATETIME NULL,       -- since when
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incidents_ticket` (`ticket_id`),
    KEY `idx_major_incidents_status_incident` (`status_incident_id`),
    KEY `idx_major_incidents_status` (`status`, `declared_datetime`),
    KEY `idx_major_incidents_tenant` (`tenant_id`),
    CONSTRAINT `fk_major_incidents_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The criteria shown as a checklist when declaring (Major incidents -> Settings -> Criteria).
CREATE TABLE IF NOT EXISTS `major_incident_criteria` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(150) NOT NULL,
    `description`    VARCHAR(500) NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which criteria were ticked when a major incident was declared (the name kept as it was then).
CREATE TABLE IF NOT EXISTS `major_incident_criteria_met` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `criterion_id`       INT NULL,
    `name`               VARCHAR(150) NOT NULL,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_criteria_met_mi` (`major_incident_id`),
    CONSTRAINT `fk_major_incident_criteria_met_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The roles (Major incidents -> Settings -> Roles). is_manager marks the major incident manager,
-- the one role that always exists; is_required asks for someone before the incident is resolved.
CREATE TABLE IF NOT EXISTS `major_incident_roles` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100) NOT NULL,
    `description`    VARCHAR(500) NULL,
    `is_manager`     TINYINT(1) NOT NULL DEFAULT 0,
    `is_required`    TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `gets_update_reminders` TINYINT(1) NOT NULL DEFAULT 0,   -- stage 3: told when an update is due (the manager always is)
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who holds each role on a major incident.
CREATE TABLE IF NOT EXISTS `major_incident_role_holders` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `role_id`            INT NOT NULL,
    `analyst_id`         INT NOT NULL,
    `assigned_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_major_incident_role_holders` (`major_incident_id`, `role_id`),
    CONSTRAINT `fk_major_incident_role_holders_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The timeline: one row per thing that happened, in time order (declared, a role given, the
-- summary or the meeting link changed, resolved, stood down...). Never edited, never deleted.
CREATE TABLE IF NOT EXISTS `major_incident_events` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `event`              VARCHAR(30) NOT NULL,
    `analyst_id`         INT NULL,
    `detail`             VARCHAR(1000) NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_events_mi` (`major_incident_id`, `created_datetime`),
    CONSTRAINT `fk_major_incident_events_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stage 3: every update sent - written once, to the audiences ticked (status, people, stakeholders,
-- channel), each audience's own wording if one was given, and how each went. Never edited.
CREATE TABLE IF NOT EXISTS `major_incident_comms` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `message`            TEXT NOT NULL,
    `audiences`          VARCHAR(100) NOT NULL DEFAULT '',   -- comma separated: status,people,stakeholders,channel
    `wording`            TEXT NULL,           -- JSON {audience: its own text}, only the ones that differ
    `results`            VARCHAR(2000) NULL,  -- JSON {audience: {sent, failed, error...}}
    `sent_by`            INT NULL,
    `sent_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_comms_mi` (`major_incident_id`, `sent_datetime`),
    CONSTRAINT `fk_major_incident_comms_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stage 4: the post-incident review. One per major incident, owned by its manager, due in N
-- working days (Settings -> General); its questions are COPIED from the template when it starts,
-- so changing the template never rewrites a review. Actions are tasks; "root cause not known"
-- is a problem linked to the major incident's ticket.
CREATE TABLE IF NOT EXISTS `major_incident_review_questions` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `question`       VARCHAR(300) NOT NULL,
    `hint`           VARCHAR(500) NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `major_incident_reviews` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `status`             VARCHAR(12) NOT NULL DEFAULT 'open',   -- open | completed
    `owner_analyst_id`   INT NULL,
    `due_date`           DATE NULL,
    `root_cause_known`   TINYINT(1) NULL,     -- NULL not decided, 1 known (root_cause says what), 0 not known (problem_id)
    `root_cause`         TEXT NULL,
    `problem_id`         INT NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_by`       INT NULL,
    `completed_datetime` DATETIME NULL,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_major_incident_reviews_mi` (`major_incident_id`),
    KEY `idx_major_incident_reviews_open` (`status`, `due_date`),
    CONSTRAINT `fk_major_incident_reviews_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `major_incident_review_answers` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `review_id`      INT NOT NULL,
    `question_id`    INT NULL,            -- the template question it came from (it may change or go)
    `question`       VARCHAR(300) NOT NULL,
    `hint`           VARCHAR(500) NULL,
    `answer`         TEXT NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_review_answers_review` (`review_id`),
    CONSTRAINT `fk_major_incident_review_answers_review` FOREIGN KEY (`review_id`) REFERENCES `major_incident_reviews` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `major_incident_review_actions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `review_id`         INT NOT NULL,
    `task_id`           INT NOT NULL,     -- the task the action became (a deleted task shows as gone)
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_review_actions_review` (`review_id`),
    CONSTRAINT `fk_major_incident_review_actions_review` FOREIGN KEY (`review_id`) REFERENCES `major_incident_reviews` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stage 5: playbooks - the major incident procedure, yours to shape. A playbook has on-declare
-- steps, ordered stages each with a checklist, and its own overrides of Settings -> General
-- (NULL = General's). One is the default (the ITIL starter, seeded). A stage's STEPS are ordinary
-- workflows on major_incident.stage_entered whose condition names the stage - not stored here.
CREATE TABLE IF NOT EXISTS `major_incident_playbooks` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `name`                   VARCHAR(150) NOT NULL,
    `description`            VARCHAR(1000) NULL,
    `is_default`             TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`              TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`          INT NOT NULL DEFAULT 0,
    `on_declare_channel`     TINYINT(1) NOT NULL DEFAULT 0,   -- open a War Room channel
    `on_declare_status`      TINYINT(1) NOT NULL DEFAULT 0,   -- open a Service Status incident
    `on_declare_priority_id` INT NULL,                         -- set the ticket's priority
    `update_every_minutes`   INT NULL,
    `children_on_resolve`    VARCHAR(10) NULL,
    `review_mode`            VARCHAR(10) NULL,
    `review_due_days`        INT NULL,
    `is_demo`                TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `major_incident_playbook_stages` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `playbook_id`    INT NOT NULL,
    `name`           VARCHAR(100) NOT NULL,
    `description`    VARCHAR(500) NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_playbook_stages_pb` (`playbook_id`, `display_order`),
    CONSTRAINT `fk_major_incident_playbook_stages_pb` FOREIGN KEY (`playbook_id`) REFERENCES `major_incident_playbooks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `major_incident_stage_items` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `stage_id`       INT NOT NULL,
    `item`           VARCHAR(300) NOT NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_stage_items_stage` (`stage_id`),
    CONSTRAINT `fk_major_incident_stage_items_stage` FOREIGN KEY (`stage_id`) REFERENCES `major_incident_playbook_stages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What was ticked on a major incident's stage checklists - the item's words COPIED, so a later
-- change to the playbook never rewrites what was done.
CREATE TABLE IF NOT EXISTS `major_incident_stage_checks` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `major_incident_id`  INT NOT NULL,
    `item_id`            INT NULL,
    `stage_id`           INT NULL,
    `item`               VARCHAR(300) NOT NULL,
    `done_by`            INT NULL,
    `done_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_major_incident_stage_checks` (`major_incident_id`, `item_id`),
    CONSTRAINT `fk_major_incident_stage_checks_mi` FOREIGN KEY (`major_incident_id`) REFERENCES `major_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stage 6: signals that SUGGEST a major incident (Q3: a person declares, unless a signal is set
-- to declare by itself). One row per suggestion: what fired, what it is about, and what became of
-- it - declared (which major incident), dismissed (by whom), or still open.
CREATE TABLE IF NOT EXISTS `major_incident_suggestions` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `signal_type`         VARCHAR(20) NOT NULL,      -- status_outage | cmdb_cluster  (TRAP: SIGNAL is a reserved word)
    `status`              VARCHAR(10) NOT NULL DEFAULT 'open',   -- open | declared | dismissed
    `ticket_id`           INT NULL,                  -- cmdb_cluster: the newest of the tickets
    `status_incident_id`  INT NULL,                  -- status_outage: the Service Status incident
    `cmdb_object_id`      INT NULL,
    `ticket_count`        INT NULL,
    `detail`              VARCHAR(500) NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `decided_by`          INT NULL,
    `decided_datetime`    DATETIME NULL,
    `major_incident_id`   INT NULL,
    `is_demo`             TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_major_incident_suggestions_status` (`status`, `created_datetime`),
    KEY `idx_major_incident_suggestions_ticket` (`ticket_id`),
    KEY `idx_major_incident_suggestions_si` (`status_incident_id`),
    KEY `idx_major_incident_suggestions_cmdb` (`cmdb_object_id`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── News (wiki News-Design, stage 1) ─────────────────────────────────────────
-- Stories for the self-service portal, built from blocks (never free HTML), aimed at
-- everyone, chosen companies and/or chosen People groups, optionally with "I've read this".
-- Topics (News -> Settings -> Topics): a short list with a colour, shown on a story and
-- used to filter the portal's News page.
CREATE TABLE IF NOT EXISTS `news_topics` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(60) NOT NULL,
    `colour`         VARCHAR(7) NOT NULL DEFAULT '#2563eb',
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A story. status is what a person chose (draft | published | withdrawn); scheduled and
-- expired are WORKED OUT from publish_at / expire_at against UTC now, never stored, so a
-- story goes live and comes down with no job having to run. Times are UTC.
-- Audience: is_everyone = 1 is for everybody; otherwise news_audiences narrows it to
-- companies and/or People groups (a person must match both kinds when both are listed).
CREATE TABLE IF NOT EXISTS `news_stories` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `title`                VARCHAR(200) NOT NULL,
    `summary`              VARCHAR(500) NULL,
    `topic_id`             INT NULL,
    `status`               VARCHAR(12) NOT NULL DEFAULT 'draft',
    `publish_at`           DATETIME NULL,
    `expire_at`            DATETIME NULL,
    `published_datetime`   DATETIME NULL,
    `is_everyone`          TINYINT(1) NOT NULL DEFAULT 1,
    `is_pinned`            TINYINT(1) NOT NULL DEFAULT 0,
    `confirm_required`     TINYINT(1) NOT NULL DEFAULT 0,
    `confirm_by`           DATE NULL,
    `template_id`          INT NULL,
    `created_by`           INT NULL,
    `created_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_by`           INT NULL,
    `updated_datetime`     DATETIME NULL,
    `published_by`         INT NULL,
    `is_demo`              TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_news_stories_live` (`status`, `publish_at`, `expire_at`),
    KEY `idx_news_stories_topic` (`topic_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The blocks of a story, in order. content is JSON in the block type's own shape,
-- validated by NewsService::cleanBlock() - text is cleaned by the HTML sanitiser.
CREATE TABLE IF NOT EXISTS `news_blocks` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `story_id`       INT NOT NULL,
    `block_type`     VARCHAR(20) NOT NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `content`        MEDIUMTEXT NOT NULL,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_news_blocks_story` (`story_id`, `display_order`),
    CONSTRAINT `fk_news_blocks_story` FOREIGN KEY (`story_id`) REFERENCES `news_stories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who a story is for, when it is not for everyone: audience_type company (tenants.id) |
-- group (directory_groups.id, People -> Groups).
CREATE TABLE IF NOT EXISTS `news_audiences` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `story_id`       INT NOT NULL,
    `audience_type`  VARCHAR(10) NOT NULL,
    `audience_id`    INT NOT NULL,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_news_audiences` (`story_id`, `audience_type`, `audience_id`),
    CONSTRAINT `fk_news_audiences_story` FOREIGN KEY (`story_id`) REFERENCES `news_stories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A portal person opened a story (read_datetime, the first time) and, where the story asks
-- for it, pressed "I've read this" (confirmed_datetime). One row per person per story.
CREATE TABLE IF NOT EXISTS `news_reads` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `story_id`            INT NOT NULL,
    `user_id`             INT NOT NULL,
    `read_datetime`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `confirmed_datetime`  DATETIME NULL,
    `is_demo`             TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_news_reads` (`story_id`, `user_id`),
    KEY `idx_news_reads_user` (`user_id`),
    CONSTRAINT `fk_news_reads_story` FOREIGN KEY (`story_id`) REFERENCES `news_stories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Templates (News -> Settings -> Templates): a starting arrangement of blocks (JSON, the same
-- shape as news_blocks) and the publishing options it sets (JSON: pinned, confirm, expire).
-- builtin_key marks the seven that ship, so Database Verification never seeds one twice.
CREATE TABLE IF NOT EXISTS `news_templates` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100) NOT NULL,
    `description`    VARCHAR(300) NULL,
    `builtin_key`    VARCHAR(30) NULL,
    `blocks`         MEDIUMTEXT NOT NULL,
    `options`        TEXT NULL,
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_news_templates_builtin` (`builtin_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pictures in stories, stored through uploadStoreFile() (file store news-images) under a
-- random name. Served only by news image endpoints that check the reader may see the story.
CREATE TABLE IF NOT EXISTS `news_images` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `story_id`         INT NULL,
    `stored_name`      VARCHAR(100) NOT NULL,
    `original_name`    VARCHAR(255) NULL,
    `mime`             VARCHAR(50) NOT NULL,
    `size_bytes`       INT NOT NULL DEFAULT 0,
    `alt_text`         VARCHAR(300) NULL,
    `uploaded_by`      INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_news_images_story` (`story_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Portal designer (wiki Portal-Designer-Design, GH #604) ──────────────────
-- The portal home page for one company, or the default (tenant_id 0) for everyone
-- whose company has none. No row at all = the template named by System ->
-- Self-service portal -> Appearance -> Home page layout, so an install that never
-- stores a design sees no change. includes/portal_designer.php is the only writer.
CREATE TABLE IF NOT EXISTS `portal_designs` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL DEFAULT 0,          -- 0 = the default design
    `look`             VARCHAR(20) NOT NULL DEFAULT 'classic',   -- classic | cards
    `template`         VARCHAR(20) NOT NULL DEFAULT '',  -- the template it started from
    `style`            TEXT NULL,                        -- JSON, PORTAL_DESIGN_STYLE choices (stage 3); NULL = every default
    `menu`             TEXT NULL,                        -- JSON, the menu's own names / hidden items; NULL = as the portal names them
    `updated_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    -- one design per company
    UNIQUE KEY `uq_portal_designs_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portal_design_sections` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `design_id`  INT NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `layout`     VARCHAR(20) NOT NULL DEFAULT 'one',   -- one | halves | two_one | one_two | thirds
    PRIMARY KEY (`id`),
    KEY `idx_portal_design_sections_design` (`design_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portal_design_widgets` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `section_id` INT NOT NULL,
    `col`        TINYINT NOT NULL DEFAULT 0,             -- 0-based column within the section
    `sort_order` INT NOT NULL DEFAULT 0,
    `widget`     VARCHAR(40) NOT NULL,                   -- portalDesignWidgets() key; each at most once per design
    `title`      VARCHAR(60) NULL,                       -- your own heading; NULL = the translated default
    `options`    TEXT NULL,                              -- JSON, checked by portalDesignValidate()
    PRIMARY KEY (`id`),
    KEY `idx_portal_design_widgets_section` (`section_id`, `col`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `problem_statuses` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `is_closed`        TINYINT(1) NOT NULL DEFAULT 0,
    `colour`           VARCHAR(20) NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `problem_priorities` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `colour`           VARCHAR(20) NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The incident link: which tickets a problem explains.
CREATE TABLE IF NOT EXISTS `problem_tickets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `problem_id`       INT NOT NULL,
    `ticket_id`        INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_problem_ticket` (`problem_id`, `ticket_id`),
    KEY `ix_ptickets_ticket` (`ticket_id`),
    CONSTRAINT `fk_ptickets_problem` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ptickets_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ticket-to-ticket links (self-referential, typed). relation_type:
--   'related'   = symmetric (order doesn't matter; reciprocal duplicates blocked);
--   'duplicate' = source is a DUPLICATE OF target (target is the master);
--   'parent'    = source is the PARENT OF target (target is the child).
-- The service enforces: no self-link, at most one parent per child, at most one
-- duplicate-master per ticket, and same-company only on multi-tenant installs.
CREATE TABLE IF NOT EXISTS `ticket_links` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `source_ticket_id`  INT NOT NULL,
    `target_ticket_id`  INT NOT NULL,
    `relation_type`     VARCHAR(20) NOT NULL DEFAULT 'related',
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_link` (`source_ticket_id`, `target_ticket_id`, `relation_type`),
    KEY `ix_ticket_links_target` (`target_ticket_id`),
    CONSTRAINT `fk_ticket_links_source` FOREIGN KEY (`source_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_links_target` FOREIGN KEY (`target_ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `problem_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `problem_id`       INT NOT NULL,
    `analyst_id`       INT NOT NULL,
    `action_type`      VARCHAR(20) NOT NULL,
    `field_name`       VARCHAR(100) NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_paudit_problem` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Free-text journal notes on a problem (who / when / the note).
CREATE TABLE IF NOT EXISTS `problem_notes` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `problem_id`       INT NOT NULL,
    `analyst_id`       INT NULL,
    `note`             LONGTEXT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_pnotes_problem` (`problem_id`),
    CONSTRAINT `fk_pnotes_problem` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Calendar
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `calendar_categories` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `name`          VARCHAR(100) NOT NULL,
    `color`         VARCHAR(7) NOT NULL DEFAULT '#ef6c00',
    `description`   VARCHAR(500) NULL,
    `is_active`     TINYINT(1) NOT NULL DEFAULT 1,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_events` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `title`             VARCHAR(255) NOT NULL,
    `description`       LONGTEXT NULL,
    `category_id`       INT NULL,
    `start_datetime`    DATETIME NOT NULL,
    `end_datetime`      DATETIME NULL,
    `all_day`           TINYINT(1) NOT NULL DEFAULT 0,
    `location`          VARCHAR(255) NULL,
    `contract_id`       INT NULL,
    `created_by`        INT NOT NULL,
    -- Marks auto-generated events (e.g. 'asset_warranty'); NULL = a normal,
    -- user-created event. Lets a generator resync its own events without
    -- touching manual ones.
    `source`            VARCHAR(30) NULL,
    `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_calendar_events_category` FOREIGN KEY (`category_id`) REFERENCES `calendar_categories` (`id`),
    CONSTRAINT `fk_calendar_events_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------
-- Scheduled work -> the analyst's own calendar (GH discussion #75)
-- ----------------------------------------------------------
--
-- Three tables, and the split is the point:
--
--   calendar_connections  ONE per install (usually), configured by an admin.
--                         Microsoft app-only and Google Workspace domain-wide
--                         delegation BOTH authenticate as the app rather than as
--                         each person, so credentials belong here, not per user.
--   calendar_enrolments   ONE per analyst. Whether they want it at all, which
--                         connection, and WHICH ADDRESS is theirs.
--   calendar_sync_events  What we put where. Without this a reassignment leaves
--                         an orphan in somebody's calendar forever.
--
-- ⚠️ Provider-agnostic ON PURPOSE. FreeITSM already runs this pattern three
-- times (messaging: Twilio/Meta; issue trackers: Jira/Azure DevOps; mailboxes:
-- Microsoft/Google/IMAP) — see includes/integrations/IssueTrackerProvider.php,
-- which itself says it copied MessagingProvider rather than reinventing. Only
-- create/update/delete-an-event differs between providers; everything difficult
-- here (whose work, what happens on reassign, not orphaning) is shared.

CREATE TABLE IF NOT EXISTS `calendar_connections` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `name`                VARCHAR(100) NOT NULL,
    -- 'microsoft' today. 'google' is the next one and needs no schema change.
    `provider`            VARCHAR(20) NOT NULL DEFAULT 'microsoft',
    -- Encrypted JSON, same convention as integration_connections.credentials.
    -- NULL when borrowing a mailbox's credentials instead (below).
    `credentials`         LONGTEXT NULL,
    -- Borrow the Azure app registration already configured for a mailbox rather
    -- than registering a second app. Most installs have done the Azure dance for
    -- mail already; adding Calendars.ReadWrite to that app is far less work than
    -- starting again. NULL = this connection carries its own credentials.
    -- ⚠️ ON DELETE SET NULL, not CASCADE: deleting a mailbox must not silently
    -- delete the calendar connection and everyone's enrolment with it. It breaks
    -- loudly instead, which is recoverable.
    `mailbox_id`          INT NULL,
    `is_active`           TINYINT(1) NOT NULL DEFAULT 1,
    -- Cached app-only access token, encrypted, exactly as target_mailboxes does
    -- it. App-only tokens carry no refresh token and last about an hour, so this
    -- is a cache and not a credential store — but it is still a bearer token that
    -- grants calendar access on its own, so it is encrypted like one.
    `token_data`          LONGTEXT NULL,
    `last_error`          VARCHAR(500) NULL,
    `last_error_datetime` DATETIME NULL,
    `created_by`          INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_calendar_connections_mailbox` FOREIGN KEY (`mailbox_id`) REFERENCES `target_mailboxes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_enrolments` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `analyst_id`         INT NOT NULL,
    -- 'off' | 'push' | 'feed'. ONE choice, not independent switches: with both a
    -- push and a subscribed feed live you see every scheduled ticket TWICE, once
    -- as a real event and once from the subscription.
    `mode`               VARCHAR(10) NOT NULL DEFAULT 'off',
    -- What of a TASK reaches the calendar: 'off' | 'work' | 'due' | 'both' (#75).
    -- Separate from `mode`, which decides HOW things get there. Folding the two
    -- together would need eight values to say two independent things, and
    -- turning tickets off would silently take tasks with them. Defaults to
    -- 'off': nobody asked for their task list to appear in Outlook overnight.
    `task_mode`          VARCHAR(10) NOT NULL DEFAULT 'off',
    `connection_id`      INT NULL,
    -- The mailbox to write into. Normally analysts.email, but an analyst's
    -- FreeITSM address is not always their mailbox UPN — a local account with a
    -- personal address, or an LDAP import keyed differently. Without this the
    -- only fix would be changing the address they log in with.
    `calendar_address`   VARCHAR(255) NULL,
    -- Reserved: encrypted per-analyst tokens, for a provider that genuinely needs
    -- them (a personal, non-Workspace Google account). Neither provider planned
    -- today uses it — the row exists so adding one is not a migration.
    `credentials`        LONGTEXT NULL,
    -- Microsoft Graph delta token for reading CHANGES back out of this mailbox
    -- (GH #75, bi-directional). Opaque and long. NULL = never polled, so the
    -- next run takes a baseline and applies nothing.
    -- Graph change-notification subscription for this mailbox (GH #75).
    -- Notifications make a change land in seconds instead of on the next poll;
    -- the poll REMAINS as a backstop, because a notification that never arrives
    -- looks exactly like nothing having changed.
    `subscription_id`      VARCHAR(255) NULL,
    -- Graph caps calendar subscriptions at ~3 days, so the cron renews them.
    `subscription_expires` DATETIME NULL,
    -- Random per subscription, echoed by Graph in every notification. It is the
    -- ONLY thing distinguishing a real callback from anyone on the internet
    -- POSTing to a deliberately public endpoint.
    `subscription_secret`  VARCHAR(128) NULL,
    `delta_token`        TEXT NULL,
    `delta_synced_datetime` DATETIME NULL,
    `last_sync_datetime` DATETIME NULL,
    `last_error`         VARCHAR(500) NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_calendar_enrolment_analyst` (`analyst_id`),
    CONSTRAINT `fk_calendar_enrolments_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_calendar_enrolments_connection` FOREIGN KEY (`connection_id`) REFERENCES `calendar_connections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_sync_events` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    -- A row belongs to a ticket OR a task, never both, so both are nullable
    -- (#75). An install that predates tasks is relaxed by the probed MODIFY in
    -- api/system/db_verify.php.
    `ticket_id`          INT NULL,
    `task_id`            INT NULL,
    -- 'work' | 'due'. ONE TASK CAN PRODUCE TWO EVENTS: its scheduled work
    -- window and its due date. Without this the second write finds the first
    -- row and overwrites it, so an analyst who asked for both gets whichever
    -- was reconciled last. Tickets only ever have a work window, hence the
    -- default and no migration for existing rows.
    `kind`               VARCHAR(16) NOT NULL DEFAULT 'work',
    -- WHOSE calendar it went into. Not derivable from the ticket at delete time:
    -- reassignment changes tickets.owner_id, and by then this row is the only
    -- record of who the event was actually created for.
    `analyst_id`         INT NOT NULL,
    `connection_id`      INT NULL,
    -- The provider's id for the event. Graph's are long and opaque.
    `remote_event_id`    VARCHAR(500) NOT NULL,
    -- The address it was written to, stored rather than looked up: an analyst can
    -- change calendar_address, and the event still lives in the OLD mailbox.
    `remote_calendar`    VARCHAR(255) NOT NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- One event per ticket per person. A ticket reassigned A -> B -> A must not
    -- accumulate rows, and this is what makes "delete the old one" a lookup.
    -- One event per ticket per person. A ticket reassigned A -> B -> A must not
    -- accumulate rows, and this is what makes "delete the old one" a lookup.
    --
    -- Still correct now ticket_id is nullable: MySQL allows any number of NULLs
    -- in a UNIQUE index, so task rows pass straight through it rather than
    -- colliding on (NULL, analyst).
    UNIQUE KEY `uniq_calendar_sync_ticket_analyst` (`ticket_id`, `analyst_id`),
    KEY `idx_calendar_sync_ticket` (`ticket_id`),
    -- The task equivalent MUST include `kind`, or a task's work event and its
    -- due event are the same row.
    UNIQUE KEY `uniq_calendar_sync_task_analyst_kind` (`task_id`, `analyst_id`, `kind`),
    KEY `idx_calendar_sync_task` (`task_id`),
    CONSTRAINT `fk_calendar_sync_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_calendar_sync_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_calendar_sync_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tasks had NO history at all until calendar sync could change one from outside
-- FreeITSM (#75) - a due date dragged in Outlook is a change nobody in FreeITSM
-- made. Mirrors ticket_audit rather than inventing a second shape for the same
-- idea, plus a `source` so an Outlook-driven change is tellable from a person's.
CREATE TABLE IF NOT EXISTS `task_audit` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `task_id`            INT NOT NULL,
    -- NULL when it was not a person: a calendar sync, a cron.
    `analyst_id`         INT NULL,
    `field_name`         VARCHAR(100) NOT NULL,
    `old_value`          VARCHAR(500) NULL,
    `new_value`          VARCHAR(500) NULL,
    `source`             VARCHAR(20) NOT NULL DEFAULT 'app',
    `created_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_task_audit_task` (`task_id`),
    CONSTRAINT `fk_task_audit_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_audit_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- ----------------------------------------------------------
-- Morning Checks
-- ----------------------------------------------------------

-- Optional grouping for the morning round (discussion #64). A check may sit in
-- one group or none; ungrouped checks behave exactly as they always have, so an
-- install that never opens the Groups tab sees no change.
--
-- ⚠️ ASSIGNMENT HERE IS GUIDANCE, NOT A LOCK. Nothing in the save path consults
-- it. Whoever is in first thing can complete any check, which is the whole point
-- on the morning somebody is off sick — the request was for routing and
-- ownership, not for a permission.
CREATE TABLE IF NOT EXISTS `morningChecks_Groups` (
    `GroupID`           INT NOT NULL AUTO_INCREMENT,
    `GroupName`         VARCHAR(255) NOT NULL,
    `GroupDescription`  LONGTEXT NULL,
    -- A group may be routed to a team OR to one analyst. Both NULL = nobody in
    -- particular, which is the default and stays the common case.
    `AssignedTeamID`    INT NULL,
    `AssignedAnalystID` INT NULL,
    `IsActive`          TINYINT(1) NOT NULL DEFAULT 1,
    `SortOrder`         INT NOT NULL DEFAULT 0,
    `CreatedDate`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ModifiedDate`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`GroupID`),
    KEY `ix_mcg_team` (`AssignedTeamID`),
    KEY `ix_mcg_analyst` (`AssignedAnalystID`),
    CONSTRAINT `fk_mcg_team`    FOREIGN KEY (`AssignedTeamID`)    REFERENCES `teams` (`id`)     ON DELETE SET NULL,
    CONSTRAINT `fk_mcg_analyst` FOREIGN KEY (`AssignedAnalystID`) REFERENCES `analysts` (`id`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `morningChecks_Checks` (
    `CheckID`           INT NOT NULL AUTO_INCREMENT,
    `CheckName`         VARCHAR(255) NOT NULL,
    `CheckDescription`  LONGTEXT NULL,
    `IsActive`          TINYINT(1) NOT NULL DEFAULT 1,
    `SortOrder`         INT NOT NULL DEFAULT 0,
    -- Discussion #64. NULL group = ungrouped, which is where every existing
    -- check starts. A check's own analyst overrides whatever its group says.
    `GroupID`           INT NULL,
    `AssignedAnalystID` INT NULL,
    `CreatedDate`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ModifiedDate`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- GH #383: when the check falls due. ScheduleType NULL = every day (every check made
    -- before schedules). Read only by includes/morning_check_schedule.php.
    `ScheduleType`      VARCHAR(12) NULL,     -- weekdays | weekly | monthly
    `ScheduleDays`      VARCHAR(20) NULL,     -- weekly: ISO days, "1,4" = Mon and Thu
    `ScheduleMonthWhen` VARCHAR(16) NULL,     -- monthly: day | first_weekday | last_weekday | last_day
    `ScheduleMonthDay`  TINYINT NULL,         -- monthly 'day': 1-31 (31 = last day of a short month)
    PRIMARY KEY (`CheckID`),
    KEY `ix_mcc_group` (`GroupID`),
    KEY `ix_mcc_analyst` (`AssignedAnalystID`),
    CONSTRAINT `fk_mcc_group`   FOREIGN KEY (`GroupID`)           REFERENCES `morningChecks_Groups` (`GroupID`) ON DELETE SET NULL,
    CONSTRAINT `fk_mcc_analyst` FOREIGN KEY (`AssignedAnalystID`) REFERENCES `analysts` (`id`)                  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configurable status options for morning checks (drives the dashboard
-- status buttons and whether picking a status pops the notes modal).
-- Defined ABOVE morningChecks_Results so the FK in Results can reference it.
CREATE TABLE IF NOT EXISTS `morningChecks_Statuses` (
    `StatusID`        INT NOT NULL AUTO_INCREMENT,
    `Label`           VARCHAR(50) NOT NULL,
    `Colour`          VARCHAR(20) NOT NULL,
    `RequiresNotes`   TINYINT(1) NOT NULL DEFAULT 0,
    `SortOrder`       INT NOT NULL DEFAULT 0,
    `IsActive`        TINYINT(1) NOT NULL DEFAULT 1,
    `CreatedDate`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ModifiedDate`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`StatusID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `morningChecks_Statuses` (`StatusID`, `Label`, `Colour`, `RequiresNotes`, `SortOrder`, `IsActive`) VALUES
    (1, 'Green', '#28a745', 0, 10, 1),
    (2, 'Amber', '#ffc107', 1, 20, 1),
    (3, 'Red',   '#dc3545', 1, 30, 1);

CREATE TABLE IF NOT EXISTS `morningChecks_Results` (
    `ResultID`      INT NOT NULL AUTO_INCREMENT,
    `CheckID`       INT NOT NULL,
    `CheckDate`     DATETIME NOT NULL,
    -- Normalised FK to morningChecks_Statuses.StatusID. NULL allowed
    -- for orphan rows (pre-normalisation imports or rows whose status
    -- was later deleted — FK is ON DELETE SET NULL).
    `StatusID`      INT NULL,
    -- Label snapshot — nullable now that StatusID is the source of
    -- truth. Holds the original label for orphan rows so the
    -- normalisation tool in Settings can show what needs remapping.
    `Status`        VARCHAR(50) NULL,
    `Notes`         LONGTEXT NULL,
    `CreatedBy`     VARCHAR(100) NULL,
    -- Who most recently SET the status (discussion #64). Deliberately separate
    -- from CreatedBy, which keeps meaning "who first recorded a result today":
    -- the v1 API exposes that as created_by, and redefining it would silently
    -- change a published contract. The dashboard credits ModifiedBy and falls
    -- back to CreatedBy, so somebody covering for an absent colleague is
    -- attributed the check they actually did rather than the person who happened
    -- to touch it first.
    `ModifiedBy`    VARCHAR(100) NULL,
    `CreatedDate`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ModifiedDate`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`ResultID`),
    UNIQUE KEY `uq_check_date` (`CheckID`, `CheckDate`),
    CONSTRAINT `fk_results_checks` FOREIGN KEY (`CheckID`) REFERENCES `morningChecks_Checks` (`CheckID`),
    CONSTRAINT `fk_results_status` FOREIGN KEY (`StatusID`) REFERENCES `morningChecks_Statuses` (`StatusID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tickets and tasks raised FROM a morning check (discussion #64).
--
-- A link table rather than a column pair on the result, because one bad check
-- can legitimately raise several things — a ticket for the supplier and a task
-- to chase it — and because the alternative is two nullable columns that then
-- need a third the first time somebody wants a second ticket.
--
-- No FK to tickets/tasks on purpose: the row is a breadcrumb, and a ticket being
-- deleted or merged should not take the record of "this check raised something"
-- with it. EntityType keeps it honest about which table the id belongs to.
CREATE TABLE IF NOT EXISTS `morningChecks_ResultLinks` (
    `LinkID`        INT NOT NULL AUTO_INCREMENT,
    `ResultID`      INT NOT NULL,
    `EntityType`    VARCHAR(20) NOT NULL,   -- 'ticket' | 'task'
    `EntityID`      INT NOT NULL,
    `EntityRef`     VARCHAR(100) NULL,      -- ticket number / task title snapshot, for display without a join
    `CreatedByID`   INT NULL,
    `CreatedDate`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`LinkID`),
    KEY `ix_mcrl_result` (`ResultID`),
    CONSTRAINT `fk_mcrl_result` FOREIGN KEY (`ResultID`) REFERENCES `morningChecks_Results` (`ResultID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Knowledge Base
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `knowledge_articles` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(255) NOT NULL,
    `body`                  LONGTEXT NULL,
    `author_id`             INT NOT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_datetime`     DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_published`          TINYINT(1) NULL DEFAULT 1,
    `view_count`            INT NULL DEFAULT 0,
    `next_review_date`      DATE NULL,
    `owner_id`              INT NULL,
    `embedding`             LONGTEXT NULL,
    `embedding_updated`     DATETIME NULL,
    `embedding_model`       VARCHAR(191) NULL,   -- GH #449: which model made `embedding` (includes/knowledge/kb_embeddings.php)
    `is_archived`           TINYINT(1) NULL DEFAULT 0,
    `archived_datetime`     DATETIME NULL,
    `archived_by_id`        INT NULL,
    `version`               INT NOT NULL DEFAULT 1,
    `tenant_id`             INT NULL,
    `audience`              VARCHAR(20) NOT NULL DEFAULT 'internal',
    `classification_id`     INT NULL,   -- GH #640: knowledge_classifications - a label, never a permission
    `folder_id`             INT NULL,
    `is_restricted`         TINYINT(1) NOT NULL DEFAULT 0,
    `inherit_permissions`   TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_knowledge_articles_tenant` (`tenant_id`),
    KEY `idx_knowledge_articles_folder` (`folder_id`),
    KEY `idx_knowledge_articles_classification` (`classification_id`),
    CONSTRAINT `fk_knowledge_articles_author` FOREIGN KEY (`author_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_knowledge_articles_owner` FOREIGN KEY (`owner_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_knowledge_articles_archived_by` FOREIGN KEY (`archived_by_id`) REFERENCES `analysts` (`id`),
    -- NO "ON DELETE SET NULL" here, unlike fk_assets_tenant. For assets NULL means
    -- "unassigned"; for knowledge NULL means "shared with EVERY company" — so
    -- SET NULL would silently promote a deleted company's private articles into
    -- everyone's knowledge base. Restrict instead: deleting a company with its
    -- own articles must be a deliberate act, not a side effect.
    CONSTRAINT `fk_knowledge_articles_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- knowledge_articles.tenant_id => which client company OWNS this article.
--   ⚠️ NULL means SHARED WITH EVERY COMPANY here — NOT "belongs to Default", which
--   is what NULL means for tickets/assets/changes. Knowledge is the one module
--   where a NULL row is deliberately visible to all tenants (an MSP's generic
--   "how to reset your password" serves every client). Hence Knowledge has its
--   own filter helper and must NOT use activeTenantFilter(). See tenancy.php.
--   NULL is also the zero-migration default: existing articles stay shared,
--   which is exactly the pre-multi-tenancy behaviour.
-- knowledge_articles.audience => WHO may read it, independent of who owns it:
--   'internal' (analysts only) | 'customer' (+ signed-in self-service users)
--   | 'public' (+ anonymous web chat visitors). Defaults to 'internal' so an
--   upgrade can never start disclosing existing articles to the public — an
--   author opts in. See includes/knowledge/audience.php.
-- knowledge_articles.folder_id => which folder it lives in. NULL = the root,
--   which is where every existing article lands on upgrade: zero migration, and
--   the resulting state (root, inheriting, unrestricted) behaves exactly as the
--   module did before folders existed.
-- knowledge_articles.is_restricted       0 = Open (access rows are DENIES)
--                                        1 = Restricted (access rows are GRANTS)
-- knowledge_articles.inherit_permissions 1 = use the folder's rules, not my own.
--   Defaults to 1 so an upgraded article inherits from a root that restricts
--   nothing. See knowledge_folders below and includes/knowledge/visibility.php.


-- ----------------------------------------------------------
-- Knowledge folders and per-document permissions
--
-- Design: https://github.com/edmozley/freeitsm/wiki/Knowledge-Folders-and-Permissions
--
-- THE RULE: every axis NARROWS, nothing widens. An article is readable only if
-- the company owns it (or it is shared), the reader's trust level reaches its
-- audience, AND the access list does not exclude them. The axes are ANDed, never
-- weighed against each other -- so an access-list grant can never reach past the
-- "Who can see this" setting, and there is no precedence puzzle to solve.
-- ----------------------------------------------------------

-- A document lives in EXACTLY ONE folder. That is the load-bearing decision:
-- with several parents "inherit from parent" has no answer -- most-permissive
-- leaks, most-restrictive loses documents people filed themselves, and every
-- system that tried it ended up with an effective-permissions dialog nobody
-- could read. Appearing in two places is what knowledge_shortcuts is for.

-- REST Knowledge migrations: protected images and durable create references.
CREATE TABLE IF NOT EXISTS `knowledge_api_references` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `analyst_id` INT NOT NULL,
    `operation` VARCHAR(16) NOT NULL,
    `parent_id` INT NOT NULL DEFAULT 0,
    `client_reference` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `request_hash` CHAR(64) NOT NULL,
    `object_id` INT NOT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_reference` (`analyst_id`, `operation`, `parent_id`, `client_reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_images` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `article_id` INT NOT NULL,
    `stored_name` VARCHAR(64) NOT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `size_bytes` INT UNSIGNED NOT NULL,
    `sha256` CHAR(64) NOT NULL,
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_knowledge_images_article` (`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_folders` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `parent_id`           INT NULL,
    `name`                VARCHAR(255) NOT NULL,
    `is_restricted`       TINYINT(1) NOT NULL DEFAULT 0,
    `inherit_permissions` TINYINT(1) NOT NULL DEFAULT 1,
    `is_deleted`          TINYINT(1) NOT NULL DEFAULT 0, -- GH #492: hidden, but kept so recycled articles keep their path and access rules.
    `owner_id`            INT NULL,
    `tenant_id`           INT NULL,
    `created_by_id`       INT NULL,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_knowledge_folders_parent` (`parent_id`),
    KEY `idx_knowledge_folders_tenant` (`tenant_id`),
    -- A folder whose parent is deleted would be unreachable but still hold
    -- documents, so deleting a parent must be a deliberate act that moves or
    -- removes its children first.
    CONSTRAINT `fk_knowledge_folders_parent` FOREIGN KEY (`parent_id`) REFERENCES `knowledge_folders` (`id`),
    -- Same reasoning as fk_knowledge_articles_tenant: NO "ON DELETE SET NULL",
    -- because NULL here means SHARED WITH EVERY COMPANY, so SET NULL would
    -- silently promote a deleted company's private folder into everyone's tree.
    CONSTRAINT `fk_knowledge_folders_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- knowledge_folders.is_restricted       0 = Open (rows below are DENIES)
--                                       1 = Restricted (rows below are GRANTS)
-- knowledge_folders.inherit_permissions 1 = take the parent's rules, ignore my own
-- knowledge_folders.tenant_id           NULL = shared with EVERY company

-- THERE IS NO allow/deny COLUMN HERE, AND ITS ABSENCE IS THE GUARANTEE.
-- The polarity comes from the OBJECT: rows against an Open object are denies,
-- rows against a Restricted object are grants. A contradictory pair therefore
-- cannot be stored -- no precedence rule to remember, no effective-permissions
-- dialog to explain. Same instinct as the audience ladder: make the
-- contradiction inexpressible rather than adjudicating it.
--
-- Flipping an object's polarity WIPES its rows. A dormant wrong-polarity row
-- that springs back on the next flip is the "unloaded checkbox looks exactly
-- like OFF" failure wearing a different hat.
CREATE TABLE IF NOT EXISTS `knowledge_acl` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `object_type`      VARCHAR(10) NOT NULL,
    `object_id`        INT NOT NULL,
    `principal_type`   VARCHAR(12) NOT NULL,
    `principal_id`     INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- The lookup every permission check makes.
    KEY `idx_knowledge_acl_object` (`object_type`, `object_id`),
    KEY `idx_knowledge_acl_principal` (`principal_type`, `principal_id`),
    -- One principal cannot be listed twice on the same object.
    UNIQUE KEY `uq_knowledge_acl` (`object_type`, `object_id`, `principal_type`, `principal_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- knowledge_acl.object_type    'folder' | 'article'
-- knowledge_acl.principal_type 'analyst' | 'team' | 'user' | 'user_group'
-- No FOREIGN KEYs on object_id/principal_id: both are polymorphic, so there is
-- no single table to point at. Rows are cleaned up where the object is deleted.

-- A pointer with NO permissions of its own: it resolves to the target and the
-- TARGET's rules decide. This is what preserves the single-parent tree while
-- letting a document appear in two places.
--   * a shortcut can never GRANT -- if you cannot read the target it is not a way in
--   * shortcuts must be filtered by TARGET readability at list time, or the row
--     leaks the target's title, which is the search-snippet leak in a new hat
CREATE TABLE IF NOT EXISTS `knowledge_shortcuts` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `folder_id`        INT NULL,
    `article_id`       INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_shortcut` (`folder_id`, `article_id`),
    CONSTRAINT `fk_knowledge_shortcuts_folder` FOREIGN KEY (`folder_id`) REFERENCES `knowledge_folders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_knowledge_shortcuts_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NOT lms_learning_groups. The driving case is ad hoc and short-lived -- three
-- engineers on site for a week needing one folder -- and routing that through the
-- LMS to grant a document permission would be daft. `users` has no grouping of
-- any kind today, so a table was needed regardless.
--
-- 📌 THE NAME IS NOW A HISTORICAL ONE. This is the product's general grouping of
-- people -- analysts and portal users together -- and it is managed on
-- tickets/users.php (the Groups tab), not anywhere in Knowledge. Knowledge is
-- simply the first thing that grants access to one.
--
-- 🔴 DO NOT RENAME IT TO MATCH. db_verify only ever CREATEs tables: under a new
-- name it would make an empty one and leave the populated one orphaned beside it,
-- and every membership on the install would silently stop granting anything --
-- with a green tick on the verification screen. The lookup in
-- knowledgeViewerPrincipals() catches its own PDOException and reads a missing
-- table as "no groups yet", so nothing would report the loss either. A slightly
-- odd table name is the cheaper of the two problems, and it is invisible to users.
CREATE TABLE IF NOT EXISTS `knowledge_user_groups` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `description`      VARCHAR(500) NULL,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_user_groups_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_user_group_members` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `group_id`         INT NOT NULL,
    `member_type`      VARCHAR(10) NOT NULL,
    `member_id`        INT NOT NULL,
    `expires_at`       DATETIME NULL,
    `source_dir_group_id` INT NULL,   -- copied in from this directory group (people_group_directory_links); NULL = added by hand
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_group_member` (`group_id`, `member_type`, `member_id`),
    KEY `idx_knowledge_group_member` (`member_type`, `member_id`),
    CONSTRAINT `fk_knowledge_group_members_group` FOREIGN KEY (`group_id`) REFERENCES `knowledge_user_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- knowledge_user_group_members.member_type 'analyst' | 'user'
-- knowledge_user_group_members.expires_at  THE REASON THIS TABLE EXISTS.
--   "For the week" is the requirement as stated, and an access list that quietly
--   stays open after the engineers go home is the failure worth designing out on
--   day one. NULL = no expiry.
-- knowledge_user_group_members.source_dir_group_id  set when the row was COPIED from a
--   directory group the People group includes; only those rows are ever removed by the copy.

-- A People group that includes directory groups (Entra ID / Active Directory): their members
-- are copied in after every directory import, and taken out when they leave the directory
-- group. Members added by hand are never touched. (#659 follow-up, Daniel's request.)
CREATE TABLE IF NOT EXISTS `people_group_directory_links` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `group_id`            INT NOT NULL,
    `directory_group_id`  INT NOT NULL,
    `added_by_analyst_id` INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pgdl` (`group_id`, `directory_group_id`),
    KEY `ix_pgdl_dir` (`directory_group_id`),
    CONSTRAINT `fk_pgdl_group` FOREIGN KEY (`group_id`) REFERENCES `knowledge_user_groups` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pgdl_dir` FOREIGN KEY (`directory_group_id`) REFERENCES `directory_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Modelled on document_access_log, which already does this for attached files.
--
-- VIEWS ARE A DIFFERENT VOLUME CLASS FROM EDITS. knowledge_articles.view_count
-- already increments on every read, and a row per view on a busy KB is millions a
-- year. Creates, edits, permission changes, deletes and administrator-floor
-- passes are RARE, and are what somebody actually comes looking for -- so views
-- get sampled, deduped per person per day, or held to a retention window rather
-- than being allowed to bury them.
-- GH #468: "Was this helpful?" votes and "Report as outdated" on articles.
-- kind: 'vote' (helpful 1/0; one per reader, a second replaces the first) or
-- 'outdated' (an analyst's report; sets the article due for review). Exactly one of
-- analyst_id / user_id says who. Comments are shown to analysts only, never the portal.
CREATE TABLE IF NOT EXISTS `knowledge_feedback` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `article_id`        INT NOT NULL,
    `analyst_id`        INT NULL,
    `user_id`           INT NULL,
    `kind`              VARCHAR(12) NOT NULL,
    `helpful`           TINYINT(1) NULL,
    `comment`           TEXT NULL,
    `resolved_datetime` DATETIME NULL,
    `resolved_by_id`    INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_knowledge_feedback_article` (`article_id`, `kind`),
    KEY `idx_knowledge_feedback_analyst` (`analyst_id`),
    KEY `idx_knowledge_feedback_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #467: the Knowledge articles a ticket used - recorded when a reply or a note
-- links one, or linked by hand from the ticket's Links strip. Once per pair.
-- source: reply, note or manual (the first way it was linked).
CREATE TABLE IF NOT EXISTS `ticket_knowledge_articles` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `ticket_id`        INT NOT NULL,
    `article_id`       INT NOT NULL,
    `source`           VARCHAR(10) NOT NULL DEFAULT 'manual',
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_knowledge_article` (`ticket_id`, `article_id`),
    KEY `idx_ticket_knowledge_articles_article` (`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #480: each analyst's pinned Knowledge articles (the start page's Pinned list).
-- Only theirs; an article they can no longer read simply drops out of the list.
CREATE TABLE IF NOT EXISTS `knowledge_pins` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `article_id`       INT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_pins` (`analyst_id`, `article_id`),
    KEY `idx_knowledge_pins_article` (`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `object_type`      VARCHAR(10) NOT NULL,
    `object_id`        INT NOT NULL,
    `action`           VARCHAR(20) NOT NULL,
    `analyst_id`       INT NULL,
    `user_id`          INT NULL,
    `detail`           LONGTEXT NULL,
    `ip_address`       VARCHAR(45) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_knowledge_audit_object` (`object_type`, `object_id`),
    KEY `idx_knowledge_audit_action` (`action`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- knowledge_audit.action 'create' | 'edit' | 'view' | 'delete' | 'restore'
--                        | 'move' | 'permissions' | 'admin_override'
--   'admin_override' is written EVERY time the knowledge.admin floor lets
--   somebody past an access list they were not on. That floor exists so a
--   Restricted folder whose only grantee has left is recoverable rather than
--   lost -- but a permission that always passes must leave a trace, or it is
--   indistinguishable from not having a permission system.
CREATE TABLE IF NOT EXISTS `knowledge_article_versions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `article_id`        INT NOT NULL,
    `version`           INT NOT NULL,
    `title`             VARCHAR(255) NOT NULL,
    `body`              LONGTEXT NULL,
    `saved_by_id`       INT NOT NULL,
    `saved_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_kav_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`),
    CONSTRAINT `fk_kav_saved_by` FOREIGN KEY (`saved_by_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #640: the information classifications an article can carry (Knowledge -> Settings -> Classifications).
-- A label, never a permission. colour: grey|blue|green|amber|red|purple (theme tokens in knowledge.css).
CREATE TABLE IF NOT EXISTS `knowledge_classifications` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(60) NOT NULL,
    `colour`           VARCHAR(10) NOT NULL DEFAULT 'grey',
    `sort_order`       INT NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #639: knowledge articles linked to configuration items (includes/knowledge/cmdb_links.php).
CREATE TABLE IF NOT EXISTS `knowledge_cmdb_objects` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `article_id`           INT NOT NULL,
    `cmdb_object_id`       INT NOT NULL,
    `linked_by_analyst_id` INT NULL,
    `linked_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_kco_pair` (`article_id`, `cmdb_object_id`),
    KEY `ix_kco_ci` (`cmdb_object_id`),
    CONSTRAINT `fk_kco_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_kco_ci` FOREIGN KEY (`cmdb_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_kco_analyst` FOREIGN KEY (`linked_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_tags` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_tags_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_article_tags` (
    `article_id`    INT NOT NULL,
    `tag_id`        INT NOT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`article_id`, `tag_id`),
    CONSTRAINT `fk_article_tags_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_article_tags_tag` FOREIGN KEY (`tag_id`) REFERENCES `knowledge_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Knowledge gaps — the Knowledge assistant
--
-- One closed ticket at a time tells you almost nothing: "reset password, asked
-- user to log in again" is not an article. Fourteen of them is a different
-- statement entirely. These three tables hold the answer to "what has this
-- service desk answered over and over that the knowledge base never learned?"
--
-- knowledge_gap_tickets is a CACHE, not a source of truth: every row can be
-- deleted and rebuilt by re-running the analysis. It exists because embedding
-- a ticket costs a paid API call, so we do it once.
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `knowledge_gap_tickets` (
    `ticket_id`             INT NOT NULL,
    `embedding`             LONGTEXT NULL,
    `embedded_datetime`     DATETIME NULL,
    -- Similarity to the CLOSEST published article. Low = nothing in the KB
    -- answers this ticket, which is what makes it a gap candidate.
    `best_article_id`       INT NULL,
    `best_similarity`       FLOAT NULL,
    -- 0-100: how much an article could actually be written from this one
    -- ticket. Drives which ticket in a cluster gets drafted from, and whether
    -- the assistant has to interview the analyst instead.
    `richness`              INT NOT NULL DEFAULT 0,
    `analysed_datetime`     DATETIME NULL,
    `tenant_id`             INT NULL,
    PRIMARY KEY (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_gap_clusters` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `label`                 VARCHAR(255) NOT NULL,
    `seed_ticket_id`        INT NULL,
    -- The ticket the assistant would draft FROM — the richest in the cluster,
    -- not the newest. A thin ticket counts towards the total but never gets
    -- handed to the model as the source.
    `best_ticket_id`        INT NULL,
    `max_richness`          INT NOT NULL DEFAULT 0,
    `ticket_count`          INT NOT NULL DEFAULT 0,
    `first_ticket_datetime` DATETIME NULL,
    `last_ticket_datetime`  DATETIME NULL,
    -- open | dismissed | written. 'dismissed' must survive a re-analysis, which
    -- is why clusters are stored at all rather than recomputed on each view.
    `status`                VARCHAR(20) NOT NULL DEFAULT 'open',
    `dismissed_by_id`       INT NULL,
    `dismissed_datetime`    DATETIME NULL,
    `article_id`            INT NULL,
    `signature`             VARCHAR(64) NULL,
    `tenant_id`             INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_kgc_status` (`status`),
    KEY `ix_kgc_signature` (`signature`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `knowledge_gap_cluster_tickets` (
    `cluster_id`    INT NOT NULL,
    `ticket_id`     INT NOT NULL,
    `similarity`    FLOAT NULL,
    PRIMARY KEY (`cluster_id`, `ticket_id`),
    CONSTRAINT `fk_kgct_cluster` FOREIGN KEY (`cluster_id`) REFERENCES `knowledge_gap_clusters` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Software Inventory & Licences
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `software_inventory_apps` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `display_name`      VARCHAR(512) NOT NULL,
    `publisher`         VARCHAR(512) NULL,
    `first_detected`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- Manually added applications (#1549). Cloud platforms - Xero, Canva, Figma -
    -- have nothing to install, so nothing discovers them and until now they could
    -- not be recorded at all. That also made the whole of `software_licences`
    -- unreachable for SaaS, because its app_id is NOT NULL: a renewal date, a
    -- seat count and a cost had nowhere to hang.
    --
    -- 'agent'  = found by the inventory agent, system-info submit or Intune
    -- 'api'    = first reported by a REST inventory import (#194)
    -- 'manual' = typed in by a person
    --
    -- ⚠️ THE AGENT MAY ADOPT A MANUAL ROW, BUT MUST NEVER OVERWRITE IT.
    -- Its lookup is `display_name = ? AND (publisher IS NULL OR publisher = ?)`,
    -- so a hand-typed "Adobe Creative Cloud" with no publisher already matches
    -- what an agent later reports - and that is CORRECT, the installs should
    -- attach to the row somebody already curated. What must not happen is the
    -- agent rewriting the name, publisher, URL or notes a person chose, or
    -- flipping source back to 'agent'. See the guard in the submit endpoint.
    `source`            VARCHAR(20) NOT NULL DEFAULT 'agent',
    -- Where you go to administer it. A SaaS app's real "location".
    `app_url`           VARCHAR(500) NULL,
    `notes`             LONGTEXT NULL,
    `created_by`        INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `ux_app_display_publisher` (`display_name`(400), `publisher`(360)),
    KEY `ix_software_apps_source` (`source`),
    CONSTRAINT `fk_software_apps_created_by` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `software_inventory_detail` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `host_id`           INT NOT NULL,
    `app_id`            INT NOT NULL,
    `display_version`   VARCHAR(100) NULL,
    `install_date`      VARCHAR(50) NULL,
    `uninstall_string`  LONGTEXT NULL,
    `install_location`  LONGTEXT NULL,
    `estimated_size`    VARCHAR(100) NULL,
    `system_component`  TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `source`            VARCHAR(64) NOT NULL DEFAULT 'agent',
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    `observed_at` DATETIME NULL,
    `imported_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `ux_software_detail_host_app_source` (`host_id`, `app_id`, `source`),
    CONSTRAINT `fk_software_detail_app` FOREIGN KEY (`app_id`) REFERENCES `software_inventory_apps` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `software_licences` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `app_id`            INT NOT NULL,
    `licence_type`      VARCHAR(50) NOT NULL,
    -- How long it lasts (Alisdair's ask): subscription | perpetual | perpetual_maintenance;
    -- NULL = not said. licence_type is how it is COUNTED (Per User, Per Device, Site,
    -- Concurrent, Other). Before 5.11.0 "Subscription" was a type: SoftwareService::
    -- migrateLegacyTerms() moves it (and "Perpetual") here. A perpetual licence has no renewal.
    `licence_term`      VARCHAR(25) NULL,
    `licence_key`       VARCHAR(500) NULL,
    `quantity`          INT NULL,
    `renewal_date`      DATE NULL,
    `notice_period_days` INT NULL,
    `portal_url`        VARCHAR(500) NULL,
    `cost`              DECIMAL(10,2) NULL,
    `currency`          VARCHAR(10) NULL DEFAULT 'GBP',
    `purchase_date`     DATE NULL,
    `vendor_contact`    VARCHAR(500) NULL,
    `notes`             LONGTEXT NULL,
    `status`            VARCHAR(20) NOT NULL DEFAULT 'Active',
    `created_by`        INT NULL,
    `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- GH #577: the contract it is bought under (optional). Cleared when the contract is deleted.
    `contract_id`       INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_software_licences_contract` (`contract_id`),
    CONSTRAINT `fk_software_licences_app` FOREIGN KEY (`app_id`) REFERENCES `software_inventory_apps` (`id`),
    CONSTRAINT `fk_software_licences_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_software_licences_analyst` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Licence seats (GH #437): who - a person (users) or an asset - uses a seat of a licence.
-- Exactly one of user_id / asset_id. A removed seat is kept (removed_datetime) so the
-- licence's history says who had it; only rows with removed_datetime NULL count as used.
-- includes/services/software_seats.php.
CREATE TABLE IF NOT EXISTS `software_licence_assignments` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `licence_id`             INT NOT NULL,
    `user_id`                INT NULL,
    `asset_id`               INT NULL,
    `note`                   VARCHAR(255) NULL,
    `assigned_by_analyst_id` INT NULL,
    `assigned_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `removed_by_analyst_id`  INT NULL,
    `removed_datetime`       DATETIME NULL,
    -- GH #578: the directory group this seat came from; NULL = given by hand (never touched by the sync).
    `source_group_id`        INT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_sla_licence` (`licence_id`, `removed_datetime`),
    KEY `ix_sla_user` (`user_id`),
    KEY `ix_sla_asset` (`asset_id`),
    CONSTRAINT `fk_sla_licence` FOREIGN KEY (`licence_id`) REFERENCES `software_licences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #578: directory groups whose members fill a licence's seats, kept in step after every directory import.
CREATE TABLE IF NOT EXISTS `software_licence_groups` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `licence_id`          INT NOT NULL,
    `group_id`            INT NOT NULL,
    `added_by_analyst_id` INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_slg` (`licence_id`, `group_id`),
    KEY `ix_slg_group` (`group_id`),
    CONSTRAINT `fk_slg_licence` FOREIGN KEY (`licence_id`) REFERENCES `software_licences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ingest log for the software-inventory agent submissions. The submit
-- endpoint has always written here (best-effort, failures swallowed) but the
-- table was never defined anywhere — added 2026-07-03 so the logging works.
CREATE TABLE IF NOT EXISTS `software_inventory_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `host_id`           INT NULL,
    `api_response`      LONGTEXT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_sil_host_id` (`host_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `apikeys` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `apikey`     VARCHAR(50) NULL,
    `analyst_id` INT NULL,
    `label`      VARCHAR(100) NULL,
    `datestamp`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `active`     TINYINT(1) NULL DEFAULT 1,
    -- Multi-tenancy: the company this ingest key belongs to. A monitoring agent
    -- authenticates with its key, so assets it reports are stamped with this
    -- company (the "pinned mailbox" equivalent for asset ingest). NULL = the
    -- Default company, so existing keys keep working unchanged at N=1.
    `tenant_id`  INT NULL,
    -- When an inventory agent / the browser extension last used this key. A key an agent has
    -- used never opens the extension dashboard (it sits on every PC); see includes/extension_keys.php.
    `agent_used_datetime`     DATETIME NULL,
    `extension_used_datetime` DATETIME NULL,
    -- The key's SHA-256; `apikey` then holds only its first 8 characters, to tell keys apart.
    -- The full key is shown once, when it is made (includes/agent_keys.php).
    `apikey_hash`             CHAR(64) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_apikeys_hash` (`apikey_hash`),
    CONSTRAINT `fk_apikeys_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_rate_limits` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `apikey_id`     INT NOT NULL,
    `request_count` INT NOT NULL DEFAULT 0,
    `window_start`  DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_apikey_window` (`apikey_id`, `window_start`),
    CONSTRAINT `fk_rate_limits_apikey` FOREIGN KEY (`apikey_id`) REFERENCES `apikeys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- REST API v1 keys (System > API) — distinct from the legacy `apikeys` table
-- above (used by the api/external ingest endpoints). v1 keys are stored as a
-- SHA-256 hash (shown once at creation), carry a granular permission map
-- (JSON: {"tickets":["read","create"],...}), an optional company scope
-- (JSON array of tenant ids; NULL = all companies), an optional expiry and
-- per-minute rate-limit override, and act as an analyst so audit rows, notes
-- and workflow events keep a real author.
-- ----------------------------------------------------------

-- MCP sign-in with OAuth (MCP-OAuth-Design, 12 December 2026). FreeITSM is the authorization
-- server: an AI app is sent to FreeITSM's own sign-in (password, SSO, MFA as always), the person
-- allows it on a consent screen, and the app gets a short access token and a rotating refresh
-- token. Every token is stored HASHED, like API keys; the raw value is shown to the app once.
--
-- oauth_clients: the apps. 'manual' = added by an administrator (client_id generated);
-- 'cimd' = an app that identified itself with a Client ID Metadata Document (client_id is its
-- HTTPS address; the document is cached here). is_approved: the "only apps I have approved" list.
CREATE TABLE IF NOT EXISTS `oauth_clients` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `client_id`         VARCHAR(500) NOT NULL,
    `client_id_hash`    CHAR(64) NOT NULL,                 -- sha256 of client_id (the unique key)
    `name`              VARCHAR(200) NOT NULL,
    `redirect_uris`     TEXT NOT NULL,                     -- JSON list, matched exactly
    `source`            VARCHAR(10) NOT NULL DEFAULT 'manual',   -- manual | cimd
    `is_approved`       TINYINT(1) NOT NULL DEFAULT 0,
    `is_blocked`        TINYINT(1) NOT NULL DEFAULT 0,     -- refused under every policy, even after it identifies itself again
    `fetched_datetime`  DATETIME NULL,                     -- cimd: when the document was last read
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_oauth_client_hash` (`client_id_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-use sign-in codes: 60 seconds, PKCE S256, bound to the app, the return address and the resource.
CREATE TABLE IF NOT EXISTS `oauth_codes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `code_hash`         CHAR(64) NOT NULL,
    `client_id_hash`    CHAR(64) NOT NULL,
    `analyst_id`        INT NOT NULL,
    `redirect_uri`      VARCHAR(1000) NOT NULL,
    `code_challenge`    VARCHAR(128) NOT NULL,
    `scopes`            VARCHAR(255) NOT NULL,
    `resource`          VARCHAR(500) NOT NULL,
    `expires_datetime`  DATETIME NOT NULL,
    `used`              TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_oauth_code_hash` (`code_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A connection ("grant"): one row per access token, chained by grant_id - a refresh replaces the
-- row's tokens (rotation). A refresh token used twice means it was copied: the whole grant is revoked.
CREATE TABLE IF NOT EXISTS `oauth_tokens` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `grant_id`              CHAR(32) NOT NULL,              -- the connection (survives rotation)
    `client_id_hash`        CHAR(64) NOT NULL,
    `analyst_id`            INT NOT NULL,
    `scopes`                VARCHAR(255) NOT NULL,
    `resource`              VARCHAR(500) NOT NULL,
    `access_hash`           CHAR(64) NOT NULL,
    `access_expires`        DATETIME NOT NULL,
    `refresh_hash`          CHAR(64) NULL,
    `refresh_expires`       DATETIME NULL,
    `replaced`              TINYINT(1) NOT NULL DEFAULT 0,  -- rotated out: its refresh token must never work again
    `revoked`               TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_datetime`    DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_oauth_access` (`access_hash`),
    KEY `idx_oauth_refresh` (`refresh_hash`),
    KEY `idx_oauth_grant` (`grant_id`),
    KEY `idx_oauth_analyst` (`analyst_id`, `revoked`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_keys` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `key_prefix`            VARCHAR(16) NOT NULL,
    `key_hash`              CHAR(64) NOT NULL,
    `analyst_id`            INT NOT NULL,
    `permissions`           LONGTEXT NULL,
    `company_ids`           TEXT NULL,
    `rate_limit_per_minute` INT NULL,
    `active`                TINYINT(1) NOT NULL DEFAULT 1,
    `expires_at`            DATETIME NULL,
    `last_used_at`          DATETIME NULL,
    `last_used_ip`          VARCHAR(45) NULL,
    -- GH #287: optional restrictions. NULL = any address / any time / the install's
    -- download limits (System -> API -> Security).
    `allowed_ips`           TEXT NULL,          -- one address or range per line
    `allowed_hours`         TEXT NULL,          -- JSON {"days":[1..7],"from":"07:00","to":"19:00"}
    `download_alert_files`  INT NULL,
    `download_limit_files`  INT NULL,
    `download_limit_mb`     INT NULL,
    `suspended_reason`      VARCHAR(255) NULL,  -- why the download guard switched it off
    `created_by`            INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_keys_hash` (`key_hash`),
    CONSTRAINT `fk_api_keys_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_api_keys_created_by` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #287: the API security log - one row per alert or refusal (download_alert,
-- download_limit, key_suspended, ip_refused, outside_hours, new_ip). Shown on
-- System -> API -> Security, and how alerts are sent once per key per hour.
CREATE TABLE IF NOT EXISTS `api_key_events` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `api_key_id`       INT NULL,
    `event`            VARCHAR(30) NOT NULL,
    `ip_address`       VARCHAR(45) NULL,
    `detail`           VARCHAR(500) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_api_key_events_key` (`api_key_id`, `event`, `created_datetime`),
    CONSTRAINT `fk_api_key_events_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #287: the API activity log - one row per REST / MCP call: who, what, the answer,
-- how long it took. Never the request or response contents. Failures always;
-- successes unless System -> API -> Activity says not. Kept api_log_keep_days, then
-- deleted or zipped into uploads/api-log-archive/ by the api_log_tidy job.
CREATE TABLE IF NOT EXISTS `api_request_log` (
    `id`               BIGINT NOT NULL AUTO_INCREMENT,
    `api_key_id`       INT NULL,                -- NULL = no valid key (a bad key, or none)
    `channel`          VARCHAR(8) NOT NULL DEFAULT 'rest',   -- rest | mcp
    `method`           VARCHAR(8) NOT NULL,
    `path`             VARCHAR(255) NOT NULL,
    `status`           SMALLINT NOT NULL,
    `error_code`       VARCHAR(50) NULL,
    `duration_ms`      INT NULL,
    `bytes_out`        BIGINT NULL,
    `ip_address`       VARCHAR(45) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_api_request_log_time` (`created_datetime`),
    KEY `idx_api_request_log_key` (`api_key_id`, `created_datetime`),
    KEY `idx_api_request_log_status` (`status`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ticket messages translated into an analyst's language (includes/ticket_ai.php,
-- Enterprise readiness roadmap item 3): once per message per language; is_same = the
-- message was already in that language, so it is never sent again.
CREATE TABLE IF NOT EXISTS `ticket_message_translations` (
    `email_id`         INT NOT NULL,
    `lang`             VARCHAR(12) NOT NULL,
    `source_lang`      VARCHAR(12) NULL,
    `is_same`          TINYINT(1) NOT NULL DEFAULT 0,
    `body`             MEDIUMTEXT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`email_id`, `lang`),
    CONSTRAINT `fk_ticket_msg_tr_email` FOREIGN KEY (`email_id`) REFERENCES `emails` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The AI activity log (includes/ai_activity.php, Enterprise readiness roadmap item 4):
-- one row per call to an AI provider - metadata only. System -> AI activity.
CREATE TABLE IF NOT EXISTS `ai_activity_log` (
    `id`               BIGINT NOT NULL AUTO_INCREMENT,
    `feature`          VARCHAR(40) NOT NULL,                   -- the AI settings namespace, e.g. tickets_reply_cleanup
    `kind`             VARCHAR(12) NOT NULL DEFAULT 'chat',    -- chat | tools | stream | embedding | voice
    `provider`         VARCHAR(30) NOT NULL DEFAULT '',
    `model`            VARCHAR(120) NOT NULL DEFAULT '',
    `outcome`          VARCHAR(8) NOT NULL DEFAULT 'ok',       -- ok | error
    `error`            VARCHAR(500) NULL,
    `tokens_in`        INT NULL,
    `tokens_out`       INT NULL,
    `duration_ms`      INT NULL,
    `items`            INT NULL,                               -- embeddings: how many texts
    `actor_type`       VARCHAR(10) NOT NULL DEFAULT 'system',  -- analyst | portal | api_key | system
    `actor_id`         INT NULL,
    `record_type`      VARCHAR(40) NULL,
    `record_id`        INT NULL,
    `endpoint`         VARCHAR(190) NULL,
    `ip_address`       VARCHAR(45) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_activity_time` (`created_datetime`),
    KEY `idx_ai_activity_feature` (`feature`, `created_datetime`),
    KEY `idx_ai_activity_actor` (`actor_type`, `actor_id`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prompts and responses, kept only while "Keep prompts and responses" is on (off by default).
CREATE TABLE IF NOT EXISTS `ai_activity_text` (
    `log_id`   BIGINT NOT NULL,
    `prompt`   MEDIUMTEXT NULL,
    `response` MEDIUMTEXT NULL,
    PRIMARY KEY (`log_id`),
    CONSTRAINT `fk_ai_activity_text_log` FOREIGN KEY (`log_id`) REFERENCES `ai_activity_log` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_key_rate_limits` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `api_key_id`    INT NOT NULL,
    `request_count` INT NOT NULL DEFAULT 0,
    `window_start`  DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_key_window` (`api_key_id`, `window_start`),
    CONSTRAINT `fk_api_key_rate_limits_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #416 / #417: a file sent to the REST API in pieces (POST /uploads, PUT pieces),
-- waiting to be handed to the record that wants it. The pieces collect in
-- uploads/api-incoming/<stored_name>, never served. An upload belongs to the key that
-- started it. expires_datetime is 24 hours after its last piece - or, once used, after
-- the hand-over, so a retry of the hand-over still finds what it became (used_*).
CREATE TABLE IF NOT EXISTS `api_uploads` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `upload_id`             CHAR(34) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,   -- 'u_' + 32 random hex
    `api_key_id`            INT NOT NULL,
    `purpose`               VARCHAR(32) NOT NULL,          -- knowledge_image | knowledge_document
    `filename`              VARCHAR(255) NOT NULL,
    `size_bytes`            BIGINT NOT NULL,
    `received_bytes`        BIGINT NOT NULL DEFAULT 0,
    `expected_sha256`       CHAR(64) NULL,
    `sha256`                CHAR(64) NULL,                 -- the assembled file's, once complete
    `stored_name`           VARCHAR(64) NOT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_datetime`    DATETIME NULL,
    `expires_datetime`      DATETIME NOT NULL,
    `used_datetime`         DATETIME NULL,
    `used_parent_id`        INT NULL,                      -- the article it was handed to
    `used_object_id`        INT NULL,                      -- the picture or document it became
    `used_client_reference` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_uploads_upload_id` (`upload_id`),
    KEY `idx_api_uploads_key` (`api_key_id`, `used_datetime`),
    KEY `idx_api_uploads_expires` (`expires_datetime`),
    CONSTRAINT `fk_api_uploads_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Tasks
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `task_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `is_closed`         TINYINT(1) NOT NULL DEFAULT 0,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_statuses_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `task_statuses` (`name`, `is_closed`, `colour`, `is_default`, `display_order`) VALUES
    ('To Do',       0, '#6b7280', 1, 10),
    ('In Progress', 0, '#9333ea', 0, 20),
    ('Blocked',     0, '#f59e0b', 0, 30),
    ('Done',        1, '#16a34a', 0, 40),
    ('Cancelled',   1, '#bdbdbd', 0, 50);

CREATE TABLE IF NOT EXISTS `task_priorities` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_priorities_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `task_priorities` (`name`, `colour`, `is_default`, `display_order`) VALUES
    ('Low',    '#16a34a', 0, 10),
    ('Medium', '#2563eb', 1, 20),
    ('High',   '#f59e0b', 0, 30),
    ('Urgent', '#dc2626', 0, 40);

CREATE TABLE IF NOT EXISTS `tasks` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `title`               VARCHAR(255) NOT NULL,
    `description`         LONGTEXT NULL,
    `status_id`           INT NULL,
    `priority_id`         INT NULL,
    `start_date`          DATE NULL,
    `due_date`            DATE NULL,
    `assigned_analyst_id` INT NULL,
    `assigned_team_id`    INT NULL,
    `assigned_supplier_id` INT NULL,                        -- 3.3.0: a contractor - a supplier doing the work (includes/task_contractors.php)
    `assigned_contact_id` INT NULL,                         -- 3.3.0: the person there (contacts, of that supplier)
    `parent_task_id`      INT NULL,
    `ticket_id`           INT NULL,
    `source_submission_id` INT NULL,                        -- GH #426: the request (form_submissions.id) whose "What happens next" made this task
    `change_id`           INT NULL,
    `contract_id`         INT NULL,
    `tenant_id`           INT NULL,                 -- NULL = the Default company
    `board_position`      INT NOT NULL DEFAULT 0,
    `created_by_id`       INT NOT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_datetime`  DATETIME NULL,
    `work_start_datetime` DATETIME NULL,             -- naive wall clock, like a ticket's scheduled work
    `work_end_datetime`   DATETIME NULL,
    `work_all_day`        TINYINT(1) NOT NULL DEFAULT 0,
    -- Recurring tasks (#94). recurrence_id names the rule that made this
    -- occurrence; recurrence_master_id points at the first task of the series.
    -- The constraints are added after task_recurrences is created, below.
    `recurrence_id`        INT NULL,
    `recurrence_master_id` INT NULL,
    -- Repeating task evidence (#181). scheduled_date: the date the repeat created
    -- this occurrence for - set once, never edited, while due_date stays editable,
    -- so a moved deadline stays visible. previous_occurrence_id: in a repeat set to
    -- "after completion", the occurrence whose completion or skip made this one -
    -- it is how a successor that should exist and does not is found. created_via:
    -- manual, or repeat_completion / repeat_schedule / repeat_catchup.
    -- completed_by_id: who completed it (cleared on reopening; task_events keeps it).
    -- skipped_datetime: set when the occurrence was SKIPPED rather than done.
    `scheduled_date`         DATE NULL,
    -- GH #190 phase 4: the period this occurrence checks (from the repeat's "This occurrence checks"),
    -- and the due date it was CREATED with (scheduled day + the repeat's due offset), set once.
    `period_start`           DATE NULL,
    `period_end`             DATE NULL,
    `original_due_date`      DATE NULL,
    `previous_occurrence_id` INT NULL,
    `created_via`            VARCHAR(20) NULL,
    `completed_by_id`        INT NULL,
    `skipped_datetime`       DATETIME NULL,
    -- Archiving (GH #442): a done task leaves the board. archived_datetime = archived by
    -- hand; restored_datetime = brought back, which gives it another N days before the
    -- automatic rule (Tasks -> Settings -> Archive) takes it again. See includes/task_archive.php.
    `archived_datetime`      DATETIME NULL,
    `restored_datetime`      DATETIME NULL,
    -- Projects (3.2.0). A project's work items ARE tasks - there is no second task
    -- system - so a task simply names the project, and the stage or phase of it,
    -- that it belongs to. Both NULL on every task that is not project work.
    `project_id`          INT NULL,
    `project_stage_id`    INT NULL,
    `estimate_hours`      DECIMAL(7,2) NULL,                -- 3.3.0: how long the work is expected to take (capacity, estimate vs actual)
    `project_position`    INT NULL,                         -- GH #184: order within its project stage (the Plan tab); NULL = after the numbered ones
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_tasks_project` (`project_id`),
    KEY `ix_tasks_supplier` (`assigned_supplier_id`),
    KEY `ix_tasks_project_stage` (`project_stage_id`),
    KEY `ix_tasks_status_id` (`status_id`),
    KEY `ix_tasks_priority_id` (`priority_id`),
    KEY `idx_tasks_tenant` (`tenant_id`),
    -- Recurring tasks (#94). The first finds every occurrence of a series, the
    -- second answers "what else came from the same original", which is what the
    -- detail panel's link to the master needs.
    --
    -- ⚠️ These were added to includes/db_verify_indexes.php by hand and never to
    -- this file, so a FRESH install never had them - only an install that ran
    -- Database Verification got them backfilled. Found when the generated index
    -- list was rebuilt and tried to delete them.
    KEY `ix_tasks_recurrence_id` (`recurrence_id`),
    KEY `ix_tasks_recurrence_master` (`recurrence_master_id`),
    KEY `ix_tasks_previous_occurrence` (`previous_occurrence_id`),
    -- GH #267: live updates read the newest change.
    KEY `ix_tasks_updated_datetime` (`updated_datetime`),
    CONSTRAINT `fk_tasks_supplier` FOREIGN KEY (`assigned_supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_contact` FOREIGN KEY (`assigned_contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_analyst` FOREIGN KEY (`assigned_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_team` FOREIGN KEY (`assigned_team_id`) REFERENCES `teams` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_parent` FOREIGN KEY (`parent_task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tasks_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    -- SET NULL, never CASCADE: deleting a project must not delete the work people
    -- did. ProjectsService::deleteProject() detaches its tasks by hand as well.
    CONSTRAINT `fk_tasks_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_project_stage` FOREIGN KEY (`project_stage_id`) REFERENCES `project_stages` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tasks_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`),
    CONSTRAINT `fk_tasks_status` FOREIGN KEY (`status_id`) REFERENCES `task_statuses` (`id`),
    CONSTRAINT `fk_tasks_priority` FOREIGN KEY (`priority_id`) REFERENCES `task_priorities` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recurring tasks (#94). One row per SERIES, not per occurrence and not a
-- template: the task a series was created from IS its first occurrence, so
-- nothing appears in a list, count or report that is not real work.
CREATE TABLE IF NOT EXISTS `task_recurrences` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    -- completion = count from the day it was finished (what Planner does, and
    -- what people mean by "monthly"). schedule = fixed dates whether or not the
    -- last one was done, which is what a compliance review needs.
    `mode`                VARCHAR(12) NOT NULL DEFAULT 'completion',
    `freq`                VARCHAR(10) NOT NULL DEFAULT 'weekly',
    `interval_n`          INT NOT NULL DEFAULT 1,
    `weekdays`            VARCHAR(20) NULL,
    `month_mode`          VARCHAR(4) NULL,
    `day_of_month`        INT NULL,
    `nth`                 INT NULL,
    `nth_weekday`         INT NULL,
    `month_of_year`       INT NULL,
    `ends_mode`           VARCHAR(12) NOT NULL DEFAULT 'never',
    `ends_on`             DATE NULL,
    `max_occurrences`     INT NULL,
    `occurrences_created` INT NOT NULL DEFAULT 1,
    `copy_description`    TINYINT(1) NOT NULL DEFAULT 1,
    `copy_subtasks`       TINYINT(1) NOT NULL DEFAULT 1,
    `copy_assignee`       TINYINT(1) NOT NULL DEFAULT 1,
    `copy_tags`           TINYINT(1) NOT NULL DEFAULT 1,
    `copy_links`          TINYINT(1) NOT NULL DEFAULT 0,
    `copy_attachments`    TINYINT(1) NOT NULL DEFAULT 0,
    -- GH #190 phase 4: what each occurrence checks (none | scheduled_day | day_before | since_previous)
    -- and when it is due relative to its scheduled day (same_day | days | next_working_day).
    `period_mode`         VARCHAR(16) NOT NULL DEFAULT 'none',
    `due_offset_mode`     VARCHAR(16) NOT NULL DEFAULT 'same_day',
    `due_offset_days`     INT NOT NULL DEFAULT 0,
    `next_due_date`       DATE NULL,
    `is_active`           TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`       INT NULL,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_task_recurrences_due` (`is_active`, `next_due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Added after task_recurrences exists. Both SET NULL, deliberately: deleting the
-- rule stops the series repeating, and deleting the first task must not take the
-- work recorded on later occurrences with it.
ALTER TABLE `tasks`
    ADD CONSTRAINT `fk_tasks_recurrence` FOREIGN KEY (`recurrence_id`) REFERENCES `task_recurrences` (`id`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_tasks_recurrence_master` FOREIGN KEY (`recurrence_master_id`) REFERENCES `tasks` (`id`) ON DELETE SET NULL;

-- ============================================================================
-- Repeating task evidence (#181). A record that OUTLIVES what it describes.
--
-- 🔴 None of these tables has a foreign key to tasks, task_recurrences or the
-- checklist tables, deliberately. An auditor's question is "show me this check was
-- done every month", and the answer must survive an occurrence being deleted, the
-- series being stopped or its tasks removed, and the checklist template being
-- deleted (Dr4inder on #181). A CASCADE here would delete the evidence with the
-- thing it is evidence about. Rows are append-only: nothing updates or deletes them.
-- ============================================================================

-- One row per thing that happened to a task: created (by a person or by the
-- repeat), status changed, completed (by whom, and the due date in force then),
-- reopened, due / start date changed, assigned, skipped, a successor expected,
-- a checklist attached or removed, evidence exported. Written by
-- includes/services/task_history.php, from the one place each change happens.
CREATE TABLE IF NOT EXISTS `task_events` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `task_id`          INT NOT NULL,
    `recurrence_id`    INT NULL,                -- the series, so the report reads one series in one query
    `event_type`       VARCHAR(30) NOT NULL,
    `analyst_id`       INT NULL,                -- NULL = not a person (the repeat, a workflow, an API key with nobody behind it)
    `actor_kind`       VARCHAR(12) NOT NULL DEFAULT 'analyst',   -- analyst | system | api | workflow | portal
    `actor_name`       VARCHAR(150) NULL,       -- as it was then: an analyst renamed later is still named as they were
    `from_value`       VARCHAR(255) NULL,
    `to_value`         VARCHAR(255) NULL,
    `detail_json`      TEXT NULL,
    `job_run_id`       INT NULL,                -- the background job run that did it (#182), if one did
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_task_events_task` (`task_id`, `id`),
    KEY `idx_task_events_series` (`recurrence_id`, `event_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every version of a repeat's rule: a snapshot each time it is set up, changed,
-- stopped, resumed or finishes on its own. 'baseline' is the version Database
-- Verification recorded for a series that already existed when this shipped.
-- Carries the series' title, first task and company, so a series whose tasks
-- are all gone can still be listed (Tasks -> Evidence) and scoped by company.
CREATE TABLE IF NOT EXISTS `task_recurrence_versions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `recurrence_id`    INT NOT NULL,
    `version_no`       INT NOT NULL,
    `change_kind`      VARCHAR(20) NOT NULL,    -- baseline | created | changed | stopped | resumed | finished
    `rule_json`        TEXT NOT NULL,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `title`            VARCHAR(255) NULL,
    `master_task_id`   INT NULL,
    `tenant_id`        INT NULL,
    `analyst_id`       INT NULL,
    `actor_name`       VARCHAR(150) NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_trv_series_version` (`recurrence_id`, `version_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A deleted occurrence of a repeat, frozen: the task as it stood, its checklists
-- with every step, tick, value, result and exception note, its step history, its
-- task history, comments, subtasks and attachment references - everything the
-- evidence report reads (#181 section 9). Belongs to the SERIES, not the task.
CREATE TABLE IF NOT EXISTS `task_removed_records` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `task_id`                INT NOT NULL,
    `recurrence_id`          INT NULL,
    `previous_occurrence_id` INT NULL,
    `tenant_id`              INT NULL,
    `title`                  VARCHAR(255) NULL,
    `scheduled_date`         DATE NULL,
    `due_date`               DATE NULL,
    `removed_by_id`          INT NULL,
    `removed_by_name`        VARCHAR(150) NULL,
    `removed_datetime`       DATETIME NOT NULL,
    `snapshot_json`          LONGTEXT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_trr_series` (`recurrence_id`),
    KEY `idx_trr_task` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Time actually spent on a task, as many sessions as it took (GH #112).
-- Mirrors ticket_time_entries column for column: it is the same idea about a
-- different record, and a second, subtly different shape is what later drifts.
CREATE TABLE IF NOT EXISTS `task_time_entries` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `task_id`             INT NOT NULL,
    `analyst_id`          INT NOT NULL,
    `notes`               LONGTEXT NULL,
    `time_spent_minutes`  INT NOT NULL,
    `entry_datetime`      DATETIME NOT NULL,
    `is_active`           TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_task_time_entries_task_id` (`task_id`),
    KEY `ix_task_time_entries_analyst_date` (`analyst_id`, `entry_datetime`),
    -- CASCADE, unlike the ticket equivalent: deleting a task deletes it outright
    -- (there is no trash for tasks), so leaving its time behind would orphan rows
    -- that nothing can ever reach or tidy.
    CONSTRAINT `fk_task_time_entries_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_time_entries_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #430: every version of a task's description, for the history's before / after view.
CREATE TABLE IF NOT EXISTS `task_description_revisions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `task_id`          INT NOT NULL,
    `before_text`      LONGTEXT NULL,
    `after_text`       LONGTEXT NULL,
    `analyst_id`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_task_desc_rev_task` (`task_id`),
    CONSTRAINT `fk_task_desc_rev_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_comments` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `task_id`           INT NOT NULL,
    `analyst_id`        INT NULL,   -- NULL = System: a workflow wrote it (GH #274)
    `comment`           LONGTEXT NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_task_comments_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_comments_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The other people on a task (GH #89, dschipfel). Shown as "Involved".
--
-- 🔴 THE OWNER IS NOT IN HERE, and that is the load-bearing decision. Who is
-- accountable stays in `tasks.assigned_analyst_id` and nowhere else: two homes
-- for one fact are two things that can disagree. Because that column keeps its
-- exact meaning, the REST contract (`assignee_id` is a scalar), every stored
-- workflow, and board grouping are unchanged BY DEFINITION rather than because
-- somebody checked.
--
-- Shape copied from `change_cab_members` — Changes already solved "several named
-- people on one record, each with their own state", and reusing it makes the
-- optional per-person tick almost free. `is_required` is deliberately NOT copied.
--
-- ⚠️ ON DELETE CASCADE for `analyst_id`, which is where this DIVERGES from
-- change_cab_members. A CAB row records a VOTE — a decision somebody made, worth
-- keeping after they leave. A collaborator row is a MEMBERSHIP, and a membership
-- held by an account that no longer exists means nothing. It also keeps
-- api/tickets/delete_analyst.php working, which a restricting constraint would
-- have blocked the first time anybody deleted an analyst who was helping on a task.
--
-- Must follow `tasks` and `analysts`: it points at both.
CREATE TABLE IF NOT EXISTS `task_collaborators` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `task_id`            INT NOT NULL,
    `analyst_id`         INT NOT NULL,
    -- Recorded whether or not the per-person setting is on. Switching the setting
    -- off hides ticks; it must never destroy them, the same rule that governs
    -- narrowing `tasks_time_scope` when somebody has already logged hours.
    `is_completed`       TINYINT(1) NOT NULL DEFAULT 0,
    `completed_datetime` DATETIME NULL,
    `added_by_id`        INT NULL,
    `added_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    -- One row per person per task: adding somebody twice is not a second fact.
    UNIQUE KEY `uq_task_collaborator` (`task_id`, `analyst_id`),
    -- ⚠️ NOT redundant with the unique key above. "My tasks" now asks
    -- "which tasks is THIS ANALYST on", which reads analyst-first; the composite
    -- key is task-first and cannot serve it. Without this the new filter is a
    -- full scan of the table on every board load.
    KEY `ix_task_collaborators_analyst` (`analyst_id`),
    CONSTRAINT `fk_task_collab_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_collab_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_collab_added_by` FOREIGN KEY (`added_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_tags` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_tags_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `task_tags` (`name`, `colour`, `display_order`) VALUES
    ('Security',    '#dc2626', 10),
    ('ISO',         '#2563eb', 20),
    ('Environment', '#16a34a', 30);

CREATE TABLE IF NOT EXISTS `task_tag_map` (
    `task_id`  INT NOT NULL,
    `tag_id`   INT NOT NULL,
    PRIMARY KEY (`task_id`, `tag_id`),
    CONSTRAINT `fk_task_tag_map_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_tag_map_tag`  FOREIGN KEY (`tag_id`)  REFERENCES `task_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Forms
-- ----------------------------------------------------------

-- A named exercise that several forms' submissions belong to - "Staff Survey
-- 2026", "ISO 27001 evidence round". Entirely optional: a laptop request form
-- belongs to no collection, and that is the normal case.
--
-- closed_datetime NULL = open. WHAT CLOSING DOES is an operator setting
-- (forms_collection_close_effect: reporting_only / stop_submissions /
-- stop_and_hide), not a property of this row, because different organisations
-- mean different things by "closed". Whatever it means, it is evaluated when
-- the portal or the fill page asks and is NEVER written onto the forms: if
-- closing stamped is_portal_visible = 0 on three forms, reopening would turn
-- all three back on, including one deliberately kept off the portal.
--
-- Declared before `forms` because forms.collection_id references it.
-- WHO may request a form from the self-service catalogue (GH #145).
--
-- 🔑 NO ROWS MEANS EVERYONE. That is the normal case and every form that
-- predates this, so the feature ships with no migration and no form silently
-- becoming invisible. A form is restricted only once somebody names an
-- audience for it.
--
-- ⚠️ This restricts the CATALOGUE, not the module. Analysts reach forms through
-- module access and are unaffected: an audience answers "which customers may
-- request this", not "who may administer it".
--
-- principal_type is 'user_group' today and nothing else. It exists as a column
-- rather than the table being form_user_groups because naming individuals is
-- the obvious next ask, and the column costs nothing now where a migration
-- would cost something then. Same shape knowledge_acl uses.
--
-- 🔴 Carried forward by createVersion(). A per-form setting left out of that
-- copy is a setting that pressing Save deletes - and here deleting it would
-- silently republish a restricted form to every customer.
CREATE TABLE IF NOT EXISTS `form_audiences` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `form_id`        INT NOT NULL,
    `principal_type` VARCHAR(12) NOT NULL,   -- 'user_group'
    `principal_id`   INT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_form_audiences_form` (`form_id`),
    -- The same audience cannot be added to a form twice.
    UNIQUE KEY `uq_form_audiences` (`form_id`, `principal_type`, `principal_id`),
    -- No FK on principal_id: it is polymorphic by design, so there is no single
    -- table to point at. A group that is deleted simply stops matching, which
    -- fails CLOSED - the form narrows rather than opening up.
    CONSTRAINT `fk_form_audiences_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- #598: catalogue items - several items ("27-inch monitor", "Notebook") sharing one form.
-- includes/services/catalogue_items.php. form_id may name any version: the current one is used.
-- #628: how the portal's request catalogue is grouped - includes/services/catalogue_categories.php.
-- Nothing is deleted (untick In use). Until one in use holds something offered, the catalogue is alphabetical as before.
CREATE TABLE IF NOT EXISTS `catalogue_categories` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `sort_order`       INT NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_catalogue_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `catalogue_items` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(150) NOT NULL,
    `form_id`          INT NOT NULL,
    `summary`          VARCHAR(255) NULL,
    `price`            DECIMAL(18,2) NULL,
    `currency`         VARCHAR(3) NULL,
    `price_period`     VARCHAR(10) NULL,
    `image_path`       VARCHAR(100) NULL,
    `fill_field_label` VARCHAR(255) NULL,   -- the form field filled with the item's name, read-only (matched by label: ids change per version)
    `fill_price_field_label` VARCHAR(255) NULL,   -- GH #647: the number/text field filled with the item's price, read-only (matched by label)
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order`       INT NOT NULL DEFAULT 0,
    `category_id`      INT NULL,             -- #628: its section of the portal catalogue (catalogue_categories)
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_catalogue_items_form` (`form_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- #598: who may request an item - none = whoever may use its form; groups narrow it.
CREATE TABLE IF NOT EXISTS `catalogue_item_audiences` (
    `item_id`        INT NOT NULL,
    `principal_type` VARCHAR(12) NOT NULL,   -- user_group | dir_group
    `principal_id`   INT NOT NULL,
    PRIMARY KEY (`item_id`, `principal_type`, `principal_id`),
    CONSTRAINT `fk_catalogue_item_aud_item` FOREIGN KEY (`item_id`) REFERENCES `catalogue_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A form somebody has started and not finished.
--
-- 🔴 A SEPARATE TABLE, NOT A STATUS ON form_submissions. That table is read by
-- the submissions list, the collection view, every count, the CSV and PDF
-- exports, the approval inbox, the workflow triggers and the REST API. Putting
-- drafts in it would mean teaching every one of those to exclude them, and any
-- reader that was missed would present a half-filled record as a real
-- submission - to an approver, in an export, or as a ticket. Here, a draft is
-- simply invisible to all of them and nothing existing had to change.
--
-- A draft holds RAW answers and is never validated: not being finished is the
-- entire point, so a required field may be empty and a conditional branch may
-- be half-answered.
CREATE TABLE IF NOT EXISTS `form_drafts` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    -- The EXACT form version this was started against.
    -- ⚠️ createVersion() gives every copied field a NEW id, so answers keyed by
    -- the old ids would silently attach to the wrong questions on a newer
    -- version. The draft is therefore pinned to the version it was typed into,
    -- and a draft whose version is no longer the current one is offered back as
    -- "this form has changed" rather than quietly mis-mapped.
    `form_id`       INT NOT NULL,
    -- WHOSE draft. `analysts` and `users` are separate id spaces, so the kind
    -- has to be stored alongside the id rather than inferred - the same trap
    -- form_submissions documents with its two separate submitted_by columns.
    -- One column pair rather than two nullable ids because a UNIQUE key over
    -- nullable columns does not constrain anything in MySQL: NULLs compare as
    -- distinct, so duplicate drafts would slip straight through.
    `owner_kind`    VARCHAR(10) NOT NULL,          -- 'analyst' | 'portal'
    `owner_id`      INT NOT NULL,
    -- {"<fieldId>": "<value>"} exactly as the filler holds it, including a
    -- table question's rows as their own JSON. No new shape to teach anything.
    `answers`       LONGTEXT NULL,
    `created_date`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- One draft per person per form version. Saving again overwrites, which is
    -- what "continue where I left off" means; several named drafts of one form
    -- is a different feature and a much larger one.
    UNIQUE KEY `uq_form_drafts_owner` (`form_id`, `owner_kind`, `owner_id`),
    -- Deleting a form takes its drafts with it. They are worthless without it.
    -- ⚠️ No FK on owner_id: it points at `analysts` OR `users` depending on
    -- owner_kind, and a column cannot reference two tables. Orphans are cleaned
    -- up by the owner's own deletion path, not by the database.
    CONSTRAINT `fk_form_drafts_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `form_collections` (
    `id`              INT NOT NULL AUTO_INCREMENT,
    `name`            VARCHAR(255) NOT NULL,
    `description`     TEXT NULL,
    `closed_datetime` DATETIME NULL,
    `closed_by`       INT NULL,
    `created_by`      INT NULL,
    `created_date`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_date`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`         TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    -- SET NULL on both: losing the analyst who made or closed a collection
    -- must not take the collection, and with it the audit trail, with them.
    CONSTRAINT `fk_form_collections_closed_by`  FOREIGN KEY (`closed_by`)  REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_form_collections_created_by` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Access services (GH #505, wiki Access-Services-Design): something people can have
-- access to, with an owner, a deputy and the group(s) that give it. One company's.
-- removal_mode none | owner | form; owner_change_mode immediate | manager - read by the
-- portal pages (stage 3).
CREATE TABLE IF NOT EXISTS `access_services` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,
    `name`              VARCHAR(150) NOT NULL,
    `description`       VARCHAR(1000) NULL,
    `owner_user_id`     INT NULL,
    `owner_group_id`    INT NULL,
    `deputy_user_id`    INT NULL,
    `removal_mode`      VARCHAR(10) NOT NULL DEFAULT 'owner',
    `removal_form_id`   INT NULL,
    `min_members`       INT NULL,
    `owner_change_mode` VARCHAR(10) NOT NULL DEFAULT 'immediate',
    -- 1 = an item with no approval step gives it at once; 0 (default) = only after an approval.
    `grant_without_approval` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (Access-Module-Design)
    `review_months`     INT NOT NULL DEFAULT 3,      -- access reviews: every N months; 0 = never (Access-Module-Design)
    `sensitivity`       VARCHAR(10) NOT NULL DEFAULT 'medium',   -- low | medium | high (privileged access: stricter reviews, on Watchtower) - stage 3
    `default_days`      INT NULL,                        -- stage 4: access lasts this many days unless the giver chooses an end date; NULL = until removed
    `knowledge_article_id` INT NULL,                -- stage 4: a Knowledge article on how to use it, linked on My access (no FK: an article can be deleted)
    `policy_course_id`  INT NULL,                        -- stage 4: an LMS policy (lms_courses, content_type 'policy') accepted before the access is given
    -- GH #574: direct adds need an approved request (the access approvers); 0 = as before.
    `changes_need_request` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_access_services_tenant` (`tenant_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #574: a service's access approvers - people (users) or people groups who authorise
-- access to it, separately from IT and the owner. Approve only.
CREATE TABLE IF NOT EXISTS `access_service_approvers` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `service_id`       INT NOT NULL,
    `member_type`      VARCHAR(10) NOT NULL,   -- user | group
    `member_id`        INT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asa_member` (`service_id`, `member_type`, `member_id`),
    KEY `idx_asa_member` (`member_type`, `member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The group(s) a service gives, and how each one's membership is changed:
-- entra | manual (a task for a team) - ldap | workflow from stage 2.
CREATE TABLE IF NOT EXISTS `access_service_groups` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `service_id`         INT NOT NULL,
    `directory_group_id` INT NULL,
    `method`             VARCHAR(10) NOT NULL,
    `label`              VARCHAR(255) NULL,
    `manual_team_id`     INT NULL,
    `sort_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (Access-Module-Design)
    PRIMARY KEY (`id`),
    KEY `idx_asg_service` (`service_id`),
    KEY `idx_asg_group` (`directory_group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who has what: one row per person per service per spell of access; removed rows kept.
-- state adding | active | removing | removed | failed | policy (stage 4: waiting for the person to accept the service's policy);
-- source request | analyst | owner | directory.
CREATE TABLE IF NOT EXISTS `access_grants` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `service_id`            INT NOT NULL,
    `user_id`               INT NOT NULL,
    `state`                 VARCHAR(10) NOT NULL,
    `source`                VARCHAR(10) NOT NULL,
    `submission_id`         INT NULL,
    `granted_by_analyst_id` INT NULL,
    `granted_by_user_id`    INT NULL,
    `granted_datetime`      DATETIME NULL,
    `removed_datetime`      DATETIME NULL,
    `removed_by_analyst_id` INT NULL,
    `removed_by_user_id`    INT NULL,
    `removal_source`        VARCHAR(10) NULL,
    `removed_reason`        VARCHAR(500) NULL,
    `expires_at`            DATETIME NULL,                -- stage 4: the day the access ends (00:00 of that date); the daily job removes it
    `expiry_reminded_datetime` DATETIME NULL,            -- stage 4: the "ends soon" reminder was sent (claimed before sending)
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (Access-Module-Design)
    PRIMARY KEY (`id`),
    KEY `idx_access_grants_service` (`service_id`, `state`),
    KEY `idx_access_grants_user` (`user_id`, `state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change FreeITSM made or tried to make to a group: the work queue and the log
-- in one, keeping the directory's own words. A failure is a row, never silence.
-- state pending | waiting | done | failed | cancelled.
CREATE TABLE IF NOT EXISTS `access_changes` (
    `id`                      INT NOT NULL AUTO_INCREMENT,
    `grant_id`                INT NOT NULL,
    `service_id`              INT NOT NULL,
    `service_group_id`        INT NULL,
    `user_id`                 INT NOT NULL,
    `action`                  VARCHAR(6) NOT NULL,
    `method`                  VARCHAR(10) NOT NULL,
    `state`                   VARCHAR(10) NOT NULL,
    `group_name`              VARCHAR(255) NULL,
    `person_name`             VARCHAR(255) NULL,
    `task_id`                 INT NULL,
    `attempts`                INT NOT NULL DEFAULT 0,
    `http_status`             INT NULL,
    `server_response`         TEXT NULL,
    `message`                 VARCHAR(1000) NULL,
    `triggered_by_analyst_id` INT NULL,
    `triggered_by_user_id`    INT NULL,
    `submission_id`           INT NULL,
    `created_datetime`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_datetime`      DATETIME NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (Access-Module-Design)
    PRIMARY KEY (`id`),
    KEY `idx_access_changes_grant` (`grant_id`),
    KEY `idx_access_changes_state` (`state`, `created_datetime`),
    KEY `idx_access_changes_task` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Named approval chains (GH #160 Part C): the same steps chosen on many forms
-- (forms.approval_chain_id) instead of copied onto each. steps is the JSON list a
-- form's own approval_steps holds. A request snapshots the steps when it is made,
-- so changing a chain affects new requests only.
CREATE TABLE IF NOT EXISTS `form_approval_chains` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `name`          VARCHAR(100) NOT NULL,
    `description`   TEXT NULL,
    `steps`         LONGTEXT NOT NULL,
    `is_active`     TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`    INT NULL,
    `created_date`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_form_approval_chains_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forms` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `title`          VARCHAR(255) NOT NULL,
    `description`    LONGTEXT NULL,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`     INT NULL,
    `created_date`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified_by`    INT NULL,
    `modified_date`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Versioning (#442): each form row is one snapshot in a chain.
    -- parent_form_id chains back to the previous version (NULL for the
    -- root). The leaf (no children) is editable; older rows are frozen.
    -- version_number is set on create / clone, never incremented by
    -- in-place saves.
    `parent_form_id` INT NULL,
    `version_number` INT NOT NULL DEFAULT 1,
    -- Show this form in the self-service portal's request catalogue.
    -- SEPARATE from is_active, which is the analyst-side on/off: an internal
    -- form (a new-starter request a manager fills in) is active but has no
    -- business being offered to every customer. Defaults to 0 so no existing
    -- form is exposed by an upgrade — the same fail-closed rule as article
    -- visibility.
    `is_portal_visible` TINYINT(1) NOT NULL DEFAULT 0,
    -- Catalogue-request approval (#928). When requires_approval is on, a portal
    -- submission of this form waits for the designated approver before a ticket is
    -- raised. approver_id is that single sign-off analyst. requires_approval on with
    -- approver_id NULL means "needs approval but nobody assigned" — treated as
    -- unconfigured so it can never hold requests hostage (submitForm skips the gate).
    `requires_approval` TINYINT(1) NOT NULL DEFAULT 0,
    `approver_id`       INT NULL,
    -- Group approval (GH #220): a team decides instead of approver_id when this is
    -- set - approvals_required different members approve, rejections_required
    -- different members reject. NULL = the named-person approval, unchanged.
    `approval_team_id`           INT NULL,
    `approvals_required`         INT NOT NULL DEFAULT 1,
    `rejections_required`        INT NOT NULL DEFAULT 1,
    -- Named-person mode only: refuse the requester approving their own request.
    `approval_exclude_requester` TINYINT(1) NOT NULL DEFAULT 0,
    -- Approval steps (GH #160 Part C): an ordered JSON list, each step a person or a
    -- team with an optional "Only when" condition and a fallback approver. NULL =
    -- the single policy above, exactly as before - no migration. approval_chain_id
    -- chooses a named chain (form_approval_chains) instead of the form's own steps.
    -- Both carried forward by createVersion() via copyApprovalPolicy().
    `approval_steps`             LONGTEXT NULL,
    `approval_chain_id`          INT NULL,
    -- What happens when this form is submitted, approved or rejected (#95).
    -- JSON: {"submitted":[…],"approved":[…],"rejected":[…]}, each a list of
    -- {type, args} in the workflow engine's own action shape — they ARE workflow
    -- actions and are run by the same handlers. JSON-in-TEXT for the same reason
    -- workflows.actions is: no migration every time a new action kind lands.
    --
    -- NULL is meaningful and differs from an empty list. NULL = never configured,
    -- so the pre-#95 behaviour applies (nothing on submit; an approval raises a
    -- ticket the hard-coded way). That is what lets this ship with no data
    -- migration: every existing form keeps behaving exactly as it did. An empty
    -- list means somebody opened the panel and chose nothing on purpose.
    `submission_actions` TEXT NULL,
    -- Which collection NEW submissions of this form are stamped into.
    -- NULL = none, and that is the normal case. Carried forward by
    -- createVersion(): the catalogue lists leaves, so a new version that
    -- dropped this would silently unpair the form the moment somebody
    -- pressed Save - exactly how approval gating was lost before #95.
    `collection_id`     INT NULL,
    -- WHERE this form's questions go, as opposed to what they are. JSON:
    --   {"type":"flow|grid","rows":[{"cells":[{"field":<id>,"width":1-12,"rowspan":n}]}]}
    --
    -- NULL is meaningful and is the normal case: "never laid out". The layout is
    -- then DERIVED from sort_order plus each field's width, which is precisely
    -- what the form already draws — so this ships with no data migration and
    -- every existing form renders unchanged.
    --
    -- 'flow' and 'grid' are the SAME format. A grid cell may span rows and may
    -- hold no question at all; a flow layout is one where every rowspan is 1.
    -- That is deliberate: it is what lets a cell designer arrive later as a UI
    -- rather than a rewrite. See docs/design/form-designer.md.
    --
    -- Carried forward by createVersion(), like collection_id and
    -- submission_actions. A per-form setting left out of that INSERT is a
    -- setting that pressing Save deletes — that is how approval gating was lost.
    `layout`            LONGTEXT NULL,
    -- The item's card in the portal catalogue (GH #348): a one-line summary, a
    -- price and a picture. All NULL = the card as before. Carried forward by
    -- createVersion() like layout. A NULL currency is the install's, fixed on each
    -- request; a NULL period is a one-off price.
    `catalogue_summary`      VARCHAR(255) NULL,
    `catalogue_price`        DECIMAL(18,2) NULL,
    `catalogue_currency`     VARCHAR(3) NULL,
    `catalogue_price_period` VARCHAR(10) NULL,
    `catalogue_image_path`   VARCHAR(100) NULL,
    -- #598: once catalogue items use this form, show the form itself as a card too (0 = the items are the cards).
    `catalogue_show_with_items` TINYINT(1) NOT NULL DEFAULT 0,
    -- #628: the portal catalogue's section this form's card is in, and its place there (NULL / 0 = as before).
    -- Carried forward by createVersion() (catalogueCardCopy()).
    `catalogue_category_id`  INT NULL,
    `catalogue_sort_order`   INT NOT NULL DEFAULT 0,
    -- GH #348 slice 3: where the ticket an approved request raises goes, and its type.
    -- NULL = as before. Checked when the ticket is raised (includes/catalogue_card.php).
    `catalogue_ticket_team_id`    INT NULL,
    `catalogue_ticket_analyst_id` INT NULL,
    `catalogue_ticket_type_id`    INT NULL,
    -- GH #505: approving a request for this item gives the requester this access service.
    -- Carried to a new version by createVersion() (accessFormCopy).
    `access_service_id`           INT NULL,
    -- GH #572: who gets it - NULL = the requester, or the label of a People question on the form.
    `access_recipient_question`   VARCHAR(255) NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_forms_approval_chain` (`approval_chain_id`),
    -- RESTRICT (no delete rule): a frozen version can't be deleted while
    -- newer versions chain off it — delete leaf-first (or the whole chain).
    CONSTRAINT `fk_forms_parent` FOREIGN KEY (`parent_form_id`) REFERENCES `forms` (`id`),
    -- SET NULL: losing the approver shouldn't delete the catalogue item, it just
    -- becomes unconfigured (and stops gating) until a new approver is chosen.
    CONSTRAINT `fk_forms_approver` FOREIGN KEY (`approver_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    -- SET NULL, like the approver: a deleted team leaves the form unconfigured.
    CONSTRAINT `fk_forms_approval_team` FOREIGN KEY (`approval_team_id`) REFERENCES `teams` (`id`) ON DELETE SET NULL,
    -- SET NULL: deleting a collection leaves its forms unpaired, which is a
    -- legitimate state. Contrast form_submissions below, where it is not.
    CONSTRAINT `fk_forms_collection` FOREIGN KEY (`collection_id`) REFERENCES `form_collections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `form_fields` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `form_id`       INT NOT NULL,
    -- One of FormsService::FIELD_TYPES. 'section' is a PRESENTATIONAL item, not a
    -- question: it renders as a heading, never produces a form_submission_data row,
    -- and owns every field below it until the next 'section'. Modelled as a row here
    -- rather than its own table so one flat sort_order still describes the whole form
    -- and the builder's existing drag-and-drop keeps working untouched.
    `field_type`    VARCHAR(50) NOT NULL,
    `label`         VARCHAR(255) NOT NULL,
    `options`       LONGTEXT NULL,
    `is_required`   TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order`    INT NOT NULL DEFAULT 0,
    -- Per-field JSON settings. Today it holds only the conditional-visibility rule:
    --   {"visible_if":{"match":"all|any","rules":[{"field":<id>,"op":...,"value":...}]}}
    -- `field` is a form_fields.id, which is exactly why field identity had to be fixed
    -- first — a rule pointing at "the third question" would not survive a reorder.
    -- NULL = always visible, which is every pre-existing row, so an upgraded form
    -- renders identically.
    `config`        LONGTEXT NULL,
    -- Soft delete. Removing a field from the builder sets this instead of dropping the
    -- row, because form_submission_data.field_id points at it: a hard delete silently
    -- destroyed the answers every past respondent gave to that question. Hidden
    -- everywhere a form is filled in; still shown in the submissions view so history
    -- stays readable.
    `is_deleted`    TINYINT(1) NOT NULL DEFAULT 0,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_form_fields_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `form_submissions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `form_id`           INT NOT NULL,
    -- The ANALYST who submitted it. Every reader LEFT JOINs this to `analysts`,
    -- so a requester's id must NOT be written here: `users` and `analysts` are
    -- separate id spaces and a collision would silently attribute a customer's
    -- request to whichever analyst happened to share the number.
    `submitted_by`      INT NULL,
    -- The REQUESTER who submitted it, via the portal's request catalogue.
    -- Exactly one of these two is set; both NULL means an old row whose
    -- submitter is unknown.
    `submitted_by_user_id` INT NULL,
    -- The ticket an analyst raised FROM this submission, once they have. NULL
    -- means "not yet actioned", which is what the analyst queue filters on.
    `ticket_id`         INT NULL,
    `submitted_date`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Catalogue-request approval (#928). approval_status is one of
    -- 'not_required' (no gate, the default and every pre-#928 row), 'pending',
    -- 'approved' or 'rejected'. approver_id is snapshotted from the form AT SUBMIT
    -- TIME so later changes to the catalogue item never re-route history.
    -- decided_by is who actually clicked (normally the approver). A fixed internal
    -- vocabulary, not a user-configurable status, so string literals are safe.
    `approval_status`            VARCHAR(20) NOT NULL DEFAULT 'not_required',
    `approver_id`                INT NULL,
    `approval_decided_by_id`     INT NULL,
    `approval_decided_datetime`  DATETIME NULL,
    `approval_comment`           TEXT NULL,
    -- Group approval (GH #220), snapshotted from the form at submit time like
    -- approver_id. approval_round goes up when an administrator moves the request;
    -- only the current round's votes count.
    `approval_team_id`           INT NULL,
    `approvals_required`         INT NULL,
    `rejections_required`        INT NULL,
    `approval_exclude_requester` TINYINT(1) NOT NULL DEFAULT 0,
    `approval_round`             INT NOT NULL DEFAULT 1,
    -- Approval steps (GH #160 Part C), SNAPSHOTTED at submit time: the whole list,
    -- each step marked skipped or not ("Only when" is decided then), and which step
    -- it is on. The columns above always hold the CURRENT step's policy, so votes,
    -- Stuck, Move and Override work per step with no second code path. NULL = a
    -- single-policy request, as before.
    `approval_steps`             LONGTEXT NULL,
    `approval_step_no`           INT NULL,
    -- GH #160 Part C2: a step decided by PEOPLE in the portal, not staff. 'manager' =
    -- the requester's manager, 'cc_owner' = the owner (or deputy) of
    -- approval_cost_centre_id. NULL = a staff step (approver_id / approval_team_id).
    -- WHO that is, is worked out at every decision, never stored: a manager who
    -- changes, or an owner who leaves, changes who can decide.
    `approver_kind`              VARCHAR(20) NULL,
    `approval_cost_centre_id`    INT NULL,
    -- A person (users) who decided - the portal's twin of approval_decided_by_id.
    `approval_decided_by_user_id` INT NULL,
    -- When the current step was reached (a deputy "after N days") and last reminded
    -- (Remind, at most once a day per step). Both reset when the step changes.
    `approval_step_datetime`     DATETIME NULL,
    `approval_reminded_datetime` DATETIME NULL,
    -- #348 slice 4: the requester's own cost centre WHEN THEY ASKED, shown to the
    -- approver and in the ticket. A snapshot, like the price.
    `requester_cost_centre_id`   INT NULL,
    -- Which collection this submission WAS part of, stamped at submit time
    -- from forms.collection_id. The two are ALLOWED TO DISAGREE and that is
    -- the point: re-pairing a form must never rewrite what last year's
    -- responses belonged to. Same snapshot rule as approver_id above.
    `collection_id`     INT NULL,
    -- GH #190: a submission made inside a task occurrence. task_id is the
    -- occurrence it is evidence for; tenant_id is that task's company, so the
    -- Forms module shows it only to people who can see the task (forms are
    -- otherwise install-wide). client_reference makes a retried submit return
    -- the submission it already made. superseded_by_id: a correction replaced it.
    `task_id`           INT NULL,
    `tenant_id`         INT NULL,
    `client_reference`  VARCHAR(64) NULL,
    `superseded_by_id`  INT NULL,
    -- GH #272: a submission made FOR a ticket (a form on the ticket - ticket_forms), with the
    -- ticket's company in tenant_id as for a task. NOT ticket_id, which means "the ticket
    -- raised FROM this submission" (a catalogue request).
    `for_ticket_id`     INT NULL,
    -- GH #348: the item's price AS REQUESTED - snapshotted at submit time, so a
    -- later price change never rewrites what was asked for and approved.
    `catalogue_price`        DECIMAL(18,2) NULL,
    `catalogue_currency`     VARCHAR(3) NULL,
    `catalogue_price_period` VARCHAR(10) NULL,
    -- #598: the catalogue item asked for, and its name AS ASKED (a snapshot - the item may be renamed or deleted).
    `catalogue_item_id`      INT NULL,
    `catalogue_item_name`    VARCHAR(150) NULL,
    -- GH #505: the access service the item granted when it was asked for (a snapshot).
    `access_service_id`      INT NULL,
    -- GH #572: the person the access is for, as asked (a snapshot); NULL = the requester.
    `access_recipient_user_id` INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_form_submissions_user` (`submitted_by_user_id`),
    KEY `idx_form_submissions_task` (`task_id`),
    KEY `idx_form_submissions_for_ticket` (`for_ticket_id`),
    UNIQUE KEY `uq_form_submissions_task_ref` (`task_id`, `client_reference`),
    UNIQUE KEY `uq_form_submissions_ticket_ref` (`for_ticket_id`, `client_reference`),
    KEY `idx_form_submissions_ticket` (`ticket_id`),
    KEY `idx_form_submissions_approval` (`approval_status`, `approver_id`),
    KEY `idx_form_submissions_team` (`approval_status`, `approval_team_id`),
    -- The collection view reads every submission for a collection across
    -- several forms, so this is the column it filters on.
    KEY `idx_form_submissions_collection` (`collection_id`),
    CONSTRAINT `fk_form_submissions_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`),
    CONSTRAINT `fk_form_submissions_user` FOREIGN KEY (`submitted_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_form_submissions_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_form_submissions_approver` FOREIGN KEY (`approver_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_form_submissions_decided_by` FOREIGN KEY (`approval_decided_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_form_submissions_approval_team` FOREIGN KEY (`approval_team_id`) REFERENCES `teams` (`id`) ON DELETE SET NULL,
    -- RESTRICT (no delete rule), DELIBERATELY: a collection holding
    -- submissions can be CLOSED but not deleted. SET NULL here would quietly
    -- destroy the very record this column exists to keep.
    CONSTRAINT `fk_form_submissions_collection` FOREIGN KEY (`collection_id`) REFERENCES `form_collections` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Group approval votes (GH #220). One row per person per request per round: the
-- UNIQUE key makes a second click from the same person count once, even when two
-- clicks race. was_member: they were in the team when they voted. A vote is kept
-- when its voter leaves the team or the company - it is the record of a decision.
CREATE TABLE IF NOT EXISTS `form_submission_votes` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `submission_id`  INT NOT NULL,
    `approval_round` INT NOT NULL DEFAULT 1,
    `analyst_id`     INT NULL,
    `decision`       VARCHAR(20) NOT NULL,            -- approved / rejected
    `comment`        TEXT NULL,
    `was_member`     TINYINT(1) NOT NULL DEFAULT 1,
    `voted_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_form_submission_votes` (`submission_id`, `approval_round`, `analyst_id`),
    CONSTRAINT `fk_form_submission_votes_submission` FOREIGN KEY (`submission_id`) REFERENCES `form_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_form_submission_votes_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An administrator's actions on a request (GH #220): override (decided without
-- the votes, with a reason) or moved (to another team or person, with a reason).
-- Kept apart from the votes on purpose: an override is never counted as votes.
CREATE TABLE IF NOT EXISTS `form_submission_approval_events` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `submission_id`  INT NOT NULL,
    `analyst_id`     INT NULL,
    `user_id`        INT NULL,                        -- GH #160 C2: a person in the portal (a manager, a cost centre owner, the requester's Remind)
    `action`         VARCHAR(30) NOT NULL,            -- override_approved / override_rejected / moved
    `detail`         TEXT NULL,
    `reason`         TEXT NULL,
    `event_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_form_submission_approval_events` (`submission_id`),
    CONSTRAINT `fk_form_submission_approval_events_submission` FOREIGN KEY (`submission_id`) REFERENCES `form_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_form_submission_approval_events_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `form_submission_data` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `submission_id` INT NOT NULL,
    `field_id`      INT NOT NULL,
    `field_value`   LONGTEXT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_submission_data_submission` FOREIGN KEY (`submission_id`) REFERENCES `form_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_submission_data_field` FOREIGN KEY (`field_id`) REFERENCES `form_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Wiki / Code Scanner
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `wiki_scan_runs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `started_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at`      DATETIME NULL,
    `status`            VARCHAR(20) NOT NULL DEFAULT 'running',
    `files_scanned`     INT NOT NULL DEFAULT 0,
    `functions_found`   INT NOT NULL DEFAULT 0,
    `classes_found`     INT NOT NULL DEFAULT 0,
    `error_message`     LONGTEXT NULL,
    `scanned_by`        VARCHAR(100) NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_files` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `scan_id`           INT NOT NULL,
    `file_path`         VARCHAR(500) NOT NULL,
    `file_name`         VARCHAR(255) NOT NULL,
    `folder_path`       VARCHAR(500) NOT NULL,
    `file_type`         VARCHAR(10) NOT NULL,
    `file_size_bytes`   BIGINT NOT NULL DEFAULT 0,
    `line_count`        INT NOT NULL DEFAULT 0,
    `last_modified`     DATETIME NULL,
    `description`       LONGTEXT NULL,
    `created_date`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_files_scan` FOREIGN KEY (`scan_id`) REFERENCES `wiki_scan_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_functions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `file_id`           INT NOT NULL,
    `function_name`     VARCHAR(255) NOT NULL,
    `line_number`       INT NOT NULL,
    `end_line_number`   INT NULL,
    `parameters`        LONGTEXT NULL,
    `class_name`        VARCHAR(255) NULL,
    `visibility`        VARCHAR(20) NULL,
    `is_static`         TINYINT(1) NOT NULL DEFAULT 0,
    `description`       LONGTEXT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_functions_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_classes` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `file_id`                   INT NOT NULL,
    `class_name`                VARCHAR(255) NOT NULL,
    `line_number`               INT NOT NULL,
    `extends_class`             VARCHAR(255) NULL,
    `implements_interfaces`     LONGTEXT NULL,
    `description`               LONGTEXT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_classes_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_dependencies` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `file_id`           INT NOT NULL,
    `dependency_type`   VARCHAR(50) NOT NULL,
    `target_path`       VARCHAR(500) NOT NULL,
    `resolved_file_id`  INT NULL,
    `line_number`       INT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_deps_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_function_calls` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `file_id`       INT NOT NULL,
    `function_name` VARCHAR(255) NOT NULL,
    `line_number`   INT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_funccalls_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_db_references` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `file_id`           INT NOT NULL,
    `table_name`        VARCHAR(255) NOT NULL,
    `reference_type`    VARCHAR(50) NOT NULL,
    `line_number`       INT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_dbrefs_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wiki_session_vars` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `file_id`       INT NOT NULL,
    `variable_name` VARCHAR(255) NOT NULL,
    `access_type`   VARCHAR(10) NOT NULL,
    `line_number`   INT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_wiki_sessvars_file` FOREIGN KEY (`file_id`) REFERENCES `wiki_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Contracts Module
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `supplier_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `supplier_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `suppliers` (
    `id`                            INT NOT NULL AUTO_INCREMENT,
    `legal_name`                    VARCHAR(255) NOT NULL,
    `trading_name`                  VARCHAR(255) NULL,
    `reg_number`                    VARCHAR(50) NULL,
    `vat_number`                    VARCHAR(50) NULL,
    `ticket_email`                  VARCHAR(255) NULL,   -- GH #307: the address their service desk takes tickets on
    `customer_number`               VARCHAR(100) NULL,   -- #601: the number this supplier knows us by - shown on contracts, POs, the PO PDF and ticket emails
    `supplier_type_id`              INT NULL,
    `supplier_status_id`            INT NULL,
    `address_line_1`                VARCHAR(255) NULL,
    `address_line_2`                VARCHAR(255) NULL,
    `city`                          VARCHAR(100) NULL,
    `county`                        VARCHAR(100) NULL,
    `postcode`                      VARCHAR(20) NULL,
    `country`                       VARCHAR(100) NULL,
    `questionnaire_date_issued`     DATE NULL,
    `questionnaire_date_received`   DATE NULL,
    `comments`                      LONGTEXT NULL,
    `is_active`                     TINYINT(1) NOT NULL DEFAULT 1,
    `supplies_assets`               TINYINT(1) NOT NULL DEFAULT 0,
    -- GH #569: data protection (includes/contracts/data_protection.php)
    `dpa_required`       VARCHAR(12) NOT NULL DEFAULT 'not_assessed',
    `dpa_status`         VARCHAR(12) NULL,
    `dpa_signed_date`    DATE NULL,
    `dpa_link`           VARCHAR(500) NULL,
    `toms_status`        VARCHAR(16) NOT NULL DEFAULT 'not_assessed',
    `toms_reviewed_date` DATE NULL,
    `toms_link`          VARCHAR(500) NULL,
    `created_datetime`              DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_suppliers_type` FOREIGN KEY (`supplier_type_id`) REFERENCES `supplier_types` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_suppliers_status` FOREIGN KEY (`supplier_status_id`) REFERENCES `supplier_statuses` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contacts` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `supplier_id`       INT NULL,
    `first_name`        VARCHAR(100) NOT NULL,
    `surname`           VARCHAR(100) NOT NULL,
    `email`             VARCHAR(255) NULL,
    `mobile`            VARCHAR(50) NULL,
    `job_title`         VARCHAR(100) NULL,
    `direct_dial`       VARCHAR(50) NULL,
    `switchboard`       VARCHAR(50) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_contacts_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #603: what a supplier's contact does for us (Contracts -> Settings -> Contact
-- roles). Seeded: Account manager, Sales, Service and support, Accounts and billing. A contact
-- can have several roles, or none (contact_role_links).
CREATE TABLE IF NOT EXISTS `contact_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contact_role_links` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `contact_id`        INT NOT NULL,
    `role_id`           INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_contact_role_links` (`contact_id`, `role_id`),
    KEY `idx_contact_role_links_role` (`role_id`),
    CONSTRAINT `fk_contact_role_links_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_contact_role_links_role` FOREIGN KEY (`role_id`) REFERENCES `contact_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contract_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_schedules` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contract_term_tabs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contracts` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `tenant_id`                 INT NULL,   -- the company that owns it (3.5.0); NULL = the Default company
    `contract_number`           VARCHAR(50) NOT NULL,
    `title`                     VARCHAR(255) NOT NULL,
    `description`               LONGTEXT NULL,
    `supplier_id`               INT NULL,
    `party_type`                VARCHAR(10) NOT NULL DEFAULT 'supplier',
    `customer_tenant_id`        INT NULL,
    `customer_user_id`          INT NULL,
    `contract_owner_id`         INT NULL,
    `contract_status_id`        INT NULL,
    `contract_start`            DATE NULL,
    `contract_end`              DATE NULL,
    `notice_period_days`        INT NULL,
    `notice_date`               DATE NULL,
    -- GH #570: the term and the notice period it is worked out from (includes/contracts/notice.php).
    -- term_type fixed | auto | open (NULL = fixed); renewal_months for auto; notice_unit days |
    -- weeks | months; notice_end_of month | quarter | year (NULL = any day). notice_date_override
    -- 1 = notice_date as typed (every contract from before this - nothing moves on upgrade).
    `term_type`                 VARCHAR(8) NULL,
    `renewal_months`            INT NULL,
    `notice_amount`             INT NULL,
    `notice_unit`               VARCHAR(8) NULL,
    `notice_end_of`             VARCHAR(8) NULL,
    `notice_date_override`      TINYINT(1) NOT NULL DEFAULT 1,
    -- GH #570: the renewal decision (renew | renegotiate | terminate; NULL = not decided) and
    -- that notice was sent - each with who and when. FreeITSM never sends a notice itself.
    `notice_decision`           VARCHAR(12) NULL,
    `notice_decided_by`         INT NULL,
    `notice_decided_datetime`   DATETIME NULL,
    `notice_sent_date`          DATE NULL,
    `notice_sent_by`            INT NULL,
    `contract_value`            DECIMAL(19,3) NULL,
    `currency`                  VARCHAR(3) NULL,
    `payment_schedule_id`       INT NULL,
    `cost_centre`               VARCHAR(100) NULL,
    `cost_centre_id`            INT NULL,            -- GH #160: the cost centre it is charged to (fk added by db_verify); cost_centre above is free text from before 3.5.0
    `location_id`               INT NULL,            -- GH #311: System -> Locations, the record's company's or a shared one (fk added by db_verify)
    `dms_link`                  VARCHAR(500) NULL,
    `terms_status`              VARCHAR(20) NULL,
    `personal_data_transferred` TINYINT(1) NULL,
    `dpia_required`             TINYINT(1) NULL,
    `dpia_completed_date`       DATE NULL,
    `dpia_dms_link`             VARCHAR(500) NULL,
    -- GH #569: the contract's own DPA / TOMs (used while dpa_own / toms_own is set) and its transfers
    `dpa_own`            TINYINT(1) NOT NULL DEFAULT 0,
    `toms_own`           TINYINT(1) NOT NULL DEFAULT 0,
    `dpa_required`       VARCHAR(12) NOT NULL DEFAULT 'not_assessed',
    `dpa_status`         VARCHAR(12) NULL,
    `dpa_signed_date`    DATE NULL,
    `dpa_link`           VARCHAR(500) NULL,
    `toms_status`        VARCHAR(16) NOT NULL DEFAULT 'not_assessed',
    `toms_reviewed_date` DATE NULL,
    `toms_link`          VARCHAR(500) NULL,
    `transfer_state`     VARCHAR(12) NOT NULL DEFAULT 'not_assessed',
    `is_active`                 TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`          DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_contracts_supplier_id` (`supplier_id`),
    KEY `ix_contracts_customer_tenant` (`customer_tenant_id`),
    KEY `ix_contracts_customer_user` (`customer_user_id`),
    KEY `ix_contracts_contract_end` (`contract_end`),
    KEY `ix_contracts_tenant` (`tenant_id`),
    KEY `ix_contracts_cost_centre` (`cost_centre_id`),
    KEY `ix_contracts_location` (`location_id`),
    CONSTRAINT `fk_contracts_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_customer_tenant` FOREIGN KEY (`customer_tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_customer_user` FOREIGN KEY (`customer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_owner` FOREIGN KEY (`contract_owner_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_status` FOREIGN KEY (`contract_status_id`) REFERENCES `contract_statuses` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_payment_schedule` FOREIGN KEY (`payment_schedule_id`) REFERENCES `payment_schedules` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_contracts_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contract_term_values` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `contract_id`       INT NOT NULL,
    `term_tab_id`       INT NOT NULL,
    `content`           LONGTEXT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ctv_contract_tab` (`contract_id`, `term_tab_id`),
    CONSTRAINT `fk_ctv_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ctv_term_tab` FOREIGN KEY (`term_tab_id`) REFERENCES `contract_term_tabs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- RFP Builder (feature of the Contracts module)
-- ----------------------------------------------------------

-- GH #569: a contract's third-country transfers - one row per destination country.
CREATE TABLE IF NOT EXISTS `contract_transfers` (
    `id`           INT NOT NULL AUTO_INCREMENT,
    `contract_id`  INT NOT NULL,
    `country_code` CHAR(2) NOT NULL,
    `mechanism`    VARCHAR(12) NULL,
    `link`         VARCHAR(500) NULL,
    `sort_order`   INT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_contract_transfers_contract` (`contract_id`),
    CONSTRAINT `fk_contract_transfers_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #570: a contract's earlier terms. When a contract that renews automatically rolls
-- forward (includes/contracts/notice.php contractNoticeDailyPass), the term that ended is
-- kept here - its end date, its notice date, the decision and notice sent, with who and when.
CREATE TABLE IF NOT EXISTS `contract_notice_cycles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `contract_id`       INT NOT NULL,
    `contract_end`      DATE NULL,
    `notice_date`       DATE NULL,
    `decision`          VARCHAR(12) NULL,
    `decided_by`        INT NULL,
    `decided_datetime`  DATETIME NULL,
    `notice_sent_date`  DATE NULL,
    `notice_sent_by`    INT NULL,
    `new_contract_end`  DATE NULL,
    `rolled_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_contract_notice_cycles_contract` (`contract_id`),
    CONSTRAINT `fk_contract_notice_cycles_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfps` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `tenant_id`                INT NULL,   -- the company that owns it (3.5.0); NULL = the Default company
    `name`                     VARCHAR(200) NOT NULL,
    `status`                   VARCHAR(50) NOT NULL DEFAULT 'draft',
    `contract_id`              INT NULL,
    `chosen_supplier_id`       INT NULL,
    `style_guide`              LONGTEXT NULL,
    `framing_context_text`     LONGTEXT NULL,
    `created_by_analyst_id`    INT NULL,
    `created_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfps_status` (`status`),
    KEY `idx_rfps_contract_id` (`contract_id`),
    KEY `idx_rfps_supplier_id` (`chosen_supplier_id`),
    KEY `idx_rfps_tenant` (`tenant_id`),
    CONSTRAINT `fk_rfps_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_rfps_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_rfps_supplier` FOREIGN KEY (`chosen_supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_rfps_creator` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_departments` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `colour`            VARCHAR(7) NOT NULL DEFAULT '#6c757d',
    `sort_order`        INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfp_departments_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_categories` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `name`              VARCHAR(200) NOT NULL,
    `description`       LONGTEXT NULL,
    `sort_order`        INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_categories_rfp_id` (`rfp_id`),
    CONSTRAINT `fk_rfp_categories_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_documents` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `department_id`     INT NULL,
    `filename`          VARCHAR(255) NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `file_path`         VARCHAR(500) NOT NULL,
    `raw_text`          LONGTEXT NULL,
    `status`            VARCHAR(50) NOT NULL DEFAULT 'uploaded',
    `uploaded_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_documents_rfp_id` (`rfp_id`),
    KEY `idx_rfp_documents_department_id` (`department_id`),
    CONSTRAINT `fk_rfp_documents_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_documents_department` FOREIGN KEY (`department_id`) REFERENCES `rfp_departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_extracted_requirements` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `document_id`       INT NOT NULL,
    `requirement_text`  LONGTEXT NOT NULL,
    `requirement_type`  VARCHAR(50) NOT NULL DEFAULT 'requirement',
    `source_quote`      LONGTEXT NULL,
    `ai_confidence`     DECIMAL(3,2) NULL,
    `is_consolidated`   TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_extracted_rfp_id` (`rfp_id`),
    KEY `idx_rfp_extracted_doc_id` (`document_id`),
    CONSTRAINT `fk_rfp_extracted_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_extracted_document` FOREIGN KEY (`document_id`) REFERENCES `rfp_documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_consolidated_requirements` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `category_id`       INT NULL,
    `requirement_text`  LONGTEXT NOT NULL,
    `requirement_type`  VARCHAR(50) NOT NULL DEFAULT 'requirement',
    `priority`          VARCHAR(20) NOT NULL DEFAULT 'medium',
    `ai_rationale`      LONGTEXT NULL,
    `is_locked`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_consolidated_rfp_id` (`rfp_id`),
    KEY `idx_rfp_consolidated_category_id` (`category_id`),
    CONSTRAINT `fk_rfp_consolidated_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_consolidated_category` FOREIGN KEY (`category_id`) REFERENCES `rfp_categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_consolidated_sources` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `consolidated_id`   INT NOT NULL,
    `extracted_id`      INT NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfp_consolidated_sources` (`consolidated_id`, `extracted_id`),
    CONSTRAINT `fk_rfp_csrcs_consolidated` FOREIGN KEY (`consolidated_id`) REFERENCES `rfp_consolidated_requirements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_csrcs_extracted` FOREIGN KEY (`extracted_id`) REFERENCES `rfp_extracted_requirements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_conflicts` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `rfp_id`                   INT NOT NULL,
    `consolidated_id_a`        INT NOT NULL,
    `consolidated_id_b`        INT NOT NULL,
    `ai_explanation`           LONGTEXT NULL,
    `resolution`               VARCHAR(50) NOT NULL DEFAULT 'open',
    `resolution_notes`         LONGTEXT NULL,
    `resolved_by_analyst_id`   INT NULL,
    `resolved_datetime`        DATETIME NULL,
    `created_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_conflicts_rfp_id` (`rfp_id`),
    KEY `idx_rfp_conflicts_a` (`consolidated_id_a`),
    KEY `idx_rfp_conflicts_b` (`consolidated_id_b`),
    CONSTRAINT `fk_rfp_conflicts_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_conflicts_a` FOREIGN KEY (`consolidated_id_a`) REFERENCES `rfp_consolidated_requirements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_conflicts_b` FOREIGN KEY (`consolidated_id_b`) REFERENCES `rfp_consolidated_requirements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_conflicts_resolver` FOREIGN KEY (`resolved_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_output_sections` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `rfp_id`              INT NOT NULL,
    `category_id`         INT NOT NULL,
    `section_title`       VARCHAR(300) NOT NULL,
    `section_content`     LONGTEXT NULL,
    `version`             INT NOT NULL DEFAULT 1,
    `is_manually_edited`  TINYINT(1) NOT NULL DEFAULT 0,
    `requirements_hash`   VARCHAR(64) NULL,
    `generated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `edited_datetime`     DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_sections_rfp_id` (`rfp_id`),
    KEY `idx_rfp_sections_category_id` (`category_id`),
    CONSTRAINT `fk_rfp_sections_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_sections_category` FOREIGN KEY (`category_id`) REFERENCES `rfp_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_document_sections` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `rfp_id`              INT NOT NULL,
    `section_key`         VARCHAR(50) NOT NULL,
    `section_title`       VARCHAR(200) NOT NULL,
    `section_content`     LONGTEXT NULL,
    `sort_order`          INT NOT NULL DEFAULT 0,
    `is_manually_edited`  TINYINT(1) NOT NULL DEFAULT 0,
    `inputs_hash`         VARCHAR(64) NULL,
    `generated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `edited_datetime`     DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfp_doc_section` (`rfp_id`, `section_key`),
    KEY `idx_rfp_doc_section_rfp_id` (`rfp_id`),
    CONSTRAINT `fk_rfp_doc_section_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_section_history` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `section_id`          INT NOT NULL,
    `version`             INT NOT NULL,
    `section_content`     LONGTEXT NULL,
    `is_manually_edited`  TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_section_history_section_id` (`section_id`),
    CONSTRAINT `fk_rfp_section_history_section` FOREIGN KEY (`section_id`) REFERENCES `rfp_output_sections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_invited_suppliers` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `supplier_id`       INT NOT NULL,
    `invited_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `demo_date`         DATE NULL,
    `notes`             LONGTEXT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfp_invited_suppliers` (`rfp_id`, `supplier_id`),
    CONSTRAINT `fk_rfp_invited_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_invited_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_scores` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `supplier_id`       INT NOT NULL,
    `analyst_id`        INT NOT NULL,
    `consolidated_id`   INT NOT NULL,
    `score`             INT NULL,
    `notes`             LONGTEXT NULL,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfp_scores` (`rfp_id`, `supplier_id`, `analyst_id`, `consolidated_id`),
    KEY `idx_rfp_scores_rfp_id` (`rfp_id`),
    CONSTRAINT `fk_rfp_scores_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_scores_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_scores_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_scores_consolidated` FOREIGN KEY (`consolidated_id`) REFERENCES `rfp_consolidated_requirements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rfp_processing_log` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `rfp_id`            INT NOT NULL,
    `document_id`       INT NULL,
    `section_id`        INT NULL,
    `action`            VARCHAR(100) NOT NULL,
    `status`            VARCHAR(50) NOT NULL,
    `details`           LONGTEXT NULL,
    `tokens_in`         INT NULL,
    `tokens_out`        INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rfp_log_rfp_id` (`rfp_id`),
    KEY `idx_rfp_log_action` (`action`),
    CONSTRAINT `fk_rfp_log_rfp` FOREIGN KEY (`rfp_id`) REFERENCES `rfps` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rfp_log_document` FOREIGN KEY (`document_id`) REFERENCES `rfp_documents` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_rfp_log_section` FOREIGN KEY (`section_id`) REFERENCES `rfp_output_sections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- LMS (Learning Management System)
-- ----------------------------------------------------------

-- A course is either an uploaded SCORM package ('scorm' — rendered by the
-- package itself inside an iframe) or authored here ('native' — lessons and
-- questions in the tables below, rendered by our own player). content_type is
-- the discriminator both player.php and the Courses tab branch on. Existing
-- rows default to 'scorm', which is what they are.
CREATE TABLE IF NOT EXISTS `lms_courses` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(255) NOT NULL,
    `description`           LONGTEXT NULL,
    `content_type`          VARCHAR(10) NOT NULL DEFAULT 'scorm',
    `pass_mark`             INT NULL,
    `scorm_version`         VARCHAR(20) NULL,
    `manifest_identifier`   VARCHAR(255) NULL,
    `launch_url`            VARCHAR(500) NULL,
    `original_filename`     VARCHAR(255) NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`         INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- A POLICY (content_type = 'policy', Policies-Design): the Knowledge article that IS the
    -- course, and the lowest article version whose acceptance still counts. A minor change
    -- leaves policy_version alone; "everyone must accept again" raises it to the new version.
    `policy_article_id`     INT NULL,
    `policy_version`        INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_lms_courses_policy_article` (`policy_article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Native course content (content_type = 'native') ----

-- An ordered lesson within a course. `body` is TinyMCE HTML, exactly as
-- knowledge_articles.body is — including inline base64 images, so a lesson is
-- entirely self-contained with nothing on disk to lose or leak.
CREATE TABLE IF NOT EXISTS `lms_lessons` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `course_id`             INT NOT NULL,
    `title`                 VARCHAR(255) NOT NULL,
    `body`                  LONGTEXT NULL,
    `display_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_lms_lessons_course` (`course_id`),
    CONSTRAINT `fk_lms_lessons_course` FOREIGN KEY (`course_id`) REFERENCES `lms_courses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A question asked at the end of a lesson. question_type is one of
-- 'single' (one right answer), 'multiple' (several) or 'truefalse'.
CREATE TABLE IF NOT EXISTS `lms_questions` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `lesson_id`             INT NOT NULL,
    `question_text`         TEXT NOT NULL,
    `question_type`         VARCHAR(20) NOT NULL DEFAULT 'single',
    `explanation`           TEXT NULL,
    `display_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_lms_questions_lesson` (`lesson_id`),
    CONSTRAINT `fk_lms_questions_lesson` FOREIGN KEY (`lesson_id`) REFERENCES `lms_lessons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One option of a question. `is_correct` is the answer key and is NEVER sent to
-- a learner — api/lms/course_content.php strips it (see the comment there).
CREATE TABLE IF NOT EXISTS `lms_answers` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `question_id`           INT NOT NULL,
    `answer_text`           VARCHAR(500) NOT NULL,
    `is_correct`            TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_lms_answers_question` (`question_id`),
    CONSTRAINT `fk_lms_answers_question` FOREIGN KEY (`question_id`) REFERENCES `lms_questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_learning_groups` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(100) NOT NULL,
    `description`           VARCHAR(500) NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`         INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_learning_group_members` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `group_id`              INT NOT NULL,
    `analyst_id`            INT NOT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lgm_group_analyst` (`group_id`, `analyst_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WHO a course is given to. Three kinds of target, and `group_id` is read
-- against whichever `target_type` names:
--
--   'learning_group'  lms_learning_groups   — ANALYSTS ONLY. The original, and
--                     still the default, so every row that existed before this
--                     column did keeps behaving exactly as it did.
--   'user_group'      knowledge_user_groups — the product's general grouping of
--                     people, holding analysts AND portal users together, managed
--                     on tickets/users.php. This is what lets training reach the
--                     self-service portal at all.
--   'all_users'       EVERY active portal user. `group_id` is 0 and means nothing.
--
-- 🔑 A DELIBERATELY NON-POLYMORPHIC-LOOKING COLUMN NAME. `group_id` would more
-- honestly be `target_id` now, but renaming it would rewrite every existing row's
-- meaning in a migration for a cosmetic gain — the same trade already refused for
-- knowledge_user_groups. The target_type beside it is what disambiguates.
CREATE TABLE IF NOT EXISTS `lms_course_assignments` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `course_id`             INT NOT NULL,
    `target_type`           VARCHAR(20) NOT NULL DEFAULT 'learning_group',
    `group_id`              INT NOT NULL,
    `deadline`              DATETIME NULL,
    `assigned_by_id`        INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- A RULE's text (Policies-Design stage 2): the department name for target_type
    -- 'department' (group_id then holds lmsDepartmentKey() of it). NULL for every other type.
    `target_value`          VARCHAR(150) NULL,
    -- People who are reached LATER (joined the group, moved into the department) get this many
    -- days from then, rather than a deadline that may already have passed. NULL = off: they
    -- get the assignment's deadline like everyone else (Policies-Design stage 2).
    `joiner_days`           INT NULL,
    PRIMARY KEY (`id`),
    -- ⚠️ target_type is IN the key. Without it, learning group 2 and user group 2
    -- collide on the same course and the second assignment is refused as a
    -- duplicate of something it has nothing to do with.
    UNIQUE KEY `uq_lca_course_target` (`course_id`, `target_type`, `group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One learner's standing on one course.
--
-- 🔑 THE LEARNER IS (learner_type, learner_id), NOT analyst_id. A course can now
-- be given to a self-service portal user, who is a `users` row and has no analyst
-- record at all — so the identity here has to say WHICH TABLE it means.
--   learner_type 'analyst' -> analysts.id
--   learner_type 'user'    -> users.id   (a self-service portal account)
--
-- ⚠️ `analyst_id` IS LEGACY AND IS NOT THE KEY ANY MORE. It is kept, in step with
-- learner_id for analyst rows and NULL for portal learners, only so that this
-- change is not a column DROP (which would make the release a MAJOR one — see
-- RELEASING.md). NOTHING SHOULD READ IT. It goes at the next major version.
--
-- 🔴 THE UNIQUE KEY HAD TO MOVE WITH IT. `analyst_id` going nullable is not
-- enough on its own: MySQL permits any number of NULLs in a unique index, so
-- under the old (analyst_id, course_id) key EVERY portal learner would be
-- unconstrained — the same person could accumulate a fresh progress row per
-- visit, each with its own bookmark, and their place in a course would appear to
-- reset at random.
CREATE TABLE IF NOT EXISTS `lms_progress` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `analyst_id`            INT NULL,
    `learner_type`          VARCHAR(10) NOT NULL DEFAULT 'analyst',
    `learner_id`            INT NOT NULL DEFAULT 0,
    `course_id`             INT NOT NULL,
    `status`                VARCHAR(20) NOT NULL DEFAULT 'not_started',
    `score_raw`             DECIMAL(10,2) NULL,
    `score_min`             DECIMAL(10,2) NULL,
    `score_max`             DECIMAL(10,2) NULL,
    `total_time`            VARCHAR(50) NULL,
    `bookmark`              VARCHAR(500) NULL,
    `suspend_data`          LONGTEXT NULL,
    `completion_datetime`   DATETIME NULL,
    `first_access`          DATETIME NULL,
    `last_access`           DATETIME NULL,
    `attempt_count`         INT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lp_learner_course` (`learner_type`, `learner_id`, `course_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ONE ROW PER REMINDER ACTUALLY SENT. This is the fire-once guarantee, not a log.
--
-- 🔴 THE UNIQUE KEY IS THE FEATURE. Reminders are found by asking "whose deadline
-- is N days away", which is true for the whole of that day and for every run
-- inside it. The send is an INSERT IGNORE against this key, so the second run
-- writes nothing and sends nothing. Without the key the INSERT IGNORE is
-- meaningless and a nightly reminder becomes an hourly one — the same shape as
-- workflow_scheduled_emissions, and the same reason.
--
-- `fingerprint` is what makes a CHANGED deadline a new reminder: it carries the
-- deadline date the reminder was about, so moving a course from the 9th to the
-- 20th legitimately reminds again, while re-running today does not. Mirrors the
-- SLA notification fingerprint.
--   kind 'before'  fingerprint '<due date>:<days before>'
--   kind 'overdue' fingerprint '<due date>:<n>'  (the nth chase)
CREATE TABLE IF NOT EXISTS `lms_reminders_sent` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `learner_type`   VARCHAR(10) NOT NULL,
    `learner_id`     INT NOT NULL,
    `course_id`      INT NOT NULL,
    `reminder_kind`  VARCHAR(10) NOT NULL,
    `fingerprint`    VARCHAR(100) NOT NULL,
    `sent_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lrs_once` (`learner_type`, `learner_id`, `course_id`, `reminder_kind`, `fingerprint`),
    KEY `idx_lrs_sent` (`sent_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who an assignment reached, and when (Policies-Design stage 2) - so somebody reached LATER
-- than the rest gets their own deadline, joiner_days from then (`deadline`; NULL for the
-- people it reached at first, who keep the assignment's). The first time an assignment is
-- looked at, everyone it reaches is recorded as there from the start, so an upgrade does not
-- turn every existing learner into a newcomer. Kept by lmsJoinersRecord().
CREATE TABLE IF NOT EXISTS `lms_assignment_reached` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `assignment_id`  INT NOT NULL,
    `learner_type`   VARCHAR(10) NOT NULL,
    `learner_id`     INT NOT NULL,
    `first_reached`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `deadline`       DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lar_once` (`assignment_id`, `learner_type`, `learner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every time someone accepts a policy (Policies-Design). APPEND-ONLY: never updated, never
-- deleted - accepting again after a new version adds a row, and the old one stays as the
-- record of what was accepted before. article_version is the version on screen when they
-- accepted; it counts while it is at least lms_courses.policy_version. No foreign keys on
-- purpose: the record must outlive the course, the article and the person.
CREATE TABLE IF NOT EXISTS `lms_policy_acceptances` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `course_id`         INT NOT NULL,
    `article_id`        INT NOT NULL,
    `article_version`   INT NOT NULL,
    `article_title`     VARCHAR(255) NULL,
    `learner_type`      VARCHAR(10) NOT NULL,
    `learner_id`        INT NOT NULL,
    `learner_name`      VARCHAR(255) NULL,
    `accepted_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ip_address`        VARCHAR(45) NULL,
    `user_agent`        VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_lpa_course_learner` (`course_id`, `learner_type`, `learner_id`),
    KEY `idx_lpa_accepted` (`accepted_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_cmi_data` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `progress_id`           INT NOT NULL,
    `element`               VARCHAR(255) NOT NULL,
    `value`                 LONGTEXT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lcd_progress_element` (`progress_id`, `element`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Competency tests (3.0.0): a question bank, tests built from it, and one
-- sitting per candidate with a frozen snapshot of what they were shown.
CREATE TABLE IF NOT EXISTS `lms_ct_questions` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `skill`                 VARCHAR(120) NOT NULL,
    `difficulty`            VARCHAR(20) NOT NULL,
    `format`                VARCHAR(20) NOT NULL,
    `question_text`         TEXT NOT NULL,
    `answers_json`          TEXT NOT NULL,
    `explanation`           TEXT NULL,
    `status`                VARCHAR(20) NOT NULL DEFAULT 'draft',
    `source`                VARCHAR(20) NOT NULL DEFAULT 'ai',
    `role_context`          VARCHAR(255) NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_lctq_skill` (`skill`, `difficulty`, `format`),
    KEY `ix_lctq_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_ct_tests` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(200) NOT NULL,
    `role_description`      TEXT NULL,
    `time_limit_minutes`    INT NULL,
    `pass_mark`             INT NULL,
    `is_archived`           TINYINT(1) NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_ct_test_skills` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `test_id`        INT NOT NULL,
    `skill`          VARCHAR(120) NOT NULL,
    `difficulty`     VARCHAR(20) NOT NULL,
    `format`         VARCHAR(20) NOT NULL,
    `question_count` INT NOT NULL DEFAULT 5,
    `sort_order`     INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_lcts_test` (`test_id`),
    CONSTRAINT `fk_lcts_test` FOREIGN KEY (`test_id`) REFERENCES `lms_ct_tests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_ct_test_questions` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `test_id`     INT NOT NULL,
    `question_id` INT NOT NULL,
    `sort_order`  INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lcttq_test_question` (`test_id`, `question_id`),
    KEY `ix_lcttq_question` (`question_id`),
    CONSTRAINT `fk_lcttq_test` FOREIGN KEY (`test_id`) REFERENCES `lms_ct_tests` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_lcttq_question` FOREIGN KEY (`question_id`) REFERENCES `lms_ct_questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lms_ct_sittings` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `test_id`               INT NULL,
    `candidate_name`        VARCHAR(200) NOT NULL,
    `candidate_email`       VARCHAR(255) NULL,
    `token_hash`            CHAR(64) NOT NULL,
    `snapshot_json`         LONGTEXT NOT NULL,
    `responses_json`        TEXT NULL,
    `time_limit_minutes`    INT NULL,
    `expires_datetime`      DATETIME NOT NULL,
    `started_datetime`      DATETIME NULL,
    `submitted_datetime`    DATETIME NULL,
    `finish_reason`         VARCHAR(20) NULL,
    `score_percent`         DECIMAL(5,1) NULL,
    `skills_json`           TEXT NULL,
    `notes`                 TEXT NULL,
    `is_cancelled`          TINYINT(1) NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lcs_token` (`token_hash`),
    KEY `ix_lcs_test` (`test_id`),
    CONSTRAINT `fk_lcs_test` FOREIGN KEY (`test_id`) REFERENCES `lms_ct_tests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Process Mapper
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `processes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `title`             VARCHAR(255) NOT NULL,
    `description`       TEXT NULL,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_steps` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `process_id`        INT NOT NULL,
    `type`              VARCHAR(50) NOT NULL DEFAULT 'process',
    `label`             VARCHAR(255) NOT NULL DEFAULT '',
    `description`       TEXT NULL,
    `url`               VARCHAR(500) NULL,
    `x`                 INT NOT NULL DEFAULT 0,
    `y`                 INT NOT NULL DEFAULT 0,
    `width`             INT NOT NULL DEFAULT 160,
    `height`            INT NOT NULL DEFAULT 80,
    `color`             VARCHAR(20) NULL DEFAULT '#0078d4',
    `color2`            VARCHAR(20) NULL,
    `lane_id`           INT NULL,
    `group_id`          INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_ps_process` (`process_id`),
    KEY `idx_ps_lane` (`lane_id`),
    KEY `idx_ps_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_connectors` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `process_id`        INT NOT NULL,
    `from_step_id`      INT NOT NULL,
    `to_step_id`        INT NOT NULL,
    `label`             VARCHAR(255) NULL DEFAULT '',
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `idx_pc_process` (`process_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_groups` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `process_id`        INT NOT NULL,
    `label`             VARCHAR(100) NULL DEFAULT '',
    `color`             VARCHAR(20) NULL DEFAULT '#e3f2fd',
    `color2`            VARCHAR(20) NULL,
    `x`                 INT NOT NULL DEFAULT 0,
    `y`                 INT NOT NULL DEFAULT 0,
    `width`             INT NOT NULL DEFAULT 240,
    `height`            INT NOT NULL DEFAULT 160,
    PRIMARY KEY (`id`),
    KEY `idx_pg_process` (`process_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_lanes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `process_id`        INT NOT NULL,
    `label`             VARCHAR(100) NULL DEFAULT '',
    `color`             VARCHAR(20) NULL DEFAULT '#f5f7fa',
    `color2`            VARCHAR(20) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `height`            INT NOT NULL DEFAULT 180,
    PRIMARY KEY (`id`),
    KEY `idx_pl_process` (`process_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_annotations` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `process_id`        INT NOT NULL,
    `text`              TEXT NULL,
    `x`                 INT NOT NULL DEFAULT 0,
    `y`                 INT NOT NULL DEFAULT 0,
    `width`             INT NOT NULL DEFAULT 180,
    `height`            INT NOT NULL DEFAULT 100,
    `color`             VARCHAR(20) NULL DEFAULT '#fff59d',
    `color2`            VARCHAR(20) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_pa_process` (`process_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_step_types` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100) NOT NULL,
    `slug`           VARCHAR(50) NOT NULL,
    `shape`          VARCHAR(30) NOT NULL DEFAULT 'rounded',
    `color`          VARCHAR(20) NOT NULL DEFAULT '#0078d4',
    `display_order`  INT NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `is_builtin`     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_process_step_types_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `process_step_types` (`name`, `slug`, `shape`, `color`, `display_order`, `is_active`, `is_builtin`) VALUES
    ('Process',  'process',  'rounded',  '#0078d4', 10, 1, 1),
    ('Decision', 'decision', 'diamond',  '#f59e0b', 20, 1, 1),
    ('Terminal', 'start',    'pill',     '#10b981', 30, 1, 1),
    ('Document', 'document', 'document', '#8764b8', 40, 1, 1);

-- ----------------------------------------------------------
-- Workflows
-- ----------------------------------------------------------

-- Trigger / condition / action engine, cross-module. Conditions and actions
-- are stored as JSON in TEXT columns rather than normalised tables so the
-- engine can evolve the shape of a rule (extra operators, new action kinds)
-- without a schema migration each time.
CREATE TABLE IF NOT EXISTS `workflows` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(255) NOT NULL,
    `description`       TEXT NULL,
    `trigger_event`     VARCHAR(100) NOT NULL,
    `conditions`        TEXT NULL,                    -- JSON array of {field, op, value}
    `actions`           TEXT NOT NULL,                -- JSON array of {type, args}
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `last_run_datetime` DATETIME NULL,
    `last_run_status`   VARCHAR(20) NULL,             -- 'success' | 'failed' | 'skipped' | 'aborted'
    `run_count`         INT NOT NULL DEFAULT 0,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- GH #209. NULL = SHARED: runs for every company's events (and every workflow
    -- from before companies). Set = runs only for that company's events, and its
    -- actions may only touch that company's records. CASCADE, never SET NULL: a
    -- deleted company's workflows must go with it, not become shared ones.
    `tenant_id`         INT NULL,
    -- Discussion #304: the order workflows on one trigger run in (Workflows -> Run order).
    -- 0 = not placed yet: runs after the placed ones, oldest first - today's order.
    `run_order`         INT NOT NULL DEFAULT 0,
    -- When this one runs (its conditions match), the workflows after it for that event do not.
    `stop_after`        TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_workflows_trigger` (`trigger_event`),
    KEY `idx_workflows_active` (`is_active`),
    KEY `idx_workflows_tenant` (`tenant_id`),
    CONSTRAINT `fk_workflows_created_by` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_workflows_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Execution rows deliberately SURVIVE workflow deletion (they're the audit
-- trail): workflow_id is nullable with ON DELETE SET NULL, and workflow_name
-- snapshots the name at run time so orphaned runs stay attributable.
CREATE TABLE IF NOT EXISTS `workflow_executions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `workflow_id`       INT NULL,
    `workflow_name`     VARCHAR(255) NULL,            -- snapshot at run time; survives workflow deletion
    `trigger_event`     VARCHAR(100) NOT NULL,
    `trigger_payload`   TEXT NULL,                    -- JSON snapshot of the event payload
    `status`            VARCHAR(20) NOT NULL,         -- 'running' | 'success' | 'failed' | 'skipped' | 'aborted'
    `is_dry_run`        TINYINT(1) NOT NULL DEFAULT 0, -- 1 = actions were described, not executed
    `started_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime` DATETIME NULL,
    `step_log`          TEXT NULL,                    -- JSON array of per-step results
    `error_message`     TEXT NULL,
    -- GH #209. The company the EVENT belonged to (the ticket's, the task's...), so
    -- the run log - which holds the payload - is shown only to people who can see
    -- that company. NULL = no company known (a settings event, or a run from
    -- before this column): shown only to people who can see every company.
    `tenant_id`         INT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_we_workflow` (`workflow_id`),
    KEY `idx_we_started` (`started_datetime`),
    KEY `idx_we_tenant` (`tenant_id`),
    CONSTRAINT `fk_we_workflow` FOREIGN KEY (`workflow_id`) REFERENCES `workflows` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_we_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbound webhook delivery queue. The `send_webhook` workflow action enqueues
-- a row (status 'pending'); the cron worker (cron/webhook_deliveries.php)
-- delivers it asynchronously with retries + exponential backoff, so a slow or
-- dead endpoint never blocks the host request. The signing secret is NOT
-- stored — the signature header is computed at enqueue time and kept in
-- request_headers, so retries reuse it without persisting the secret.
-- Time-based workflow triggers: the fire-once ledger.
--
-- Every other trigger hangs off a write path (someone saved a ticket), so there
-- is a moment to dispatch from. "The SLA is about to breach" is not an event —
-- nothing happened, TIME PASSED — so a cron has to go looking. And the condition
-- it finds STAYS TRUE: a breached SLA is still breached on the next run. Without
-- this ledger the escalation would re-fire every few minutes, forever.
--
-- `fingerprint` is the state the emission was recorded against (an SLA target,
-- a contract end date). If that changes — priority changed, contract renewed —
-- the fingerprint changes, and the new deadline is allowed to fire again. Without
-- it, "fire once" would silently mean "fire once ever, even if the thing you were
-- watching changed underneath you".
--
-- The UNIQUE key is what makes it atomic: INSERT IGNORE, and only the insert that
-- actually created a row dispatches. Two overlapping cron runs cannot double-fire.
CREATE TABLE IF NOT EXISTS `workflow_scheduled_emissions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `trigger_event`     VARCHAR(100) NOT NULL,   -- e.g. 'sla.breached'
    `entity_key`        VARCHAR(120) NOT NULL,   -- WHAT: 'ticket:183:response'
    `fingerprint`       VARCHAR(64)  NOT NULL,   -- the STATE it fired against
    `emitted_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_wse_once` (`trigger_event`, `entity_key`, `fingerprint`),
    KEY `idx_wse_emitted` (`emitted_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Webhook message formats. A chat "preset" is just a JSON body template with a
-- {{message}} slot — Slack is {"text": "{{message}}"}, Discord is
-- {"content": "{{message}}"} — so they live as DATA rather than a PHP switch,
-- and an admin can add Google Chat / Mattermost / Rocket.Chat with no code change.
-- Built-ins are seeded and LOCKED (is_builtin = 1); users add their own.
-- NB `custom` and `full` are NOT rows here: they aren't message-wrapping formats,
-- they're structurally different, and they stay in the engine.
CREATE TABLE IF NOT EXISTS `webhook_message_formats` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `format_key`     VARCHAR(40) NOT NULL,           -- stored in the workflow's action args
    `label`          VARCHAR(100) NOT NULL,          -- shown in the Format dropdown
    `body_template`  TEXT NOT NULL,                  -- JSON, with {{message}} (and any payload vars)
    `url_pattern`    VARCHAR(255) NULL,              -- regex fragment; warns on a mismatched webhook URL
    `markdown_hint`  VARCHAR(255) NULL,              -- e.g. Discord's **bold** vs Slack's *bold*
    `is_builtin`     TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = shipped, not editable/deletable
    `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`  INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_wmf_key` (`format_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `webhook_message_formats` (`format_key`, `label`, `body_template`, `url_pattern`, `markdown_hint`, `is_builtin`, `display_order`) VALUES
    ('slack',   'Slack',            '{"text": "{{message}}"}',    'hooks\\.slack\\.com',                                        'Slack mrkdwn: *bold*, _italic_, `code`. Links are <https://example.com|like this>.', 1, 10),
    ('teams',   'Microsoft Teams',  '{"@type": "MessageCard", "@context": "https://schema.org/extensions", "summary": "{{message}}", "text": "{{message}}"}', 'webhook\\.office\\.com|office\\.com/webhookb2|logic\\.azure\\.com', 'Teams MessageCard: **bold**, *italic*, [link](https://example.com).', 1, 20),
    ('discord', 'Discord',          '{"content": "{{message}}"}', 'discord(app)?\\.com/api/webhooks',                           'Discord markdown: **bold** (two asterisks — a single *asterisk* is italic). Emoji shortcodes like :rotating_light: work.', 1, 30),
    ('teams_workflows', 'Microsoft Teams (Workflows card)', '{"type": "message", "attachments": [{"contentType": "application/vnd.microsoft.card.adaptive", "contentUrl": null, "content": {"$schema": "http://adaptivecards.io/schemas/adaptive-card.json", "type": "AdaptiveCard", "version": "1.4", "msteams": {"width": "Full"}, "body": [{"type": "TextBlock", "text": "{{message}}", "wrap": true}], "actions": [{"type": "Action.OpenUrl", "title": "Open in FreeITSM", "url": "{{link}}"}]}}]}', 'logic\\.azure\\.com|powerplatform\\.com|powerautomate\\.com', 'Teams card: **bold**, *italic*, [link](https://example.com), - a list item; a blank line starts a new paragraph.', 1, 40);

CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `workflow_id`        INT NULL,                       -- source workflow (SET NULL if deleted)
    `execution_id`       INT NULL,                       -- the workflow_executions row that enqueued it
    `preset`             VARCHAR(20) NULL,               -- 'custom' | 'slack' | 'teams' | 'discord'
    -- 2000, not 1000: the URL is ENCRYPTED at rest (AES-256-GCM, ENC: prefix),
    -- which inflates it by ~1/3 + 28 bytes. A max-length 1000-char URL becomes
    -- ~1377 chars — at VARCHAR(1000) MySQL would silently truncate it, and a
    -- truncated ciphertext can never be decrypted again.
    `url`                VARCHAR(2000) NOT NULL,
    `method`             VARCHAR(10) NOT NULL DEFAULT 'POST',
    `request_headers`    TEXT NULL,                      -- JSON array of header lines (Content-Type + optional signature; NO secret)
    `request_body`       MEDIUMTEXT NULL,                -- the rendered JSON payload; purged per the payload-retention setting
    `payload_purged`     TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = body scrubbed by retention (so "empty" != "never had one"); blocks Replay
    `status`             VARCHAR(20) NOT NULL DEFAULT 'pending', -- pending | delivering | delivered | failed | dead
    `attempts`           INT NOT NULL DEFAULT 0,
    `max_attempts`       INT NOT NULL DEFAULT 6,
    `next_attempt_at`    DATETIME NULL,                  -- earliest time to (re)try; NULL = asap
    `last_status_code`   INT NULL,
    `last_error`         VARCHAR(500) NULL,
    `response_snippet`   MEDIUMTEXT NULL,                 -- full response body from the endpoint, for the delivery log
    `created_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `delivered_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_wd_due` (`status`, `next_attempt_at`),
    KEY `idx_wd_workflow` (`workflow_id`),
    KEY `idx_wd_created` (`created_datetime`),
    CONSTRAINT `fk_wd_workflow` FOREIGN KEY (`workflow_id`) REFERENCES `workflows` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- System
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `system_logs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `log_type`          VARCHAR(50) NOT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `analyst_id`        INT NULL,
    `details`           LONGTEXT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key`       VARCHAR(100) NOT NULL,
    `setting_value`     LONGTEXT NULL,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('tasks_calendar_span_mode', 'deadline');

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('ticket_checklist_closure_mode', 'per_template'),
    ('ticket_checklist_empty_closure_mode', 'off');

-- SSO global switches: master kill switch (off until a provider is configured)
-- and the local-login break-glass toggle (on by default).
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('sso_enabled', '0'),
    ('local_login_enabled', '1');

-- Install-wide date and time format (GH #105). Set in System > Date and time
-- formats; an analyst can override it for themselves in Preferences. These are
-- the values the app rendered BEFORE the setting existed, so seeding them means
-- an upgrade changes nothing on screen. Values are KEYS from DateFmt, never
-- pattern strings - see includes/timezone.php.
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('date_format', 'd_mon_y'),
    ('time_format', '24h');

-- Asset reconciliation: default list of generic/placeholder serial numbers to ignore
-- intune_sync_hostnames is ON for a new install (there is nothing to rename yet)
-- and OFF on an upgrade (db_verify seeds '0'), so an upgrade renames nothing.
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('intune_company_id', NULL),
    ('intune_sync_hostnames', '1'),
    -- OFF everywhere: assigning assets to people is the administrator's to switch on.
    ('intune_assign_primary_user', '0'),
    -- GH #335: moving an asset when its device's primary user changes - OFF everywhere too.
    ('intune_follow_primary_user', '0'),
    -- GH #336: which asset type each kind of Intune device gets - nothing until somebody maps it.
    ('intune_type_map', ''),
    -- PR #166: a new install asks chat customers in their chat (an upgrade gets '0').
    ('csat_in_channel', '1'),
    ('asset_reconciliation_ignored_serials', 'TO BE FILLED BY O.E.M.\nDEFAULT STRING\nNONE\nSYSTEM SERIAL NUMBER\nNOT SPECIFIED\n123456789');

-- Asset tag auto-generation (PR #164). Off, so a new install behaves as before
-- until somebody switches it on. The format uses ticket numbering's tokens.
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
    ('asset_tag_autogen_enabled', '0'),
    ('asset_tag_format', 'AST-{#####}'),
    ('asset_tag_start', '1'),
    ('asset_tag_scope', 'per_company');

CREATE TABLE IF NOT EXISTS `trusted_devices` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `analyst_id`         INT NOT NULL,
    `device_token_hash`  VARCHAR(255) NOT NULL,
    `user_agent`         VARCHAR(500) NULL,
    `ip_address`         VARCHAR(45) NULL,
    `created_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Keep me signed in" (GH #443, includes/keep_signed_in.php): one row per browser.
-- selector is looked up; only a SHA-256 of the validator is kept. previous_hash is the
-- validator before the last rotation, accepted for two minutes so requests that race
-- the rotation are not taken for a stolen cookie.
CREATE TABLE IF NOT EXISTS `analyst_login_tokens` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `analyst_id`         INT NOT NULL,
    `selector`           CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `validator_hash`     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `previous_hash`      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `rotated_datetime`   DATETIME NULL,
    `user_agent`         VARCHAR(500) NULL,
    `ip_address`         VARCHAR(45) NULL,
    `created_datetime`   DATETIME NOT NULL,
    `last_used_datetime` DATETIME NULL,
    `expires_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_analyst_login_tokens_selector` (`selector`),
    KEY `idx_analyst_login_tokens_analyst` (`analyst_id`, `expires_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Signed-in devices (GH #443, includes/analyst_sessions.php): one row per signed-in
-- session. revoked_datetime = signed out from another device (or by Sign out); the
-- session ends on its next request. kept_token_id = its Keep me signed in token.
CREATE TABLE IF NOT EXISTS `analyst_sessions` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `analyst_id`         INT NOT NULL,
    `ip_address`         VARCHAR(45) NULL,
    `user_agent`         VARCHAR(500) NULL,
    `signed_in_how`      VARCHAR(16) NOT NULL DEFAULT 'sign_in',   -- sign_in | sso | kept
    `kept_token_id`      INT NULL,
    `signed_in_datetime` DATETIME NOT NULL,
    `last_seen_datetime` DATETIME NOT NULL,
    `revoked_datetime`   DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_analyst_sessions_analyst` (`analyst_id`, `last_seen_datetime`),
    KEY `idx_analyst_sessions_token` (`kept_token_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `analyst_id`        INT NOT NULL,
    `token_hash`        VARCHAR(255) NOT NULL,
    `expires_datetime`  DATETIME NOT NULL,
    `used`              TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_prt_token` (`token_hash`),
    KEY `idx_prt_analyst` (`analyst_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rate guard (5.12.0, includes/rate_guard.php): attempts counted per (scope, subject) -
-- the analyst sign-in's IP ban is scope 'login'; portal registration and password
-- resets have their own. blocked_until = refused until then.
CREATE TABLE IF NOT EXISTS `rate_guard` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `scope`             VARCHAR(40) NOT NULL,
    `subject`           VARCHAR(191) NOT NULL,
    `attempt_count`     INT NOT NULL DEFAULT 0,
    `block_count`       INT NOT NULL DEFAULT 0,
    `blocked_until`     DATETIME NULL,
    `last_attempt`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rate_guard_scope_subject` (`scope`, `subject`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Portal registrations (5.12.0, includes/portal_registration.php): every portal sign-up,
-- and every password set on an account with no company, that was let in, held for an
-- administrator or refused. outcome: approved | pending | refused | throttled.
-- decision/decided_by/decided_at: an administrator's Approve or Decline on a pending one.
CREATE TABLE IF NOT EXISTS `portal_registration_attempts` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `email`             VARCHAR(255) NOT NULL,
    `display_name`      VARCHAR(255) NULL,
    `domain`            VARCHAR(255) NULL,
    `ip_address`        VARCHAR(45) NULL,
    `user_agent`        VARCHAR(255) NULL,
    `route`             VARCHAR(16) NOT NULL DEFAULT 'register',   -- register | reset
    `outcome`           VARCHAR(16) NOT NULL,
    `reason`            VARCHAR(32) NULL,
    `user_id`           INT NULL,
    `decision`          VARCHAR(16) NULL,   -- approved | declined
    `decided_by`        INT NULL,
    `decided_at`        DATETIME NULL,
    `created_at`        DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_portal_reg_created` (`created_at`),
    KEY `idx_portal_reg_user` (`user_id`),
    KEY `idx_portal_reg_decided_by` (`decided_by`),
    CONSTRAINT `fk_portal_reg_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Retired in 5.12.0: the sign-in's IP ban is rate_guard scope 'login'. Kept only so
-- Database Verification can carry a running ban across, once.
CREATE TABLE IF NOT EXISTS `ip_login_bans` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `ip_address`        VARCHAR(45) NOT NULL,
    `attempt_count`     INT NOT NULL DEFAULT 0,
    `ban_count`         INT NOT NULL DEFAULT 0,
    `banned_until`      DATETIME NULL,
    `last_attempt`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ip_bans_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Service Status
-- ----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `status_services` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_incident_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `is_resolved`       TINYINT(1) NOT NULL DEFAULT 0,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_service_incident_statuses_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `service_incident_statuses` (`name`, `is_resolved`, `colour`, `is_default`, `display_order`) VALUES
    ('Investigating', 0, '#dc2626', 1, 10),
    ('Identified',    0, '#f59e0b', 0, 20),
    ('Monitoring',    0, '#0891b2', 0, 30),
    ('3rd Party',     0, '#9333ea', 0, 40),
    ('Resolved',      1, '#16a34a', 0, 50);

-- Service impact levels: severity_order drives "worst current impact" ordering
-- (replaces the hardcoded CASE statement that used to live in get_dashboard.php).
-- 1 = worst, 5 = best — matches the existing CASE convention.
CREATE TABLE IF NOT EXISTS `service_impact_levels` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(50) NOT NULL,
    `colour`            VARCHAR(20) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `severity_order`    INT NOT NULL DEFAULT 99,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    -- Does time at this level count against uptime? A property OF the level
    -- rather than a separate "downtime rules" screen, so a custom level added
    -- later is asked the question when it is created instead of silently
    -- defaulting to whatever a second list happened to say. Planned maintenance
    -- is excluded by convention — counting it makes a well-run service look
    -- worse than a neglected one.
    `counts_as_downtime` TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_service_impact_levels_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `service_impact_levels` (`name`, `colour`, `is_default`, `severity_order`, `display_order`, `counts_as_downtime`) VALUES
    ('Major Outage',   '#dc2626', 0, 1, 10, 1),
    ('Partial Outage', '#f59e0b', 0, 2, 20, 1),
    ('Degraded',       '#eab308', 0, 3, 30, 1),
    ('Maintenance',    '#0891b2', 0, 4, 40, 0),
    ('Operational',    '#16a34a', 1, 5, 50, 0),
    ('No Disruption',  '#9ca3af', 0, 6, 60, 0);

CREATE TABLE IF NOT EXISTS `status_incidents` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `title`                 VARCHAR(255) NOT NULL,
    `status_id`             INT NULL,
    `comment`               LONGTEXT NULL,
    `created_by_id`         INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_datetime`     DATETIME NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_status_incidents_status_id` (`status_id`),
    CONSTRAINT `fk_status_incidents_status` FOREIGN KEY (`status_id`) REFERENCES `service_incident_statuses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_incident_services` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `incident_id`       INT NOT NULL,
    `service_id`        INT NOT NULL,
    `impact_level_id`   INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_sis_impact_level_id` (`impact_level_id`),
    CONSTRAINT `fk_sis_impact_level` FOREIGN KEY (`impact_level_id`) REFERENCES `service_impact_levels` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Incident update log (discussion #59, phase 2)
--
-- status_incident_services holds only the CURRENT impact per service: saving an
-- incident deletes and re-inserts those rows, so downgrading a service from
-- Major Outage to Degraded overwrote the earlier value and the history reported
-- the whole incident at whatever it ended on. That is what this fixes.
--
-- ⚠️ EACH UPDATE IS A FULL SNAPSHOT, not a diff. Every save writes one row here
-- plus one _update_services row per affected service, describing the state at
-- that moment. Carrying values forward from a diff would mean the reader has to
-- reconstruct state, and a single missing row would silently shift a service's
-- whole timeline. A snapshot costs a few more rows and cannot drift.
--
-- A service being restored is recorded either by moving it to a level that does
-- not count as downtime, or by dropping it from the snapshot entirely. Both end
-- its interval at that update, which is why the reader does not need a special
-- "resolved" marker per service.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_incident_updates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `incident_id`       INT NOT NULL,
    `status_id`         INT NULL,
    `comment`           LONGTEXT NULL,
    -- Internal by default (#99). An update written before this column
    -- existed becomes internal, so an upgrade can never retroactively
    -- publish troubleshooting notes to the self-service portal.
    `is_internal` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- Every read walks an incident's updates in time order, so both are indexed.
    KEY `ix_siu_incident_id` (`incident_id`),
    KEY `ix_siu_created` (`created_datetime`),
    CONSTRAINT `fk_siu_incident` FOREIGN KEY (`incident_id`) REFERENCES `status_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_incident_update_services` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `update_id`         INT NOT NULL,
    `service_id`        INT NOT NULL,
    `impact_level_id`   INT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_sius_update_id` (`update_id`),
    KEY `ix_sius_service_id` (`service_id`),
    CONSTRAINT `fk_sius_update` FOREIGN KEY (`update_id`) REFERENCES `status_incident_updates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Planned maintenance (3.2.0) - includes/service_status_planned.php
--
-- 🔑 NOT a status_incidents row until it starts. Fifteen readers (the board,
-- the portal, Watchtower, uptime, Report Packs, the REST API, Warbot) decide
-- "open" from the incident's status, and none of them knows a start time; a
-- future incident would show the service under maintenance days early and
-- count from the wrong moment. So the plan waits here, shown as Upcoming, and
-- at planned_start becomes an ordinary incident (backdated to planned_start)
-- through ServiceStatusService - workflows fire as for any incident - and at
-- planned_end is resolved (backdated to planned_end). state: scheduled |
-- started | finished | cancelled. planned_end NULL = resolved by hand.
-- project_id: the project that announced it (Projects -> Connections).
-- change_id: the change that announced it (a change's Service Status section).
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `status_planned` (
    `id`                      INT NOT NULL AUTO_INCREMENT,
    `title`                   VARCHAR(255) NOT NULL,
    `comment`                 TEXT NULL,
    `planned_start_datetime`  DATETIME NOT NULL,   -- UTC
    `planned_end_datetime`    DATETIME NULL,       -- UTC
    `state`                   VARCHAR(12) NOT NULL DEFAULT 'scheduled',
    `incident_id`             INT NULL,
    `project_id`              INT NULL,
    `change_id`               INT NULL,
    `created_by_id`           INT NULL,
    `created_datetime`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`                 TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_sp_state_start` (`state`, `planned_start_datetime`),
    KEY `ix_sp_project` (`project_id`),
    KEY `ix_sp_change` (`change_id`),
    CONSTRAINT `fk_sp_incident` FOREIGN KEY (`incident_id`) REFERENCES `status_incidents` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_sp_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_sp_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `status_planned_services` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `planned_id`        INT NOT NULL,
    `service_id`        INT NOT NULL,
    `impact_level_id`   INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_sps_planned` (`planned_id`),
    CONSTRAINT `fk_sps_planned` FOREIGN KEY (`planned_id`) REFERENCES `status_planned` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- CMDB (Configuration Management Database)
-- See docs/cmdb.md for the full design rationale.
-- ----------------------------------------------------------

-- Curated icon library. The icon_key references SVG path data held in PHP
-- (cmdb/includes/icons.php once the picker UX lands); the DB only stores
-- which icon a class has chosen, not the SVG itself. Keeping it as a lookup
-- (rather than a free-text VARCHAR on cmdb_classes) means adding/renaming
-- icons later doesn't require touching every class row.
CREATE TABLE IF NOT EXISTS `cmdb_icons` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `icon_key`          VARCHAR(50) NOT NULL,
    `label`             VARCHAR(100) NOT NULL,
    `display_order`     INT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_icons_key` (`icon_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_classes` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `class_key`         VARCHAR(100) NOT NULL,
    `name`              VARCHAR(150) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `icon_id`           INT NULL,
    `display_order`     INT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_classes_key` (`class_key`),
    KEY `ix_cmdb_classes_icon_id` (`icon_id`),
    CONSTRAINT `fk_cmdb_classes_icon` FOREIGN KEY (`icon_id`) REFERENCES `cmdb_icons` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_class_properties` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `class_id`          INT NOT NULL,
    `property_key`      VARCHAR(100) NOT NULL,
    `label`             VARCHAR(150) NOT NULL,
    `property_type`     VARCHAR(20) NOT NULL,
    -- text | number | date | boolean | dropdown | object_ref
    `target_class_id`   INT NULL,
    -- only used when property_type = 'object_ref'
    `is_required`       TINYINT(1) NULL DEFAULT 0,
    -- object_ref only: a dependency recorded as a field rather than a
    -- relationship (e.g. a Database whose "Host Server" points at a Server).
    -- 1 = if the referenced object fails, the object holding this field is
    -- affected. Ignored for every other property type.
    `spreads_impact`    TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NULL DEFAULT 0,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_class_property_key` (`class_id`, `property_key`),
    CONSTRAINT `fk_cmdb_cp_class` FOREIGN KEY (`class_id`) REFERENCES `cmdb_classes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cmdb_cp_target_class` FOREIGN KEY (`target_class_id`) REFERENCES `cmdb_classes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_class_property_options` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `property_id`       INT NOT NULL,
    `option_value`      VARCHAR(255) NOT NULL,
    `colour`            VARCHAR(7) NULL,
    -- hex colour like "#22c55e", optional. Drives the coloured pill on the
    -- object detail page when set; plain text fallback otherwise.
    `display_order`     INT NULL DEFAULT 0,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_cmdb_cpo_property_id` (`property_id`),
    CONSTRAINT `fk_cmdb_cpo_property` FOREIGN KEY (`property_id`) REFERENCES `cmdb_class_properties` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_objects` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `class_id`          INT NOT NULL,
    `name`              VARCHAR(255) NOT NULL,
    `parent_id`         INT NULL,
    `is_planned`        TINYINT(1) NOT NULL DEFAULT 0,
    `retired_datetime`  DATETIME NULL,                    -- GH #510: when it left service; NULL = planned or in service (is_planned says which)
    `ai_summary`        LONGTEXT NULL,
    `ai_summary_generated_at` DATETIME NULL,
    -- Multi-tenancy: SCOPED DATA. The company this configuration item belongs
    -- to; NULL = the Default company (which is every CI on a single-company
    -- install, and every pre-existing CI on upgrade). A CI belongs to exactly
    -- one company — there are no shared CIs — so parent/child, relationships and
    -- object_ref properties must all stay within one company; that invariant is
    -- enforced in CmdbService, not by the schema.
    -- Only cmdb_objects carries this: classes, properties, relationship types
    -- and icons are install-wide admin config, and the child tables
    -- (cmdb_object_properties, cmdb_object_relationships, ticket_cmdb_objects)
    -- inherit their company from the object they hang off.
    `tenant_id`         INT NULL,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_cmdb_objects_class_id` (`class_id`),
    KEY `ix_cmdb_objects_parent_id` (`parent_id`),
    KEY `ix_cmdb_objects_name` (`name`),
    KEY `ix_cmdb_objects_is_planned` (`is_planned`),
    KEY `ix_cmdb_objects_tenant_id` (`tenant_id`),
    CONSTRAINT `fk_cmdb_objects_class` FOREIGN KEY (`class_id`) REFERENCES `cmdb_classes` (`id`),
    CONSTRAINT `fk_cmdb_objects_parent` FOREIGN KEY (`parent_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    -- SET NULL, never CASCADE: deleting a company must not destroy its CI
    -- records — they revert to Default so the estate history survives. Mirrors
    -- fk_assets_tenant.
    CONSTRAINT `fk_cmdb_objects_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_object_properties` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `object_id`         INT NOT NULL,
    `property_id`       INT NOT NULL,
    `value_text`        TEXT NULL,
    `value_number`      DECIMAL(20,4) NULL,
    `value_date`        DATETIME NULL,
    `value_boolean`     TINYINT(1) NULL,
    `value_object_id`   INT NULL,
    -- GH #312: a person, analyst, team, location, company, supplier or contract,
    -- for the record-reference property types. Which table it names is the
    -- property's type; there is no FK (one column, seven tables), and a removed
    -- record leaves the id here so the CI can say "(removed)". NEVER put these in
    -- value_object_id - everything reading that column assumes it is a CI.
    `value_ref_id`      INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_op_obj_prop` (`object_id`, `property_id`),
    KEY `ix_cmdb_op_value_object_id` (`value_object_id`),
    KEY `ix_cmdb_op_value_ref_id` (`value_ref_id`),
    CONSTRAINT `fk_cmdb_op_object` FOREIGN KEY (`object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cmdb_op_property` FOREIGN KEY (`property_id`) REFERENCES `cmdb_class_properties` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cmdb_op_value_object` FOREIGN KEY (`value_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_relationship_types` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `verb`              VARCHAR(100) NOT NULL,
    `inverse_verb`      VARCHAR(100) NOT NULL,
    `description`       VARCHAR(500) NULL,
    -- Whether a failure travels along this relationship, and which way.
    --   'none'    = it does not spread impact (e.g. "is located in")
    --   'to_from' = if the TO object fails, the FROM object is affected
    --               ("A depends on B": B breaks, so A is affected)
    --   'from_to' = if the FROM object fails, the TO object is affected
    --               ("A hosts B": A breaks, so B is affected)
    -- Defaults to 'none' so an upgraded install reports nothing until someone
    -- deliberately says a relationship carries impact.
    `impact_direction`  VARCHAR(10) NOT NULL DEFAULT 'none',
    -- GH #199 Part C: what a failure travelling along this relationship MEANS.
    --   'none'       = an ordinary dependency: the object it reaches is affected
    --   'membership' = membership of a redundant group ("is a member of" a cluster):
    --                  losing some members reduces the group's redundancy; losing all
    --                  of them affects it
    --   'placement'  = placement with failover ("runs on", for a highly available
    --                  role ONLY): the object may be interrupted while its host's group
    --                  has another member, and is affected when it has none
    -- One column, so a type can never be both. 'none' everywhere means today's results.
    `redundancy`        VARCHAR(20) NOT NULL DEFAULT 'none',
    `display_order`     INT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NULL DEFAULT 1,
    `created_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_rel_type_verb` (`verb`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #508: a change history for each CI. field_kind: created | deleted | name |
-- parent | planned | property | relationship. A relationship is stored once, on its
-- "from" CI (ref_object_id = the "to" CI), and read from both ends. source: app |
-- api | discovery | assistant | workflow. No foreign key to cmdb_objects: the rows of
-- a deleted CI stay, with one 'deleted' row naming its class and descendants.
CREATE TABLE IF NOT EXISTS `cmdb_object_history` (
    `id`               BIGINT NOT NULL AUTO_INCREMENT,
    `object_id`        INT NOT NULL,
    `field_kind`       VARCHAR(16) NOT NULL,
    `field_key`        VARCHAR(100) NULL,
    `old_value`        TEXT NULL,
    `new_value`        TEXT NULL,
    `value_ref_kind`   VARCHAR(30) NULL,
    `ref_object_id`    INT NULL,
    `analyst_id`       INT NULL,
    `actor_kind`       VARCHAR(16) NULL,
    `actor_name`       VARCHAR(255) NULL,
    `source`           VARCHAR(16) NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cmdb_object_history_object` (`object_id`, `created_datetime`),
    KEY `idx_cmdb_object_history_ref` (`ref_object_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_object_relationships` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `from_object_id`        INT NOT NULL,
    `to_object_id`          INT NOT NULL,
    `relationship_type_id`  INT NOT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cmdb_or_triple` (`from_object_id`, `to_object_id`, `relationship_type_id`),
    KEY `ix_cmdb_or_to_object_id` (`to_object_id`),
    CONSTRAINT `fk_cmdb_or_from` FOREIGN KEY (`from_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cmdb_or_to`   FOREIGN KEY (`to_object_id`)   REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cmdb_or_type` FOREIGN KEY (`relationship_type_id`) REFERENCES `cmdb_relationship_types` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Join table linking tickets to CMDB objects (M:N).
-- Drives the "Affected CMDB Objects" section on the ticket reading pane and
-- the "Activity" panel on the CMDB object detail page.
CREATE TABLE IF NOT EXISTS `ticket_cmdb_objects` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `ticket_id`           INT NOT NULL,
    `cmdb_object_id`      INT NOT NULL,
    `created_datetime`    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `created_by_analyst_id` INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_cmdb_obj` (`ticket_id`, `cmdb_object_id`),
    KEY `ix_tco_cmdb_object_id` (`cmdb_object_id`),
    CONSTRAINT `fk_tco_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tco_cmdb_object` FOREIGN KEY (`cmdb_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tco_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CMDB 5.3.0 (GH #313): the CMDB assistant - includes/cmdb/assistant.php.
-- A PRIVATE conversation per analyst per company (cmdb_ai_threads, like the Projects
-- assistant's), and what it LEARNS about the company (cmdb_ai_facts), shared by
-- everyone who works in that company. tenant_id is always the real company id -
-- never NULL for the Default company. `summary` is the conversation's long-term
-- memory (older turns folded in, includes/ai_conversation.php).
-- TRAP: code never relies on these foreign keys - installs built by Database
-- Verification have none, so clean-up deletes by id.
CREATE TABLE IF NOT EXISTS `cmdb_ai_threads` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NOT NULL,                               -- the company the conversation is about
    `analyst_id`        INT NOT NULL,                               -- whose conversation (always private)
    `summary`           MEDIUMTEXT NULL,                            -- what earlier turns established
    `summary_upto_id`   INT NULL,                                   -- the last message folded into it
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cait_owner` (`tenant_id`, `analyst_id`),
    KEY `ix_cait_analyst` (`analyst_id`),
    CONSTRAINT `fk_cait_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cait_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmdb_ai_messages` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `thread_id`         INT NOT NULL,
    `role`              VARCHAR(10) NOT NULL,                       -- user | assistant
    `kind`              VARCHAR(10) NOT NULL DEFAULT 'chat',        -- chat | open (a greeting) | resume (since we last spoke)
    `content`           MEDIUMTEXT NULL,
    `proposals`         MEDIUMTEXT NULL,                            -- JSON: what it proposed, each with status pending | applied | dismissed | failed
    `looked_at`         TEXT NULL,                                  -- JSON: the read tools it used
    `learned`           TEXT NULL,                                  -- JSON: the cmdb_ai_facts ids it noted this turn (the Noted chips)
    `analyst_id`        INT NULL,                                   -- whose conversation (the thread's analyst), so leaving removes it on installs without FKs
    `model`             VARCHAR(120) NULL,
    `tokens_in`         INT NULL,
    `tokens_out`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_caim_thread` (`thread_id`, `id`),
    CONSTRAINT `fk_caim_thread` FOREIGN KEY (`thread_id`) REFERENCES `cmdb_ai_threads` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_caim_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One thing the assistant knows about a company, one row per (company, topic, subject):
-- remembering the same subject again replaces the statement. topic is one of
-- organisation, service, application, hosting, network, devices, dependency,
-- ownership, tracking, exclude, convention.
CREATE TABLE IF NOT EXISTS `cmdb_ai_facts` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NOT NULL,
    `topic`                 VARCHAR(20) NOT NULL,
    `subject`               VARCHAR(200) NOT NULL,
    `statement`             VARCHAR(1000) NOT NULL,
    `source`                VARCHAR(10) NOT NULL DEFAULT 'assistant',   -- assistant (noted in conversation) | user (edited on the Learned view)
    `source_message_id`     INT NULL,                                   -- the cmdb_ai_messages turn that noted it (no FK: the conversation can be cleared)
    `created_by_analyst_id` INT NULL,
    `updated_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_caif_subject` (`tenant_id`, `topic`, `subject`),
    KEY `ix_caif_topic` (`tenant_id`, `topic`),
    CONSTRAINT `fk_caif_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_caif_created_by` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_caif_updated_by` FOREIGN KEY (`updated_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Join table linking tickets to assets (M:N). Asked for in discussion #57.
-- Drives the "Affected equipment" section on the ticket reading pane and the
-- "Tickets" tab on the asset detail page.
--
-- Two nullable "created by" columns, not one: an analyst can attach any asset
-- from the ticket screen, and a portal user can attach one of their own when
-- raising a ticket. Analysts and end users live in different tables, so there is
-- no single id that covers both. Exactly one is set on any given row; both are
-- NULL only where the row was created by an automated path.
--
-- No tenant_id: the company is inherited from the ticket and the asset, both of
-- which carry their own, and a link may only ever be made between two rows in
-- the same company. That is enforced in application code, as it is for
-- ticket_cmdb_objects.
-- Assets covered by a contract (discussion #106).
--
-- No tenant_id, for the same reason ticket_assets has none: the company comes
-- from the asset, which carries its own. Contracts are NOT company-scoped at
-- all today, so the asset side is the only side that can answer "whose is
-- this?" - which is exactly why every list of linked assets must be filtered to
-- the companies the reader can reach, and why the write re-checks rather than
-- trusting the list it was picked from.
--
-- `reference` is the link's own free text: the phone number on a SIM, a line
-- ID, a seat number. It belongs on the LINK rather than the asset because it
-- describes the asset's place in this contract, and the same handset moved to a
-- different agreement keeps the handset and loses the line.
CREATE TABLE IF NOT EXISTS `contract_assets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `contract_id`      INT NOT NULL,
    `asset_id`         INT NOT NULL,
    `reference`        VARCHAR(190) NULL,
    `linked_by_id`     INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_contract_asset` (`contract_id`, `asset_id`),
    KEY `ix_ca_asset_id` (`asset_id`),
    CONSTRAINT `fk_ca_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ca_asset`    FOREIGN KEY (`asset_id`)    REFERENCES `assets` (`id`)    ON DELETE CASCADE,
    CONSTRAINT `fk_ca_analyst`  FOREIGN KEY (`linked_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Saved table views (discussion #96).
--
-- One row per saved view, for ANY table that runs the shared data-table engine
-- (assets/js/data-table.js). `table_key` names which — 'assets', 'tasks',
-- 'calendar', 'changes' — so a view saved on the asset table can never appear on
-- the tasks table.
--
-- `config` is the engine's own state as JSON: which columns are visible and in
-- what order, the sort, and the per-column filters. Deliberately opaque to the
-- database: the engine owns that shape and a column per setting would need a
-- migration every time it gained one.
--
-- No tenant_id. A view is a way of LOOKING at rows, not the rows themselves; its
-- filters are applied to whatever the reader was already allowed to see, so a
-- shared view cannot expose another company's assets.
--
-- owner_id is SET NULL rather than CASCADE, so a team or public view survives
-- the person who wrote it leaving. A private view with no owner then matches
-- nobody, which is harmless - it is unreachable rather than exposed.
CREATE TABLE IF NOT EXISTS `table_views` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `table_key`        VARCHAR(32) NOT NULL,
    `name`             VARCHAR(120) NOT NULL,
    `description`      VARCHAR(500) NULL,
    `owner_id`         INT NULL,
    `visibility`       VARCHAR(10) NOT NULL DEFAULT 'private',
    `team_id`          INT NULL,
    `config`           MEDIUMTEXT NOT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    `last_used_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_tv_table_key` (`table_key`),
    KEY `ix_tv_owner` (`owner_id`),
    KEY `ix_tv_team` (`team_id`),
    CONSTRAINT `fk_tv_owner` FOREIGN KEY (`owner_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_tv_team`  FOREIGN KEY (`team_id`)  REFERENCES `teams` (`id`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `report_packs` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(200) NOT NULL,
    `description`      VARCHAR(500) NULL,
    `owner_id`         INT NULL,
    `design`           LONGTEXT NOT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    `updated_by`       INT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_rp_owner` (`owner_id`),
    CONSTRAINT `fk_rp_owner`   FOREIGN KEY (`owner_id`)   REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_rp_updater` FOREIGN KEY (`updated_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `report_pack_shares` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `pack_id`          INT NOT NULL,
    `target_type`      VARCHAR(20) NOT NULL,
    `target_id`        INT NULL,
    `target_value`     VARCHAR(255) NULL,
    `can_edit`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_rps_pack` (`pack_id`),
    KEY `ix_rps_target` (`target_type`, `target_id`),
    CONSTRAINT `fk_rps_pack` FOREIGN KEY (`pack_id`) REFERENCES `report_packs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `ticket_assets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `ticket_id`             INT NOT NULL,
    `asset_id`              INT NOT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `created_by_analyst_id` INT NULL,
    `created_by_user_id`    INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_asset` (`ticket_id`, `asset_id`),
    KEY `ix_ta_asset_id` (`asset_id`),
    CONSTRAINT `fk_ta_ticket`  FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ta_asset`   FOREIGN KEY (`asset_id`)  REFERENCES `assets` (`id`)  ON DELETE CASCADE,
    CONSTRAINT `fk_ta_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ta_user`    FOREIGN KEY (`created_by_user_id`)    REFERENCES `users` (`id`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Network Mapper — visual diagrams over the CMDB graph.
-- A diagram is a curated view of a subset of CMDB objects plus the connections
-- between them. Diagrams support versioning: parent_diagram_id chains forward
-- through versions, with the "current" (editable) version being whichever row
-- in the chain has no children. Old versions are read-only historical records.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `network_diagrams` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `parent_diagram_id`     INT NULL,
    `title`                 VARCHAR(255) NOT NULL,
    `description`           TEXT NULL,
    `version_label`         VARCHAR(50) NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- Optional paper-size guide overlay (off when NULL). Sets up the
    -- WYSIWYG bounds for PNG/PDF export and shows a dashed outline on the
    -- canvas so analysts know what'll fit. Persisted per-diagram.
    `paper_size`            VARCHAR(20) NULL,
    `paper_orientation`     VARCHAR(20) NULL,
    -- Per-diagram header/footer override slots. NULL = inherit the org-wide
    -- default from system_settings (`branding_header_left` etc.); non-NULL
    -- (including '') = explicit override. Renders only when paper_size is set.
    `header_left`           VARCHAR(200) NULL,
    `header_center`         VARCHAR(200) NULL,
    `header_right`          VARCHAR(200) NULL,
    `footer_left`           VARCHAR(200) NULL,
    `footer_center`         VARCHAR(200) NULL,
    `footer_right`          VARCHAR(200) NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_net_diag_parent` (`parent_diagram_id`),
    KEY `ix_net_diag_author` (`created_by_analyst_id`),
    CONSTRAINT `fk_net_diag_parent` FOREIGN KEY (`parent_diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_net_diag_author` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `network_diagram_nodes` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `diagram_id`     INT NOT NULL,
    `cmdb_object_id` INT NOT NULL,
    `x`              INT NOT NULL DEFAULT 0,
    `y`              INT NOT NULL DEFAULT 0,
    `size`           VARCHAR(20) NOT NULL DEFAULT 'medium',
    `icon_override`  VARCHAR(100) NULL,
    -- GH #433: a node's own colour (#rrggbb; NULL = the normal look) and its box size in
    -- canvas pixels (NULL = automatic: as wide as the icon, label clamped to two lines).
    `colour_override` VARCHAR(20) NULL,
    `w`              INT NULL,
    `h`              INT NULL,
    -- Shapes: the node's own look as JSON (fill, gradient, border, shadow, opacity,
    -- rounded corners, font) - only the keys that differ from the normal look.
    -- NetworkMapperService::sanitiseStyle() whitelists every key. NULL = normal.
    `style`          TEXT NULL,
    -- Pages and layers: which page (network_diagram_pages.page_key) and which layer on it
    -- (network_diagram_layers.layer_key) the node is on. 0 / 0 = the first page and its
    -- first layer, which every diagram has even before it has any page rows.
    `page_key`       INT NOT NULL DEFAULT 0,
    `layer_key`      INT NOT NULL DEFAULT 0,
    -- A group: nodes and shapes on the same page with the same group_key move and select
    -- together (Group / Ungroup in the editor). NULL = not grouped.
    `group_key`      VARCHAR(40) NULL,
    -- A Knowledge article the node links to (click in Present; the book marker or right-click menu in the editor).
    -- Who may read it is Knowledge's own rule - the diagram never shows a title past it.
    `article_id`     INT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_net_node_diag` (`diagram_id`),
    KEY `ix_net_node_cmdb` (`cmdb_object_id`),
    KEY `ix_net_node_article` (`article_id`),
    CONSTRAINT `fk_net_node_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_node_cmdb` FOREIGN KEY (`cmdb_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_node_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `network_diagram_connectors` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `diagram_id`               INT NOT NULL,
    -- GH #433: an end is a node (from_node_id / to_node_id) OR a shape (from_shape_uid /
    -- to_shape_uid - network_diagram_shapes.uid, stable across saves where row ids are not).
    `from_node_id`             INT NULL,
    `to_node_id`               INT NULL,
    `from_shape_uid`           VARCHAR(20) NULL,
    `to_shape_uid`             VARCHAR(20) NULL,
    `cmdb_relationship_id`     INT NULL,
    `label`                    VARCHAR(255) NULL,
    `line_style`               VARCHAR(20) NULL DEFAULT 'solid',
    -- The line's own look as JSON: colour, width, arrowStart, arrowEnd (none / arrow / open /
    -- diamond / circle), routing (straight / elbow / curved). NULL = the normal grey arrow.
    `style`                    TEXT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_net_conn_diag` (`diagram_id`),
    KEY `ix_net_conn_from` (`from_node_id`),
    KEY `ix_net_conn_to` (`to_node_id`),
    CONSTRAINT `fk_net_conn_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_conn_from` FOREIGN KEY (`from_node_id`) REFERENCES `network_diagram_nodes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_conn_to`   FOREIGN KEY (`to_node_id`)   REFERENCES `network_diagram_nodes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_conn_rel`  FOREIGN KEY (`cmdb_relationship_id`) REFERENCES `cmdb_object_relationships` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shapes: freestanding shapes on a diagram - rectangles, flowchart symbols, arrows,
-- zones, text and notes - that are NOT bound to a CMDB object. shape_type is a key of
-- the shape library in assets/js/network-mapper-shapes.js (an unknown key draws as a
-- rectangle, so the library can grow without a schema change). style is the same JSON
-- as network_diagram_nodes.style. layer: 'back' = behind connectors and nodes,
-- 'front' = in front of them; z orders shapes within a layer.
CREATE TABLE IF NOT EXISTS `network_diagram_shapes` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `diagram_id`     INT NOT NULL,
    `shape_type`     VARCHAR(40) NOT NULL,
    `x`              INT NOT NULL DEFAULT 0,
    `y`              INT NOT NULL DEFAULT 0,
    `w`              INT NOT NULL DEFAULT 120,
    `h`              INT NOT NULL DEFAULT 80,
    `rotation`       INT NOT NULL DEFAULT 0,
    `text`           TEXT NULL,
    `style`          TEXT NULL,
    `layer`          VARCHAR(10) NOT NULL DEFAULT 'back',
    `z`              INT NOT NULL DEFAULT 0,
    -- An icon from an imported icon library (shape_type 'icon'); NULL for drawn shapes, and
    -- for an icon whose library was removed (the shape keeps its place, loses the picture).
    `icon_id`        INT NULL,
    `page_key`       INT NOT NULL DEFAULT 0,   -- as network_diagram_nodes.page_key
    `layer_key`      INT NOT NULL DEFAULT 0,
    `group_key`      VARCHAR(40) NULL,         -- as network_diagram_nodes.group_key
    -- A stable id for connectors to point at (letters, digits, _ and -). Row ids change on
    -- every save because shapes are replaced; this does not.
    `uid`            VARCHAR(20) NULL,
    `article_id`     INT NULL,                 -- as network_diagram_nodes.article_id
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    KEY `ix_net_shape_diag` (`diagram_id`),
    KEY `ix_net_shape_icon` (`icon_id`),
    KEY `ix_net_shape_article` (`article_id`),
    CONSTRAINT `fk_net_shape_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_shape_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #433: Knowledge articles related to a diagram as a whole ("Articles" in the editor), and
-- listed back on the article as "Network diagrams". One row per diagram VERSION - a new
-- version copies them. Titles are only ever shown through Knowledge's own read rule.
CREATE TABLE IF NOT EXISTS `network_diagram_articles` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `diagram_id`            INT NOT NULL,
    `article_id`            INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_diag_article` (`diagram_id`, `article_id`),
    KEY `ix_net_diag_article` (`article_id`),
    CONSTRAINT `fk_net_da_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_da_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_net_da_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pages and layers: a diagram has tabs (pages); each page has layers that can be hidden or
-- locked. Items carry page_key / layer_key - small numbers stable across saves and versions
-- (rows are replaced on every save, ids are not stable). A diagram with no rows here is one
-- page with one layer, key 0 / 0. sort orders tabs left to right and layers bottom to top.
CREATE TABLE IF NOT EXISTS `network_diagram_pages` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `diagram_id`  INT NOT NULL,
    `page_key`    INT NOT NULL DEFAULT 0,
    `name`        VARCHAR(100) NOT NULL,
    `sort`        INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_page` (`diagram_id`, `page_key`),
    CONSTRAINT `fk_net_page_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `network_diagram_layers` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `diagram_id`  INT NOT NULL,
    `page_key`    INT NOT NULL DEFAULT 0,
    `layer_key`   INT NOT NULL DEFAULT 0,
    `name`        VARCHAR(100) NOT NULL,
    `sort`        INT NOT NULL DEFAULT 0,
    `visible`     TINYINT(1) NOT NULL DEFAULT 1,
    `locked`      TINYINT(1) NOT NULL DEFAULT 0,
    `is_background` TINYINT(1) NOT NULL DEFAULT 0,   -- discussion #434: the page's background layer, kept at the bottom
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_layer` (`diagram_id`, `page_key`, `layer_key`),
    CONSTRAINT `fk_net_layer_diag` FOREIGN KEY (`diagram_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #503 (Network-Mapper-Viewing-Design, stage 3): a map shown on the self-service
-- portal. A view belongs to the MAP - map_id is the first version of the chain - so it keeps
-- working when a new version is saved, and the portal always shows the newest version.
--   is_everyone  1 = everyone signed in to the portal; 0 = network_diagram_portal_audiences
--                narrows it to chosen companies and/or People groups (as news_audiences)
--   layers       JSON ["page_key:layer_key", ...] - the layers shown; background layers always are
--   hover        JSON {"props": {"<class_id>": ["property_key", ...]}, "linked": [class_id, ...]} -
--                the CMDB details shown on hover (none chosen = the name only) and the kinds of
--                linked item listed, one step out
-- Nothing appears on any portal until System -> Self-service portal -> "Show network maps".
-- See includes/services/network_portal.php.
CREATE TABLE IF NOT EXISTS `network_diagram_portal_views` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `map_id`                INT NOT NULL,
    `name`                  VARCHAR(100) NOT NULL,
    `is_everyone`           TINYINT(1) NOT NULL DEFAULT 1,
    `layers`                TEXT NULL,
    `hover`                 TEXT NULL,
    `sort`                  INT NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `ix_net_portal_view_map` (`map_id`),
    CONSTRAINT `fk_net_portal_view_map` FOREIGN KEY (`map_id`) REFERENCES `network_diagrams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `network_diagram_portal_audiences` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `view_id`       INT NOT NULL,
    `audience_type` VARCHAR(10) NOT NULL,
    `audience_id`   INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_portal_audience` (`view_id`, `audience_type`, `audience_id`),
    CONSTRAINT `fk_net_portal_audience_view` FOREIGN KEY (`view_id`) REFERENCES `network_diagram_portal_views` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Icon libraries imported from icons.diagrams.net (draw.io's icon catalogue). The icons are
-- COPIED here, so diagrams never depend on that site. licence / author / source come from the
-- set's own library file and are shown wherever the set is. status: importing | ready.
-- See includes/services/network_icons.php.
CREATE TABLE IF NOT EXISTS `network_icon_libraries` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `slug`             VARCHAR(120) NOT NULL,
    `title`            VARCHAR(255) NOT NULL,
    `licence`          VARCHAR(255) NULL,
    `author`           VARCHAR(255) NULL,
    `author_url`       VARCHAR(500) NULL,
    `source`           VARCHAR(500) NULL,
    `icon_total`       INT NOT NULL DEFAULT 0,
    `icon_count`       INT NOT NULL DEFAULT 0,
    `status`           VARCHAR(20) NOT NULL DEFAULT 'importing',
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_iconlib_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One icon of an imported library: the picture itself (PNG / JPEG / GIF / WebP as sent; SVG
-- only after NetworkIconService::cleanSvg), served by api/network-mapper/icon.php with a
-- sandbox CSP. sort = its position in the set, unique per library so a retried batch is safe.
CREATE TABLE IF NOT EXISTS `network_icon_library_icons` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `library_id`  INT NOT NULL,
    `sort`        INT NOT NULL DEFAULT 0,
    `title`       VARCHAR(255) NULL,
    `tags`        VARCHAR(1000) NULL,
    `mime`        VARCHAR(40) NOT NULL,
    `data`        MEDIUMBLOB NOT NULL,
    `w`           INT NOT NULL DEFAULT 64,
    `h`           INT NOT NULL DEFAULT 64,
    -- GH #433: who added a My images picture (NULL for imported sets). Only they, or an
    -- admin, may remove it from the shared group.
    `uploaded_by_analyst_id` INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_net_icon_lib_sort` (`library_id`, `sort`),
    CONSTRAINT `fk_net_icon_lib` FOREIGN KEY (`library_id`) REFERENCES `network_icon_libraries` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `network_diagram_shapes`
    ADD CONSTRAINT `fk_net_shape_icon` FOREIGN KEY (`icon_id`) REFERENCES `network_icon_library_icons` (`id`) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- Search corpus. One row per SEARCHABLE UNIT, whatever it came from: a ticket
-- subject, an email body, an internal note, and later the extracted text of an
-- attachment or a knowledge article. Keeping them in one table (rather than a
-- FULLTEXT index per source table) is what lets a single query rank a note hit
-- against an attachment hit -- relevance scores from different full-text indexes
-- are computed against their own corpus statistics and are not comparable.
--
-- DERIVED, NOT AUTHORITATIVE. Every row is rebuildable from its source; nothing
-- is stored here that does not exist elsewhere. `body` holds STRIPPED PLAINTEXT,
-- never the HTML in emails.body_content -- indexing markup makes every ticket
-- "contain" div, span and style.
--
-- ⚠️ tenant_scope exists because NULL means DIFFERENT THINGS in the source
-- tables: a ticket with tenant_id IS NULL belongs to the DEFAULT company, while
-- a knowledge article with tenant_id IS NULL is SHARED WITH EVERY company -- the
-- exact opposite. Overloading NULL here would make the scope of a row depend on
-- which source_type it came from, so the meaning is written down instead:
--   'company' -> visible to tenant_id only
--   'default' -> the source's NULL meant "the default company"
--   'shared'  -> the source's NULL meant "every company"
--
-- ⚠️ PORTAL EXPOSURE IS DELIBERATELY NOT MODELLED YET. is_internal is a fact we
-- can always establish (a note is internal or it is not). Whether a requester
-- may see a message sent to a third party is an install SETTING applied at read
-- time, and whether portal users get content search at all is still an open
-- product question -- so phase 1 is analyst-only and nothing here should be read
-- as sufficient for exposing search to customers.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `search_documents` (
    `id`               BIGINT NOT NULL AUTO_INCREMENT,
    `source_type`      VARCHAR(32) NOT NULL,
    `source_id`        INT NOT NULL,
    `ticket_id`        INT NULL,
    `tenant_id`        INT NULL,
    `tenant_scope`     VARCHAR(16) NOT NULL DEFAULT 'company',
    `is_internal`      TINYINT(1) NOT NULL DEFAULT 0,
    `title`            VARCHAR(500) NULL,
    `body`             MEDIUMTEXT NULL,
    `source_datetime`  DATETIME NULL,
    `indexed_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_search_docs_source` (`source_type`,`source_id`),
    KEY `idx_search_docs_ticket` (`ticket_id`),
    KEY `idx_search_docs_tenant` (`tenant_id`),
    FULLTEXT KEY `ft_search_docs` (`title`,`body`),
    FULLTEXT KEY `ft_search_docs_title` (`title`),
    CONSTRAINT `fk_search_docs_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the curated icon library on first run. Adding more icons later means
-- inserting a row here AND adding the SVG path to cmdb/includes/icons.php.
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`)
SELECT * FROM (SELECT 'server'        AS icon_key, 'Server'         AS label,  10 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'server');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'database'      AS icon_key, 'Database'       AS label,  20 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'database');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'application'   AS icon_key, 'Application'    AS label,  30 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'application');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'service'       AS icon_key, 'Service'        AS label,  40 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'service');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'website'       AS icon_key, 'Website'        AS label,  50 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'website');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'api'           AS icon_key, 'API'            AS label,  60 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'api');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'vm'            AS icon_key, 'Virtual Machine' AS label, 70 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'vm');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'container'     AS icon_key, 'Container'      AS label,  80 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'container');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cloud'         AS icon_key, 'Cloud Resource' AS label,  90 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cloud');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'network'       AS icon_key, 'Network Device' AS label, 100 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'network');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'firewall'      AS icon_key, 'Firewall'       AS label, 110 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'firewall');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'router'        AS icon_key, 'Router'         AS label, 120 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'router');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'switch'        AS icon_key, 'Switch'         AS label, 130 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'switch');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'storage'       AS icon_key, 'Storage'        AS label, 140 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'storage');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'workstation'   AS icon_key, 'Workstation'    AS label, 150 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'workstation');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'printer'       AS icon_key, 'Printer'        AS label, 160 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'printer');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'person'        AS icon_key, 'Person'         AS label, 170 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'person');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'team'          AS icon_key, 'Team'           AS label, 180 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'team');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'document'      AS icon_key, 'Document'       AS label, 190 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'document');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'box'           AS icon_key, 'Generic'        AS label, 200 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'box');

-- Extended icon library (added with the Network Mapper per-node override
-- feature). Display orders interleaved so related variants group together
-- in the CMDB Classes picker. Same NOT EXISTS guard pattern so re-running
-- the SQL is idempotent.
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'server-rack'    AS icon_key, 'Server (rack)'      AS label,  11 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'server-rack');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'server-blade'   AS icon_key, 'Server (blade)'     AS label,  12 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'server-blade');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'server-tower'   AS icon_key, 'Server (tower)'     AS label,  13 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'server-tower');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'mainframe'      AS icon_key, 'Mainframe'          AS label,  14 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'mainframe');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'function'       AS icon_key, 'Function'           AS label,  71 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'function');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'database-cluster' AS icon_key, 'Database cluster' AS label,  21 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'database-cluster');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'database-cache' AS icon_key, 'Database (cache)'   AS label,  22 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'database-cache');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'storage-san'    AS icon_key, 'SAN'                AS label, 141 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'storage-san');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'storage-tape'   AS icon_key, 'Tape backup'        AS label, 142 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'storage-tape');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'backup'         AS icon_key, 'Backup'             AS label, 143 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'backup');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'load-balancer'  AS icon_key, 'Load balancer'      AS label, 111 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'load-balancer');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'proxy'          AS icon_key, 'Proxy'              AS label, 112 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'proxy');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'vpn'            AS icon_key, 'VPN'                AS label, 113 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'vpn');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'gateway'        AS icon_key, 'Gateway'            AS label, 114 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'gateway');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'wireless-ap'    AS icon_key, 'Wireless AP'        AS label, 131 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'wireless-ap');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'modem'          AS icon_key, 'Modem'              AS label, 132 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'modem');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cdn'            AS icon_key, 'CDN'                AS label, 115 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cdn');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'dns'            AS icon_key, 'DNS'                AS label, 116 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'dns');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'shield'         AS icon_key, 'Shield'             AS label, 117 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'shield');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'lock'           AS icon_key, 'Lock'               AS label, 118 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'lock');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'key'            AS icon_key, 'Key'                AS label, 119 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'key');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'ids'            AS icon_key, 'IDS / IPS'          AS label, 121 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'ids');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'siem'           AS icon_key, 'SIEM'               AS label, 122 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'siem');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cloud-private'  AS icon_key, 'Private cloud'      AS label,  91 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cloud-private');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cloud-public'   AS icon_key, 'Public cloud'       AS label,  92 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cloud-public');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cloud-hybrid'   AS icon_key, 'Hybrid cloud'       AS label,  93 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cloud-hybrid');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'region'         AS icon_key, 'Region'             AS label,  94 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'region');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'container-pod'  AS icon_key, 'Pod'                AS label,  81 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'container-pod');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'kubernetes'     AS icon_key, 'Kubernetes'         AS label,  82 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'kubernetes');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'registry'       AS icon_key, 'Registry'           AS label,  83 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'registry');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'microservice'   AS icon_key, 'Microservice'       AS label,  31 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'microservice');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'queue'          AS icon_key, 'Message queue'      AS label,  32 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'queue');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'cache'          AS icon_key, 'Cache'              AS label,  33 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'cache');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'dashboard'      AS icon_key, 'Dashboard'          AS label,  34 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'dashboard');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'laptop'         AS icon_key, 'Laptop'             AS label, 151 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'laptop');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'mobile'         AS icon_key, 'Mobile'             AS label, 152 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'mobile');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'tablet'         AS icon_key, 'Tablet'             AS label, 153 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'tablet');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'iot'            AS icon_key, 'IoT device'         AS label, 154 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'iot');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'monitor'        AS icon_key, 'Monitor / gauge'    AS label, 161 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'monitor');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'alert'          AS icon_key, 'Alert'              AS label, 162 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'alert');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'log'            AS icon_key, 'Log'                AS label, 163 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'log');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'org'            AS icon_key, 'Org'                AS label, 181 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'org');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'folder'         AS icon_key, 'Folder'             AS label, 191 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'folder');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'globe'          AS icon_key, 'Globe'              AS label, 192 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'globe');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'mail'           AS icon_key, 'Mail'               AS label, 193 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'mail');
INSERT INTO `cmdb_icons` (`icon_key`, `label`, `display_order`) SELECT * FROM (SELECT 'calendar'       AS icon_key, 'Calendar'           AS label, 194 AS display_order) AS t WHERE NOT EXISTS (SELECT 1 FROM `cmdb_icons` WHERE icon_key = 'calendar');

-- Seed a small starter set of relationship verbs so analysts have something
-- to work with on first run. Easily editable from CMDB → Settings.
-- Only 'depends on' carries impact out of the box: "A depends on B" means B
-- failing affects A, so impact travels to_from. A network link and a management
-- relationship do NOT propagate failure, so they stay 'none' — the blast radius
-- should under-claim by default rather than invent consequences.
INSERT INTO `cmdb_relationship_types` (`verb`, `inverse_verb`, `description`, `impact_direction`, `display_order`)
SELECT * FROM (SELECT 'depends on'  AS verb, 'is depended on by' AS inverse_verb, 'A needs B in order to function'  AS description, 'to_from' AS impact_direction, 10 AS display_order) AS t
WHERE NOT EXISTS (SELECT 1 FROM `cmdb_relationship_types` WHERE verb = 'depends on');
INSERT INTO `cmdb_relationship_types` (`verb`, `inverse_verb`, `description`, `impact_direction`, `display_order`)
SELECT * FROM (SELECT 'connects to' AS verb, 'is connected from' AS inverse_verb, 'A has a network or data link to B' AS description, 'none' AS impact_direction, 20 AS display_order) AS t
WHERE NOT EXISTS (SELECT 1 FROM `cmdb_relationship_types` WHERE verb = 'connects to');
INSERT INTO `cmdb_relationship_types` (`verb`, `inverse_verb`, `description`, `impact_direction`, `display_order`)
SELECT * FROM (SELECT 'managed by'  AS verb, 'manages'           AS inverse_verb, 'A is administered by B'           AS description, 'none' AS impact_direction, 30 AS display_order) AS t
WHERE NOT EXISTS (SELECT 1 FROM `cmdb_relationship_types` WHERE verb = 'managed by');

-- ----------------------------------------------------------
-- War room — fallback chat for when Teams/Slack is unavailable
-- ----------------------------------------------------------
-- Every conversation is a row in `warroom_channels`, of one of four KINDS, so
-- that a message needs exactly one foreign key rather than a nullable column per
-- kind. The kinds differ in where their identity comes from:
--
--   all    the one all-hands room. Always exists, always listed first: in a real
--          outage you want one obvious place for everybody, not six team rooms
--          and an argument about which to use.
--   team   one per team. `team_id` is UNIQUE and CASCADEs, and the channel's NAME
--          IS NOT STORED — it is read from `teams` at display time. So a team
--          channel cannot be duplicated, cannot be orphaned, and cannot be
--          renamed into something the team is no longer called.
--   custom somebody made it. This kind, and only this kind, has a lifecycle
--          (create, rename, archive) — the cost of the feature, paid knowingly.
--   dm     a pair of analysts. `dm_key` is "<lower id>:<higher id>" and UNIQUE.
--          Without that constraint two people opening a DM with each other at the
--          same moment get one conversation each and neither sees the other's —
--          exactly the failure you would hit mid-incident, when both are trying.
--
-- Retention is a setting (`warroom_retention_days`, 0 = keep forever) applied
-- opportunistically on send, so it needs no cron — a tool for the day the
-- internet is down should not depend on scheduled jobs having been set up.
CREATE TABLE IF NOT EXISTS `warroom_channels` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `kind`              VARCHAR(10) NOT NULL DEFAULT 'custom',
    `team_id`           INT NULL,
    `dm_key`            VARCHAR(41) NULL,
    `name`              VARCHAR(120) NULL,
    `topic`             VARCHAR(255) NULL,
    `is_private`        TINYINT(1) NOT NULL DEFAULT 0,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `archived_datetime` DATETIME NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    -- One channel per team, and one DM per pair. Both are UNIQUE over a NULLABLE
    -- column, which MySQL allows to repeat NULLs — so the other kinds are unaffected.
    UNIQUE KEY `uq_warroom_channels_team` (`team_id`),
    UNIQUE KEY `uq_warroom_channels_dm` (`dm_key`),
    KEY `ix_warroom_channels_kind` (`kind`, `archived_datetime`),
    CONSTRAINT `fk_warroom_channels_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE,
    -- SET NULL: a channel must outlive whoever opened it, or deleting a leaver
    -- would take the incident room with them.
    CONSTRAINT `fk_warroom_channels_creator` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Membership, for private custom channels and for DMs. Team membership is NOT
-- duplicated here — it lives in `analyst_teams` and is read from there, so the
-- two can never disagree about who is in a team.
CREATE TABLE IF NOT EXISTS `warroom_channel_members` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `channel_id`       INT NOT NULL,
    `analyst_id`       INT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_member` (`channel_id`, `analyst_id`),
    KEY `ix_warroom_member_analyst` (`analyst_id`),
    CONSTRAINT `fk_warroom_member_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_member_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The two delete rules on a message differ on purpose:
--   channel_id CASCADE   delete a channel and its conversation goes with it.
--   analyst_id SET NULL  delete an analyst and the conversation SURVIVES. This
--                        is the record of what was said during an incident;
--                        losing half of it because somebody left the company
--                        would be the wrong trade. Those rows show as
--                        "Former analyst".
--
-- `edited_datetime` / `deleted_datetime` are RECORDED, not hidden. This table is
-- the record of what was said during an incident, so a message that changed after
-- the fact says so, and a deleted one leaves a tombstone rather than a silent gap.
-- The body and any attachments really are destroyed on delete — the point is that
-- somebody can see a message was removed, not that its contents survive.
CREATE TABLE IF NOT EXISTS `warroom_messages` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `channel_id`       INT NULL,
    `analyst_id`       INT NULL,
    `body`             TEXT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_bot`           TINYINT(1) NOT NULL DEFAULT 0,
    `reply_to_id`      INT NULL,
    `edited_datetime`  DATETIME NULL,
    `deleted_datetime` DATETIME NULL,
    `deleted_by`       INT NULL,
    -- The message this one quotes (5.9.0). A reference, not pasted text: the page
    -- draws the quote. Deliberately NO foreign key: when retention removes the
    -- original, the id stays, so the reply can say "no longer available" instead of
    -- silently losing the box that gave it its context.
    `quote_of_id`      INT NULL,
    -- When something about the message changed that is not its text - a reaction
    -- (5.9.0). The poll re-sends anything changed in the last 30 seconds, because
    -- the message's id is below the reader's since_id watermark.
    `changed_datetime` DATETIME NULL,
    -- The language the message is written in (5.9.0), detected once by the AI when
    -- it is first translated - so a message is never sent anywhere for a reader who
    -- already speaks its language. NULL = not detected yet.
    `lang`             VARCHAR(16) NULL,
    -- Threads (5.9.0): the message a reply hangs off (always a top-level message),
    -- and whether the reply was also sent to the conversation. Deliberately NO
    -- foreign key: retention may remove the first message and the replies stay.
    `thread_root_id`   INT NULL,
    `also_in_channel`  TINYINT(1) NOT NULL DEFAULT 0,
    -- Forwarded messages (5.9.0): the original (a reference - no FK, the original may
    -- go), and who wrote it, where and when, kept as they were when forwarded,
    -- because the people reading the forward may not be able to read the original.
    `forwarded_from_id` INT NULL,
    `fwd_author`       VARCHAR(150) NULL,
    `fwd_channel`      VARCHAR(150) NULL,
    `fwd_created`      DATETIME NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    -- (channel_id, id): every read is "this channel, newer than id N".
    KEY `ix_warroom_messages_channel` (`channel_id`, `id`),
    -- The poll's "changed in the last 30 seconds" in this channel.
    KEY `ix_warroom_messages_changed` (`channel_id`, `changed_datetime`),
    KEY `ix_warroom_messages_quote` (`quote_of_id`),
    KEY `ix_warroom_messages_thread` (`thread_root_id`, `id`),
    -- Retention deletes by age across every channel at once.
    KEY `ix_warroom_messages_created` (`created_datetime`),
    -- Warbot's reply points at the message it answers, which is also how a
    -- duplicate answer is prevented when the trigger is retried.
    KEY `ix_warroom_messages_reply` (`reply_to_id`),
    CONSTRAINT `fk_warroom_messages_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_messages_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_warroom_messages_deleter` FOREIGN KEY (`deleted_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ⚠️ THERE IS NO `content_type` COLUMN, AND THAT IS THE POINT. What an attachment
-- is served as is worked out from its extension against our own map at serve time
-- (`attachmentServeRules`, security finding F5 — an attachment that declares its
-- own type can declare `image/svg+xml` and run script in the reader's session).
-- Storing the uploader's claim would only leave something for a future endpoint to
-- trust by mistake, so the temptation is removed rather than merely documented.
--
-- `stored_name` is the random name includes/uploads.php generated; `original_name`
-- is for display and the download filename only, and never touches the path.
CREATE TABLE IF NOT EXISTS `warroom_attachments` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `message_id`       INT NOT NULL,
    `stored_name`      VARCHAR(100) NOT NULL,
    `original_name`    VARCHAR(255) NOT NULL,
    `size_bytes`       INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_warroom_attachments_message` (`message_id`),
    KEY `ix_warroom_attachments_stored` (`stored_name`),
    CONSTRAINT `fk_warroom_attachments_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who was named in a message. One row PER RECIPIENT — `@everyone` is expanded at
-- send time rather than stored as a flag, which keeps "what has my name on it" a
-- simple equality, and makes the record point-in-time correct: you notified the
-- people entitled to that channel then, not whoever is entitled to it now.
--
-- ⚠️ There is no read column. A mention is unread when its message is newer than
-- your `warroom_reads` marker for that channel — reusing state that already exists
-- rather than adding a second copy that can disagree with it.
CREATE TABLE IF NOT EXISTS `warroom_mentions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `message_id`       INT NOT NULL,
    `analyst_id`       INT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- The same person cannot be named twice by one message, however many times
    -- their name appears in it.
    UNIQUE KEY `uq_warroom_mention` (`message_id`, `analyst_id`),
    -- (analyst_id, id): the notifications panel asks "mine, newest first".
    KEY `ix_warroom_mentions_analyst` (`analyst_id`, `id`),
    CONSTRAINT `fk_warroom_mentions_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_mentions_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emoji reactions to a message (5.9.0): one row per person per emoji.
--
-- TRAP: `emoji` is utf8mb4_bin, NOT the table's unicode_ci. unicode_ci gives many
-- emoji the same weight, so the unique key would refuse 😂 on a message that already
-- has 😀 from the same person - and GROUP BY would merge different emoji.
CREATE TABLE IF NOT EXISTS `warroom_reactions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `message_id`       INT NOT NULL,
    `analyst_id`       INT NOT NULL,
    `emoji`            VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_reaction` (`message_id`, `analyst_id`, `emoji`),
    KEY `ix_warroom_reactions_analyst` (`analyst_id`),
    CONSTRAINT `fk_warroom_reactions_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_reactions_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Translations of war room messages (5.9.0), one per message per language - not per
-- person, so a message is translated at most once into each language however many
-- people read it. The original in warroom_messages is always the record.
CREATE TABLE IF NOT EXISTS `warroom_translations` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `message_id`       INT NOT NULL,
    `lang`             VARCHAR(16) NOT NULL,
    `body`             TEXT NOT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_translation` (`message_id`, `lang`),
    CONSTRAINT `fk_warroom_translations_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files cards (5.9.0): a message's links to files in the Files module. A LINK, not a
-- copy - it always opens the latest version, with the viewer's own Files permissions.
-- `name` is the file's name when it was shared, shown to people who cannot open it
-- (it was posted into a conversation they can read). No foreign key to files_items:
-- a purged file leaves the card saying it is no longer available.
CREATE TABLE IF NOT EXISTS `warroom_file_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `message_id`       INT NOT NULL,
    `file_item_id`     INT NOT NULL,
    `name`             VARCHAR(255) NOT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_warroom_file_links_message` (`message_id`),
    CONSTRAINT `fk_warroom_file_links_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seen by (5.9.0): one row each time an analyst's read marker in a channel moves
-- forward, so "read at" is real - the time their marker first passed a message.
-- Recorded only while War room -> Settings -> Seen by is on.
CREATE TABLE IF NOT EXISTS `warroom_read_marks` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `channel_id`       INT NOT NULL,
    `up_to_message_id` INT NOT NULL,
    `read_datetime`    DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_warroom_read_marks_channel` (`channel_id`, `up_to_message_id`),
    KEY `ix_warroom_read_marks_analyst` (`analyst_id`),
    CONSTRAINT `fk_warroom_read_marks_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_read_marks_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pinned messages (5.9.0): pinned for everyone in the conversation. Anyone who can
-- post may pin or unpin; who pinned it is shown. One pin per message.
CREATE TABLE IF NOT EXISTS `warroom_pins` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `channel_id`       INT NOT NULL,
    `message_id`       INT NOT NULL,
    `pinned_by`        INT NULL,
    `pinned_datetime`  DATETIME NOT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_pin` (`message_id`),
    KEY `ix_warroom_pins_channel` (`channel_id`, `id`),
    CONSTRAINT `fk_warroom_pins_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_pins_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_pins_by` FOREIGN KEY (`pinned_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saved messages (5.9.0): a personal bookmark. Nobody else sees it.
CREATE TABLE IF NOT EXISTS `warroom_saved` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `message_id`       INT NOT NULL,
    `saved_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_saved` (`analyst_id`, `message_id`),
    KEY `ix_warroom_saved_message` (`message_id`),
    CONSTRAINT `fk_warroom_saved_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_saved_message` FOREIGN KEY (`message_id`) REFERENCES `warroom_messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How far each analyst has read in each channel, so the list can show what is new.
-- Upserted, and the id only ever moves forward (GREATEST) — an out-of-order poll
-- must not un-read a channel.
CREATE TABLE IF NOT EXISTS `warroom_reads` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `analyst_id`           INT NOT NULL,
    `channel_id`           INT NOT NULL,
    `last_read_message_id` INT NOT NULL DEFAULT 0,
    `updated_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_read` (`analyst_id`, `channel_id`),
    CONSTRAINT `fk_warroom_reads_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_reads_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who is currently in the war room. Knowing whether anyone is actually reading
-- is most of the value when your usual chat is down, so this is not a frill.
--
-- One row per analyst, upserted by the same poll that fetches messages: presence
-- costs no extra request, and the table cannot grow beyond the analyst count.
-- Shape mirrors `ticket_presence` (surrogate id + UNIQUE on the natural key) —
-- the pattern collision detection already established. Unlike messages, presence
-- is ephemeral, so an analyst delete CASCADEs it away.
CREATE TABLE IF NOT EXISTS `warroom_presence` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `analyst_id` INT NOT NULL,
    `channel_id` INT NULL,
    `last_seen`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_warroom_presence` (`analyst_id`),
    KEY `ix_warroom_presence_last_seen` (`last_seen`),
    CONSTRAINT `fk_warroom_presence_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_warroom_presence_channel` FOREIGN KEY (`channel_id`) REFERENCES `warroom_channels` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The recent trail (#124). Every record an analyst opens, in the order they
-- opened it, so the waffle drawer can draw an outline of how they got where they
-- are: a heading per run of records in one module, the records indented under it.
-- includes/recent_trail.php carries the reasoning; the two properties that are
-- easy to "correct" by mistake are these:
--
-- 🔴 NO UNIQUE KEY on (analyst_id, entity_type, entity_id), and that is the whole
--    design rather than an omission. This is a LOG. Opening a ticket at 09:00 and
--    again at 15:00 has to be two rows under two headings — deduplicating them
--    into one would delete the fact the outline exists to show. recentTrailPrune()
--    caps the table instead, by count and by age.
--
-- ⚠️ entity_type holds the ENTITY names from entityLinkTypes() — 'knowledge_article',
--    not the module key 'knowledge'. The module a row is filed under is derived at
--    render time, so moving a record type between modules is one edit in one PHP
--    file and never a data migration.
--
-- Must follow `analysts`: it points at it, and CASCADE is right because a trail is
-- one analyst's own history and means nothing once the account is gone.
CREATE TABLE IF NOT EXISTS `analyst_recent_trail` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `entity_type`      VARCHAR(40) NOT NULL,
    `entity_id`        INT NOT NULL,
    `visited_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    -- Every read and every prune is "this analyst, newest first". One index does
    -- both, and it is the only one the table needs.
    KEY `ix_analyst_recent_trail_analyst` (`analyst_id`, `visited_datetime`),
    CONSTRAINT `fk_analyst_recent_trail_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The all-hands room. Seeded rather than created on demand so a fresh install has
-- somewhere to talk before anybody has a team; warRoomEnsureChannels() creates it
-- too, for installations that predate this line.
INSERT INTO `warroom_channels` (`kind`, `created_datetime`)
SELECT 'all', UTC_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `warroom_channels` WHERE `kind` = 'all');


-- ------------------------------------------------------------
-- Checklists & SOP Management
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `checklist_categories` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `checklist_roles` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `checklist_templates` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `tenant_id` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `keywords` TEXT NULL,
    `category` VARCHAR(100) NULL DEFAULT 'General',
    `suggested_role` VARCHAR(100) NULL,
    `scope` ENUM('ticket','task','both') NOT NULL DEFAULT 'both',
    `closure_mode` ENUM('warn','block') NOT NULL DEFAULT 'warn',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `version_no` INT NOT NULL DEFAULT 0,       -- #181: the newest checklist_template_versions row; 0 = never versioned
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_tpl_category` (`category`),
    KEY `idx_tpl_scope` (`scope`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `checklist_template_items` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `template_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
    `suggested_role` VARCHAR(100) NULL,
    `sort_order` INT NOT NULL DEFAULT 1,
    `requires_input` TINYINT(1) NOT NULL DEFAULT 0,
    `input_placeholder` VARCHAR(255) NULL,
    `default_value` VARCHAR(255) NULL,
    `result_mode` VARCHAR(10) NOT NULL DEFAULT 'none',   -- #181: 'pass_fail' asks for Pass / Fail / Not applicable on tasks
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_item_tpl` (`template_id`),
    CONSTRAINT `fk_chk_tpl_items_tpl` FOREIGN KEY (`template_id`) REFERENCES `checklist_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Checklists on CHANGES (GH #558). The same two shapes as ticket_checklists /
-- ticket_checklist_items, keyed on a change: attaching copies the template's steps, so
-- editing a template never changes a change already worked. Every step on a change asks
-- for a result - Done (pass), Failed (fail, with a note) or Not applicable (na).
-- A standard change template names one (change_templates.checklist_template_id, frozen
-- into its approved version); a change raised from it gets the copy.
-- ⚠️ ChecklistsService deletes the steps itself - a table grown by Database Verification
-- has no foreign keys, so the CASCADEs cannot be relied on everywhere.
CREATE TABLE IF NOT EXISTS `change_checklists` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `change_id` INT NOT NULL,
    `template_id` INT NULL,
    `template_version` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_chgchk_change` (`change_id`),
    CONSTRAINT `fk_change_checklists_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TRAP: not change_checklist_items - that is the older simple list on a change (earlier in this file).
CREATE TABLE IF NOT EXISTS `change_checklist_steps` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `change_checklist_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 1,
    `result` VARCHAR(10) NULL,                     -- pass (Done), fail, na; NULL = not answered
    `exception_note` TEXT NULL,                    -- the comment; required for fail
    `answered_by_id` INT NULL,
    `answered_by_name` VARCHAR(150) NULL,
    `answered_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_chgchk_steps` (`change_checklist_id`),
    CONSTRAINT `fk_change_chk_steps_chk` FOREIGN KEY (`change_checklist_id`) REFERENCES `change_checklists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_checklists` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `ticket_id` INT NOT NULL,
    `template_id` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `closure_mode` ENUM('warn','block') NOT NULL DEFAULT 'warn',
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `template_version` INT NULL,                          -- GH #271: the template version it was copied from (as tasks, #181)
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_chk_ticket` (`ticket_id`),
    CONSTRAINT `fk_ticket_checklists_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_checklist_items` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `ticket_checklist_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `suggested_role` VARCHAR(100) NULL,
    `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
    `is_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `completed_by_id` INT NULL,
    `completed_by_name` VARCHAR(150) NULL,
    `completed_datetime` DATETIME NULL,
    `requires_input` TINYINT(1) NOT NULL DEFAULT 0,
    `input_placeholder` VARCHAR(255) NULL,
    `response_value` TEXT NULL,
    `sort_order` INT NOT NULL DEFAULT 1,
    `description` TEXT NULL,                              -- GH #271: the template step's description, copied (as tasks, #190)
    `result_mode` VARCHAR(10) NOT NULL DEFAULT 'none',    -- GH #271: 'pass_fail' asks for Pass / Fail / Not applicable
    `result` VARCHAR(10) NULL,                            -- pass, fail or na
    `exception_note` TEXT NULL,                           -- what went wrong, required for fail
  `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_item_ticket_chk` (`ticket_checklist_id`),
    CONSTRAINT `fk_ticket_chk_items_chk` FOREIGN KEY (`ticket_checklist_id`) REFERENCES `ticket_checklists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Checklists on TASKS (discussion #138, round three). The same two shapes as
-- ticket_checklists / ticket_checklist_items, keyed on a task: attaching a
-- checklist copies the template's steps, exactly as it does on a ticket, so
-- editing a template later never changes work already in progress. Only used
-- while Tasks → Settings → Checklists is switched on (tasks_checklists_enabled).
-- ⚠️ The code deletes children itself (ChecklistsService) - a table grown by
-- Database Verification has no foreign keys, so the CASCADEs below cannot be
-- relied on everywhere.
CREATE TABLE IF NOT EXISTS `task_checklists` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `task_id` INT NOT NULL,
    `template_id` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `closure_mode` ENUM('warn','block') NOT NULL DEFAULT 'warn',
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `template_version` INT NULL,                -- #181: which checklist_template_versions row it was copied from
    `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_task_chk_task` (`task_id`),
    CONSTRAINT `fk_task_checklists_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Forms a task needs (GH #190): the requirement, its shared draft and the
-- submission that met it. One row per form per task occurrence; the repeat copies
-- the requirement (never the answers) to each new occurrence. Only used while
-- Tasks → Settings → Checklists has "Forms on tasks" on (tasks_forms_enabled).
-- 🔴 NO foreign keys, like the #181 history tables: the submission and this row
-- are an occurrence's evidence and must not be cascaded away with a form.
-- `revision` makes every draft save and submit CONDITIONAL on what the saver
-- last read, so two analysts with the occurrence open get a visible conflict
-- rather than one silently overwriting the other.
-- GH #272: forms a TICKET needs - the ticket twin of task_forms, same columns and the
-- same engine (TaskForms, host-aware; TicketForms is the ticket host). Tickets ->
-- Settings -> Checklists has "Forms on tickets" on (tickets_forms_enabled).
CREATE TABLE IF NOT EXISTS `ticket_forms` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `ticket_id` INT NOT NULL,
    `form_id` INT NOT NULL,                     -- the exact form VERSION this ticket is filled on
    `title` VARCHAR(255) NOT NULL,
    `is_required` TINYINT(1) NOT NULL DEFAULT 1,
    `requirement_mode` ENUM('warn','block') NOT NULL DEFAULT 'block',
    `submission_id` INT NULL,
    `draft_json` LONGTEXT NULL,
    `draft_by_id` INT NULL,
    `draft_by_name` VARCHAR(150) NULL,
    `draft_datetime` DATETIME NULL,
    `revision` INT NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `added_by_id` INT NULL,
    `added_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_forms_form` (`ticket_id`, `form_id`),
    KEY `idx_ticket_forms_submission` (`submission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_forms` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `task_id` INT NOT NULL,
    `form_id` INT NOT NULL,                     -- the exact form VERSION this occurrence is filled on
    `title` VARCHAR(255) NOT NULL,              -- the form's title when added, kept if the form is renamed
    `is_required` TINYINT(1) NOT NULL DEFAULT 1,
    `requirement_mode` ENUM('warn','block') NOT NULL DEFAULT 'block',
    `submission_id` INT NULL,                   -- the submission that currently meets it
    `draft_json` LONGTEXT NULL,                 -- shared by everyone who may work the occurrence
    `draft_by_id` INT NULL,
    `draft_by_name` VARCHAR(150) NULL,
    `draft_datetime` DATETIME NULL,
    `revision` INT NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `added_by_id` INT NULL,
    `added_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_task_forms_task` (`task_id`),
    KEY `idx_task_forms_submission` (`submission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The procedures a task occurrence is carried out against (GH #190 phase 2):
-- references to Knowledge articles, shown in the task's Work view through
-- Knowledge's own visibility rules. When the occurrence is completed (or
-- skipped), each article's text AS IT STOOD is frozen into a snapshot, because
-- an ordinary Knowledge save edits an article in place - only "save as a new
-- version" keeps the old text - so the version number alone cannot promise
-- the words behind historical evidence. No foreign keys: evidence outlives
-- the article, the task and the series.
CREATE TABLE IF NOT EXISTS `task_procedures` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `task_id` INT NOT NULL,
    `article_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,              -- the article's title when added
    `sort_order` INT NOT NULL DEFAULT 0,
    `added_by_id` INT NULL,
    `added_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `snapshot_id` INT NULL,                     -- the text it was completed against
    `article_version` INT NULL,                 -- knowledge_articles.version at that moment
    `frozen_datetime` DATETIME NULL,
    `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_task_procedures_task` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each distinct procedure text ONCE, keyed by its hash: 365 daily occurrences
-- done against the same SOP store it once.
CREATE TABLE IF NOT EXISTS `task_procedure_snapshots` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `content_hash` CHAR(64) NOT NULL,
    `article_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `body` LONGTEXT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_procedure_snapshots_hash` (`content_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Follow-up work raised from, or linked to, a task occurrence (GH #190 phase 3):
-- a ticket or task that fixes what a check found. Its own table because
-- tasks.ticket_id is already "the ticket this task belongs to", and a subtask is
-- part of the task rather than a follow-up from it. `source_kind` / `source_id`
-- say where it came from (a checklist step, or a form submission);
-- `client_reference` stops a retried Create making a second one. No foreign keys:
-- the link is part of the occurrence's record.
CREATE TABLE IF NOT EXISTS `task_follow_ups` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `task_id` INT NOT NULL,
    `kind` VARCHAR(10) NOT NULL,                -- ticket | task
    `record_id` INT NOT NULL,
    `created_here` TINYINT(1) NOT NULL DEFAULT 0,
    `source_kind` VARCHAR(10) NULL,             -- step | form
    `source_id` INT NULL,
    `note` TEXT NULL,
    `client_reference` VARCHAR(64) NULL,
    `created_by_id` INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_task_follow_ups_task` (`task_id`),
    UNIQUE KEY `uq_task_follow_ups_ref` (`task_id`, `client_reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_checklist_items` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `task_checklist_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,                    -- GH #190: the template step's description, copied so the step reads in place
    `suggested_role` VARCHAR(100) NULL,
    `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
    `is_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `completed_by_id` INT NULL,
    `completed_by_name` VARCHAR(150) NULL,
    `completed_datetime` DATETIME NULL,
    `requires_input` TINYINT(1) NOT NULL DEFAULT 0,
    `input_placeholder` VARCHAR(255) NULL,
    `response_value` TEXT NULL,
    `sort_order` INT NOT NULL DEFAULT 1,
    -- #181: a step can ask for a RESULT as well as a tick - Pass, Fail or Not
    -- applicable, and Fail asks for an exception note - so a task can be done
    -- while recording that the control it checked did not pass. Copied from the
    -- template step's result_mode: 'none' (a tick, as before) or 'pass_fail'.
    `result_mode` VARCHAR(10) NOT NULL DEFAULT 'none',
    `result` VARCHAR(10) NULL,                -- pass | fail | na
    `exception_note` TEXT NULL,
    `is_demo` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_item_task_chk` (`task_checklist_id`),
    CONSTRAINT `fk_task_chk_items_chk` FOREIGN KEY (`task_checklist_id`) REFERENCES `task_checklists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- #181: every tick, untick, value and result on a task's checklist step, with who
-- and when, before and after. Unticking used to erase who ticked a step; this keeps
-- it. after_completion marks a change made once the task was already complete.
-- No foreign keys, for the reason given on task_events.
CREATE TABLE IF NOT EXISTS `task_checklist_item_events` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `task_id`           INT NOT NULL,
    `task_checklist_id` INT NOT NULL,
    `item_id`           INT NOT NULL,
    `checklist_title`   VARCHAR(255) NULL,
    `item_title`        VARCHAR(255) NULL,
    `action`            VARCHAR(20) NOT NULL,    -- ticked | unticked | value | result
    `before_json`       TEXT NULL,
    `after_json`        TEXT NULL,
    `after_completion`  TINYINT(1) NOT NULL DEFAULT 0,
    `analyst_id`        INT NULL,
    `actor_name`        VARCHAR(150) NULL,
    `created_datetime`  DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_tcie_task` (`task_id`, `id`),
    KEY `idx_tcie_item` (`item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- #181: every saved version of a checklist template. Saving a template rewrites
-- its steps; the version keeps what it said before, and each checklist on a task
-- records which version it was copied from (task_checklists.template_version).
-- Outlives the template, so a deleted procedure is still on the record.
CREATE TABLE IF NOT EXISTS `checklist_template_versions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `template_id`      INT NOT NULL,
    `version_no`       INT NOT NULL,
    `snapshot_json`    LONGTEXT NOT NULL,
    `analyst_id`       INT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ctv_template_version` (`template_id`, `version_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Domains module (GitHub #154)
-- ----------------------------------------------------------
-- A register of the web domains an organisation (or each client company of an
-- MSP) holds: who registered them, when they expire, how they are protected,
-- and whether their DNS and certificates look healthy. SCOPED DATA: a domain
-- belongs to one company, and tenant_id NULL means the Default company.

-- The operator's own words for where a domain has got to. Global, like ticket
-- statuses: a status has to MEAN the same in a cross-company report.
-- alerts_enabled = 0 is how "we are letting this one lapse" stops the reminders.
CREATE TABLE IF NOT EXISTS `domain_statuses` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `colour`           VARCHAR(7) NULL,
    `alerts_enabled`   TINYINT(1) NOT NULL DEFAULT 1,
    `security_checks`  TINYINT(1) NOT NULL DEFAULT 1,   -- GH #551: 0 pauses the scheduled health checks + weekly watches
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The account at a registrar that holds some of the domains: which login, who
-- owns it, who holds its second factor. NEVER a password - that belongs in a
-- password manager, and the notes field says where.
CREATE TABLE IF NOT EXISTS `domain_registrar_accounts` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `tenant_id`           INT NULL,                  -- NULL = the Default company
    `supplier_id`         INT NULL,                  -- the registrar, as a Contracts supplier
    `account_name`        VARCHAR(150) NOT NULL,
    `account_reference`   VARCHAR(150) NULL,         -- account number / login name at the registrar
    `login_url`           VARCHAR(500) NULL,
    `owner_analyst_id`    INT NULL,
    `two_factor_holder`   VARCHAR(255) NULL,
    `notes`               TEXT NULL,
    `created_by`          INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`             TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_dra_tenant` (`tenant_id`),
    KEY `idx_dra_supplier` (`supplier_id`),
    CONSTRAINT `fk_dra_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_dra_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_dra_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `domains` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `tenant_id`              INT NULL,               -- NULL = the Default company
    `domain_name`            VARCHAR(253) NOT NULL,  -- lower-case ASCII (punycode for IDNs)
    `display_name`           VARCHAR(253) NULL,      -- the Unicode form, only when it differs
    `status_id`              INT NULL,
    `purpose`                VARCHAR(20) NOT NULL DEFAULT 'primary',
    `registrar_supplier_id`  INT NULL,
    `registrar_account_id`   INT NULL,
    `registrar_name`         VARCHAR(255) NULL,      -- as the registry reports it
    `registration_date`      DATE NULL,
    `expiry_date`            DATE NULL,
    `last_renewed_date`      DATE NULL,
    `registry_updated_date`  DATE NULL,
    `renewal_mode`           VARCHAR(20) NOT NULL DEFAULT 'unknown',
    `transfer_lock`          TINYINT(1) NULL,        -- NULL = not known
    `registry_lock`          TINYINT(1) NULL,
    `dnssec`                 TINYINT(1) NULL,
    `registry_statuses`      VARCHAR(500) NULL,
    `auth_code`              TEXT NULL,              -- encrypted at rest (encryptValue); never returned by a list
    `registrant_name`        VARCHAR(255) NULL,
    -- GH #551: registrar vs registry expiry (renewal grace period); expiry_date follows the registrar's while it is set.
    `registrar_expiry_date` DATE NULL,
    `registry_expiry_date` DATE NULL,
    `owner_analyst_id`       INT NULL,
    `tech_contact_id`        INT NULL,               -- a Contracts contact (the agency, the host)
    `customer_user_id`       INT NULL,               -- the person at the customer this domain is for
    `customer_supplier_id`   INT NULL,               -- OR a supplier (organisation) it is for (#162)
    `customer_contact_id`    INT NULL,               -- and optionally one of that supplier's contacts
    `tech_analyst_id`        INT NULL,               -- OR the technical contact is one of your analysts (#162)
    `nameservers`            TEXT NULL,              -- one per line
    `dns_provider`           VARCHAR(255) NULL,
    `hosting_provider`       VARCHAR(255) NULL,
    `ssl_hosts`              VARCHAR(500) NULL,      -- extra host names to check certificates on
    `dkim_selectors`         VARCHAR(255) NULL,
    `cost`                   DECIMAL(10,2) NULL,
    `currency`               VARCHAR(3) NULL,
    `billing_years`          TINYINT NOT NULL DEFAULT 1,
    `cost_centre`            VARCHAR(100) NULL,             -- the free text from before GH #188, shown until a cost centre is chosen
    `cost_centre_id`         INT NULL,                      -- GH #188: System -> Cost centres, in the domain's company
    `contract_id`            INT NULL,
    `tags`                   VARCHAR(500) NULL,
    `notes`                  TEXT NULL,
    `monitoring_enabled`     TINYINT(1) NOT NULL DEFAULT 1,
    `lookup_source`          VARCHAR(10) NULL,       -- rdap | whois | manual
    `last_lookup_datetime`   DATETIME NULL,
    `last_lookup_error`      VARCHAR(255) NULL,
    `last_check_datetime`    DATETIME NULL,
    `ssl_expiry_date`        DATE NULL,              -- the soonest-expiring certificate checked
    `ssl_issuer`             VARCHAR(255) NULL,
    `security_score`         TINYINT NULL,
    `security_grade`         VARCHAR(2) NULL,
    `check_results`          LONGTEXT NULL,          -- JSON: the last posture checks
    `watch_baseline`         LONGTEXT NULL,          -- JSON: what change detection compares against
    -- A subdomain's parent (students.example.org → example.org), in the same
    -- company. Its registration - registrar, expiry, renewal - is the parent's:
    -- it is never looked up at a registry and has no expiry alerts of its own.
    -- One level only: a parent is never itself a subdomain.
    `parent_domain_id`       INT NULL,
    -- GH #203. public | internal (DomainScope, includes/domains/scope.php). An
    -- internal domain never leaves the network: DNS through this server only, no
    -- registry, CT, look-alike scan or HTTPS connection. It gets a health status
    -- instead of a grade.
    `scope`                  VARCHAR(10) NOT NULL DEFAULT 'public',
    -- Internal health: the last COMPLETED result (healthy | problem), when that
    -- was, when it was last healthy, and whether the latest attempt failed to
    -- complete. Stale is worked out when read (domainHealth), never stored.
    `health_status`              VARCHAR(10) NULL,
    `health_completed_datetime`  DATETIME NULL,
    `health_healthy_datetime`    DATETIME NULL,
    `health_incomplete`          TINYINT(1) NOT NULL DEFAULT 0,
    `created_by`             INT NULL,
    `created_datetime`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`       DATETIME NULL,
    `is_demo`                TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_domains_tenant` (`tenant_id`),
    KEY `idx_domains_name` (`domain_name`),
    KEY `idx_domains_expiry` (`expiry_date`),
    KEY `idx_domains_status` (`status_id`),
    KEY `idx_domains_customer_user` (`customer_user_id`),
    KEY `idx_domains_customer_supplier` (`customer_supplier_id`),
    KEY `idx_domains_customer_contact` (`customer_contact_id`),
    KEY `idx_domains_tech_analyst` (`tech_analyst_id`),
    KEY `idx_domains_cost_centre` (`cost_centre_id`),
    KEY `idx_domains_parent` (`parent_domain_id`),
    CONSTRAINT `fk_domains_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_status` FOREIGN KEY (`status_id`) REFERENCES `domain_statuses` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_registrar` FOREIGN KEY (`registrar_supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_account` FOREIGN KEY (`registrar_account_id`) REFERENCES `domain_registrar_accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_customer_user` FOREIGN KEY (`customer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_tech_contact` FOREIGN KEY (`tech_contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_customer_supplier` FOREIGN KEY (`customer_supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_customer_contact` FOREIGN KEY (`customer_contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_tech_analyst` FOREIGN KEY (`tech_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_domains_cost_centre` FOREIGN KEY (`cost_centre_id`) REFERENCES `cost_centres` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Field-level history, the same shape as task_audit. analyst_id is NULL when
-- nobody did it: a lookup, a nightly check or change detection wrote the row,
-- and `source` says which.
-- GH #551: a finding on a domain accepted on purpose (a Redirect domain that still takes
-- mail). Matched on the finding's key + identifying details (match_hash); a changed finding
-- no longer matches. Deleted with the domain (ON DELETE CASCADE; DomainsService deletes too).
CREATE TABLE IF NOT EXISTS `domain_finding_acceptances` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `domain_id` INT NOT NULL,
    `finding_key` VARCHAR(80) NOT NULL,
    `match_hash` CHAR(40) NOT NULL,
    `finding_params` TEXT NULL,
    `reason` TEXT NOT NULL,
    `review_date` DATE NULL,
    `accepted_by_id` INT NULL,
    `accepted_by_name` VARCHAR(150) NULL,
    `accepted_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `review_notified_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_dom_accept_domain` (`domain_id`),
    CONSTRAINT `fk_dom_accept_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `domain_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `domain_id`        INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `source`           VARCHAR(20) NOT NULL DEFAULT 'app',   -- app | api | lookup | check | monitor | import
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_domain_audit_domain` (`domain_id`, `created_datetime`),
    CONSTRAINT `fk_domain_audit_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fire-once ledger for alerts: one row per (domain, kind, fingerprint). The
-- fingerprint carries the date the alert is about, so renewing a domain (a new
-- expiry date) re-arms every window without anybody clearing anything.
CREATE TABLE IF NOT EXISTS `domain_alerts_sent` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `domain_id`      INT NOT NULL,
    `alert_kind`     VARCHAR(30) NOT NULL,
    `fingerprint`    VARCHAR(100) NOT NULL,
    `sent_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_alert` (`domain_id`, `alert_kind`, `fingerprint`),
    CONSTRAINT `fk_domain_alerts_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Look-alike domains found by the typo-squat scanner: somebody else's
-- registration of a name one keystroke from yours. has_mx matters most - a
-- look-alike that can receive mail can catch misaddressed invoices.
CREATE TABLE IF NOT EXISTS `domain_lookalikes` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `domain_id`           INT NOT NULL,
    `lookalike`           VARCHAR(253) NOT NULL,
    `technique`           VARCHAR(30) NOT NULL,
    `has_a`               TINYINT(1) NOT NULL DEFAULT 0,
    `has_mx`              TINYINT(1) NOT NULL DEFAULT 0,
    `first_seen_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_datetime`  DATETIME NULL,
    `dismissed`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_lookalike` (`domain_id`, `lookalike`),
    CONSTRAINT `fk_domain_lookalikes_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Certificates the public Certificate Transparency logs say were issued for a
-- domain (via crt.sh). An unexpected issuer or host name is how you learn that
-- somebody obtained a certificate for your name.
CREATE TABLE IF NOT EXISTS `domain_certificates` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `domain_id`           INT NOT NULL,
    `crtsh_id`            BIGINT NOT NULL,
    `common_name`         VARCHAR(255) NULL,
    `name_value`          TEXT NULL,
    `issuer`              VARCHAR(500) NULL,
    `not_before`          DATETIME NULL,
    `not_after`           DATETIME NULL,
    `first_seen_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `acknowledged`        TINYINT(1) NOT NULL DEFAULT 0,
    -- GH #551: a precertificate and its final certificate are two log entries with one
    -- serial number - shown as one row. ct_kind: first (the first scan), renewal, new_name,
    -- new_issuer, or same (another log entry of a certificate already seen).
    `serial_number`       VARCHAR(100) NULL,
    `ct_kind`             VARCHAR(12) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_certificate` (`domain_id`, `crtsh_id`),
    KEY `idx_domain_cert_serial` (`domain_id`, `serial_number`),
    CONSTRAINT `fk_domain_certificates_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Certificates recorded by hand against a domain or subdomain: the ones its
-- checks cannot reach (an internal server, a VPN appliance, a SAML signing or
-- code-signing certificate). Their expiry joins the checked certificates'
-- alerts, calendar entries and Watchtower count. The provider is a Contracts
-- supplier (supplier_id) or, when it is not one, plain text (provider_name).
CREATE TABLE IF NOT EXISTS `domain_manual_certificates` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `domain_id`        INT NOT NULL,
    `purpose`          VARCHAR(255) NOT NULL,         -- the system or purpose it is for
    `cert_type_id`     INT NULL,
    `supplier_id`      INT NULL,
    `provider_name`    VARCHAR(255) NULL,
    `expiry_date`      DATE NOT NULL,
    `url`              VARCHAR(500) NULL,
    `notes`            TEXT NULL,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_dmc_domain` (`domain_id`),
    KEY `idx_dmc_expiry` (`expiry_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The certificate types a recorded certificate can be (Domains → Settings),
-- one list for every company, like the domain statuses.
CREATE TABLE IF NOT EXISTS `domain_certificate_types` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- HTTPS endpoints on an INTERNAL domain (GH #203, slice 2): the host:port whose
-- certificate is checked, switched on per target - never assumed on the domain,
-- its apex or www. The host is the domain or a name under it; the address it
-- resolves to must be in a permitted network, and the port a permitted port
-- (Domains -> Settings -> Internal monitoring), at every connection. The
-- connection goes to the address this server's resolver gave, with the host
-- name kept for SNI and the certificate's name check.
-- Two dates, as for the domain's own health: the last COMPLETED check (one that
-- ran to an answer, a confirmed problem included) and the last HEALTHY one.
-- status: healthy | expiring | problem (the last completed result).
-- incomplete: the latest attempt could not run (a resolver error, a refused
-- address or port) - it says nothing about the target, so the known status stays.
CREATE TABLE IF NOT EXISTS `domain_endpoints` (
    `id`                      INT NOT NULL AUTO_INCREMENT,
    `domain_id`               INT NOT NULL,
    `host`                    VARCHAR(253) NOT NULL,
    `port`                    INT NOT NULL DEFAULT 443,
    `warn_days`               INT NOT NULL DEFAULT 21,     -- certificate warning window
    `trust_profile_id`        INT NULL,                    -- NULL = the server's normal CA bundle
    `http_path`               VARCHAR(500) NULL,           -- GH #243: an optional HTTP check - the path to GET
    `http_expect`             VARCHAR(100) NULL,           -- its expected status codes, e.g. "200, 204"; empty = 200
    `status`                  VARCHAR(12) NULL,
    `incomplete`              TINYINT(1) NOT NULL DEFAULT 0,
    `detail_key`              VARCHAR(40) NULL,            -- why: expired, untrusted, no_answer, network_refused ...
    `detail_params`           TEXT NULL,                   -- JSON for the detail's message
    `address`                 VARCHAR(45) NULL,            -- the address last connected to
    `cert_json`               TEXT NULL,                   -- the certificate last read: subject, issuer, dates, names, checks
    `last_attempt_datetime`   DATETIME NULL,
    `last_completed_datetime` DATETIME NULL,
    `last_healthy_datetime`   DATETIME NULL,
    `created_by`              INT NULL,
    `created_datetime`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`        DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_endpoint` (`domain_id`, `host`, `port`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Expected DNS records (GH #243, #203 slice 3): what each name of an internal
-- domain should hold. No values = the record type only has to exist (an address
-- that changes, say); values = the normalised, sorted set must match exactly.
-- Checked through this server's resolver only, like the rest of an internal domain.
CREATE TABLE IF NOT EXISTS `domain_expected_records` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `domain_id`        INT NOT NULL,
    `host`             VARCHAR(253) NOT NULL,
    `record_type`      VARCHAR(5) NOT NULL,                -- DomainRecordType: A | AAAA | CNAME | NS | SOA
    `expected_values`  TEXT NULL,                          -- one per line; NULL = only that the type exists
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_expected_record` (`domain_id`, `host`, `record_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trust profiles (GH #203, slice 2): an organisation's own certificate
-- authorities, for checking internal certificates. A profile changes WHICH CAs
-- are trusted for an endpoint, never WHETHER the chain and the host name are
-- checked. Domains only, one list for every company; administrators only.
CREATE TABLE IF NOT EXISTS `domain_trust_profiles` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `ca_pem`           MEDIUMTEXT NOT NULL,                -- one or more CA certificates, PEM
    `summary`          VARCHAR(1000) NULL,                 -- each CA's name and expiry, worked out on save
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Domains, joined to the rest of FreeITSM (3.0.0). Four plain links - each is
-- one row per pair, deleted with either side - and the record of which status
-- incident a domain raised. A link carries no company of its own: it is only
-- ever made, and only ever shown, between two records the analyst can already
-- see (includes/domains/links.php).
-- ---------------------------------------------------------------------------

-- The configuration items that depend on a domain: what breaks if it lapses.
CREATE TABLE IF NOT EXISTS `domain_cmdb_objects` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `domain_id`             INT NOT NULL,
    `cmdb_object_id`        INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_cmdb_obj` (`domain_id`, `cmdb_object_id`),
    KEY `ix_dco_cmdb_object` (`cmdb_object_id`),
    CONSTRAINT `fk_dco_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dco_cmdb_object` FOREIGN KEY (`cmdb_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dco_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The Service Status services that run on a domain: the ones a lapsed domain
-- or a failed certificate takes down (Domains -> Settings -> Service Status).
CREATE TABLE IF NOT EXISTS `domain_status_services` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `domain_id`             INT NOT NULL,
    `service_id`            INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_status_service` (`domain_id`, `service_id`),
    KEY `ix_dss_service` (`service_id`),
    CONSTRAINT `fk_dss_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dss_service` FOREIGN KEY (`service_id`) REFERENCES `status_services` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dss_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tickets about a domain, linked from either side (the ticket's reading pane
-- or the domain's page) - the same shape as ticket_cmdb_objects.
CREATE TABLE IF NOT EXISTS `ticket_domains` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `ticket_id`             INT NOT NULL,
    `domain_id`             INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_domain` (`ticket_id`, `domain_id`),
    KEY `ix_ticket_domains_domain` (`domain_id`),
    CONSTRAINT `fk_td_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_td_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_td_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Runbooks: knowledge articles pinned to a domain ("how to move this domain's
-- DNS"), linked from the domain or from the article.
CREATE TABLE IF NOT EXISTS `domain_knowledge_articles` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `domain_id`             INT NOT NULL,
    `article_id`            INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_article` (`domain_id`, `article_id`),
    KEY `ix_dka_article` (`article_id`),
    CONSTRAINT `fk_dka_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dka_article` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dka_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Status incidents a domain raised by itself (Domains -> Settings -> Service
-- Status -> raise automatically). One row per (domain, trigger, fingerprint):
-- the fingerprint carries the date the problem is about, so the same lapse
-- never raises twice, and renewing re-arms it - the domain_alerts_sent rule.
-- resolved_datetime is set when the domain recovers and the incident is closed.
CREATE TABLE IF NOT EXISTS `domain_status_incidents` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `domain_id`         INT NOT NULL,
    `incident_id`       INT NOT NULL,
    `trigger_kind`      VARCHAR(30) NOT NULL,
    `fingerprint`       VARCHAR(100) NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_domain_status_incident` (`domain_id`, `trigger_kind`, `fingerprint`),
    KEY `ix_dsi_incident` (`incident_id`),
    CONSTRAINT `fk_dsi_domain` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dsi_incident` FOREIGN KEY (`incident_id`) REFERENCES `status_incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Cost centres (GH #160, stage 1) - System -> Cost Centres
-- ----------------------------------------------------------
-- The finance department's list, kept here so things can be charged to it later
-- (stage 2: assets and service bookings). Most organisations hold the real list
-- in their accounting system and copy it in by import or through the REST API,
-- so a cost centre is matched on its CODE, never on its id.
--
-- 🔑 Always belongs to ONE company - tenant_id is NOT NULL, unlike most config
-- tables where NULL means "shared". Two companies can both have a 0010.
CREATE TABLE IF NOT EXISTS `cost_centres` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    -- 🔑 TEXT, NEVER A NUMBER. "0010" and "N1414" are both real codes, and a
    -- number column would turn the first into 10. Unique per company, and the
    -- unicode_ci collation makes that check ignore case: n1414 = N1414.
    `code`             VARCHAR(50) NOT NULL,
    `name`             VARCHAR(150) NOT NULL,
    `description`      VARCHAR(500) NULL,
    -- The hierarchy. NULL = top level. Always in the same company - the service
    -- refuses anything else, and refuses a loop.
    `parent_id`        INT NULL,
    -- Inactive = not offered for NEW assignments. Anything already charged to it
    -- keeps it. Retiring, not deleting, is the normal path.
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    -- GH #160 Part B: who answers for it. The owner is a PERSON (users) or a PEOPLE
    -- GROUP (knowledge_user_groups - analysts and portal users alike), never both;
    -- the deputy is a person. A named person must be in the cost centre's company.
    -- People, not analysts: most budget holders have no service desk account.
    `owner_user_id`    INT NULL,
    `owner_group_id`   INT NULL,
    `deputy_user_id`   INT NULL,
    -- GH #614: whom a PO charged here is billed to - printed as Bill to on the PO sent to a
    -- supplier. Both optional; empty = the nearest parent's (CostCentresService::billTo).
    `billing_name`     VARCHAR(150) NULL,
    `billing_address`  VARCHAR(1000) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cost_centres_code` (`tenant_id`, `code`),
    KEY `ix_cost_centres_parent` (`parent_id`),
    KEY `ix_cost_centres_owner` (`owner_user_id`),
    KEY `ix_cost_centres_owner_group` (`owner_group_id`),
    KEY `ix_cost_centres_deputy` (`deputy_user_id`),
    -- SET NULL rather than RESTRICT: the service already refuses to delete a cost
    -- centre that has children, and RESTRICT on a self-reference can block the
    -- company CASCADE below part-way through.
    CONSTRAINT `fk_cost_centres_parent` FOREIGN KEY (`parent_id`) REFERENCES `cost_centres` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_cost_centres_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Chart of accounts (GH #282) - System -> Chart of Accounts.
-- The finance department's account codes: the WHAT of a cost, beside the cost
-- centre's WHO. Built exactly like cost_centres, plus `kind`.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `accounts` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    -- TEXT, never a number: "2.0.3.0.4" and "0010" are real codes. Unique per
    -- company, and the unicode_ci collation makes that check ignore case.
    `code`             VARCHAR(50) NOT NULL,
    `name`             VARCHAR(150) NOT NULL,
    -- expense | fixed_asset | payroll | income (AccountsService::KINDS) - which
    -- section of a project's By-account breakdown the account lands in.
    `kind`             VARCHAR(20) NOT NULL DEFAULT 'expense',
    `description`      VARCHAR(500) NULL,
    -- The hierarchy. NULL = top level. Always in the same company.
    `parent_id`        INT NULL,
    -- Inactive = not offered for NEW assignments; whatever already names it keeps it.
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    -- 6.4.0: the second catalogue's account this one rolls up to (catalogue_accounts), or
    -- NULL. Many to one, same company. No FK: CatalogueAccountsService refuses deleting
    -- a catalogue account that accounts still map to.
    `catalogue_account_id` INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_accounts_code` (`tenant_id`, `code`),
    KEY `ix_accounts_parent` (`parent_id`),
    KEY `ix_accounts_catalogue` (`catalogue_account_id`),
    CONSTRAINT `fk_accounts_parent` FOREIGN KEY (`parent_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_accounts_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- A second account catalogue (6.4.0) - System -> Chart of Accounts -> Second catalogue.
-- Someone else's codes the spending is also reported under (a lender's, the public
-- budget codes); each account maps to one (accounts.catalogue_account_id), many to one.
-- Its name is the setting accounts_catalogue_name. See includes/services/catalogue_accounts.php.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `catalogue_accounts` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NOT NULL,
    `code`             VARCHAR(50) NOT NULL,       -- TEXT, like accounts.code
    `name`             VARCHAR(150) NOT NULL,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_catalogue_accounts_code` (`tenant_id`, `code`),
    CONSTRAINT `fk_catalogue_accounts_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Preference templates (discussion #124) - System -> Preference templates.
-- A named set of preferences captured from somebody's real ones and given to
-- people in one go. See includes/preference_templates.php.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `preference_templates` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `description`      VARCHAR(255) NULL,
    -- JSON: user_preferences key => value, or null for "the built-in default"
    -- (applying a null REMOVES the person's own value). Only the keys of the
    -- sections ticked when it was captured.
    `settings`         LONGTEXT NOT NULL,
    -- 1 = given to every analyst the moment they are created. At most one row.
    `for_new_analysts` TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Leases (3.5.0) - Assets -> Leases. A lease agreement, its schedules (each with
-- its own dates and cost), and the assets on each schedule with what became of
-- them. See includes/leases.php.
-- ----------------------------------------------------------

-- What became of a leased asset. A configurable list (Assets -> Settings ->
-- Leasing). `kind`: 'active' = still on lease (counts towards Due back);
-- 'closed' = finished with (returned, bought out).
CREATE TABLE IF NOT EXISTS `lease_outcomes` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `kind`             VARCHAR(10) NOT NULL DEFAULT 'active',
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`    INT NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `lease_outcomes` (`id`, `name`, `kind`, `is_default`, `display_order`) VALUES
    (1, 'On lease',   'active', 1, 1),
    (2, 'Extended',   'active', 0, 2),
    (3, 'Returned',   'closed', 0, 3),
    (4, 'Bought out', 'closed', 0, 4);

-- The agreement. Scoped data like assets: NULL tenant = the Default company.
CREATE TABLE IF NOT EXISTS `leases` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `name`             VARCHAR(200) NOT NULL,
    `reference`        VARCHAR(100) NULL,     -- the lessor's agreement number
    `supplier_id`      INT NULL,              -- the lessor (shared supplier list)
    `cost_centre_id`   INT NULL,              -- GH #160: one of the lease's company's
    `contract_id`      INT NULL,              -- optional, in the same company
    `notice_days`      INT NULL,              -- notice the lessor needs before an end date
    `notes`            TEXT NULL,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_leases_tenant` (`tenant_id`),
    KEY `ix_leases_supplier` (`supplier_id`),
    KEY `ix_leases_cost_centre` (`cost_centre_id`),
    KEY `ix_leases_contract` (`contract_id`),
    CONSTRAINT `fk_leases_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_leases_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_leases_cost_centre` FOREIGN KEY (`cost_centre_id`) REFERENCES `cost_centres` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_leases_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A group of kit on one agreement with its own dates and cost - 10 PCs from one
-- date, 10 monitors from another. A simple lease has one.
CREATE TABLE IF NOT EXISTS `lease_schedules` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `lease_id`         INT NOT NULL,
    `name`             VARCHAR(200) NULL,
    `reference`        VARCHAR(100) NULL,     -- the lessor's schedule number
    `start_date`       DATE NULL,
    `end_date`         DATE NULL,
    `cost`             DECIMAL(18,2) NULL,
    `cost_period`      VARCHAR(10) NOT NULL DEFAULT 'month',   -- month | quarter | year | total
    `currency`         VARCHAR(3) NULL,
    `order_number`     VARCHAR(100) NULL,
    `notes`            TEXT NULL,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_lease_schedules_lease` (`lease_id`),
    KEY `ix_lease_schedules_end` (`end_date`),
    CONSTRAINT `fk_lease_schedules_lease` FOREIGN KEY (`lease_id`) REFERENCES `leases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An asset on a schedule. start_date / end_date are the asset's OWN dates when
-- they differ from the schedule's (extending one laptop); NULL = the schedule's.
-- The asset's lease_start / lease_expiry are kept in step with the effective dates.
CREATE TABLE IF NOT EXISTS `lease_assets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `schedule_id`      INT NOT NULL,
    `asset_id`         INT NOT NULL,
    `outcome_id`       INT NULL,
    `start_date`       DATE NULL,
    `end_date`         DATE NULL,
    `outcome_date`     DATE NULL,             -- when it was returned / bought out
    `notes`            VARCHAR(500) NULL,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lease_assets` (`schedule_id`, `asset_id`),
    KEY `ix_lease_assets_asset` (`asset_id`),
    KEY `ix_lease_assets_outcome` (`outcome_id`),
    CONSTRAINT `fk_lease_assets_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `lease_schedules` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_lease_assets_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_lease_assets_outcome` FOREIGN KEY (`outcome_id`) REFERENCES `lease_outcomes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- System -> Photo Album: a webcam photo turned into ASCII art, in the browser.
-- 🔑 The PHOTO is never sent here - only the art (text), its colours when the
-- Colour palette is used, and a small JPEG of the art for the album grid.
-- Personal: each analyst sees and deletes only their own.
CREATE TABLE IF NOT EXISTS `photo_album` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    `title`            VARCHAR(150) NOT NULL,
    `style`            VARCHAR(20) NOT NULL DEFAULT 'braille',  -- braille | classic | blocks
    `palette`          VARCHAR(20) NOT NULL DEFAULT 'green',    -- green | amber | paper | colour
    `width_chars`      SMALLINT NOT NULL,
    `height_chars`     SMALLINT NOT NULL,
    `art`              MEDIUMTEXT NOT NULL,                     -- the characters, one line per row
    `colours`          MEDIUMTEXT NULL,                         -- base64 RGB, 3 bytes per character; Colour palette only
    `thumbnail`        MEDIUMTEXT NOT NULL,                     -- data:image/jpeg;base64 of the art, for the album grid
    `created_datetime` DATETIME NOT NULL,                       -- UTC
    PRIMARY KEY (`id`),
    KEY `ix_photo_album_analyst` (`analyst_id`, `created_datetime`),
    CONSTRAINT `fk_photo_album_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Projects (3.2.0). Design: docs/design/projects.md.
-- ----------------------------------------------------------
-- A project is a CONTAINER over ordinary tasks (tasks.project_id), not a second
-- task system. Scoped data like tickets: NULL tenant_id = the Default company.
CREATE TABLE IF NOT EXISTS `projects` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NULL,
    `location_id`       INT NULL,   -- GH #311: System -> Locations, the record's company's or a shared one (fk added by db_verify)
    `name`              VARCHAR(200) NOT NULL,
    `summary`           TEXT NULL,                        -- a paragraph: what and why
    `goal`              VARCHAR(500) NULL,                -- one sentence: what "done" means
    -- A key into the code-defined presets (includes/projects/methodologies.php).
    -- A LENS over one data model: switching it converts and deletes nothing.
    `methodology`       VARCHAR(20) NOT NULL DEFAULT 'simple',   -- simple | staged | agile
    `status`            VARCHAR(20) NOT NULL DEFAULT 'proposed', -- proposed | active | on_hold | closed | cancelled
    -- 'auto' = worked out from the plan; anything else is a person's call, and
    -- health_note says why.
    `health`            VARCHAR(10) NOT NULL DEFAULT 'auto',     -- auto | green | amber | red
    `health_note`       VARCHAR(500) NULL,
    `priority`          VARCHAR(10) NOT NULL DEFAULT 'medium',  -- 3.3.0: low | medium | high | critical (the words are a setting)
    `visibility`        VARCHAR(10) NOT NULL DEFAULT 'everyone', -- 3.3.0: everyone | members (includes/projects/visibility.php)
    `report_schedule`   VARCHAR(12) NOT NULL DEFAULT 'off',      -- 3.3.0: off | weekly | fortnightly | monthly - a draft report each period
    `report_schedule_kind` VARCHAR(20) NOT NULL DEFAULT 'highlight', -- highlight | checkpoint | exception
    `owner_analyst_id`  INT NULL,                         -- the project manager
    `start_date`        DATE NULL,
    `target_end_date`   DATE NULL,
    `actual_end_date`   DATE NULL,
    -- The project's identity on its card: a colour from a fixed palette and an
    -- icon key from a fixed set (validated by the service, never free CSS/SVG).
    `colour`            VARCHAR(20) NOT NULL DEFAULT 'coral',
    `icon`              VARCHAR(30) NOT NULL DEFAULT 'rocket',
    -- Phase 2. The business case (Staged projects - reviewed at every gate) and
    -- the tailoring: which tools this project uses, as JSON, against its method's
    -- defaults. NULL = the method's defaults.
    `business_case`     TEXT NULL,
    `tailoring`         VARCHAR(500) NULL,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_datetime`   DATETIME NULL,
    -- What the alert scan last SAW (includes/projects/alerts.php): the health
    -- shown and the tolerance breaches, so an alert fires on a change only and
    -- re-arms once it clears. NULL health = never scanned: the first scan only
    -- records, so an upgrade does not ring every bell at once.
    `alert_health`      VARCHAR(10) NULL,
    `alert_exceptions`  VARCHAR(100) NULL,
    -- The project's budget currency (ISO 4217), stamped when it is created and
    -- never derived on read: changing the install's default later must not
    -- relabel a budget that already exists (includes/projects/budget.php).
    `currency`          CHAR(3) NULL,
    -- The chart of accounts (#282): where this project's spending counts when a
    -- budget line names no account (other_account_id) and where its time counts
    -- (labour_account_id). NULL = the install default for its company, by code.
    `labour_account_id` INT NULL,
    `other_account_id`  INT NULL,
    -- Intake and approval (3.3.0) - includes/projects/intake.php. The case for
    -- the project is business_case; these are the proposal's own figures, who
    -- proposed it when that was not an analyst (a form), and the approval.
    -- approval_status: NULL = needs none (and every project before 3.3.0),
    -- pending, approved, rejected.
    `estimated_cost`    DECIMAL(18,2) NULL,
    `estimated_benefit` TEXT NULL,
    `approval_status`   VARCHAR(10) NULL,
    `approval_by_id`    INT NULL,
    `approval_datetime` DATETIME NULL,
    `approval_notes`    TEXT NULL,
    `form_submission_id` INT NULL,
    `proposed_by_name`  VARCHAR(200) NULL,
    `proposed_by_email` VARCHAR(255) NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (#1297)
    -- 6.4.0: the number in the organisation's own format (includes/projects/numbering.php).
    -- NULL until issued, then never changed. Unique: two projects never share one.
    `number`            VARCHAR(80) NULL,
    `number_issued_datetime` DATETIME NULL,
    -- 6.4.0: the project this one sits inside (includes/projects/hierarchy.php), at most
    -- 4 levels deep. No foreign key on purpose: a parent with sub-projects cannot be
    -- deleted (the service refuses), so nothing is ever silently orphaned.
    `parent_project_id` INT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_projects_number` (`number`),
    KEY `idx_projects_parent` (`parent_project_id`),
    KEY `idx_projects_tenant` (`tenant_id`),
    KEY `idx_projects_approval` (`approval_status`),
    KEY `idx_projects_status` (`status`),
    KEY `idx_projects_owner` (`owner_analyst_id`),
    KEY `idx_projects_location` (`location_id`),
    CONSTRAINT `fk_projects_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_projects_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_projects_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_projects_approval_by` FOREIGN KEY (`approval_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    KEY `ix_projects_labour_account` (`labour_account_id`),
    KEY `ix_projects_other_account` (`other_account_id`),
    CONSTRAINT `fk_projects_submission` FOREIGN KEY (`form_submission_id`) REFERENCES `form_submissions` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_projects_labour_account` FOREIGN KEY (`labour_account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_projects_other_account` FOREIGN KEY (`other_account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Budget lines (3.2.0) - includes/projects/budget.php. Planned and actual per
-- line, in the PROJECT's currency. A line can name a contract (its value is
-- the actual unless one is typed, and only when the currencies match) and a
-- cost centre of the project's company. Labour is not a line: it is worked
-- out from the time logged on the project's tasks.
CREATE TABLE IF NOT EXISTS `project_budget_lines` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `title`            VARCHAR(200) NOT NULL,
    `category`         VARCHAR(20) NOT NULL DEFAULT 'other',   -- hardware | software | services | labour | travel | other
    `planned_amount`   DECIMAL(18,2) NULL,
    `actual_amount`    DECIMAL(18,2) NULL,
    `contract_id`      INT NULL,
    `cost_centre_id`   INT NULL,
    `notes`            VARCHAR(500) NULL,
    `planned_date`     DATE NULL,                              -- 3.3.0: when the money is expected to go out
    `spent_date`       DATE NULL,                              -- 3.3.0: when it went out
    `forecast_amount`  DECIMAL(18,2) NULL,                     -- 3.3.0: expected final cost; NULL = the larger of planned and actual
    `account_split`    VARCHAR(10) NULL,                       -- #282: how the editor shows a split - 'percent' | 'amount'; the rows always hold percentages
    `task_id`          INT NULL,                               -- a cost of one task of the project (top-level); NULL = the project as a whole
    `position`         INT NOT NULL DEFAULT 0,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_pbl_project` (`project_id`),
    KEY `ix_pbl_task` (`task_id`),
    CONSTRAINT `fk_pbl_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pbl_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE SET NULL,   -- a deleted task's cost stays in the budget
    CONSTRAINT `fk_pbl_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pbl_cost_centre` FOREIGN KEY (`cost_centre_id`) REFERENCES `cost_centres` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The accounts a budget line counts in (#282, slice 2). One account = one row at
-- 100; a split = several rows adding up to 100. Always percentages, so planned,
-- actual and forecast are split the same way; "split by amount" is converted to
-- percentages of the line when it is saved (project_budget_lines.account_split
-- remembers which the editor shows). A line with no rows counts in the project's
-- other_account_id. An account is never deleted while a row names it.
CREATE TABLE IF NOT EXISTS `project_budget_line_accounts` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `line_id`     INT NOT NULL,
    `account_id`  INT NOT NULL,
    `percent`     DECIMAL(9,6) NOT NULL,
    `position`    INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pbla_line_account` (`line_id`, `account_id`),
    KEY `ix_pbla_account` (`account_id`),
    CONSTRAINT `fk_pbla_line` FOREIGN KEY (`line_id`) REFERENCES `project_budget_lines` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pbla_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The accounts the time on a task counts in (#282, slice 3), as DATED VERSIONS: each
-- change of a task's split is a version from that day (a second change the same day
-- replaces it). A version with no shares = "no account" (the project's account for
-- time). Projects -> Settings -> Budget says whether every hour follows the latest
-- version (the default) or the one in force on the day it was logged. A subtask with
-- no versions of its own follows its parent's. Shares are percentages adding up to 100.
CREATE TABLE IF NOT EXISTS `task_account_versions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `task_id`          INT NOT NULL,
    `effective_from`   DATE NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tav_task_from` (`task_id`, `effective_from`),
    CONSTRAINT `fk_tav_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `task_account_shares` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `version_id`  INT NOT NULL,
    `account_id`  INT NOT NULL,
    `percent`     DECIMAL(9,6) NOT NULL,
    `position`    INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tas_version_account` (`version_id`, `account_id`),
    KEY `ix_tas_account` (`account_id`),
    CONSTRAINT `fk_tas_version` FOREIGN KEY (`version_id`) REFERENCES `task_account_versions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tas_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money a project brings in (#282, slice 4): a charge back to a client, grant
-- funding. Beside the budget lines, NEVER added to them - the budget is costs; the
-- Budget tab shows income on its own and "income less costs". In the project's
-- currency. account_id: an Income account of the project's company (kind income).
CREATE TABLE IF NOT EXISTS `project_income_lines` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `title`            VARCHAR(200) NOT NULL,
    `planned_amount`   DECIMAL(18,2) NULL,
    `received_amount`  DECIMAL(18,2) NULL,
    `planned_date`     DATE NULL,
    `received_date`    DATE NULL,
    `account_id`       INT NULL,
    `notes`            VARCHAR(500) NULL,
    `position`         INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_pil_project` (`project_id`),
    KEY `ix_pil_account` (`account_id`),
    CONSTRAINT `fk_pil_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pil_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Project reports (3.2.0) - the AI project manager's drafts and people's own
-- reports. kind: briefing (the Overview's "Brief me" - the latest one is shown)
-- | highlight | exception | checkpoint. status: draft | approved. The AI
-- PROPOSES, a person approves: ai_drafted says the AI wrote it, ai_edited that
-- a person has since changed it, and only approved reports are final.
CREATE TABLE IF NOT EXISTS `project_reports` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `project_id`        INT NOT NULL,
    `kind`              VARCHAR(20) NOT NULL,
    `title`             VARCHAR(200) NOT NULL,
    `body`              MEDIUMTEXT NULL,
    `status`            VARCHAR(10) NOT NULL DEFAULT 'draft',
    `ai_drafted`        TINYINT(1) NOT NULL DEFAULT 0,
    `ai_edited`         TINYINT(1) NOT NULL DEFAULT 0,
    `ai_model`          VARCHAR(120) NULL,
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_by_id`     INT NULL,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `approved_by_id`    INT NULL,
    `approved_datetime` DATETIME NULL,
    `sent_datetime`     DATETIME NULL,                         -- 3.3.0: last emailed
    `sent_by_id`        INT NULL,
    `sent_to`           TEXT NULL,                             -- every address it has gone to, comma-separated
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_prep_project` (`project_id`, `kind`),
    CONSTRAINT `fk_prep_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hourly rates for labour (3.2.0), each from a date. Time logged on a day is
-- priced at the rate in force THAT day, so raising a rate never re-prices the
-- past. scope: default (ref_id NULL, the install's currency) | project
-- (ref_id = project, its currency) | analyst (ref_id = analyst, the install's
-- currency). Which scopes count is Projects -> Settings -> Budget.
CREATE TABLE IF NOT EXISTS `project_labour_rates` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `scope`            VARCHAR(10) NOT NULL,
    `ref_id`           INT NULL,
    `hourly_rate`      DECIMAL(12,2) NOT NULL,
    `effective_from`   DATE NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `ix_plr_scope` (`scope`, `ref_id`, `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The TIME BOXES of a project. One table for phases, stages and sprints, because
-- they are the same thing seen through different methods - which is what makes
-- switching method safe: nothing has to be converted.
CREATE TABLE IF NOT EXISTS `project_stages` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `project_id`        INT NOT NULL,
    `kind`              VARCHAR(10) NOT NULL DEFAULT 'phase',    -- phase | stage | sprint
    `name`              VARCHAR(150) NOT NULL,
    `goal`              VARCHAR(500) NULL,
    `start_date`        DATE NULL,
    `end_date`          DATE NULL,
    `position`          INT NOT NULL DEFAULT 0,
    `status`            VARCHAR(10) NOT NULL DEFAULT 'planned',  -- planned | active | closed
    -- The gate at the end of a stage (Staged projects): go | go_with_conditions | stop.
    `gate_decision`         VARCHAR(20) NULL,
    `gate_notes`            TEXT NULL,
    `gate_decided_by`       INT NULL,
    `gate_decided_datetime` DATETIME NULL,
    `gate_kind`         VARCHAR(10) NOT NULL DEFAULT 'standard',   -- 3.3.0: standard | golive (a go-live gate starts with its own checklist)
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_project_stages_project` (`project_id`, `position`),
    CONSTRAINT `fk_project_stages_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A project's history: who changed what, when. Method switches, status changes
-- and health overrides always land here.
CREATE TABLE IF NOT EXISTS `project_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `source`           VARCHAR(20) NOT NULL DEFAULT 'app',   -- app | api | demo
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `idx_project_audit_project` (`project_id`, `created_datetime`),
    CONSTRAINT `fk_project_audit_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Projects joined to the rest of FreeITSM (3.2.0). One join table per kind -
-- the Domains pattern - so every link is a real FK that cascades with either
-- side, and permission checks stay per module (includes/projects/links.php).
CREATE TABLE IF NOT EXISTS `project_assets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `asset_id`              INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pas_pair` (`project_id`, `asset_id`),
    KEY `ix_pas_target` (`asset_id`),
    CONSTRAINT `fk_pas_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pas_target` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pas_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_changes` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `change_id`             INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pch_pair` (`project_id`, `change_id`),
    KEY `ix_pch_target` (`change_id`),
    CONSTRAINT `fk_pch_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pch_target` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pch_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_tickets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `ticket_id`             INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ptk_pair` (`project_id`, `ticket_id`),
    KEY `ix_ptk_target` (`ticket_id`),
    CONSTRAINT `fk_ptk_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ptk_target` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ptk_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_contracts` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `contract_id`           INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pco_pair` (`project_id`, `contract_id`),
    KEY `ix_pco_target` (`contract_id`),
    CONSTRAINT `fk_pco_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pco_target` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pco_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_cmdb_objects` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `cmdb_object_id`        INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pcm_pair` (`project_id`, `cmdb_object_id`),
    KEY `ix_pcm_target` (`cmdb_object_id`),
    CONSTRAINT `fk_pcm_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pcm_target` FOREIGN KEY (`cmdb_object_id`) REFERENCES `cmdb_objects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pcm_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_knowledge_articles` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `article_id`            INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pka_pair` (`project_id`, `article_id`),
    KEY `ix_pka_target` (`article_id`),
    CONSTRAINT `fk_pka_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pka_target` FOREIGN KEY (`article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pka_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Projects 3.3.0: the problems a project exists to fix (or that it caused).
CREATE TABLE IF NOT EXISTS `project_problems` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `problem_id`            INT NOT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ppr_pair` (`project_id`, `problem_id`),
    KEY `ix_ppr_target` (`problem_id`),
    CONSTRAINT `fk_ppr_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ppr_target` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ppr_analyst` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Project numbering (6.4.0) - includes/projects/numbering.php ----
-- The lists a number is built from (Department, Plan...), install-wide like project roles.
CREATE TABLE IF NOT EXISTS `project_number_lists` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_project_number_lists_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A list's values: the CODE goes into the number (IT), the label is what people read.
-- A value a project uses is switched off, never deleted.
CREATE TABLE IF NOT EXISTS `project_number_list_values` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `list_id`           INT NOT NULL,
    `code`              VARCHAR(20) NOT NULL,
    `label`             VARCHAR(100) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pnlv_list_code` (`list_id`, `code`),
    CONSTRAINT `fk_pnlv_list` FOREIGN KEY (`list_id`) REFERENCES `project_number_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each project's chosen value per list.
CREATE TABLE IF NOT EXISTS `project_number_values` (
    `project_id`        INT NOT NULL,
    `list_id`           INT NOT NULL,
    `value_id`          INT NOT NULL,
    PRIMARY KEY (`project_id`, `list_id`),
    KEY `ix_pnv_value` (`value_id`),
    CONSTRAINT `fk_pnv_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pnv_list` FOREIGN KEY (`list_id`) REFERENCES `project_number_lists` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pnv_value` FOREIGN KEY (`value_id`) REFERENCES `project_number_list_values` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One counter per scope and year ("y2027|1=5"): no AUTO_INCREMENT id on purpose -
-- counter_key as the PK is what lets the claim be ONE statement (the ticket numbering design).
CREATE TABLE IF NOT EXISTS `project_number_counters` (
    `counter_key`       VARCHAR(190) NOT NULL,
    `next_value`        BIGINT NOT NULL DEFAULT 1,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`counter_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================
-- LOGISTICS (#554, wiki Asset-Logistics-Design): shipments - one consignment, one tracking
-- reference - In, Out or Transfer (between two FreeITSM Locations), with the assets in them,
-- a courier (a Supplier) and one of its services, a purpose and a state. The service is the
-- only writer: includes/services/logistics.php.
-- ==========================================================

-- A courier's service ("Blue Dart - Express"): the courier is a Supplier (Contracts), so no
-- courier list of its own. tracking_url holds {ref} where the tracking reference goes.
CREATE TABLE IF NOT EXISTS `logistics_services` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `supplier_id`      INT NOT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `tracking_url`     VARCHAR(500) NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `idx_logistics_services_supplier` (`supplier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Why something is shipped, per direction (in | out | transfer). needs_ack: the person must
-- acknowledge receipt before the shipment can close (agreed 21 Dec: per purpose, off by default).
CREATE TABLE IF NOT EXISTS `logistics_purposes` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `direction`        VARCHAR(10) NOT NULL,
    `needs_ack`        TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- States carry a fixed MEANING the module acts on, so they can be renamed and added to:
-- draft | ready | in_transit | delivered (the courier says so) | received (physically, by
-- your staff) | exception | closed | cancelled. asset_status_id: what the shipment's assets'
-- status becomes on reaching it (NULL = leave it).
CREATE TABLE IF NOT EXISTS `logistics_states` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(60) NOT NULL,
    `meaning`          VARCHAR(20) NOT NULL,
    `asset_status_id`  INT NULL,
    `colour`           VARCHAR(7) NULL,
    `is_default`       TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A shipment. Each end is a Location, a person or a typed address (from_type / to_type).
-- received_applied: the assets' Location / holder were changed on receipt - once.
CREATE TABLE IF NOT EXISTS `logistics_shipments` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NULL,
    `direction`             VARCHAR(10) NOT NULL,
    `purpose_id`            INT NULL,
    `state_id`              INT NULL,
    `mode`                  VARCHAR(20) NULL,
    `title`                 VARCHAR(200) NULL,
    `from_type`             VARCHAR(10) NULL,
    `from_location_id`      INT NULL,
    `from_user_id`          INT NULL,
    `from_address`          VARCHAR(1000) NULL,
    `to_type`               VARCHAR(10) NULL,
    `to_location_id`        INT NULL,
    `to_user_id`            INT NULL,
    `to_address`            VARCHAR(1000) NULL,
    `service_id`            INT NULL,
    `supplier_id`           INT NULL,
    `tracking_ref`          VARCHAR(100) NULL,
    `dispatched_date`       DATE NULL,
    `expected_date`         DATE NULL,
    `delivered_date`        DATE NULL,
    `received_date`         DATE NULL,
    `acknowledged_datetime` DATETIME NULL,
    `received_applied`      TINYINT(1) NOT NULL DEFAULT 0,
    `notes`                 TEXT NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL,
    `updated_datetime`      DATETIME NULL,
    `closed_datetime`       DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `idx_logistics_shipments_tenant` (`tenant_id`),
    KEY `idx_logistics_shipments_state` (`state_id`),
    KEY `idx_logistics_shipments_tracking` (`tracking_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The assets in a shipment.
CREATE TABLE IF NOT EXISTS `logistics_shipment_assets` (
    `shipment_id`      INT NOT NULL,
    `asset_id`         INT NOT NULL,
    `added_datetime`   DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`shipment_id`, `asset_id`),
    KEY `idx_logistics_shipment_assets_asset` (`asset_id`),
    CONSTRAINT `fk_logistics_shipment_assets_shipment` FOREIGN KEY (`shipment_id`) REFERENCES `logistics_shipments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to a shipment, field by field.
CREATE TABLE IF NOT EXISTS `logistics_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `shipment_id`      INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `created_datetime` DATETIME NOT NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `idx_logistics_audit_shipment` (`shipment_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a shipment is linked to (22 Dec 2026, the design's "Linked to"): a ticket, a purchase
-- order or a Starters & leavers case - LogisticsService::LINK_TYPES. Each side is shown on the
-- other (the ticket's Links strip, the PO and case pages).
CREATE TABLE IF NOT EXISTS `logistics_shipment_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `shipment_id`      INT NOT NULL,
    `entity_type`      VARCHAR(30) NOT NULL,
    `entity_id`        INT NOT NULL,
    `linked_by`        INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_logistics_links` (`shipment_id`, `entity_type`, `entity_id`),
    KEY `idx_logistics_links_entity` (`entity_type`, `entity_id`),
    CONSTRAINT `fk_logistics_links_shipment` FOREIGN KEY (`shipment_id`) REFERENCES `logistics_shipments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Purchase orders (6.10.0, discussion #559) - includes/services/purchase_orders.php ----
-- Statuses carry a fixed STAGE the module acts on (like change_statuses.stage), so they can
-- be renamed and added to without breaking anything: new | documents | approval | returned |
-- rejected | approved | archived.
CREATE TABLE IF NOT EXISTS `purchase_order_statuses` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `stage`             VARCHAR(20) NOT NULL DEFAULT 'new',
    `colour`            VARCHAR(7) NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `tenant_id`         INT NULL,   -- discussion #603: NULL = shared by every company; set = that company's own (it hides shared ones in tenant_config_hidden, entity_type 'po_status')
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_po_statuses_tenant` (`tenant_id`),
    CONSTRAINT `fk_po_statuses_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #603: the roles another organisation can have on a PO (Purchase orders ->
-- Settings -> Organisation roles). Seeded: Reseller, Manufacturer, Service provider,
-- Installer, Finance company.
CREATE TABLE IF NOT EXISTS `purchase_order_org_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A purchase order: received (someone sent it to us) or issued (we sent it). The other
-- party is a supplier, a customer company (tenant) and optionally a person there - the
-- same party model as contracts (includes/contract_party.php) - or a one-off organisation
-- named on the PO itself (party_type other), which @acelr22 asked for.
CREATE TABLE IF NOT EXISTS `purchase_orders` (
    `id`                       INT NOT NULL AUTO_INCREMENT,
    `tenant_id`                INT NULL,
    `number`                   VARCHAR(80) NULL,
    `number_issued_datetime`   DATETIME NULL,
    `direction`                VARCHAR(10) NOT NULL DEFAULT 'received',   -- received | issued
    `party_type`               VARCHAR(10) NOT NULL DEFAULT 'supplier',   -- supplier | customer | other
    `supplier_id`              INT NULL,
    `customer_tenant_id`       INT NULL,
    `customer_user_id`         INT NULL,
    `party_name`               VARCHAR(255) NULL,                          -- a one-off organisation (party_type other)
    `their_reference`          VARCHAR(100) NULL,
    `po_date`                  DATE NULL,
    `title`                    VARCHAR(255) NOT NULL,
    `notes`                    TEXT NULL,
    `currency`                 VARCHAR(3) NOT NULL DEFAULT 'GBP',
    `total`                    DECIMAL(18,2) NULL,
    `status_id`                INT NULL,
    `status_changed_datetime`  DATETIME NULL,                              -- when it entered its status: what Overdue counts from
    `cost_centre_id`           INT NULL,
    `contract_id`              INT NULL,
    `files_folder_id`          INT NULL,
    `original_item_id`         INT NULL,                                   -- the original PO document (files_items), locked: never replaced
    `registered_by_analyst_id` INT NULL,
    `requested_by_user_id`     INT NULL,   -- 7.0.0 stage 2: the person who asked for it; a manager step uses their manager
    `category_id`              INT NULL,   -- 7.0.0 stage 2: purchase_order_categories
    `expected_delivery_date`   DATE NULL,  -- 7.0.0 stage 2: on the Calendar when Settings -> General says so
    `tax_rate_id`              INT NULL,            -- 7.0.0 stage 3: the rate on the total (line items off); NULL = no tax
    `tax_percent`              DECIMAL(7,3) NULL,   -- the rate's percent, copied: a rate changed later never changes an old PO
    `total_net`                DECIMAL(18,2) NULL,  -- net and tax, stored; `total` stays the gross (what it costs)
    `total_tax`                DECIMAL(18,2) NULL,
    `prices_include_tax`       TINYINT(1) NULL,     -- how its amounts were typed (Settings -> Tax rates), stamped on the PO
    `budget_id`                INT NULL,            -- 7.0.0 stage 3: purchase_order_budgets - issued POs only, same currency
    `actual_cost`              DECIMAL(18,2) NULL,  -- 7.0.0 stage 3 (#533): what it finally cost, gross...
    `actual_net`               DECIMAL(18,2) NULL,  --   ...and net (split by the PO's own net/total ratio)
    `delivered_date`           DATE NULL,           -- stamped when it reaches a Delivered status: what budgets count as spent
    `main_contact_id`          INT NULL,            -- discussion #603: the supplier's contact for this PO (Send offers them first)
    `created_datetime`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`         DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`                  TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_purchase_orders_number` (`number`),
    KEY `idx_purchase_orders_tenant` (`tenant_id`),
    KEY `idx_purchase_orders_status` (`status_id`),
    KEY `idx_purchase_orders_supplier` (`supplier_id`),
    KEY `idx_purchase_orders_customer` (`customer_tenant_id`),
    KEY `idx_purchase_orders_cost_centre` (`cost_centre_id`),
    KEY `idx_purchase_orders_contract` (`contract_id`),
    KEY `idx_purchase_orders_date` (`po_date`),
    KEY `idx_purchase_orders_category` (`category_id`),
    KEY `idx_purchase_orders_requested_by` (`requested_by_user_id`),
    KEY `idx_purchase_orders_budget` (`budget_id`),
    KEY `idx_purchase_orders_main_contact` (`main_contact_id`),
    CONSTRAINT `fk_purchase_orders_status` FOREIGN KEY (`status_id`) REFERENCES `purchase_order_statuses` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_purchase_orders_main_contact` FOREIGN KEY (`main_contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #603: the other organisations involved in a PO besides the one it is with - a
-- reseller, the manufacturer, an installer - each with a role and, optionally, a contact. Only
-- the PO's own supplier is paid on it (answer 1a): these carry no money. A directory supplier
-- (supplier_id) or a one-off typed on the PO (name + contact_* until Add to suppliers).
CREATE TABLE IF NOT EXISTS `purchase_order_parties` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `purchase_order_id` INT NOT NULL,
    `role_id`           INT NULL,
    `supplier_id`       INT NULL,
    `name`              VARCHAR(255) NULL,
    `contact_id`        INT NULL,
    `contact_name`      VARCHAR(150) NULL,
    `contact_email`     VARCHAR(255) NULL,
    `contact_phone`     VARCHAR(50) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_po_parties_po` (`purchase_order_id`),
    KEY `idx_po_parties_supplier` (`supplier_id`),
    KEY `idx_po_parties_role` (`role_id`),
    KEY `idx_po_parties_contact` (`contact_id`),
    CONSTRAINT `fk_po_parties_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_po_parties_role` FOREIGN KEY (`role_id`) REFERENCES `purchase_order_org_roles` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_po_parties_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_po_parties_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional line items (Purchase orders -> Settings -> Use line items).
CREATE TABLE IF NOT EXISTS `purchase_order_lines` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `purchase_order_id` INT NOT NULL,
    `line_no`           INT NOT NULL DEFAULT 1,
    `description`       VARCHAR(500) NOT NULL,
    `quantity`          DECIMAL(12,2) NOT NULL DEFAULT 1,
    `unit_price`        DECIMAL(18,2) NOT NULL DEFAULT 0,
    `line_total`        DECIMAL(18,2) NOT NULL DEFAULT 0,   -- quantity x unit price, as typed (net or gross - see the PO)
    `tax_rate_id`       INT NULL,             -- 7.0.0 stage 3
    `tax_percent`       DECIMAL(7,3) NULL,
    `line_net`          DECIMAL(18,2) NULL,
    `line_tax`          DECIMAL(18,2) NULL,
    `received_qty`      DECIMAL(12,2) NULL,   -- 7.0.0 stage 3: how many arrived (Settings -> General, "Received quantity per line")
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_po_lines_po` (`purchase_order_id`, `line_no`),
    CONSTRAINT `fk_po_lines_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who changed what, when - the Domains audit pattern.
CREATE TABLE IF NOT EXISTS `purchase_order_audit` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `purchase_order_id` INT NOT NULL,
    `analyst_id`        INT NULL,
    `field_name`        VARCHAR(100) NOT NULL,
    `old_value`         VARCHAR(1000) NULL,
    `new_value`         VARCHAR(1000) NULL,
    `source`            VARCHAR(20) NOT NULL DEFAULT 'app',   -- app | api | ai
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_po_audit_po` (`purchase_order_id`, `created_datetime`),
    CONSTRAINT `fk_po_audit_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Links to the records a PO was bought for or bought: ticket | change | project | asset |
-- software_licence | consumable_delivery. Each side's own permissions decide what shows.
CREATE TABLE IF NOT EXISTS `purchase_order_links` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `purchase_order_id` INT NOT NULL,
    `entity_type`       VARCHAR(30) NOT NULL,
    `entity_id`         INT NOT NULL,
    `linked_by`         INT NULL,
    `line_id`           INT NULL,             -- 7.0.0 stage 3: the line an asset or a stock delivery was made from
    `quantity`          DECIMAL(12,2) NULL,   --   ...and how many of it (a stock delivery)
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_po_links` (`purchase_order_id`, `entity_type`, `entity_id`),
    KEY `idx_po_links_entity` (`entity_type`, `entity_id`),
    CONSTRAINT `fk_po_links_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PO numbering: the shared NumberingEngine (includes/numbering_engine.php), same shape as
-- the project_number_* tables.
CREATE TABLE IF NOT EXISTS `purchase_order_number_lists` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_number_list_values` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `list_id`           INT NOT NULL,
    `code`              VARCHAR(20) NOT NULL,
    `label`             VARCHAR(100) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_ponlv_list` (`list_id`),
    CONSTRAINT `fk_ponlv_list` FOREIGN KEY (`list_id`) REFERENCES `purchase_order_number_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_number_values` (
    `purchase_order_id` INT NOT NULL,
    `list_id`           INT NOT NULL,
    `value_id`          INT NOT NULL,
    PRIMARY KEY (`purchase_order_id`, `list_id`),
    KEY `ix_ponv_value` (`value_id`),
    CONSTRAINT `fk_ponv_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ponv_list` FOREIGN KEY (`list_id`) REFERENCES `purchase_order_number_lists` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ponv_value` FOREIGN KEY (`value_id`) REFERENCES `purchase_order_number_list_values` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_number_counters` (
    `counter_key`       VARCHAR(190) NOT NULL,
    `next_value`        BIGINT NOT NULL DEFAULT 1,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`counter_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- PO budgets (7.0.0 stage 3, discussion #533): named pools within a budget year,
-- each optionally tied to a cost centre (Ed, 19 Dec 2026 - wiki Purchase-Orders-Design,
-- "Stage 3"). includes/services/purchase_order_budgets.php. The id (`code`) comes from the
-- shared NumberingEngine with its own lists, values and counters below; for budgets the
-- counter may be left out (BDGT-2026-SW_LIC) and a clash is then refused.
CREATE TABLE IF NOT EXISTS `purchase_order_budgets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NULL,
    `code`                  VARCHAR(80) NULL,        -- issued once by the numbering builder, never changed
    `code_issued_datetime`  DATETIME NULL,
    `name`                  VARCHAR(150) NOT NULL,
    `budget_year`           INT NOT NULL,            -- named by the calendar year it starts in
    `starts_on`             DATE NOT NULL,           -- stamped from Settings -> Budgets when made: moving the
    `ends_on`               DATE NOT NULL,           --   year's start later never moves an old budget
    `amount`                DECIMAL(18,2) NOT NULL DEFAULT 0,   -- the approved amount
    `currency`              VARCHAR(3) NOT NULL DEFAULT 'GBP',
    `cost_centre_id`        INT NULL,
    `owner_analyst_id`      INT NULL,
    `notes`                 TEXT NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_po_budgets_code` (`code`),
    KEY `idx_po_budgets_tenant_year` (`tenant_id`, `budget_year`),
    KEY `idx_po_budgets_cost_centre` (`cost_centre_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_budget_number_lists` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(60) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_budget_number_list_values` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `list_id`           INT NOT NULL,
    `code`              VARCHAR(20) NOT NULL,
    `label`             VARCHAR(100) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_pobnlv_list` (`list_id`),
    CONSTRAINT `fk_pobnlv_list` FOREIGN KEY (`list_id`) REFERENCES `purchase_order_budget_number_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_budget_number_values` (
    `budget_id`         INT NOT NULL,
    `list_id`           INT NOT NULL,
    `value_id`          INT NOT NULL,
    PRIMARY KEY (`budget_id`, `list_id`),
    KEY `ix_pobnv_value` (`value_id`),
    CONSTRAINT `fk_pobnv_budget` FOREIGN KEY (`budget_id`) REFERENCES `purchase_order_budgets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pobnv_list` FOREIGN KEY (`list_id`) REFERENCES `purchase_order_budget_number_lists` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pobnv_value` FOREIGN KEY (`value_id`) REFERENCES `purchase_order_budget_number_list_values` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_budget_number_counters` (
    `counter_key`       VARCHAR(190) NOT NULL,
    `next_value`        BIGINT NOT NULL DEFAULT 1,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`counter_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Approvals (7.0.0, PO stage 2): a record of their own, for any module ----
-- Decided 19 Dec 2026 (wiki Purchase-Orders-Design, "Stage 2 - how approvals are built"):
-- the RULES are shared with catalogue requests (includes/approval_rules.php); WHERE an
-- approval stands lives here, keyed by what is approved (subject_type + subject_id), so
-- the next module plugs in instead of copying. Only purchase orders use it in 7.0.0.
-- Engine: includes/approvals.php.

-- Named chains of steps a module's records can follow, chosen in order by applies_when.
CREATE TABLE IF NOT EXISTS `approval_chains` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `subject_type`      VARCHAR(40) NOT NULL,          -- purchase_order
    `name`              VARCHAR(100) NOT NULL,
    `steps`             MEDIUMTEXT NOT NULL,           -- JSON list, the catalogue's step shape plus status_id
    `applies_when`      TEXT NULL,                     -- JSON "Use this chain when"; NULL = any record
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_approval_chains_subject` (`subject_type`, `is_active`, `display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One run of approval for one record. The current step's policy is copied into the row
-- (as form_submissions does), the whole chain snapshotted into steps - editing a chain
-- changes new approvals only. Votes are counted per round; passing a step or returning
-- the record starts a new round.
CREATE TABLE IF NOT EXISTS `approvals` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `subject_type`          VARCHAR(40) NOT NULL,
    `subject_id`            INT NOT NULL,
    `chain_id`              INT NULL,
    `chain_name`            VARCHAR(100) NULL,
    `steps`                 MEDIUMTEXT NOT NULL,       -- the snapshot, with skipped / skip_detail per step
    `status`                VARCHAR(12) NOT NULL DEFAULT 'pending',   -- pending | returned | approved | rejected | withdrawn | reopened
    `step_no`               INT NULL,
    `round`                 INT NOT NULL DEFAULT 1,
    `approver_id`           INT NULL,                  -- the current step: a named analyst...
    `team_id`               INT NULL,                  -- ...or a team...
    `approvals_required`    INT NULL,
    `rejections_required`   INT NULL,
    `exclude_requester`     TINYINT(1) NOT NULL DEFAULT 1,
    `approver_kind`         VARCHAR(20) NULL,          -- ...or people: manager | cc_owner (decided in the portal)
    `cost_centre_id`        INT NULL,                  -- the cost centre an owner step goes to
    `requester_user_id`     INT NULL,                  -- the record's Requested by (users) - never decides
    `sent_by_analyst_id`    INT NULL,                  -- who sent it for approval - never decides (unless a step allows)
    `before_state`          VARCHAR(40) NULL,          -- the record's status before, for Withdraw
    `step_datetime`         DATETIME NULL,             -- when the current step was reached (UTC)
    `reminded_datetime`     DATETIME NULL,
    `started_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_datetime`     DATETIME NULL,
    -- The signed record (slice 6): written by the SERVER when the approval is finished
    -- (approved, or rejected when the module's setting says so) - the data it was made
    -- from (never changed), the locked file in the record's Files folder and its SHA-256,
    -- and the PDF copy a browser saved from the same data (Register only; the record is
    -- the authoritative one). subject_snapshot = the fields it was approved on, for
    -- "changed since it was approved".
    `record_data`           MEDIUMTEXT NULL,
    `record_item_id`        INT NULL,
    `record_sha256`         CHAR(64) NULL,
    `pdf_item_id`           INT NULL,
    `subject_snapshot`      TEXT NULL,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_approvals_subject` (`subject_type`, `subject_id`),
    KEY `idx_approvals_person` (`status`, `approver_id`),
    KEY `idx_approvals_team` (`status`, `team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every decision, with everything recorded at the time (decision 5): who, when (UTC),
-- the IP address, the name they typed, the note, the round and the step. A team member's
-- vote is a sign-off too; one per person per round.
CREATE TABLE IF NOT EXISTS `approval_signoffs` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `approval_id`       INT NOT NULL,
    `round`             INT NOT NULL,
    `step_no`           INT NULL,
    `step_name`         VARCHAR(100) NULL,
    `analyst_id`        INT NULL,                      -- staff...
    `user_id`           INT NULL,                      -- ...or a person in the portal
    `decision`          VARCHAR(12) NOT NULL,          -- approved | rejected | returned
    `typed_name`        VARCHAR(150) NOT NULL,
    `comment`           TEXT NULL,
    `ip_address`        VARCHAR(45) NULL,
    `is_override`       TINYINT(1) NOT NULL DEFAULT 0, -- an administrator decided without the votes
    `decided_datetime`  DATETIME NOT NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_approval_signoffs_analyst` (`approval_id`, `round`, `analyst_id`),
    UNIQUE KEY `uq_approval_signoffs_user` (`approval_id`, `round`, `user_id`),
    CONSTRAINT `fk_approval_signoffs_approval` FOREIGN KEY (`approval_id`) REFERENCES `approvals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What happened to an approval: started, step_skipped, step_fallback, step_passed,
-- returned, resubmitted, withdrawn, override, approved, rejected, stuck.
CREATE TABLE IF NOT EXISTS `approval_events` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `approval_id`       INT NOT NULL,
    `analyst_id`        INT NULL,
    `user_id`           INT NULL,
    `action`            VARCHAR(30) NOT NULL,
    `detail`            VARCHAR(1000) NULL,
    `reason`            TEXT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_approval_events_approval` (`approval_id`, `created_datetime`),
    CONSTRAINT `fk_approval_events_approval` FOREIGN KEY (`approval_id`) REFERENCES `approvals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A category on every PO (7.0.0 stage 2): your own list, like ticket categories; a chain
-- can be chosen by it.
CREATE TABLE IF NOT EXISTS `purchase_order_categories` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(80) NOT NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tax rates (7.0.0 stage 3): Purchase orders -> Settings -> Tax rates. No rows = no tax
-- shown anywhere. A PO copies the percent, so editing a rate never changes an old PO.
CREATE TABLE IF NOT EXISTS `purchase_order_tax_rates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(80) NOT NULL,
    `percent`           DECIMAL(7,3) NOT NULL DEFAULT 0,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.0.0 stage 3 (several companies, Ed 19 Dec 2026): a tax rate kept to some companies.
-- No rows for a rate = every company uses it (a single-company install never has any).
CREATE TABLE IF NOT EXISTS `purchase_order_tax_rate_companies` (
    `rate_id`           INT NOT NULL,
    `tenant_id`         INT NOT NULL,
    PRIMARY KEY (`rate_id`, `tenant_id`),
    CONSTRAINT `fk_potrc_rate` FOREIGN KEY (`rate_id`) REFERENCES `purchase_order_tax_rates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.0.0 stage 3 (several companies): a company's own sending mailbox and terms for a PO
-- sent to a supplier. NULL = the install's (Settings -> General).
CREATE TABLE IF NOT EXISTS `purchase_order_company_settings` (
    `tenant_id`         INT NOT NULL,
    `send_mailbox_id`   INT NULL,
    `send_terms`        TEXT NULL,
    `dashboard_tiles`   VARCHAR(500) NULL,   -- discussion #603: the tiles this company hides (JSON list of keys); NULL = the install's choice
    `updated_datetime`  DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.0.0 stage 4: the PO assistant (Ask AI on a purchase order) - includes/services/purchase_order_assistant.php.
-- One conversation per person per PO (analyst_id), or one the PO shares when Purchase orders ->
-- Settings -> AI -> memory is 'po' (analyst_id NULL). The same shape as project_ai_threads /
-- project_ai_messages, so includes/ai_conversation.php serves all three.
CREATE TABLE IF NOT EXISTS `purchase_order_ai_threads` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `purchase_order_id`  INT NOT NULL,
    `analyst_id`         INT NULL,                                  -- NULL = the PO's shared conversation
    `summary`            MEDIUMTEXT NULL,                           -- what earlier turns established
    `summary_upto_id`    INT NULL,                                  -- the last message folded into it
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`            TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_poait_owner` (`purchase_order_id`, `analyst_id`),
    KEY `ix_poait_analyst` (`analyst_id`),
    CONSTRAINT `fk_poait_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_poait_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_ai_messages` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `thread_id`         INT NOT NULL,
    `role`              VARCHAR(10) NOT NULL,                       -- user | assistant
    `kind`              VARCHAR(10) NOT NULL DEFAULT 'chat',        -- chat | open (a greeting) | resume (since we last spoke)
    `content`           MEDIUMTEXT NULL,
    `proposals`         MEDIUMTEXT NULL,                            -- JSON: changes the assistant proposed, each with its status
    `looked_at`         TEXT NULL,                                  -- JSON: the read tools it used
    `analyst_id`        INT NULL,                                   -- who wrote it (a user turn), or who it answered
    `model`             VARCHAR(120) NULL,
    `tokens_in`         INT NULL,
    `tokens_out`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_poaim_thread` (`thread_id`, `id`),
    CONSTRAINT `fk_poaim_thread` FOREIGN KEY (`thread_id`) REFERENCES `purchase_order_ai_threads` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_poaim_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Projects phase 2 (3.2.0): roles, members, scope, RACI, RAID, tolerances ----

-- The project roles offered on a project's People tab. Seeded with the
-- PRINCE2-style roles plus Team member and Stakeholder; editable in
-- Projects -> Settings -> Roles. Install-wide, like a list of words.
CREATE TABLE IF NOT EXISTS `project_roles` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(100) NOT NULL,
    `description`       VARCHAR(255) NULL,
    `display_order`     INT NOT NULL DEFAULT 0,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_project_roles_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who is on a project: exactly one of an analyst, a team or a person from People
-- (a business sponsor with no analyst account can still hold a role). They are
-- the RACI matrix's columns.
CREATE TABLE IF NOT EXISTS `project_members` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `analyst_id`            INT NULL,
    `team_id`               INT NULL,
    `user_id`               INT NULL,
    `role_id`               INT NULL,
    `supplier_id`           INT NULL,                           -- 3.3.0: a contractor on the team (Contracts -> Suppliers)
    `contact_id`            INT NULL,                           -- 3.3.0: a person at that supplier
    `notes`                 VARCHAR(255) NULL,
    `power`                 TINYINT NULL,                       -- 3.3.0 stakeholder map: 1-5, how much they can affect it
    `interest`              TINYINT NULL,                       -- 1-5, how much it affects them
    `stance`                VARCHAR(10) NULL,                   -- champion | supporter | neutral | sceptic | blocker
    `keep_informed`         VARCHAR(255) NULL,                  -- the communications plan: how, and how often
    `position`              INT NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_project_members_project` (`project_id`, `position`),
    KEY `ix_pmem_analyst` (`analyst_id`),
    CONSTRAINT `fk_pmem_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pmem_role` FOREIGN KEY (`role_id`) REFERENCES `project_roles` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pmem_created_by` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Deliverables and requirements, in one tree. The MoSCoW board and the RACI
-- matrix are two views of it: MoSCoW sorts the rows, RACI says who does what.
CREATE TABLE IF NOT EXISTS `project_items` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `project_id`          INT NOT NULL,
    `parent_id`           INT NULL,
    `title`               VARCHAR(255) NOT NULL,
    `description`         TEXT NULL,
    `acceptance_criteria` TEXT NULL,
    `moscow`              VARCHAR(10) NULL,                         -- must | should | could | wont
    `stage_id`            INT NULL,
    `status`              VARCHAR(20) NOT NULL DEFAULT 'proposed',  -- proposed | agreed | in_progress | accepted | dropped
    `position`            INT NOT NULL DEFAULT 0,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`             TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_project_items_project` (`project_id`, `position`),
    CONSTRAINT `fk_pitem_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pitem_parent` FOREIGN KEY (`parent_id`) REFERENCES `project_items` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pitem_stage` FOREIGN KEY (`stage_id`) REFERENCES `project_stages` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The RACI matrix: one letter per (item, member). Exactly one A per item is a
-- rule the screen enforces and the service checks.
CREATE TABLE IF NOT EXISTS `project_raci` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `project_id`  INT NOT NULL,
    `item_id`     INT NOT NULL,
    `member_id`   INT NOT NULL,
    `letter`      CHAR(1) NOT NULL,                                 -- R | A | C | I
    `is_demo`     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_praci_cell` (`item_id`, `member_id`),
    KEY `ix_praci_project` (`project_id`),
    CONSTRAINT `fk_praci_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_praci_item` FOREIGN KEY (`item_id`) REFERENCES `project_items` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_praci_member` FOREIGN KEY (`member_id`) REFERENCES `project_members` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The RAID log: risks, assumptions, issues, decisions (and lessons). The risk
-- heat map is drawn from it, never kept separately.
CREATE TABLE IF NOT EXISTS `project_raid` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `project_id`        INT NOT NULL,
    `type`              VARCHAR(12) NOT NULL,                       -- risk | assumption | issue | dependency (3.3.0) | decision | lesson
    `title`             VARCHAR(255) NOT NULL,
    `description`       TEXT NULL,
    `probability`       TINYINT NULL,                               -- 1-5, risks only
    `impact`            TINYINT NULL,                               -- 1-5, risks and issues
    `response`          VARCHAR(12) NULL,                           -- avoid | reduce | transfer | accept | share
    `response_plan`     TEXT NULL,
    `owner_analyst_id`  INT NULL,
    `status`            VARCHAR(10) NOT NULL DEFAULT 'open',        -- open | closed
    `due_date`          DATE NULL,
    `ticket_id`         INT NULL,                                   -- an issue that became, or came from, a ticket
    `knowledge_article_id` INT NULL,                                -- a lesson turned into a Knowledge article
    `escalated_datetime` DATETIME NULL,                             -- 3.3.0: set = escalated (open entries only)
    `escalated_by_id`   INT NULL,
    `escalation_note`   VARCHAR(500) NULL,
    `decided_by`        VARCHAR(150) NULL,                          -- 3.3.0, decisions: who made it (a name - often not an analyst)
    `decided_date`      DATE NULL,
    `rationale`         TEXT NULL,                                  -- why it was decided
    `raised_by_id`      INT NULL,
    `raised_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_datetime`   DATETIME NULL,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_project_raid_project` (`project_id`, `type`, `status`),
    CONSTRAINT `fk_praid_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_praid_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_praid_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_praid_raised_by` FOREIGN KEY (`raised_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_praid_article` FOREIGN KEY (`knowledge_article_id`) REFERENCES `knowledge_articles` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_praid_escalated_by` FOREIGN KEY (`escalated_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Follow-up actions on a RAID entry (3.3.0): ordinary project tasks - what was
-- agreed after a decision, the mitigation for a risk, the fix for an issue. A
-- join, so the Tasks table is untouched; deleting either side drops the link
-- only, never the task.
-- GH #592: strategic alignment - a scope item (the deliverable) contributes to a scope item in a
-- project it sits inside (the objective). Many to many; both ends go with their item.
CREATE TABLE IF NOT EXISTS `project_item_contributions` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `item_id`           INT NOT NULL,
    `objective_item_id` INT NOT NULL,
    `created_by`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pic_pair` (`item_id`, `objective_item_id`),
    KEY `ix_pic_objective` (`objective_item_id`),
    CONSTRAINT `fk_pic_item` FOREIGN KEY (`item_id`) REFERENCES `project_items` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pic_objective` FOREIGN KEY (`objective_item_id`) REFERENCES `project_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.1: observers on a cost centre - People groups (analysts or portal users) who may SEE what is
-- charged to it (orders, requests), beside its owner and deputy, never approve or change it.
CREATE TABLE IF NOT EXISTS `cost_centre_observers` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `cost_centre_id` INT NOT NULL,
    `group_id`       INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cco_pair` (`cost_centre_id`, `group_id`),
    KEY `ix_cco_group` (`group_id`),
    CONSTRAINT `fk_cco_cc` FOREIGN KEY (`cost_centre_id`) REFERENCES `cost_centres` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cco_group` FOREIGN KEY (`group_id`) REFERENCES `knowledge_user_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #591: the app launcher's Links tab - the other tools a team uses (password manager, tenant
-- portals, remote access, monitoring). Per company (tenant_id NULL = the Default company); an
-- icon key and a colour key from includes/app_links.php - never an uploaded image.
CREATE TABLE IF NOT EXISTS `app_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `url`              VARCHAR(500) NOT NULL,
    `icon`             VARCHAR(30) NULL,
    `colour`           VARCHAR(20) NOT NULL DEFAULT 'slate',
    `position`         INT NOT NULL DEFAULT 0,
    `group_id`         INT NULL,            -- discussion #599: its group (app_link_groups); NULL = ungrouped
    `description`      VARCHAR(255) NULL,   -- discussion #599: a short line shown under the name
    `audience`         VARCHAR(10) NOT NULL DEFAULT 'analysts',   -- discussion #599: analysts | portal | both
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_app_links_tenant` (`tenant_id`, `position`),
    KEY `ix_app_links_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #599: headed groups of links (IT Infrastructure, Cloud consoles, HR systems),
-- per company like the links, in the order set.
CREATE TABLE IF NOT EXISTS `app_link_groups` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `position`         INT NOT NULL DEFAULT 0,
    `created_by`       INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_app_link_groups_tenant` (`tenant_id`, `position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #599: who on the self-service portal sees a portal link - a location (System ->
-- Locations, its sub-locations included) or a department (as recorded on people). None of a
-- type = no limit of that type; both types listed = both must match.
CREATE TABLE IF NOT EXISTS `app_link_targets` (
    `id`           INT NOT NULL AUTO_INCREMENT,
    `link_id`      INT NOT NULL,
    `target_type`  VARCHAR(12) NOT NULL,    -- location | department
    `target_value` VARCHAR(150) NOT NULL,   -- a location id, or a department as written on people
    PRIMARY KEY (`id`),
    KEY `ix_alt_link` (`link_id`),
    CONSTRAINT `fk_alt_link` FOREIGN KEY (`link_id`) REFERENCES `app_links` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #599 stage 2: My links - a person's own links, seen only by them and shown first.
-- Exactly one owner: an analyst (the app launcher and Ctrl+K) or a portal person (the portal
-- Links page). They follow the person, not a company. System -> Links can switch them off
-- (system_settings app_links_personal = '0'; on by default).
CREATE TABLE IF NOT EXISTS `app_link_personal` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NULL,
    `user_id`          INT NULL,
    `name`             VARCHAR(100) NOT NULL,
    `url`              VARCHAR(500) NOT NULL,
    `colour`           VARCHAR(20) NOT NULL DEFAULT 'slate',
    `position`         INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_alp_analyst` (`analyst_id`, `position`),
    KEY `ix_alp_user` (`user_id`, `position`),
    CONSTRAINT `fk_alp_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_alp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #599 stage 2: a group's editors - analysts who may add, change, order and remove
-- that group's links (Preferences -> Links) without being administrators.
CREATE TABLE IF NOT EXISTS `app_link_group_editors` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `group_id`   INT NOT NULL,
    `analyst_id` INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_alge_pair` (`group_id`, `analyst_id`),
    KEY `ix_alge_analyst` (`analyst_id`),
    CONSTRAINT `fk_alge_group` FOREIGN KEY (`group_id`) REFERENCES `app_link_groups` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_alge_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #599 stage 2: every change to a company's shared links and groups, and who made it
-- (an administrator or a group editor). No foreign keys: the history outlives what it describes.
CREATE TABLE IF NOT EXISTS `app_link_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,
    `analyst_id`       INT NULL,
    `action`           VARCHAR(20) NOT NULL,    -- link_added | link_changed | link_removed | links_ordered | group_added | group_renamed | group_removed | groups_ordered | editors_set
    `link_id`          INT NULL,
    `group_id`         INT NULL,
    `name`             VARCHAR(100) NOT NULL DEFAULT '',   -- the link's or group's name at the time
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_ala_tenant` (`tenant_id`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #591: a link limited to certain roles (none listed = everyone with access to FreeITSM).
CREATE TABLE IF NOT EXISTS `app_link_roles` (
    `id`       INT NOT NULL AUTO_INCREMENT,
    `link_id`  INT NOT NULL,
    `role_id`  INT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_alr_pair` (`link_id`, `role_id`),
    KEY `ix_alr_role` (`role_id`),
    CONSTRAINT `fk_alr_link` FOREIGN KEY (`link_id`) REFERENCES `app_links` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_alr_role` FOREIGN KEY (`role_id`) REFERENCES `rbac_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_raid_tasks` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `raid_id`           INT NOT NULL,
    `task_id`           INT NOT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_prt_pair` (`raid_id`, `task_id`),
    KEY `ix_prt_task` (`task_id`),
    CONSTRAINT `fk_prt_raid` FOREIGN KEY (`raid_id`) REFERENCES `project_raid` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_prt_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tolerances: how far a project (stage_id NULL) or a stage may drift before it is
-- an exception. time = days late; risk = the highest open risk score (1-25).
CREATE TABLE IF NOT EXISTS `project_tolerances` (
    `id`          INT NOT NULL AUTO_INCREMENT,
    `project_id`  INT NOT NULL,
    `stage_id`    INT NULL,
    `dimension`   VARCHAR(12) NOT NULL,                             -- time | risk | cost (3.3.0)
    `value`       INT NOT NULL,
    `is_demo`     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ptol_dimension` (`project_id`, `stage_id`, `dimension`),
    CONSTRAINT `fk_ptol_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ptol_stage` FOREIGN KEY (`stage_id`) REFERENCES `project_stages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Asset targets (3.2.0): live progress measured from Assets - "312 of 480
-- laptops replaced". A set of assets in scope (the project's linked assets, or
-- a filter: type and/or a field containing a value, in the project's company)
-- and a rule for when one counts as done. Counts are worked out on read, never
-- stored; the snapshots only keep one point a day for the burn-up line.
CREATE TABLE IF NOT EXISTS `project_asset_targets` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `name`                  VARCHAR(150) NOT NULL,
    `scope`                 VARCHAR(10) NOT NULL DEFAULT 'filter',   -- filter | linked
    `scope_type_id`         INT NULL,                                 -- asset_types.id, filter only
    `scope_field`           VARCHAR(30) NULL,                         -- model | manufacturer | operating_system | hostname
    `scope_value`           VARCHAR(100) NULL,                        -- "contains" text for scope_field
    `done_field`            VARCHAR(30) NOT NULL,                     -- status | location | operating_system | feature_release | model | manufacturer | bitlocker_status | tpm_version
    `done_op`               VARCHAR(20) NOT NULL,                     -- is | is_not | contains | not_contains | at_least
    `done_value`            VARCHAR(100) NULL,
    `target_date`           DATE NULL,                                -- NULL = the project's target end date
    `position`              INT NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_patg_project` (`project_id`, `position`),
    CONSTRAINT `fk_patg_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_patg_type` FOREIGN KEY (`scope_type_id`) REFERENCES `asset_types` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_patg_created_by` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One point a day per target for the burn-up line, written when the project is opened.
CREATE TABLE IF NOT EXISTS `project_asset_target_snapshots` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `target_id`  INT NOT NULL,
    `snap_date`  DATE NOT NULL,
    `done`       INT NOT NULL DEFAULT 0,
    `total`      INT NOT NULL DEFAULT 0,
    `is_demo`    TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_patgs_day` (`target_id`, `snap_date`),
    CONSTRAINT `fk_patgs_target` FOREIGN KEY (`target_id`) REFERENCES `project_asset_targets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Project templates saved from a project (3.2.0). The plan is JSON with days
-- counted from the start and no people, companies or links, so one template
-- serves every company. The built-in templates live in code, not here.
CREATE TABLE IF NOT EXISTS `project_templates` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(150) NOT NULL,
    `description`           VARCHAR(500) NULL,
    `content`               MEDIUMTEXT NOT NULL,                      -- see includes/projects/templates.php
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,            -- 0 = not offered for new projects
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_project_templates_name` (`name`),
    CONSTRAINT `fk_ptpl_created_by` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Milestones (3.3.0): the dates a project promises ("Move day", "Go-live").
-- A named date, not work. Done, missed or due is worked out from done_date and
-- due_date, never stored; a missed one turns automatic health amber.
CREATE TABLE IF NOT EXISTS `project_milestones` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `project_id`            INT NOT NULL,
    `stage_id`              INT NULL,                                 -- NULL = the whole project's
    `name`                  VARCHAR(150) NOT NULL,
    `due_date`              DATE NOT NULL,
    `done_date`             DATE NULL,                                -- set = reached
    `done_by_analyst_id`    INT NULL,
    `notes`                 VARCHAR(500) NULL,
    `position`              INT NOT NULL DEFAULT 0,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_pms_project` (`project_id`, `due_date`),
    KEY `ix_pms_stage` (`stage_id`),
    CONSTRAINT `fk_pms_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pms_stage` FOREIGN KEY (`stage_id`) REFERENCES `project_stages` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pms_done_by` FOREIGN KEY (`done_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pms_created_by` FOREIGN KEY (`created_by_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Change control (3.3.0) - includes/projects/control.php. A baseline is the
-- plan as it stood when it was agreed: dates, budget, work and Must scope, with
-- the detail (stages, milestones, Must items, budget lines) as JSON so later
-- drift can be shown item by item. Never edited; a new one is taken instead.
CREATE TABLE IF NOT EXISTS `project_baselines` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `project_id`        INT NOT NULL,
    `number`            INT NOT NULL,                                 -- 1, 2, 3 within the project
    `label`             VARCHAR(150) NULL,
    `reason`            VARCHAR(12) NOT NULL DEFAULT 'manual',       -- manual | start | stage | change
    `stage_id`          INT NULL,                                     -- the stage whose start took it
    `change_request_id` INT NULL,                                     -- the change whose approval took it
    `start_date`        DATE NULL,
    `target_end_date`   DATE NULL,
    `budget_planned`    DECIMAL(14,2) NULL,
    `currency`          CHAR(3) NULL,
    `task_count`        INT NOT NULL DEFAULT 0,
    `estimate_hours`    DECIMAL(9,2) NULL,
    `must_count`        INT NOT NULL DEFAULT 0,
    `snapshot`          MEDIUMTEXT NULL,                              -- JSON: stages, milestones, must, lines
    `created_by_id`     INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `idx_pbase_project` (`project_id`, `number`),
    KEY `ix_pbase_stage` (`stage_id`),
    KEY `ix_pbase_change` (`change_request_id`),
    CONSTRAINT `fk_pbase_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pbase_stage` FOREIGN KEY (`stage_id`) REFERENCES `project_stages` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pbase_created_by` FOREIGN KEY (`created_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A request to change the agreed plan, with what it does to time, cost and
-- scope. Approved, rejected or withdrawn - never deleted, it is the audit trail.
-- `applied` records what approving did (JSON: the target moved, the budget line added).
CREATE TABLE IF NOT EXISTS `project_change_requests` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `number`           INT NOT NULL,                                  -- CR-1, CR-2 within the project
    `title`            VARCHAR(200) NOT NULL,
    `description`      TEXT NULL,
    `reason`           TEXT NULL,
    `impact_days`      INT NULL,                                      -- + later, - sooner
    `impact_cost`      DECIMAL(14,2) NULL,                            -- + more, - a saving
    `impact_scope`     VARCHAR(1000) NULL,
    `status`           VARCHAR(12) NOT NULL DEFAULT 'proposed',       -- proposed | approved | rejected | withdrawn
    `raised_by_id`     INT NULL,
    `raised_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `decided_by_id`    INT NULL,
    `decided_datetime` DATETIME NULL,
    `decision_notes`   TEXT NULL,
    `applied`          TEXT NULL,
    `baseline_id`      INT NULL,
    `updated_datetime` DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `idx_pcr_project` (`project_id`, `status`),
    KEY `ix_pcr_baseline` (`baseline_id`),
    CONSTRAINT `fk_pcr_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pcr_raised_by` FOREIGN KEY (`raised_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pcr_decided_by` FOREIGN KEY (`decided_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pcr_baseline` FOREIGN KEY (`baseline_id`) REFERENCES `project_baselines` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Benefits realisation (3.3.0) - includes/projects/benefits.php. What the
-- project is meant to improve, measured from a baseline towards a target, and
-- reviewed on a date - including AFTER the project has closed, which is when
-- most benefits arrive. status: open (still reviewed) | closed (stop reviewing).
-- Achieved / missed are worked out from the measurements, never stored.
CREATE TABLE IF NOT EXISTS `project_benefits` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `title`            VARCHAR(200) NOT NULL,
    `measure`          VARCHAR(255) NULL,                             -- how it is measured
    `unit`             VARCHAR(30) NULL,
    `direction`        VARCHAR(4) NOT NULL DEFAULT 'up',              -- up = higher is better, down = lower is better
    `baseline_value`   DECIMAL(18,2) NULL,
    `target_value`     DECIMAL(18,2) NULL,
    `target_date`      DATE NULL,
    `owner_analyst_id` INT NULL,
    `review_date`      DATE NULL,
    `review_months`    INT NULL,                                      -- NULL / 0 = no repeat
    `status`           VARCHAR(10) NOT NULL DEFAULT 'open',
    `notes`            TEXT NULL,
    `position`         INT NOT NULL DEFAULT 0,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_pben_project` (`project_id`, `position`),
    KEY `ix_pben_review` (`status`, `review_date`),
    KEY `ix_pben_owner` (`owner_analyst_id`),
    CONSTRAINT `fk_pben_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pben_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Task flow (3.3.0) - includes/projects/flow.php. How many of a project's tasks
-- sat in each status at the end of each day - the cumulative flow diagram. The
-- day's row is rewritten until the day is over; nothing earlier is touched.
-- Before the first row, only when tasks were created and finished is known.
CREATE TABLE IF NOT EXISTS `project_task_flow` (
    `project_id`  INT NOT NULL,
    `day`         DATE NOT NULL,
    `status_id`   INT NOT NULL,
    `task_count`  INT NOT NULL DEFAULT 0,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`project_id`, `day`, `status_id`),
    CONSTRAINT `fk_ptf_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Task dependencies (3.3.0) - includes/projects/dependencies.php. Finish-to-
-- start: task_id cannot start until depends_on_id has finished (plus lag_days).
-- "Waiting on", clashes and the critical path are worked out on read.
CREATE TABLE IF NOT EXISTS `task_dependencies` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `task_id`          INT NOT NULL,                                  -- the one that waits
    `depends_on_id`    INT NOT NULL,                                  -- the one it waits for
    `lag_days`         INT NOT NULL DEFAULT 0,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tdep_pair` (`task_id`, `depends_on_id`),
    KEY `ix_tdep_on` (`depends_on_id`),
    CONSTRAINT `fk_tdep_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tdep_on` FOREIGN KEY (`depends_on_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #441 stage 2: saved task boards - a name, the statuses that are its columns and
-- its filter (config JSON: statuses [ids], filter my|all, tag id, project ''|none|id),
-- seen by its owner, a team or everyone (visibility private | team | public). Like a
-- saved view it holds no data, so it needs no company.
CREATE TABLE IF NOT EXISTS `task_boards` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `owner_id`         INT NOT NULL,
    `visibility`       VARCHAR(10) NOT NULL DEFAULT 'private',
    `team_id`          INT NULL,
    `config`           TEXT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_task_boards_owner` (`owner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Knowledge from web chats a person answered (Ed's idea, 2026-12-05): what was done
-- with each chat in the Knowledge assistant's "From web chats" list - written up (the
-- draft) or dismissed. No row = still to look at. includes/knowledge/chat_learn.php
CREATE TABLE IF NOT EXISTS `webchat_learn` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `conversation_id`  INT NOT NULL,
    `status`           VARCHAR(10) NOT NULL,
    `article_id`       INT NULL,
    `decided_by_id`    INT NULL,
    `decided_datetime` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webchat_learn_conversation` (`conversation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Talk (voice assistant stage 2): questions asked per person per day - the daily limit and the
-- AI's cost. Never the questions themselves: no transcripts are kept. includes/talk.php
CREATE TABLE IF NOT EXISTS `talk_usage` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `analyst_id` INT NOT NULL,
    `day`        DATE NOT NULL,
    `questions`  INT NOT NULL DEFAULT 0,
    `tokens_in`  INT NOT NULL DEFAULT 0,
    `tokens_out` INT NOT NULL DEFAULT 0,
    `live_seconds` INT NOT NULL DEFAULT 0,   -- stage 2b: seconds of live voice (paid per minute)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_talk_usage_day` (`analyst_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The browser extension's personal keys (includes/extension_keys.php): one per connected browser,
-- made by the analyst themselves (Connect, or Preferences). Only the SHA-256 of the key is kept.
-- A key reads that analyst's Watchtower summary and nothing else.
CREATE TABLE IF NOT EXISTS `extension_keys` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `analyst_id`         INT NOT NULL,
    `key_hash`           CHAR(64) NOT NULL,
    `key_hint`           VARCHAR(12) NULL,          -- the last characters, to tell keys apart
    `label`              VARCHAR(100) NULL,
    `created_datetime`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_datetime` DATETIME NULL,
    `active`             TINYINT(1) NOT NULL DEFAULT 1,
    `rate_window`        DATETIME NULL,             -- the per-minute limit, counted here (api_rate_limits is keyed to apikeys)
    `rate_count`         INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_extension_keys_hash` (`key_hash`),
    KEY `idx_extension_keys_analyst` (`analyst_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Voice assistant stage 2 (includes/ai_untrusted.php): every time a door read a ticket's TEXT for
-- an AI - an MCP key (api_key_id) or a person on the Talk page (api_key_id NULL) - so the
-- reading limit can count it and an administrator can see afterwards what was read.
CREATE TABLE IF NOT EXISTS `ai_text_reads` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `door`             VARCHAR(10) NOT NULL,
    `api_key_id`       INT NULL,
    `analyst_id`       INT NOT NULL,
    `ticket_id`        INT NOT NULL,
    `level`            VARCHAR(10) NOT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ai_text_reads_key` (`api_key_id`, `created_datetime`),
    KEY `idx_ai_text_reads_analyst` (`analyst_id`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Learning from web chats, stage 3: the articles the web chat AI was given for each answer,
-- closest first (rank 1), so the Assistant can count chats later answered by an article that
-- came from a chat - without a person. Only written while Suggest articles from web chats is
-- on, and only from the embedding search (without it every article is given, so none is
-- "the closest"). includes/webchat/ai.php, includes/knowledge/chat_learn.php
CREATE TABLE IF NOT EXISTS `webchat_ai_articles` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `conversation_id`  INT NOT NULL,
    `article_id`       INT NOT NULL,
    `article_rank`     TINYINT NOT NULL,
    `similarity`       DECIMAL(5,4) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_webchat_ai_articles_article` (`article_id`, `article_rank`, `created_datetime`),
    KEY `idx_webchat_ai_articles_conversation` (`conversation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #605: the Knowledge pictures a web chat conversation may be shown - each one the AI
-- chose from the articles its answer was built from. api/webchat/image.php serves a picture
-- only to the conversation that holds a row for it (and only while the widget's setting is
-- on and the article is still public). includes/webchat/images.php
CREATE TABLE IF NOT EXISTS `webchat_answer_images` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `conversation_id`  INT NOT NULL,
    `image_id`         INT NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webchat_answer_image` (`conversation_id`, `image_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #605 follow-up: the same for pictures EMBEDDED in an article (data: addresses - every
-- picture added in the article editor), named by the article and the sha1 of the picture's
-- base64. Served by decoding it from the article as it is now. includes/webchat/images.php
CREATE TABLE IF NOT EXISTS `webchat_answer_embedded_images` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `conversation_id`  INT NOT NULL,
    `article_id`       INT NOT NULL,
    `picture_hash`     CHAR(40) NOT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webchat_answer_embedded` (`conversation_id`, `article_id`, `picture_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- #605 follow-up: what an optional picture-description model (Knowledge -> Settings -> AI,
-- knowledge_vision) saw in each picture of a PUBLIC article, so the web chat AI can choose a
-- picture by what it shows. Keyed by the PICTURE: "e:<sha1 of its base64>" (embedded in an
-- article - every picture added in the editor) or "s:<knowledge_images id>". description NULL
-- = not described yet / failed (error says why); tried at most 3 times.
-- includes/knowledge/picture_descriptions.php, cron/knowledge_picture_descriptions.php
CREATE TABLE IF NOT EXISTS `knowledge_picture_descriptions` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `picture_key`      VARCHAR(60) NOT NULL,
    `description`      VARCHAR(400) NULL,
    `model`            VARCHAR(150) NULL,
    `error`            VARCHAR(255) NULL,
    `attempts`         TINYINT NOT NULL DEFAULT 0,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_knowledge_picture_key` (`picture_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #505 stage 3: a portal decision waiting on somebody - a member giving access up
-- (waits for the owner), or an owner's own change on a service that needs a second
-- approval (waits for the owner's line manager, approver_user_id). Approved, it becomes
-- the grant or removal through AccessServicesService. includes/services/access_portal.php
CREATE TABLE IF NOT EXISTS `access_requests` (
    `id`                   INT NOT NULL AUTO_INCREMENT,
    `service_id`           INT NOT NULL,
    `grant_id`             INT NULL,
    `user_id`              INT NOT NULL,
    `action`               VARCHAR(10) NOT NULL,
    `requested_by_user_id` INT NOT NULL,
    `reason`               VARCHAR(500) NULL,
    `waits_for`            VARCHAR(10) NOT NULL,
    `approver_user_id`     INT NULL,
    `state`                VARCHAR(10) NOT NULL DEFAULT 'pending',
    `decided_by_user_id`   INT NULL,
    `decided_datetime`     DATETIME NULL,
    `decision_note`        VARCHAR(500) NULL,
    `created_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (Access-Module-Design)
    PRIMARY KEY (`id`),
    KEY `idx_access_requests_service` (`service_id`, `state`),
    KEY `idx_access_requests_approver` (`approver_user_id`, `state`),
    KEY `idx_access_requests_grant` (`grant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Access reviews (Access-Module-Design, stage 2): a round of review, one item per service in
-- it, and one decision row per person who had the access when it started - written once
-- (pending -> keep | remove) and never changed after: the auditors' record.
CREATE TABLE IF NOT EXISTS `access_review_campaigns` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `name`                  VARCHAR(150) NOT NULL,
    `due_date`              DATE NOT NULL,
    `state`                 VARCHAR(10) NOT NULL DEFAULT 'open',   -- open | closed
    `is_auto`               TINYINT(1) NOT NULL DEFAULT 0,          -- started by the schedule, not by hand
    `started_by_analyst_id` INT NULL,
    `started_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_datetime`       DATETIME NULL,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_arc_state` (`state`, `due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `access_review_items` (
    `id`                        INT NOT NULL AUTO_INCREMENT,
    `campaign_id`               INT NOT NULL,
    `service_id`                INT NOT NULL,
    `reviewer_kind`             VARCHAR(10) NOT NULL,          -- user | group | managers
    `reviewer_user_id`          INT NULL,
    `reviewer_group_id`         INT NULL,
    `reviewer_rule`             VARCHAR(20) NOT NULL,          -- which rule chose them: owner | deputy | owner_group | fallback | managers | reassigned
    `trust`                     VARCHAR(10) NOT NULL,          -- directory (compared after each import) | record (FreeITSM's record only)
    `state`                     VARCHAR(10) NOT NULL DEFAULT 'open',   -- open | done
    `completed_datetime`        DATETIME NULL,
    `notified_datetime`         DATETIME NULL,
    `reminded_datetime`         DATETIME NULL,
    `chased_datetime`           DATETIME NULL,
    `manager_notified_datetime` DATETIME NULL,
    `reassigned_by_analyst_id`  INT NULL,
    `is_demo`                   TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ari_campaign_service` (`campaign_id`, `service_id`),
    KEY `idx_ari_service` (`service_id`),
    KEY `idx_ari_reviewer` (`reviewer_user_id`, `state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `access_review_decisions` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `item_id`               INT NOT NULL,
    `campaign_id`           INT NOT NULL,
    `service_id`            INT NOT NULL,
    `grant_id`              INT NOT NULL,
    `user_id`               INT NOT NULL,
    `person_name`           VARCHAR(255) NULL,             -- kept, so the record outlives the person
    `flags`                 VARCHAR(100) NULL,             -- left,moved,never,directory,self - when the review started
    `source_at_review`      VARCHAR(10) NULL,
    `decision`              VARCHAR(10) NOT NULL DEFAULT 'pending',   -- pending | keep | remove (written once)
    `reason`                VARCHAR(500) NULL,
    `via_keep_all`          TINYINT(1) NOT NULL DEFAULT 0,
    `decided_by_user_id`    INT NULL,
    `decided_by_analyst_id` INT NULL,
    `decided_datetime`      DATETIME NULL,
    `removal_state`         VARCHAR(10) NULL,              -- pending | done | failed | request (waits for the owner)
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ard_item_grant` (`item_id`, `grant_id`),
    KEY `idx_ard_campaign` (`campaign_id`),
    KEY `idx_ard_grant` (`grant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The Access module's audit trail: one row per field changed on a service (field 'created' /
-- 'deleted' for the whole service), and per Access -> Settings value (service_id NULL).
-- No foreign key on purpose: the trail outlives a deleted service, so its name is kept too.
CREATE TABLE IF NOT EXISTS `access_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `service_id`       INT NULL,
    `service_name`     VARCHAR(150) NULL,
    `analyst_id`       INT NULL,                       -- NULL: not a person (the REST API without one, a script)
    `field_name`       VARCHAR(60) NOT NULL,
    `old_value`        VARCHAR(500) NULL,
    `new_value`        VARCHAR(500) NULL,
    `source`           VARCHAR(10) NOT NULL DEFAULT 'ui',   -- ui | api
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_aa_service` (`service_id`, `created_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #329: translations uploaded under System -> Translations - the master copy. Pages
-- never read this table: includes/lang_overrides.php writes a JSON cache file per locale
-- and namespace that includes/i18n.php lays over lang/<locale>/<namespace>.php.
CREATE TABLE IF NOT EXISTS `lang_overrides` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `locale`           VARCHAR(10) NOT NULL,
    `namespace`        VARCHAR(64) NOT NULL,
    `string_key`       VARCHAR(255) NOT NULL,
    `value`            TEXT NOT NULL,
    `updated_by_id`    INT NULL,
    `updated_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lang_overrides` (`locale`, `namespace`, `string_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #398: "May also raise requests for" - other companies a person may raise portal
-- requests for, besides their own (users.tenant_id). Each ticket stays in one company.
-- includes/user_acts_for.php
CREATE TABLE IF NOT EXISTS `user_acts_for` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `user_id`          INT NOT NULL,
    `tenant_id`        INT NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_acts_for` (`user_id`, `tenant_id`),
    KEY `idx_user_acts_for_tenant` (`tenant_id`),
    CONSTRAINT `fk_user_acts_for_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_acts_for_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #530: the Delete records bin (System -> Maintenance -> Delete records). One row per
-- delete: the record and every row its delete removed or cleared, as JSON in snapshot,
-- so Restore can put it all back. snapshot is NULL once restored or purged (after
-- record_bin_days); the row stays as the record of the delete. includes/record_delete.php
CREATE TABLE IF NOT EXISTS `record_bin` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `record_type`       VARCHAR(20) NOT NULL,
    `record_id`         INT NOT NULL,
    `record_name`       VARCHAR(255) NULL,
    `tenant_id`         INT NULL,
    `snapshot`          LONGTEXT NULL,
    `rows_touched`      INT NOT NULL DEFAULT 0,
    `deleted_by_id`     INT NULL,
    `deleted_datetime`  DATETIME NOT NULL,
    `restored_by_id`    INT NULL,
    `restored_datetime` DATETIME NULL,
    `purged_datetime`   DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_record_bin_record` (`record_type`, `record_id`),
    KEY `idx_record_bin_deleted` (`deleted_datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #441: links between tasks - kind relates | duplicates | clones | causes, read
-- from both ends (task_id "duplicates" other_task_id; the other end "is duplicated
-- by"). "Waits for / blocks" stays in task_dependencies, "parent / child" is subtasks.
CREATE TABLE IF NOT EXISTS `task_links` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `task_id`          INT NOT NULL,
    `other_task_id`    INT NOT NULL,
    `kind`             VARCHAR(12) NOT NULL,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_links` (`task_id`, `other_task_id`, `kind`),
    KEY `idx_task_links_other` (`other_task_id`),
    CONSTRAINT `fk_task_links_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_links_other` FOREIGN KEY (`other_task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A stage gate's checklist (3.3.0) - includes/projects/gatecheck.php. What must
-- be true before a go: a tick (check), a document attached to the project
-- (document), a named analyst's sign-off (signoff) or a linked change approved
-- (change - worked out from the change, never stored as done).
CREATE TABLE IF NOT EXISTS `project_gate_items` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `project_id`       INT NOT NULL,
    `stage_id`         INT NOT NULL,
    `kind`             VARCHAR(10) NOT NULL DEFAULT 'check',          -- check | document | signoff | change
    `title`            VARCHAR(200) NOT NULL,
    `analyst_id`       INT NULL,                                      -- signoff: who signs
    `change_id`        INT NULL,                                      -- change: which linked change
    `document_id`      INT NULL,                                      -- document: the one that satisfies it
    `done_by_id`       INT NULL,
    `done_datetime`    DATETIME NULL,
    `notes`            VARCHAR(500) NULL,
    `position`         INT NOT NULL DEFAULT 0,
    `created_by_id`    INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `idx_pgi_stage` (`stage_id`, `position`),
    KEY `ix_pgi_project` (`project_id`),
    KEY `ix_pgi_analyst` (`analyst_id`),
    CONSTRAINT `fk_pgi_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pgi_stage` FOREIGN KEY (`stage_id`) REFERENCES `project_stages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pgi_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_pgi_done_by` FOREIGN KEY (`done_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One measurement of a benefit, on a date. The latest by date is "now".
CREATE TABLE IF NOT EXISTS `project_benefit_measures` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `benefit_id`       INT NOT NULL,
    `value`            DECIMAL(18,2) NOT NULL,
    `measured_date`    DATE NOT NULL,
    `note`             VARCHAR(500) NULL,
    `recorded_by_id`   INT NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- 3.3.0: System -> Demo data
    PRIMARY KEY (`id`),
    KEY `idx_pbm_benefit` (`benefit_id`, `measured_date`),
    CONSTRAINT `fk_pbm_benefit` FOREIGN KEY (`benefit_id`) REFERENCES `project_benefits` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pbm_recorded_by` FOREIGN KEY (`recorded_by_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Projects 3.3.0: the AI project assistant (Ask AI on a project) - includes/projects/assistant_chat.php.
-- One conversation per person per project (analyst_id), or one shared by the project when
-- Projects -> Settings -> AI -> Assistant memory is 'project' (analyst_id NULL). `summary` is the
-- long-term memory: older turns folded into a few paragraphs, so a long conversation resumes warm.
CREATE TABLE IF NOT EXISTS `project_ai_threads` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `project_id`        INT NOT NULL,
    `analyst_id`        INT NULL,                                   -- NULL = the project's shared conversation
    `summary`           MEDIUMTEXT NULL,                            -- what earlier turns established
    `summary_upto_id`   INT NULL,                                   -- the last message folded into it
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pait_owner` (`project_id`, `analyst_id`),
    KEY `ix_pait_analyst` (`analyst_id`),
    CONSTRAINT `fk_pait_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pait_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_ai_messages` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `thread_id`         INT NOT NULL,
    `role`              VARCHAR(10) NOT NULL,                       -- user | assistant
    `kind`              VARCHAR(10) NOT NULL DEFAULT 'chat',        -- chat | open (a greeting) | resume (since we last spoke)
    `content`           MEDIUMTEXT NULL,
    `proposals`         MEDIUMTEXT NULL,                            -- JSON: changes the assistant proposed, each with its status
    `looked_at`         TEXT NULL,                                  -- JSON: the read tools it used, for 'what did it check'
    `analyst_id`        INT NULL,                                   -- who wrote it (a user turn), or who it answered
    `model`             VARCHAR(120) NULL,
    `tokens_in`         INT NULL,
    `tokens_out`        INT NULL,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_paim_thread` (`thread_id`, `id`),
    CONSTRAINT `fk_paim_thread` FOREIGN KEY (`thread_id`) REFERENCES `project_ai_threads` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_paim_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Files: secure file and folder sharing on a desktop (files/).
-- PESSIMISTIC: nothing is visible to anybody until a files_permissions row
-- grants it. The bytes live on disk as <storage root>/yyyy/mm/dd/<random>.bin;
-- the real name, type, size and SHA-256 live here only. See includes/files/.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `files_folders` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `parent_id`             INT NULL,                               -- NULL = a top-level folder
    `name`                  VARCHAR(255) NOT NULL,
    `inherit_permissions`   TINYINT(1) NOT NULL DEFAULT 1,          -- 1 = parent's entries apply here too
    `watermark`             TINYINT(1) NULL,                        -- viewer watermark: NULL = as the parent, 0 off, 1 on
    `created_by`            INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_by`            INT NULL,
    `updated_datetime`      DATETIME NULL,
    `deleted_by`            INT NULL,
    `deleted_datetime`      DATETIME NULL,                          -- set = in the recycle bin
    `managed_module`        VARCHAR(40) NULL,                       -- 6.10.0: a module-managed folder - access comes from this module, never from shares
    `managed_record_id`     INT NULL,                               -- the record it belongs to (NULL = the module's own top or year folder)
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_files_folders_parent` (`parent_id`, `deleted_datetime`),
    KEY `ix_files_folders_managed` (`managed_module`, `managed_record_id`),
    KEY `ix_files_folders_deleted` (`deleted_datetime`),
    CONSTRAINT `fk_files_folders_parent` FOREIGN KEY (`parent_id`) REFERENCES `files_folders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `files_items` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `folder_id`             INT NOT NULL,
    `name`                  VARCHAR(255) NOT NULL,
    `current_version_id`    INT NULL,
    `size_bytes`            BIGINT NOT NULL DEFAULT 0,              -- of the current version
    `mime_type`             VARCHAR(150) NULL,
    `created_by`            INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_by`            INT NULL,
    `updated_datetime`      DATETIME NULL,
    `deleted_by`            INT NULL,
    `deleted_datetime`      DATETIME NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_files_items_folder` (`folder_id`, `deleted_datetime`),
    KEY `ix_files_items_deleted` (`deleted_datetime`),
    CONSTRAINT `fk_files_items_folder` FOREIGN KEY (`folder_id`) REFERENCES `files_folders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per uploaded version. A copied file SHARES its source's storage_path
-- rather than duplicating the bytes, so a purge must check nothing else points
-- at a .bin before deleting it.
CREATE TABLE IF NOT EXISTS `files_versions` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `item_id`               INT NOT NULL,
    `version_no`            INT NOT NULL DEFAULT 1,
    `storage_path`          VARCHAR(255) NOT NULL,                  -- relative to the storage root: yyyy/mm/dd/<hex>.bin
    `size_bytes`            BIGINT NOT NULL DEFAULT 0,
    `mime_type`             VARCHAR(150) NULL,
    `sha256`                CHAR(64) NULL,
    `uploaded_by`           INT NULL,
    `uploaded_datetime`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `note`                  VARCHAR(255) NULL,                      -- what changed, typed with Upload new version (GH #303)
    `restored_from_no`      INT NULL,                               -- set = this version is a restore of version N (shares its bytes)
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_files_versions_item` (`item_id`, `version_no`),
    KEY `ix_files_versions_path` (`storage_path`),
    KEY `ix_files_versions_sha` (`sha256`),
    CONSTRAINT `fk_files_versions_item` FOREIGN KEY (`item_id`) REFERENCES `files_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grants only - there are no Deny entries. level: 1 View, 2 Download, 3 Upload,
-- 4 Modify, 5 Full control; each includes the ones below it.
CREATE TABLE IF NOT EXISTS `files_permissions` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `folder_id`             INT NOT NULL,
    `principal_type`        VARCHAR(10) NOT NULL,                   -- analyst | team
    `principal_id`          INT NOT NULL,
    `level`                 TINYINT NOT NULL DEFAULT 1,
    `granted_by`            INT NULL,
    `granted_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_permission` (`folder_id`, `principal_type`, `principal_id`),
    KEY `ix_files_permissions_principal` (`principal_type`, `principal_id`),
    CONSTRAINT `fk_files_permissions_folder` FOREIGN KEY (`folder_id`) REFERENCES `files_folders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- EVERY action, including reads and refusals. No foreign keys on purpose: the
-- trail must outlive the folders, files and people it mentions, so the name and
-- path are copied in at the time.
CREATE TABLE IF NOT EXISTS `files_audit` (
    `id`                    BIGINT NOT NULL AUTO_INCREMENT,
    `analyst_id`            INT NULL,
    `analyst_name`          VARCHAR(150) NULL,
    `action`                VARCHAR(40) NOT NULL,
    `folder_id`             INT NULL,
    `item_id`               INT NULL,
    `version_id`            INT NULL,
    `target_path`           VARCHAR(1000) NULL,
    `detail`                TEXT NULL,                              -- JSON
    `ip_address`            VARCHAR(45) NULL,
    `user_agent`            VARCHAR(255) NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer
    PRIMARY KEY (`id`),
    KEY `ix_files_audit_created` (`created_datetime`),
    KEY `ix_files_audit_item` (`item_id`, `id`),
    KEY `ix_files_audit_folder` (`folder_id`, `id`),
    KEY `ix_files_audit_analyst` (`analyst_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shortcuts. EITHER in a folder (folder_id set: everyone who can see the folder
-- sees it - but only if they can also see the target) OR on one person's desktop
-- (analyst_id set, folder_id NULL). A shortcut grants nothing: opening it goes
-- through the target's own permissions.
CREATE TABLE IF NOT EXISTS `files_shortcuts` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `folder_id`             INT NULL,                               -- in this folder
    `analyst_id`            INT NULL,                               -- on this person's desktop
    `target_type`           VARCHAR(10) NOT NULL,                   -- folder | item
    `target_id`             INT NOT NULL,
    `name`                  VARCHAR(255) NOT NULL,
    `created_by`            INT NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `ix_files_shortcuts_folder` (`folder_id`),
    KEY `ix_files_shortcuts_analyst` (`analyst_id`),
    KEY `ix_files_shortcuts_target` (`target_type`, `target_id`),
    CONSTRAINT `fk_files_shortcuts_folder` FOREIGN KEY (`folder_id`) REFERENCES `files_folders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A chunked upload in progress. The pieces collect in <storage root>/_incoming/<token>.part.
CREATE TABLE IF NOT EXISTS `files_uploads` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `token`                 CHAR(32) NOT NULL,
    `analyst_id`            INT NOT NULL,
    `folder_id`             INT NOT NULL,
    `item_id`               INT NULL,                               -- set = a new version of this file
    `replace_mode`          VARCHAR(10) NULL,                       -- 'overwrite' = the file's earlier versions are deleted on finish (GH #303)
    `version_note`          VARCHAR(255) NULL,                      -- the note for the new version
    `file_name`             VARCHAR(255) NOT NULL,
    `size_bytes`            BIGINT NOT NULL DEFAULT 0,
    `received_bytes`        BIGINT NOT NULL DEFAULT 0,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_uploads_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Moving stored bytes between storage locations (a folder, S3-compatible storage).
-- One row per stored object to copy; reads fall back to the previous location until
-- its row is 'verified'. See includes/files/storage_migration.php.
CREATE TABLE IF NOT EXISTS `storage_migration_items` (
    `id`                    BIGINT NOT NULL AUTO_INCREMENT,
    `store`                 VARCHAR(20) NOT NULL,                   -- files
    `object_key`            VARCHAR(255) NOT NULL,
    `size_bytes`            BIGINT NOT NULL,
    `sha256`                CHAR(64) NULL,
    `state`                 VARCHAR(10) NOT NULL DEFAULT 'pending', -- pending | verified | failed | removed | skipped
    `attempts`              INT NOT NULL DEFAULT 0,
    `last_error`            VARCHAR(500) NULL,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_storage_migration_key` (`store`, `object_key`),
    KEY `ix_storage_migration_state` (`store`, `state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stored bytes of permanently deleted Files whose deletion could not reach storage
-- (S3 down). The rows that pointed at them are already gone; the
-- files_recycle_purge job tries again. See includes/services/files_recycle.php.
CREATE TABLE IF NOT EXISTS `files_purge_pending` (
    `id`                    BIGINT NOT NULL AUTO_INCREMENT,
    `storage_path`          VARCHAR(255) NOT NULL,                  -- yyyy/mm/dd/<hex>.bin
    `attempts`              INT NOT NULL DEFAULT 0,
    `last_error`            VARCHAR(500) NULL,
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_purge_pending_path` (`storage_path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files thumbnails (GH #424): one small picture per stored fingerprint, shared by
-- every copy of the same file. Made once - by the server for pictures, by the
-- uploader's browser for a PDF's first page - and kept in the database, so a move
-- to another storage location takes nothing to carry over. status says why a file
-- has none (waiting for a browser, too large, unsupported, failed), so a file is
-- tried once and set aside rather than retried on every folder open.
CREATE TABLE IF NOT EXISTS `files_thumbnails` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `sha256`                CHAR(64) NOT NULL,                      -- files_versions.sha256
    `status`                VARCHAR(16) NOT NULL,                   -- ready | too_large | unsupported | failed
    `mime_type`             VARCHAR(30) NULL,                       -- image/webp, or image/jpeg without WebP in GD
    `width`                 SMALLINT NULL,
    `height`                SMALLINT NULL,
    `data`                  MEDIUMBLOB NULL,                        -- the picture, a few KB
    `made_by`               VARCHAR(10) NULL,                       -- server | browser
    `made_by_id`            INT NULL,                               -- the analyst whose browser drew it
    `detail`                VARCHAR(255) NULL,                      -- why it could not be made
    `created_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_thumbnails_sha` (`sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Discussion #545: one profile photo per person (users) and per analyst, re-drawn by the
-- server to small squares (never served as uploaded). `source` is where it came from, and
-- decides what may replace it: a photo set by hand (manual, self, api) is replaced only by
-- hand; a directory (entra, ldap) replaces only its own (`source_provider_id`), or fills an
-- empty one. `source_etag` tells a sync whether the directory's photo changed.
-- includes/person_photos.php has the rules.
CREATE TABLE IF NOT EXISTS `person_photos` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `owner_type`            VARCHAR(10) NOT NULL,                   -- user | analyst
    `owner_id`              INT NOT NULL,
    `photo_96`              MEDIUMBLOB NOT NULL,                    -- 96 x 96 JPEG
    `photo_32`              BLOB NOT NULL,                          -- 32 x 32 JPEG
    `mime_type`             VARCHAR(30) NOT NULL DEFAULT 'image/jpeg',
    `source`                VARCHAR(10) NOT NULL,                   -- manual | self | api | entra | ldap
    `source_provider_id`    INT NULL,                               -- the auth_providers row of a directory source
    `source_etag`           VARCHAR(100) NULL,
    `updated_by_analyst_id` INT NULL,
    `updated_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`               TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_person_photos_owner` (`owner_type`, `owner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files kept on the server as well as in S3-compatible storage ("Make available offline").
-- A mark on a folder covers everything in it, now and later; only the current version
-- of each file is copied, to <storage root>/offline/<key>. See includes/files/offline.php.
CREATE TABLE IF NOT EXISTS `files_offline` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `target_type`           VARCHAR(10) NOT NULL,                   -- folder | item
    `target_id`             INT NOT NULL,
    -- 1 = "Don't keep offline": left out of a folder kept offline (the nearest mark wins).
    `excluded`              TINYINT(1) NOT NULL DEFAULT 0,
    `marked_by`             INT NULL,
    `marked_datetime`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_offline_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The offline copies on the server, one row per stored file: 'ready' (a complete copy of
-- size_bytes) or 'failed' (its copy failed at failed_datetime; tried again a day later).
-- Written by includes/services/files_offline.php; read for the ticks and the Storage tab.
CREATE TABLE IF NOT EXISTS `files_offline_copies` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `storage_path`          VARCHAR(255) NOT NULL,                  -- yyyy/mm/dd/<hex>.bin
    `size_bytes`            BIGINT NOT NULL DEFAULT 0,
    `state`                 VARCHAR(10) NOT NULL,                   -- ready | failed
    `failed_datetime`       DATETIME NULL,
    `updated_datetime`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_offline_copies_path` (`storage_path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where the kept files directly in each folder stand (0 ready, 1 failed, 2 pending), so a
-- folder's offline tick is one lookup. Rewritten by the files_offline_sync job each run;
-- set to pending by the service when something is added to copy.
CREATE TABLE IF NOT EXISTS `files_offline_folders` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `folder_id`             INT NOT NULL,
    `state`                 TINYINT NOT NULL DEFAULT 2,
    `updated_datetime`      DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),   -- to the millisecond: a run keeps rows marked pending after it began
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_offline_folders_folder` (`folder_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 1;

-- Seed: the project roles a fresh install starts with (PRINCE2-style, in our
-- own words). Only into an empty table, so an edited list is never put back.
INSERT INTO `project_roles` (`name`, `description`, `display_order`)
SELECT * FROM (
    SELECT 'Executive' AS n, 'Owns the business case and makes the final call at each gate' AS d, 1 AS o UNION ALL
    SELECT 'Senior User', 'Speaks for the people who will use what the project delivers', 2 UNION ALL
    SELECT 'Senior Supplier', 'Speaks for the people building or supplying it', 3 UNION ALL
    SELECT 'Project Manager', 'Runs the project day to day', 4 UNION ALL
    SELECT 'Team Manager', 'Leads a team delivering part of the work', 5 UNION ALL
    SELECT 'Project Assurance', 'Checks independently that the project is being run properly', 6 UNION ALL
    SELECT 'Project Support', 'Helps with plans, records and admin', 7 UNION ALL
    SELECT 'Team member', 'Does the work', 8 UNION ALL
    SELECT 'Stakeholder', 'Needs to be kept informed', 9
) s
WHERE NOT EXISTS (SELECT 1 FROM `project_roles` LIMIT 1);

-- Seed: the domain statuses a fresh install starts with. Only into an empty
-- table, so a deliberately edited list is never put back.
INSERT INTO `domain_statuses` (`name`, `colour`, `alerts_enabled`, `display_order`)
SELECT * FROM (
    SELECT 'Active' AS n, '#16a34a' AS c, 1 AS a, 1 AS o UNION ALL
    SELECT 'Transfer in progress', '#2563eb', 1, 2 UNION ALL
    SELECT 'Parked', '#64748b', 1, 3 UNION ALL
    SELECT 'Letting lapse', '#d97706', 0, 4 UNION ALL
    SELECT 'Cancelled', '#dc2626', 0, 5
) s
WHERE NOT EXISTS (SELECT 1 FROM `domain_statuses` LIMIT 1);

-- Seed: the certificate types, into an empty table only (the same rule).
INSERT INTO `domain_certificate_types` (`name`, `display_order`)
SELECT * FROM (
    SELECT 'DV (domain validated)' AS n, 1 AS o UNION ALL
    SELECT 'OV (organisation validated)', 2 UNION ALL
    SELECT 'EV (extended validation)', 3 UNION ALL
    SELECT 'Wildcard', 4 UNION ALL
    SELECT 'Multi-domain (SAN)', 5 UNION ALL
    SELECT 'Code signing', 6 UNION ALL
    SELECT 'Email (S/MIME)', 7 UNION ALL
    SELECT 'Client / device', 8 UNION ALL
    SELECT 'Internal CA', 9 UNION ALL
    SELECT 'Other', 10
) t
WHERE NOT EXISTS (SELECT 1 FROM `domain_certificate_types` LIMIT 1);
-- ===========================================================================
-- Starters & leavers (4.6.0). A case is someone joining, moving or leaving.
-- The module owns only what nothing else holds - who, which kind, which date,
-- which template - and drives the rest through other modules' services: the
-- steps are TASKS (a parent task, a subtask per step), kit moves through ASSET
-- custody, checklists come from CHECKLISTS, automation from WORKFLOWS.
-- See includes/starters/service.php.
-- ===========================================================================

-- What happens for a kind of change: a named list of steps.
CREATE TABLE IF NOT EXISTS `jml_templates` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `tenant_id`         INT NULL,                       -- NULL = shared by every company
    `kind`              VARCHAR(10) NOT NULL,           -- starter | mover | leaver (JmlKind)
    `name`              VARCHAR(150) NOT NULL,
    `description`       VARCHAR(500) NULL,
    `is_active`         TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`     INT NOT NULL DEFAULT 0,
    -- The questions (a Forms form, any version of it) - asked on the case's task,
    -- or answered in the portal before the case opens. NULL = no questions.
    `form_id`           INT NULL,
    -- When a form opens a case, which template it gets: JSON {match, rules:[{question,
    -- op, value}]} against the answers, by question LABEL so a new form version
    -- keeps working. NULL = the template to use when no other one matches.
    `match_rule`        TEXT NULL,
    -- GH #316: for steps raised as TICKETS - the ticket type they get (NULL = the usual
    -- default), and whether their requester gets the automatic emails and survey.
    `ticket_type_id`    INT NULL,
    `email_requester`   TINYINT(1) NOT NULL DEFAULT 0,
    -- Discussion #548: 1 = mark a case done by itself when every step is finished.
    `auto_done`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_jml_templates_kind` (`kind`, `is_active`),
    CONSTRAINT `fk_jml_templates_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_jml_templates_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_templates_ticket_type` FOREIGN KEY (`ticket_type_id`) REFERENCES `ticket_types` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One step of a template. Becomes a subtask of the case's task, due
-- due_offset_days from the case's date (negative = before it), for the team or
-- analyst named, with the checklist template attached if one is chosen.
CREATE TABLE IF NOT EXISTS `jml_template_steps` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `template_id`            INT NOT NULL,
    `title`                  VARCHAR(255) NOT NULL,
    `description`            TEXT NULL,
    `assigned_team_id`       INT NULL,
    `assigned_analyst_id`    INT NULL,
    `due_offset_days`        INT NOT NULL DEFAULT 0,
    `checklist_template_id`  INT NULL,
    -- Only if: JSON {match, rules:[{question, op, value}]} against the case's
    -- answers (same operators as a form's show/hide rules). NULL = always.
    `condition_rule`         TEXT NULL,
    -- GH #316: raised as a 'task' (a subtask of the case, as always) or a 'ticket'.
    -- Ticket steps with the same ticket_name become ONE ticket, each step an item of
    -- its checklist. Blank = a ticket of its own.
    `raise_as`               VARCHAR(10) NOT NULL DEFAULT 'task',
    `ticket_name`            VARCHAR(100) NULL,
    `display_order`          INT NOT NULL DEFAULT 0,
    `is_demo`                TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_jml_template_steps_template` (`template_id`, `display_order`),
    CONSTRAINT `fk_jml_steps_template` FOREIGN KEY (`template_id`) REFERENCES `jml_templates` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_jml_steps_team` FOREIGN KEY (`assigned_team_id`) REFERENCES `teams` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_steps_analyst` FOREIGN KEY (`assigned_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_steps_checklist` FOREIGN KEY (`checklist_template_id`) REFERENCES `checklist_templates` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A case: one person joining, moving or leaving on a date. The work is the
-- task parent_task_id and its subtasks - progress is read from them, never
-- stored here twice.
CREATE TABLE IF NOT EXISTS `jml_cases` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `tenant_id`           INT NULL,                     -- NULL = the Default company
    `kind`                VARCHAR(10) NOT NULL,         -- starter | mover | leaver
    -- The person: a user already in FreeITSM, or - for a starter not yet in
    -- Users - just a name and an email until they are added.
    `user_id`             INT NULL,
    `person_name`         VARCHAR(255) NOT NULL,
    `person_email`        VARCHAR(255) NULL,
    `job_title`           VARCHAR(150) NULL,
    `manager_user_id`     INT NULL,
    `effective_date`      DATE NOT NULL,                -- first day, move date or last day
    `status`              VARCHAR(12) NOT NULL DEFAULT 'open',   -- open | done | cancelled
    `template_id`         INT NULL,
    `parent_task_id`      INT NULL,
    -- The answers: a Forms submission - from the portal, or filled in on the task.
    `form_submission_id`  INT NULL,
    -- 1 while the template's steps wait for the answers they depend on.
    `steps_pending`       TINYINT(1) NOT NULL DEFAULT 0,
    `notes`               TEXT NULL,
    `owner_analyst_id`    INT NULL,
    `created_by`          INT NULL,
    `created_datetime`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_datetime`  DATETIME NULL,
    -- Discussion #548: when every step was last seen finished (the jml.steps_finished
    -- trigger fires once per finish); NULL while a step is open.
    `steps_finished_datetime` DATETIME NULL,
    `is_demo`             TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_jml_cases_status_date` (`status`, `effective_date`),
    KEY `idx_jml_cases_tenant` (`tenant_id`),
    KEY `idx_jml_cases_user` (`user_id`),
    CONSTRAINT `fk_jml_cases_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_manager` FOREIGN KEY (`manager_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_template` FOREIGN KEY (`template_id`) REFERENCES `jml_templates` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_task` FOREIGN KEY (`parent_task_id`) REFERENCES `tasks` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_owner` FOREIGN KEY (`owner_analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_created_by` FOREIGN KEY (`created_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_jml_cases_submission` FOREIGN KEY (`form_submission_id`) REFERENCES `form_submissions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GH #316: the tickets a case raised (template steps raised as tickets). Progress
-- counts each as one step, done when the ticket is closed. mute_requester is the
-- template's "email the requester" when the ticket was raised, kept here so a later
-- change to the template does not change tickets already out (includes/ticket_requester_mute.php).
CREATE TABLE IF NOT EXISTS `jml_case_tickets` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `case_id`          INT NOT NULL,
    `ticket_id`        INT NOT NULL,
    `ticket_name`      VARCHAR(100) NULL,
    `mute_requester`   TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jml_case_ticket` (`case_id`, `ticket_id`),
    KEY `idx_jml_case_tickets_ticket` (`ticket_id`),
    CONSTRAINT `fk_jml_ct_case` FOREIGN KEY (`case_id`) REFERENCES `jml_cases` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_jml_ct_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A case's history, the same shape as project_audit.
CREATE TABLE IF NOT EXISTS `jml_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `case_id`          INT NOT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_jml_audit_case` (`case_id`, `created_datetime`),
    CONSTRAINT `fk_jml_audit_case` FOREIGN KEY (`case_id`) REFERENCES `jml_cases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------
-- The help assistant's index (wiki Help-Assistant-Design)
-- ----------------------------------------------------------
-- ONLY A CACHE. The help pages and language files are the truth; this is what
-- the builder (includes/help_index.php) rendered from them, one row per help
-- section per language, so the assistant can search without rendering pages.
-- Emptying it loses nothing - the next build fills it again.
CREATE TABLE IF NOT EXISTS `help_sections` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    -- The page and the section's id on it: 'tickets/help.php#settings'.
    `section_key`      VARCHAR(191) NOT NULL,
    -- The language folder code: 'en', 'de', 'pt-BR'.
    `locale`           VARCHAR(10) NOT NULL DEFAULT 'en',
    `page`             VARCHAR(150) NOT NULL,
    `anchor`           VARCHAR(100) NOT NULL,
    -- The module the page belongs to ('system' for System help) - the access filter.
    `module`           VARCHAR(50) NOT NULL,
    -- A capability (the Cap enum) the section describes, from data-cap; NULL when open to the module.
    `cap`              VARCHAR(80) NULL,
    `title`            VARCHAR(255) NOT NULL,
    `body`             MEDIUMTEXT NOT NULL,
    -- sha256 of title + body: what the section says now.
    `text_hash`        CHAR(64) NOT NULL,
    `built_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_help_sections_key_locale` (`section_key`, `locale`),
    KEY `idx_help_sections_locale_module` (`locale`, `module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The help assistant's vectors: one per help section per embedding MODEL, so a
-- new model can be built while the old one keeps answering. Only vectors made by
-- the model in use (help_vectors_model) are ever compared with a question - from
-- different models they mean nothing to each other. Also only a cache.
CREATE TABLE IF NOT EXISTS `help_section_vectors` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `section_id`       INT NOT NULL,
    -- The model's identity, aiEmbeddingModelId(): 'openai:text-embedding-3-small@512'.
    `model`            VARCHAR(120) NOT NULL,
    -- The section's text_hash when this was made - different from the section's now means out of date.
    `text_hash`        CHAR(64) NOT NULL,
    -- float32, base64 (aiVectorPack()).
    `vector`           MEDIUMTEXT NOT NULL,
    -- 'built' here, or 'release' when it came with a FreeITSM release; and which one.
    `source`           VARCHAR(20) NOT NULL DEFAULT 'built',
    `source_version`   VARCHAR(20) NULL,
    `built_datetime`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_help_section_vectors` (`section_id`, `model`),
    KEY `idx_help_section_vectors_model` (`model`),
    CONSTRAINT `fk_help_section_vectors_section` FOREIGN KEY (`section_id`) REFERENCES `help_sections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Questions the help assistant could not answer - the list of help that is
-- missing, in people's own words. Admins see it on System -> Help assistant and
-- get a bell notification; the asker never does. analyst_id is only filled in
-- for an analyst whose name an admin chose to record (help_assistant_named).
CREATE TABLE IF NOT EXISTS `help_assistant_unanswered` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `question`         VARCHAR(500) NOT NULL,
    `locale`           VARCHAR(10) NOT NULL,
    -- The module the asker was in, when the page said.
    `module`           VARCHAR(50) NULL,
    -- 'none' (nothing found), 'weak' (only weak matches) or 'not_covered' (the AI read the help and said so).
    `kind`             VARCHAR(20) NOT NULL,
    -- The closest section it did find, if any.
    `best_title`       VARCHAR(255) NULL,
    `analyst_id`       INT NULL,
    `dealt_by`         INT NULL,
    `dealt_datetime`   DATETIME NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_help_assistant_unanswered_open` (`dealt_datetime`, `id`),
    CONSTRAINT `fk_help_assistant_unanswered_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_help_assistant_unanswered_dealt_by` FOREIGN KEY (`dealt_by`) REFERENCES `analysts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The help assistant's conversation, one row per message, per analyst - kept
-- across pages until they click Reset (which deletes their rows). Only ever
-- shown to that analyst.
CREATE TABLE IF NOT EXISTS `help_assistant_messages` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `analyst_id`       INT NOT NULL,
    -- 'user' (the question) or 'assistant' (the reply).
    `role`             VARCHAR(10) NOT NULL,
    `body`             TEXT NOT NULL,
    -- The reply's kind (clear / several / weak / module / none) and its results, as JSON.
    `results`          MEDIUMTEXT NULL,
    `created_datetime` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_help_assistant_messages_analyst` (`analyst_id`, `id`),
    CONSTRAINT `fk_help_assistant_messages_analyst` FOREIGN KEY (`analyst_id`) REFERENCES `analysts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emailed reports sent as a download link (5.3.0, includes/report_downloads.php).
-- Only the SHA-256 of the link's token is stored, never the token. The PDF lives
-- in uploads/report-downloads/ (denied to the web) and is read only by
-- api/system/report_download.php, which lets nobody but the owner have it.
-- Every create, download and refusal is in system_logs as 'report_download'.
-- file_deleted_at: the scheduled tidy-up removed the file (the row is kept).
CREATE TABLE IF NOT EXISTS `report_downloads` (
    `id`                  INT NOT NULL AUTO_INCREMENT,
    `token_hash`          CHAR(64) NOT NULL,
    `analyst_id`          INT NOT NULL,
    `filename`            VARCHAR(255) NOT NULL,
    `mime`                VARCHAR(100) NOT NULL DEFAULT 'application/pdf',
    `size_bytes`          INT NOT NULL DEFAULT 0,
    `storage_path`        VARCHAR(100) NOT NULL,
    `created_at`          DATETIME NOT NULL,
    `expires_at`          DATETIME NOT NULL,
    `revoked_at`          DATETIME NULL,
    `revoked_by`          INT NULL,
    `download_count`      INT NOT NULL DEFAULT 0,
    `last_downloaded_at`  DATETIME NULL,
    `file_deleted_at`     DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_report_downloads_token` (`token_hash`),
    KEY `idx_report_downloads_analyst` (`analyst_id`, `id`),
    KEY `idx_report_downloads_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==========================================================
-- Consumables (Assets -> Consumables, 5.8.0): the things a service desk COUNTS
-- rather than tracks one by one - toner, paper, mice, RAM. Design and decisions:
-- wiki Consumables-Design. includes/services/consumables.php is the only writer.
--
-- 🔑 STOCK IS A LEDGER. consumable_movements is append-only: a movement is never
-- updated or deleted, a mistake is undone by a reversing movement. consumable_stock
-- is the running total, changed only in the same transaction as the movement that
-- explains it; ConsumablesService::verify() checks the two still agree.
--
-- 🔑 A STORE ON EVERY ROW. One store per company to start (Ed, 2026-11-21), made
-- on first use - but stock and movements always name the store, so more stores per
-- company later is screens and a transfer, not a data migration.
-- ==========================================================

CREATE TABLE IF NOT EXISTS `consumable_types` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL,
    `description`      VARCHAR(255) NULL,
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `display_order`    INT NOT NULL DEFAULT 0,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_stores` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `tenant_id`        INT NULL,          -- the company; NULL = the Default company's
    `name`             VARCHAR(150) NOT NULL,
    `location_id`      INT NULL,          -- #594: the office it is at (asset_locations); one store per location
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_datetime` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_consumable_stores_tenant` (`tenant_id`),
    -- #594: a location has one store (saveStore() says so first). Comment on its own line: the index generator reads to the end of the line.
    UNIQUE KEY `uq_consumable_stores_location` (`tenant_id`, `location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_items` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `tenant_id`             INT NULL,     -- the company it belongs to; NULL = the Default company's
    `type_id`               INT NULL,
    `name`                  VARCHAR(200) NOT NULL,
    `part_number`           VARCHAR(100) NULL,
    `unit`                  VARCHAR(30) NULL,          -- each, box, ream...
    `supplier_id`           INT NULL,
    `unit_cost`             DECIMAL(12,2) NULL,        -- the latest receipt's price, unless set by hand
    `notes`                 TEXT NULL,
    `is_active`             TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_datetime`      DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    KEY `idx_consumable_items_tenant` (`tenant_id`),
    KEY `idx_consumable_items_type` (`type_id`),
    CONSTRAINT `fk_consumable_items_type` FOREIGN KEY (`type_id`) REFERENCES `consumable_types` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- On hand per item per store, with the levels that say when to reorder.
CREATE TABLE IF NOT EXISTS `consumable_stock` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `item_id`               INT NOT NULL,
    `store_id`              INT NOT NULL,
    `on_hand`               INT NOT NULL DEFAULT 0,
    `min_level`             INT NULL,     -- the least there should ever be
    `reorder_point`         INT NULL,     -- at or below this: low, reorder
    `low_notified_datetime` DATETIME NULL, -- the bell went for this dip; cleared when stock recovers
    `updated_datetime`      DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_consumable_stock` (`item_id`, `store_id`),
    KEY `idx_consumable_stock_store` (`store_id`),
    CONSTRAINT `fk_consumable_stock_item` FOREIGN KEY (`item_id`) REFERENCES `consumable_items` (`id`),
    CONSTRAINT `fk_consumable_stock_store` FOREIGN KEY (`store_id`) REFERENCES `consumable_stores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stock takes, and per item what was expected, what was there and what that was worth.
CREATE TABLE IF NOT EXISTS `consumable_counts` (
    `id`                     INT NOT NULL AUTO_INCREMENT,
    `store_id`               INT NOT NULL,
    `status`                 VARCHAR(12) NOT NULL DEFAULT 'open',   -- open | finished | cancelled
    `note`                   VARCHAR(500) NULL,
    `started_by_analyst_id`  INT NULL,
    `started_datetime`       DATETIME NULL,
    `finished_by_analyst_id` INT NULL,
    `finished_datetime`      DATETIME NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    KEY `idx_consumable_counts_store` (`store_id`, `status`),
    CONSTRAINT `fk_consumable_counts_store` FOREIGN KEY (`store_id`) REFERENCES `consumable_stores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_count_lines` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `count_id`              INT NOT NULL,
    `item_id`               INT NOT NULL,
    `expected`              INT NOT NULL,          -- on hand when it was counted
    `counted`               INT NOT NULL,
    `difference`            INT NOT NULL,          -- counted - expected
    `unit_cost`             DECIMAL(12,2) NULL,
    `value_difference`      DECIMAL(14,2) NULL,    -- difference x unit_cost, fixed when counted
    `counted_by_analyst_id` INT NULL,
    `counted_datetime`      DATETIME NULL,
    `movement_id`           INT NULL,              -- the Counted movement that posted it, once finished
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_consumable_count_line` (`count_id`, `item_id`),
    KEY `idx_consumable_count_lines_item` (`item_id`),
    CONSTRAINT `fk_consumable_count_lines_count` FOREIGN KEY (`count_id`) REFERENCES `consumable_counts` (`id`),
    CONSTRAINT `fk_consumable_count_lines_item` FOREIGN KEY (`item_id`) REFERENCES `consumable_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A delivery (Ed, 2026-11-21): one order - its supplier, order number (optional), invoice and
-- documents - with a line per item. Every receipt belongs to one; each line is a receive
-- movement carrying delivery_id. Documents attach to it through the shared panel
-- (documentEntityRegistry 'consumable_delivery').
CREATE TABLE IF NOT EXISTS `consumable_deliveries` (
    `id`                    INT NOT NULL AUTO_INCREMENT,
    `store_id`              INT NOT NULL,
    `tenant_id`             INT NULL,          -- the store's company, for the documents' company scope
    `supplier_id`           INT NULL,
    `order_ref`             VARCHAR(100) NULL, -- the purchase order number; optional (Ed)
    `invoice_ref`           VARCHAR(100) NULL,
    `invoice_date`          DATE NULL,
    `received_date`         DATE NOT NULL,
    `note`                  VARCHAR(500) NULL,
    `created_by_analyst_id` INT NULL,
    `created_datetime`      DATETIME NOT NULL, -- UTC
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    KEY `idx_consumable_deliveries_store` (`store_id`, `received_date`),
    KEY `idx_consumable_deliveries_tenant` (`tenant_id`),
    KEY `idx_consumable_deliveries_order` (`order_ref`),
    CONSTRAINT `fk_consumable_deliveries_store` FOREIGN KEY (`store_id`) REFERENCES `consumable_stores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The ledger. APPEND-ONLY - see the note at the top of this block.
CREATE TABLE IF NOT EXISTS `consumable_movements` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `item_id`           INT NOT NULL,
    `store_id`          INT NOT NULL,
    `kind`              VARCHAR(12) NOT NULL,    -- receive | issue | return | adjust | count | reverse | transfer (#594)
    `quantity`          INT NOT NULL,            -- signed: + into the store, - out of it
    `balance_after`     INT NOT NULL,            -- on hand straight after it
    `unit_cost`         DECIMAL(12,2) NULL,      -- valued at this, for ever
    `ticket_id`         INT NULL,
    `recipient_user_id` INT NULL,                -- issued to / returned by
    `supplier_id`       INT NULL,
    `invoice_ref`       VARCHAR(100) NULL,
    `invoice_date`      DATE NULL,
    `reason`            VARCHAR(500) NULL,
    `reverses_id`       INT NULL,                -- the movement this one undoes
    `count_id`          INT NULL,                -- the stock take that posted it
    `delivery_id`       INT NULL,                -- the delivery a receipt (or its undo) belongs to
    `transfer_id`       INT NULL,                -- #594: a transfer's other half (out <-> in), both ways
    `analyst_id`        INT NULL,                -- who; NULL = FreeITSM itself
    `source`            VARCHAR(20) NOT NULL DEFAULT 'app',   -- app | ticket | api
    `created_datetime`  DATETIME NOT NULL,       -- UTC
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_consumable_movements_reverses` (`reverses_id`),   -- undone once, never twice
    KEY `idx_consumable_movements_item` (`item_id`, `store_id`, `id`),
    KEY `idx_consumable_movements_ticket` (`ticket_id`),
    KEY `idx_consumable_movements_recipient` (`recipient_user_id`),
    KEY `idx_consumable_movements_when` (`created_datetime`),
    KEY `idx_consumable_movements_delivery` (`delivery_id`),
    KEY `idx_consumable_movements_transfer` (`transfer_id`),
    CONSTRAINT `fk_consumable_movements_item` FOREIGN KEY (`item_id`) REFERENCES `consumable_items` (`id`),
    CONSTRAINT `fk_consumable_movements_store` FOREIGN KEY (`store_id`) REFERENCES `consumable_stores` (`id`),
    CONSTRAINT `fk_consumable_movements_reverses` FOREIGN KEY (`reverses_id`) REFERENCES `consumable_movements` (`id`),
    CONSTRAINT `fk_consumable_movements_delivery` FOREIGN KEY (`delivery_id`) REFERENCES `consumable_deliveries` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to an item, a type, a level or a stock take, field by field.
CREATE TABLE IF NOT EXISTS `consumable_audit` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `item_id`          INT NULL,
    `type_id`          INT NULL,
    `count_id`         INT NULL,
    `delivery_id`      INT NULL,
    `analyst_id`       INT NULL,
    `field_name`       VARCHAR(100) NOT NULL,
    `old_value`        VARCHAR(1000) NULL,
    `new_value`        VARCHAR(1000) NULL,
    `source`           VARCHAR(20) NOT NULL DEFAULT 'app',
    `created_datetime` DATETIME NOT NULL,        -- UTC
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    KEY `idx_consumable_audit_item` (`item_id`, `id`),
    KEY `idx_consumable_audit_type` (`type_id`),
    KEY `idx_consumable_audit_count` (`count_id`),
    KEY `idx_consumable_audit_delivery` (`delivery_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom fields on consumable items: the shared TypedFields engine through
-- RecordFieldsService, as companies and people have them. A field belongs to every
-- type (consumable_type_id NULL) or one type - "properties based on the item type".
CREATE TABLE IF NOT EXISTS `consumable_fields` (
    `id`                 INT NOT NULL AUTO_INCREMENT,
    `field_key`          VARCHAR(100) NOT NULL,
    `label`              VARCHAR(150) NOT NULL,
    `field_type`         VARCHAR(20) NOT NULL,
    `config`             LONGTEXT NULL,
    `help_text`          VARCHAR(500) NULL,
    `is_required`        TINYINT(1) NOT NULL DEFAULT 0,
    `display_order`      INT NOT NULL DEFAULT 0,
    `consumable_type_id` INT NULL,               -- NULL = every type
    `is_deleted`         TINYINT(1) NOT NULL DEFAULT 0,
    `created_datetime`   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_consumable_fields_type_key` (`consumable_type_id`, `field_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_field_options` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `field_id`      INT NOT NULL,
    `option_value`  VARCHAR(255) NOT NULL,
    `display_order` INT NOT NULL DEFAULT 0,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    KEY `ix_consumable_field_options_field` (`field_id`),
    CONSTRAINT `fk_consumable_field_options_field` FOREIGN KEY (`field_id`) REFERENCES `consumable_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `consumable_field_values` (
    `id`            INT NOT NULL AUTO_INCREMENT,
    `item_id`       INT NOT NULL,
    `field_id`      INT NOT NULL,
    `seq`           INT NOT NULL DEFAULT 0,
    `value_text`    TEXT NULL,
    `value_number`  DECIMAL(20,4) NULL,
    `value_date`    DATETIME NULL,
    `value_boolean` TINYINT(1) NULL,
    `value_ref_id`  INT NULL,
    `is_demo`          TINYINT(1) NOT NULL DEFAULT 0,   -- set by the demo data importer (5.8.0)
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_consumable_field_value` (`item_id`, `field_id`, `seq`),
    KEY `ix_cfv_field_text` (`field_id`, `value_text`(64)),
    CONSTRAINT `fk_cfv_item` FOREIGN KEY (`item_id`) REFERENCES `consumable_items` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_consumable_fv_field` FOREIGN KEY (`field_id`) REFERENCES `consumable_fields` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- Seed: Default admin account
-- ----------------------------------------------------------
-- Username: admin  |  Password: freeitsm
-- The account is created with must_change_password = 1, so this password cannot be
-- kept: the first sign-in can go nowhere but the change-password screen.
--
-- ⚠️ must_change_password MUST be listed here explicitly. It defaults to 0, and
-- docker-compose.yml mounts this file as a /docker-entrypoint-initdb.d script — so on
-- the Docker quickstart THIS seed runs, not the one in api/system/db_verify.php, whose
-- `COUNT(*) === 0` test then finds the row already present and never fires. Leaving the
-- column out here left admin/freeitsm permanently valid on the flagship install path,
-- while README.md promised the opposite. Reported by Erlend Volden.
INSERT INTO `analysts` (`username`, `password_hash`, `full_name`, `email`, `is_active`, `is_admin`, `must_change_password`, `created_datetime`)
SELECT 'admin', '$2y$12$z9jzs9Sqol4i.ThVE/wwL.EzvbYtZrU0GHpzUJX7UC6ODp5h.q2U2', 'Administrator', 'admin@localhost', 1, 1, 1, UTC_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `analysts` LIMIT 1);
