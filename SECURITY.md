# Security policy

FreeITSM is a service desk. Installations hold ticket histories, customer contact
details, screen recordings, mailbox credentials and, on multi-company installs,
several clients' data side by side. Security reports are genuinely welcome and will
be treated as a priority.

## Am I affected?

**If you run 7.12.0 or later, none of the problems below affect you.**
Your version is shown on the System page, and in `includes/version.php`.

| Problem | Affected versions | Fixed in | Severity | Reported by | Advisory |
|---|---|---|---|---|---|
| Portal map views could be shared beyond an analyst's companies | 7.11.0 | [7.12.0](https://github.com/edmozley/freeitsm/releases/tag/v7.12.0) | Low | @cyber-nexus-75 | [PR #634](https://github.com/edmozley/freeitsm/pull/634) |
| Changes waiting for approval visible across companies | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Moderate | @ucsurf | advisory to follow (CVE requested) |
| Locations visible and usable across companies | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Moderate | @cyber-nexus-75 | [GHSA-6rqw-w9vg-4fph](https://github.com/edmozley/freeitsm/security/advisories/GHSA-6rqw-w9vg-4fph) |
| A Knowledge folder name could run as script in the Knowledge audit | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Moderate | @cyber-nexus-75 | [GHSA-77gm-gmqf-5xhw](https://github.com/edmozley/freeitsm/security/advisories/GHSA-77gm-gmqf-5xhw) |
| Another company's cost centre name could show on the purchase order overview | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Low | @cyber-nexus-75 | [GHSA-2vcr-5hh4-f8q7](https://github.com/edmozley/freeitsm/security/advisories/GHSA-2vcr-5hh4-f8q7) |
| Some portal pages and mailbox sign-in could show internal error details | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Low | @cyber-nexus-75 | [GHSA-fv9f-r96g-27jq](https://github.com/edmozley/freeitsm/security/advisories/GHSA-fv9f-r96g-27jq) |
| Portal approvals could show internal error details | up to 7.9.0 | [7.10.0](https://github.com/edmozley/freeitsm/releases/tag/v7.10.0) | Low | @cyber-nexus-75 | [GHSA-fm3f-qg46-vhp6](https://github.com/edmozley/freeitsm/security/advisories/GHSA-fm3f-qg46-vhp6) |
| Names and saved content shown as page code in six places | up to 7.6.0 | [7.7.0](https://github.com/edmozley/freeitsm/releases/tag/v7.7.0) | Moderate | Found in my own review | [GHSA-7m44-grm4-ggx4](https://github.com/edmozley/freeitsm/security/advisories/GHSA-7m44-grm4-ggx4) |
| LMS lesson text could run script in viewers' browsers | up to 7.5.0 | [7.6.0](https://github.com/edmozley/freeitsm/releases/tag/v7.6.0) | Moderate | @cyber-nexus-75 | [GHSA-rjwp-grcp-q4hf](https://github.com/edmozley/freeitsm/security/advisories/GHSA-rjwp-grcp-q4hf) |
| Password-reset links, email links, SCORM uploads and webhooks (4 issues) | up to 6.6.0 | [6.6.1](https://github.com/edmozley/freeitsm/releases/tag/v6.6.1) | High | @BWS-Support | [GHSA-wvg2-6j79-h353](https://github.com/edmozley/freeitsm/security/advisories/GHSA-wvg2-6j79-h353) |
| Contract terms readable across companies | up to 6.6.0 | [6.6.1](https://github.com/edmozley/freeitsm/releases/tag/v6.6.1) | Moderate | @arpitjain099 | [GHSA-c533-738p-wrgj](https://github.com/edmozley/freeitsm/security/advisories/GHSA-c533-738p-wrgj) |
| Asset custom fields readable and editable across companies | up to 5.9.0 | [5.9.1](https://github.com/edmozley/freeitsm/releases/tag/v5.9.1) | Moderate | @M4ru-0x03 | [GHSA-33pg-6935-h22c](https://github.com/edmozley/freeitsm/security/advisories/GHSA-33pg-6935-h22c) |
| Tickets of other departments could be taken over and read | 5.1.0 to 5.9.0 | [5.9.1](https://github.com/edmozley/freeitsm/releases/tag/v5.9.1) | High | @M4ru-0x03 | [GHSA-p5pp-7cqw-rcmc](https://github.com/edmozley/freeitsm/security/advisories/GHSA-p5pp-7cqw-rcmc) |
| Directory sync could attach a person's record to the wrong person | up to 4.8.0 | [4.9.0](https://github.com/edmozley/freeitsm/releases/tag/v4.9.0) | Moderate | @vsc55 | [GHSA-gwgh-rphf-wjcq](https://github.com/edmozley/freeitsm/security/advisories/GHSA-gwgh-rphf-wjcq) |
| A crafted link could run script in the Tickets attachment viewer | 1.0.0 to 2.10.1 | [2.10.2](https://github.com/edmozley/freeitsm/releases/tag/v2.10.2) | Moderate | @KHr00t | [GHSA-77cq-6f86-qp6p](https://github.com/edmozley/freeitsm/security/advisories/GHSA-77cq-6f86-qp6p) |

Some fixes were found by the project itself rather than reported, and have no
advisory; those are described in the **Security** section of the release notes of the
version that fixed them (for example [6.6.0](https://github.com/edmozley/freeitsm/releases/tag/v6.6.0)).
Only the latest release is supported, so the answer to every row is the same: upgrade.

## Reporting a vulnerability

**Please do not open a public issue or a Discussion for a security problem.** Those
are visible to everyone, including before there is a fix, and every FreeITSM
installation is self-hosted — operators need a chance to upgrade.

Use one of these instead:

1. **GitHub private vulnerability reporting** — the *Report a vulnerability* button
   on the [Security tab](https://github.com/edmozley/freeitsm/security). This is the
   preferred route: it is private, it threads properly, and it is where an advisory
   would be published from.
2. **Email** — <edmozley@gmail.com>. Say "FreeITSM security" in the subject line.

You do not need to write an exploit, and you are not expected to. A description, a
file and line reference, and enough detail to reproduce it is more than enough.

## What to expect

- **Acknowledgement within a few days.** FreeITSM is maintained by one person in his
  own time, so please allow for that; if you have heard nothing in a week, chase.
- A decision on severity, and an honest answer if a report is not something that will
  be fixed, with the reasoning.
- Credit in the changelog and in any advisory, unless you would rather not be named.
- No legal action for good-faith research against your own installation.

## Scope

**In scope:** the application in this repository — authentication and session
handling, the permission and multi-company isolation layers, file upload and
serving, injection of any kind, secrets at rest, the REST API, and the bundled
third-party libraries listed in [VENDOR.md](VENDOR.md).

**Out of scope:** anything about a specific person's deployment rather than the
code — an operator's TLS configuration, an out-of-date PHP, a database exposed to
the internet, or a `/setup` folder left in place on a live install. Findings that
depend on an attacker already having administrator access are usually
post-compromise impact rather than a vulnerability, but say so and send it anyway if
you think it matters; more than one report in that shape has been worth fixing.

## Testing safely

Test against your own installation. Do not test against somebody else's service
desk, and please do not use automated scanners against a host you do not own.

If you want an install to attack, `docker compose up` gives you a throwaway one in a
couple of minutes — see the [README](README.md).

## Things worth knowing before you dig

Written down so nobody spends an afternoon rediscovering them:

- `includes/uploads.php` is the single home for upload rules. Anything writing files
  outside it is a bug worth reporting on its own.
- `includes/tenancy.php` holds the multi-company isolation checks; endpoints that
  bypass it and query tables directly are the likeliest source of cross-company
  problems.
- The CSRF check in `includes/csrf.php` covers every method except `GET`, so every
  endpoint that writes must call `csrfRequireWriteMethod()`; `tests/get-must-not-write.php`
  enforces it. An endpoint that changes something on a `GET` anyway is worth reporting.
- `api/system/db_verify.php` builds and migrates the schema. It is administrator-only
  except on an install with no analyst accounts yet, where it is the bootstrap.
- There is no `composer.json` or `package.json`, so no dependency scanner sees the
  bundled libraries. [VENDOR.md](VENDOR.md) lists them with versions.

## Credits

- **Erlend Volden** — a private audit in August 2026 covering
  attachment handling, credential storage at rest, session management, default
  credentials and multi-company isolation. Nine security findings, every one of them
  real, plus three correctness issues found while tracing them.
