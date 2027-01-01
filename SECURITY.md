# Security policy

FreeITSM is a service desk. Installations hold ticket histories, customer contact
details, screen recordings, mailbox credentials and, on multi-company installs,
several clients' data side by side. Security reports are genuinely welcome and will
be treated as a priority.

## Am I affected?

**If you run 7.17.0 or later, none of the problems below affect you.**
Your version is shown on the System page, and in `includes/version.php`.

| Problem | Affected versions | Fixed in | Severity | Reported by | Advisory |
|---|---|---|---|---|---|
| An inbound email could run script in the analyst's browser | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | High | @ooclaar, then KVC | [GHSA-q84q-j3v8-8r2x](https://github.com/edmozley/freeitsm/security/advisories/GHSA-q84q-j3v8-8r2x) |
| RFP Builder sections stored and shown as page code | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | High | KVC (published without coordinated disclosure) | [GHSA-gphf-cmrw-j372](https://github.com/edmozley/freeitsm/security/advisories/GHSA-gphf-cmrw-j372) |
| Any Tickets analyst could take over the triage queue and a domain's email | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | High | KVC (published without coordinated disclosure) | [GHSA-7jpq-hwj5-hgcr](https://github.com/edmozley/freeitsm/security/advisories/GHSA-7jpq-hwj5-hgcr) |
| Contract terms stored and shown as page code | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | High | KVC (published without coordinated disclosure) | [GHSA-4pm6-87jf-2246](https://github.com/edmozley/freeitsm/security/advisories/GHSA-4pm6-87jf-2246) |
| Status and priority names shown as page code in search results and the calendar | up to 7.6.0 | [7.7.0](https://github.com/edmozley/freeitsm/releases/tag/v7.7.0) | High | KVC (published without coordinated disclosure) | [GHSA-mj65-7r6f-hp55](https://github.com/edmozley/freeitsm/security/advisories/GHSA-mj65-7r6f-hp55) |
| Change field labels shown as page code | up to 7.6.0 | [7.7.0](https://github.com/edmozley/freeitsm/releases/tag/v7.7.0) | High | KVC (published without coordinated disclosure) | [GHSA-4rcv-hhwg-rr88](https://github.com/edmozley/freeitsm/security/advisories/GHSA-4rcv-hhwg-rr88) |
| LMS lesson content shown as page code | before 7.6.0 | [7.6.0](https://github.com/edmozley/freeitsm/releases/tag/v7.6.0) | High | KVC (published without coordinated disclosure) | [GHSA-c9pm-m82h-p5hv](https://github.com/edmozley/freeitsm/security/advisories/GHSA-c9pm-m82h-p5hv) |
| Repointing an integration sent its saved password to the new server | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-3558-q2xw-qv37](https://github.com/edmozley/freeitsm/security/advisories/GHSA-3558-q2xw-qv37) |
| A negative quantity could push a catalogue total under an approval threshold | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-46m6-895f-x56h](https://github.com/edmozley/freeitsm/security/advisories/GHSA-46m6-895f-x56h) |
| A company-limited REST API key could link and download other companies' documents | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-p48f-69f3-w48f](https://github.com/edmozley/freeitsm/security/advisories/GHSA-p48f-69f3-w48f) |
| Sessions survived a password change or an administrator's reset | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-qmvx-fvhw-c644](https://github.com/edmozley/freeitsm/security/advisories/GHSA-qmvx-fvhw-c644) |
| A catalogue approver could change the answers a request's approvals were worked out from | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-cfxx-9894-9j5v](https://github.com/edmozley/freeitsm/security/advisories/GHSA-cfxx-9894-9j5v) |
| A signed-in session could replace two-step sign-in without the password | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-cmxg-6p8c-p23q](https://github.com/edmozley/freeitsm/security/advisories/GHSA-cmxg-6p8c-p23q) |
| Form answers readable without Forms access | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-2967-gccq-hqqv](https://github.com/edmozley/freeitsm/security/advisories/GHSA-2967-gccq-hqqv) |
| With portal managers on, any analyst could set a requester's manager | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-mgrq-xcx6-h995](https://github.com/edmozley/freeitsm/security/advisories/GHSA-mgrq-xcx6-h995) |
| A company-limited REST API key could read every CI's properties through a diagram | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | @cyber-nexus-75, then KVC | [GHSA-hrpm-fx26-9m87](https://github.com/edmozley/freeitsm/security/advisories/GHSA-hrpm-fx26-9m87) |
| Unused reset links and trusted devices survived password and two-step changes | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-8736-prq3-6pm2](https://github.com/edmozley/freeitsm/security/advisories/GHSA-8736-prq3-6pm2) |
| The current-password check could be guessed without limit | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-m3fq-wmvw-2c66](https://github.com/edmozley/freeitsm/security/advisories/GHSA-m3fq-wmvw-2c66) |
| Contract calendar events visible across companies | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-qp28-9m4q-3c8h](https://github.com/edmozley/freeitsm/security/advisories/GHSA-qp28-9m4q-3c8h) |
| Portal sign-up gave an account to whoever opened the emailed link | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Moderate | KVC (published without coordinated disclosure) | [GHSA-2f9c-25mh-c4q3](https://github.com/edmozley/freeitsm/security/advisories/GHSA-2f9c-25mh-c4q3) |
| A REST API key could list a CI's tickets outside its departments | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-f3m5-p3q5-46fw](https://github.com/edmozley/freeitsm/security/advisories/GHSA-f3m5-p3q5-46fw) |
| A requester marked as left could keep using the portal | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-2ggr-r569-gfrf](https://github.com/edmozley/freeitsm/security/advisories/GHSA-2ggr-r569-gfrf) |
| Any module analyst could read every system setting | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-gf2r-2q4f-9hmr](https://github.com/edmozley/freeitsm/security/advisories/GHSA-gf2r-2q4f-9hmr) |
| Anyone who knew a ticket number could email into that ticket | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-c8hc-2529-jxwv](https://github.com/edmozley/freeitsm/security/advisories/GHSA-c8hc-2529-jxwv) |
| Parallel sign-in attempts got past the lockout limit | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-hm4r-cvh7-c6vg](https://github.com/edmozley/freeitsm/security/advisories/GHSA-hm4r-cvh7-c6vg) |
| A change's requester could be swapped to approve it | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-w3m2-8r32-99g6](https://github.com/edmozley/freeitsm/security/advisories/GHSA-w3m2-8r32-99g6) |
| An access service's owner could make themselves its approver | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-73r3-c27g-rh3c](https://github.com/edmozley/freeitsm/security/advisories/GHSA-73r3-c27g-rh3c) |
| Portal sign-up could sign in a requester marked as left | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-hfx9-24c8-p283](https://github.com/edmozley/freeitsm/security/advisories/GHSA-hfx9-24c8-p283) |
| MCP sign-in built its addresses from the request's Host header | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-8jw6-j2p3-24h2](https://github.com/edmozley/freeitsm/security/advisories/GHSA-8jw6-j2p3-24h2) |
| Two-step codes could be raced and reused | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-7vg2-3p2r-66gv](https://github.com/edmozley/freeitsm/security/advisories/GHSA-7vg2-3p2r-66gv) |
| The sign-in page told strangers which addresses have accounts | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-f52r-m8m7-6v63](https://github.com/edmozley/freeitsm/security/advisories/GHSA-f52r-m8m7-6v63) |
| The AI reply clean-up passed an outsider's email to the AI as instructions | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-mrvp-rr2h-8jr7](https://github.com/edmozley/freeitsm/security/advisories/GHSA-mrvp-rr2h-8jr7) |
| Portal sign-up told strangers which addresses have accounts | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-q3cf-g2wr-rj2p](https://github.com/edmozley/freeitsm/security/advisories/GHSA-q3cf-g2wr-rj2p) |
| REST API writes skipped the permission the screens ask | up to 7.16.0 | [7.17.0](https://github.com/edmozley/freeitsm/releases/tag/v7.17.0) | Low | KVC (published without coordinated disclosure) | [GHSA-2w38-53g4-729w](https://github.com/edmozley/freeitsm/security/advisories/GHSA-2w38-53g4-729w) |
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
