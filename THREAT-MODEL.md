# Threat model: Phproject
<!-- threat-model-format: 1 -->

Last reviewed: 2026-12-28

## System
Phproject is a GPL-3.0 project management web application (issues, projects, sprints, taskboards, files, users, groups) built on Fat-Free Framework 3.9 for PHP 8.1+, backed by MySQL 8 or SQLite. It ships as a whole-repository web app operated by a single administrator per install (`install.php` creates the admin and config); cron scripts and plugins extend it. Deployment facts not shown by the repo: single-tenant install, exposed to the internet, fronted by Apache or nginx (see `.htaccess`, `nginx-example.conf`, `Dockerfile`), served over HTTPS.
Defaults that decide reachability: `security.restrict_access` is off, and it is a best-effort display feature, not a strict authorization boundary: when on, it narrows issue listings and the handlers that call `allowAccess`, but search, exports, feeds, the API, notifications, and plugins may still expose issue data to any authenticated user (N2). `security.api_session_auth` is unset (off); `site.demo` is 0 (off; a user ID here logs every anonymous visitor in as that user); public registration is chosen at install and is on for a CLI install without `--disable-registration`.
`tests/`, `.vscode/`, and dev tooling (phpcs, phpstan, rector, phpunit) do not ship. `.github/` does not ship but builds the release archive and Docker images. `vendor/` ships as installed dependencies.

## Principals
- P1 Anonymous visitor: no session. Controls: login/registration/reset form fields, query and path parameters on public routes, API key values in guesses. Trusted for: nothing.
- P2 Authenticated regular user (rank CLIENT, USER, or MANAGER; public registration gives CLIENT): controls issue, comment, taskboard, backlog, and tag fields; profile fields; avatar and attachment uploads; search terms. Trusted for: acting inside issue access limits and rank. CLIENT may read, comment, and upload; USER may also create and edit issues; MANAGER may also sort the backlog and delete or restore the issues of others. GUEST (rank 0) fails `_requireLogin`.
- P3 API client: holds a user API key (`user.api_key`). Controls: every GET/POST/PUT/DELETE parameter on `*.json` routes and `/atom.xml`, and the key itself. Trusted for: the access scope of its key's user.
- P4 Administrator (`role = admin`, rank ADMIN): all of P2 plus user, group, and sprint administration. Trusted for: admin operations.
- P5 Super administrator (rank SUPER): all of P4 plus site configuration and plugin administration. Trusted for: configuration values stored in the `config` table.
- P6 Operator: writes `config.php`, schedules cron, places plugin directories on disk. Trusted for: code and configuration deployment.
- P7 Mail sender: any party whose email reaches the mailbox the cron mail gateway polls. Controls: the From header that selects the acting user, subject, body, recipients, attachments. Trusted for: nothing; sender authentication (SPF/DKIM/DMARC) is left to the mail server.
- P8 Outside contributor: opens a pull request on the public repository. Controls: the code and workflow input that CI runs for that pull request. Trusted for: nothing until a maintainer merges.

## Assets
- A1 Project data: issues, comments, attachments, sprints, taskboards, and their confidentiality and integrity across projects and groups.
- A2 Accounts and credentials: password hashes, password reset tokens, session tokens, API keys; compromise yields account takeover.
- A3 Server: writable upload directories, config, and plugin code paths; file-write or code-execution primitives. Includes the published Docker images and release archives, which run on every install.
- A4 Availability of the site and of cron jobs.

## Wanted
- W1 With `security.restrict_access` on, a non-admin reads or changes an issue, comment, or attachment through a handler that implements the `Issue::allowAccess` check: the single-issue web handlers, the single-issue API routes, `/atom.xml`, and the mail gateway. Low severity: the setting is a best-effort display feature, not a strict authorization boundary, and coverage gaps elsewhere are accepted (N2). Where: S1, S2, S3, S4, S7. Why: the implemented enforcement points are where a bypass is a real defect, and these routes still draw outside reports.
- W2 An unauthenticated principal or a non-admin reaches an API or admin operation. Where: S4, S5. Why: the API and admin surface is where rank is enforced.
- W3 Stored XSS in issue text, comments, notification mail, or attachment filenames that executes in another user's browser. Where: S2, S3. Why: user-supplied rich text is parsed and rendered to all viewers.
- W4 SQL injection through search terms, list filters, or sort parameters. Where: S2, S4. Why: several handlers build SQL fragments from input.
- W5 CSRF that changes state as an authenticated user or as an admin. Where: S1, S2, S5, S8. Why: cookie-based sessions with an XSRF-TOKEN cookie.
- W6 Account takeover through the login, registration, or password-reset flows. Where: S1. Why: reset tokens and legacy hashes are the weakest credential paths.
- W7 An uploaded or mailed file that yields code execution or script delivery from the server. Where: S3, S7. Why: `uploads/` sits under the web root and only web server rules block direct access.
- W8 A regular admin (rank ADMIN) gains SUPER rights or manages a SUPER user. Where: S5. Why: configuration and plugins are reserved for SUPER.
- W9 Password guessing against the login form without an effective rate limit. Where: S1. Why: the form is exposed to the internet and a guessed password is an account takeover.

## Not wanted
- N1 Account enumeration: a response or timing difference on login, registration, or password reset that shows whether an email address or username has an account.
  Reason: accepted risk. Source: maintainer decision, 2026-12-24.
- N2 Issue data exposed to an authenticated user because `security.restrict_access` does not cover a feature: search, exports, feeds, the API list routes, notifications, and plugins. Reason: accepted risk; the setting is a best-effort visibility filter, was never fully implemented, and completing it is not planned. Source: `SECURITY.md` "Security Model and Scope".

## Validation
- V1 Every finding names the route or entry point, the principal that sends it, the handler path from entry to sink with files and symbols, and the control that is missing or bypassed.
- V2 An authorization finding demonstrates a request from a principal without the required rank or access that reaches the protected operation; the missing or bypassed check is cited by file and symbol.
- V3 An injection finding points to the exact query-string construction and the input bytes that reach it unescaped; a value that passes through a bound parameter, `$db->quote`, `intval`, or a column whitelist is not a finding.
- V4 Regression checks run with `vendor/bin/phpunit` (bootstrap `tests/bootstrap.php`); style with `vendor/bin/phpcs`. Source: `AGENTS.md`, `phpunit.xml`.
- V5 An issue-access finding states whether it needs `security.restrict_access`; with the setting off, reading another user's non-deleted issue is intended, and a finding that only the display filter fails to cover a feature is not a finding (N2). Findings against the implemented enforcement points (W1) are low severity. Source: `app/model/issue.php` `allowAccessRow`; `SECURITY.md`.

## Surfaces
### S1 Public web routes (authentication, registration, password reset, sessions, Atom feed)
- paths: `app/controller/index.php`, `app/routes.ini`, `app/model/session.php`, `app/model/user.php`, `app/helper/security.php`
- reached by: P1, P2, P3
- input: login username/email/password, registration fields, reset email and token, `to` redirect target, session cookie, Atom feed `key`, `user`, and `type`
- invariants:
  - I1 Every state-changing public POST (login, register, reset, forced reset, logout) calls `validateCsrf` before it changes state. Enforced: `app/controller/index.php` `loginpost`, `registerpost`, `reset`, `reset_complete`, `reset_forced`, `logout`; `app/helper/security.php` `validateCsrfToken`.
  - I2 New passwords are stored with bcrypt; verification uses `password_verify` for bcrypt hashes and `hash_equals` for legacy SHA1, and a legacy hash is replaced with bcrypt at the next login. Enforced: `app/helper/security.php` `hash`, `verifyPassword`; `app/controller/index.php` `loginpost`.
  - I3 Reset tokens are stored only as SHA-384 hashes and validated with `hash_equals` plus a timestamp-suffix TTL (`security.reset_ttl`). Enforced: `app/model/user.php` `generateResetToken`, `validateResetToken`.
  - I4 The post-login `to` redirect is refused when it contains `://` or starts with `//`. Enforced: `app/controller/index.php` `login`, `loginpost`.
  - I5 Sessions carry a random token (`salt_sha2` over `random_bytes`) and expire after `session_lifetime`. Enforced: `app/model/session.php` `__construct`, `loadCurrent`.
  - I28 A password change or account deletion clears the reset token and deletes the user's other sessions. Enforced: `app/model/user.php` `save`.
  - I29 `/atom.xml` requires the API key of a non-deleted user and drops issues that user cannot access. Enforced: `app/controller/index.php` `atom`.
- sinks: user lookup queries, session creation, password hashing and storage, reset mail dispatch, HTTP redirect.

### S2 Authenticated web application (issues, comments, search, taskboard, backlog, tags, user pages)
- paths: `app/controller.php`, `app/controller/issues.php`, `app/controller/issues/**`, `app/controller/user.php`, `app/controller/taskboard.php`, `app/controller/backlog.php`, `app/controller/tag.php`, `app/model.php`, `app/model/**`, `app/helper/**`, `app/view/**`, `js/*.js`
- reached by: P2, P4, P5
- input: issue and comment fields, search and filter parameters, bulk update and sort requests, profile fields, AJAX query terms
- invariants:
  - I6 Every state-changing handler calls `validateCsrf`; creating or editing issues, watchers of others, dependencies, and files needs RANK_USER, backlog sort needs RANK_MANAGER, and issue delete/restore needs admin, RANK_MANAGER, or the author. Commenting and uploading need only login and issue access. Enforced: `app/controller/issues.php` `save`, `bulk_update`, `single_delete`, `comment_save`, `upload`; `app/controller/taskboard.php` `add`, `edit`; `app/controller/backlog.php` `edit`, `sort`; `app/controller.php` `validateCsrf`, `_requireLogin`.
  - I7 A handler that opens or changes one issue calls `allowAccess` first: admins pass, deleted issues are refused, and with `security.restrict_access` on the user must be the owner, the author, or in the owner group. This is a best-effort display control (W1, N2), not a strict authorization boundary. Enforced: `app/model/issue.php` `allowAccess`, `allowAccessRow`; called in `app/controller/issues.php`, `app/controller/taskboard.php`, `app/controller/backlog.php`, `app/controller/issues/project.php`.
  - I8 A row is loaded only by a numeric ID or a bound-parameter filter; IDs from a request body go through `loadId` or `intval`, because `load` treats an array as a raw filter. Enforced: `app/model.php` `load`, `loadId`.
  - I9 Rendered rich text passes through `cleanXss` (AntiXss) inside `parseText`, and is HTML-encoded when no markup parser is enabled. Every other user value in a template uses the `esc` filter, because the framework's auto-escape is off. Enforced: `app/helper/view.php` `parseText`; `app/helper/security/antixss.php` `xss_clean`; `app/view/**`.
  - I30 Users cannot set `id`, `author_id`, `created_date`, `closed_date`, or `deleted_date` of an issue from form input; only admins may set `author_id`. Enforced: `app/model/issue.php` `PROTECTED_FIELDS`, `filterInput`; called in `app/controller/issues.php` `_saveUpdate`, `_saveNew`, `bulk_update`.
  - I31 Backlog, taskboard, tag, user, and dashboard listings add `Issue::accessFilter` to their query. Enforced: `app/model/issue.php` `accessFilter`; `app/controller/backlog.php`, `app/controller/taskboard.php`, `app/controller/tag.php`, `app/controller/user.php`, `app/helper/dashboard.php`.
- sinks: issue/comment create-update-delete queries, notification mail, JSON/AJAX output, template rendering with `ESCAPE` disabled at framework level (`index.php` `"ESCAPE" => false`).

### S3 File delivery and uploads (attachments, avatars, thumbnails)
- paths: `app/controller/files.php`, `app/model/issue/file.php`, `app/helper/file.php`, `uploads/**`
- reached by: P2, P4, P5
- input: attachment multipart upload, avatar multipart upload, file id and name path parameters, thumbnail size and format parameters
- invariants:
  - I10 Attachment uploads are rejected above `files.maxsize` and when the name matches the `security.file_blacklist` pattern (seeded by `db/database*.sql`; no check when the setting is empty); stored names are reduced to `[A-Z0-9._-]`, slugified, and prefixed with the time. Enforced: `app/controller/issues.php` `upload` (receive callback, blacklist check).
  - I11 Avatars must have a content-derived MIME type in the jpeg/gif/png/bmp whitelist (`finfo_file`), take their extension from that type and not from the client, and are capped at `files.maxsize`. Enforced: `app/controller/user.php` `avatar`.
  - I12 File and thumbnail downloads require login and `File->allowAccess` before any bytes are sent. Enforced: `app/controller/files.php` `file`, `thumb`, `__construct`; `app/model/issue/file.php` `allowAccess`.
  - I13 Thumbnail dimensions are capped at 1024 and output formats restricted to png/jpeg/gif/webp. Enforced: `app/controller/files.php` `thumb`.
  - I14 Downloads force `Content-Disposition: attachment` except for images, plain text, PDF, MP4, and WebM as detected from the content; SVG is always forced to download. Enforced: `app/controller/files.php` `file`, `_sendFile`.
  - I32 The web server refuses direct requests to `uploads/`, so a stored file is served only through `Files`. Enforced: `.htaccess`, `uploads/.htaccess`, `nginx-example.conf`.
- sinks: `readfile`, F3 `Web::receive` file move into `uploads/`, GD image rendering, header emission.

### S4 REST API (`*.json` routes)
- paths: `app/controller/api.php`, `app/controller/api/**`
- reached by: P3; P2 by session cookie only when `security.api_session_auth` is on, and then without CSRF protection
- input: API key via `key` GET parameter or `X-Redmine-API-Key`/`X-API-Key` headers; GET/POST/PUT/DELETE body and query parameters (filters, order, limit, offset)
- invariants:
  - I15 Every API route runs `beforeroute` -> `_requireAuth`, which matches the supplied key against a non-deleted user's `api_key` or 401s; the session user's key is used only when `security.api_session_auth` is on. Enforced: `app/controller/api.php` `beforeroute`, `_requireAuth`.
  - I16 API list filters bind values through `$db->quote`, and sort column/direction are whitelisted against the model's schema fields. Enforced: `app/controller/api/issues.php` `get` (`$allowedColumns`, `$db->quote`).
  - I17 Issue lists for non-admin API users add the filter of `Model\Issue::accessFilter`, and single-issue, comment, and tag routes check `allowAccess`; the filter is best-effort (W1, N2). Enforced: `app/controller/api/issues.php` `_accessFilter`, `single_get`, `single_put`, `single_delete`, `single_comments`, `single_comments_post`, `tag_single`.
  - I33 API create and update need RANK_USER, and delete needs admin, RANK_MANAGER, or the author. Enforced: `app/controller/api/issues.php` `post`, `single_put`, `single_delete`.
  - I34 `PUT` writes only real issue columns outside `PROTECTED_FIELDS`, and a new parent must be accessible to the user. Enforced: `app/controller/api/issues.php` `single_put`.
- sinks: SQL filter construction, JSON output (includes user email addresses), issue/comment writes on PUT/POST/DELETE.

### S5 Administration
- paths: `app/controller/admin.php`
- reached by: P4, P5
- input: user/group/sprint form fields, config attribute/value pairs, cache actions, plugin admin actions
- invariants:
  - I18 Every admin handler is behind `_requireAdmin` in the controller constructor; config handlers additionally require `RANK_SUPER`. Enforced: `app/controller/admin.php` `__construct`, `config`, `config_post_saveattribute`.
  - I19 Every built-in admin handler that changes state calls `validateCsrf` first; plugin admin pages must do so themselves. Enforced: `app/controller/admin.php` `index` (clearcache), `config_post_saveattribute`, `user_*`, `group_*`, `sprint_new`, `sprint_edit`.
  - I20 An admin cannot edit, delete, or restore a user of higher rank, assign a rank above their own, or change their own rank; `role` always follows rank. Enforced: `app/controller/admin.php` `canManageUser`, `user_edit`, `user_save`, `user_delete`, `user_undelete`.
- sinks: user/group/sprint writes, `config` table writes (each row becomes a framework variable at bootstrap, `app/model/config.php` `loadAll`), method dispatch by URL (`GET /admin/@tab`), cache reset, GitHub release fetch (`releaseCheck`).

### S6 Install, bootstrap, configuration loading, and web server rules
- paths: `install.php`, `index.php`, `app/model/config.php`, `app/helper/cli.php`, `app/helper/sql.php`, `db/**`, `.htaccess`, `nginx-example.conf`, `Dockerfile`, `.dockerignore`
- reached by: P1 (web installer before install), P6 (CLI installer, config files)
- input: install form/CLI options (site, DB credentials, admin account), `config.php` contents, `db/*.sql` migration files
- invariants:
  - I21 The web installer refuses to run its POST path when `config.php` already exists. Enforced: `install.php` (POST guard `!$f3->exists('success')`).
  - I22 Bootstrap migration considers only files matching `/^(\d+\.\d+\.\d+)\.sql$/` under `db/` that are newer than the stored version, and applies one per request (the `.sqlite.sql` variant on SQLite). Enforced: `app/helper/security.php` `checkDatabaseVersion`, `updateDatabase`.
  - I23 Install requires an admin password of at least 6 characters and stores it with bcrypt. Enforced: `install.php`; `app/helper/security.php` `hash`.
  - I35 The web server refuses direct requests to application source, `tmp/`, `log/`, `db/`, `cron/`, `vendor/`, `.git`, and database, log, and ini files. Enforced: `.htaccess`, `nginx-example.conf`.
- sinks: `config.php` generation, DB schema execution, admin account creation.

### S7 Cron jobs and mail gateway
- paths: `cron/**`
- reached by: P6 (scheduler), P7 (mail content)
- input: mailbox subjects, bodies, recipients, attachments; CLI options
- invariants:
  - I24 Every cron script includes the shared base, which refuses non-CLI execution and reads the database settings from `cron/config.php`. Enforced: `cron/base.php`.
  - I25 Mail attachments are skipped above `files.maxsize` or on a `security.file_blacklist` match, and names are reduced to `[A-Z0-9._-]`; users and issues are found with bound parameters. Enforced: `cron/checkmail.php`, `cron/checkmail2.php`.
  - I36 A `[#id]` subject reaches an existing issue only if the sending user passes `allowAccess`, and a recipient becomes a watcher only if they pass it. Enforced: `cron/checkmail2.php`.
- sinks: issue/comment creation from mail, attachment storage into `uploads/`, notification mail.

### S8 Plugin loading and hooks
- paths: `app/plugin/**`, `app/plugin.php`, `app/helper/plugin.php`
- reached by: P5 (plugin admin page), P6 (plugin files on disk)
- input: plugin directory names and PHP source in `app/plugin/`, hook data passed through `callHook`
- invariants:
  - I26 Plugins are instantiated only from directories under `app/plugin/` containing `base.php`, as `Plugin\<Name>\Base`, and run `_install`/`_load` at bootstrap. Enforced: `index.php` (plugin loop); `app/plugin.php` `Base`.
  - I27 The page of a single plugin, which runs its `_admin` code, requires `RANK_SUPER`; the plugin list requires only admin. Enforced: `app/controller/admin.php` `plugin_single`, `__construct`.
- sinks: arbitrary PHP execution from plugin source, hook callbacks on model save and text parse.

### S9 Release pipeline and dependencies
- paths: `.github/workflows/**`, `composer.json`, `composer.lock`
- reached by: P8, P6
- input: pull request code, tags, the manual `tag` input, Composer packages
- invariants:
  - I37 CI pushes an image only for `master`, and the release workflow runs only on a `v1.**` tag or a manual start. Enforced: `.github/workflows/ci.yml` `build-image`; `.github/workflows/release.yml` `on`.
  - I38 Shipped dependencies are installed from `composer.lock` without dev packages. Enforced: `.github/workflows/release.yml`, `.github/workflows/ci.yml` `build-image`.
- sinks: Docker Hub and GHCR image push, release archive upload, registry credentials.

## Global invariants
- G1 The CSRF token is generated by the server (`salt_sha2` over `random_bytes`) when the browser sends none, kept in a `SameSite=Lax` cookie, and compared with `hash_equals` to the form field or `X-XSRF-Token` header on every validated POST. Enforced: `app/helper/security.php` `initCsrfToken`, `validateCsrfToken`; `index.php` `JAR.samesite`.
- G2 Untrusted values reach SQL only as bound parameters, through `$db->quote`, as integers, or as a whitelisted column name. Enforced: `app/model.php` `load`, `loadId`; `app/controller/issues.php` `_buildFilter`, `_buildSearchWhere`; `app/controller/api/issues.php` `get`.
- G3 Authorization uses rank (`RANK_CLIENT`..`RANK_SUPER`) for actions, `role = admin` plus rank for administration, and `Issue::allowAccess` for issue data; `allowAccess` is driven by `security.restrict_access`, a best-effort display feature rather than a strict authorization boundary (W1, N2). Enforced: `app/controller.php` `_requireLogin`, `_requireAdmin`; `app/model/user.php` rank constants; `app/model/issue.php` `allowAccessRow`.
