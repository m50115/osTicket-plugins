# ost-workflow-web

Session-authenticated JSON API for the BestCare Workflow **web** client (`/workflow/` inside osTicket).
Independent from `ost-workflow` (V1): its own manifest id (`ost:workflow-web`), namespace (`OstWorkflowWeb\`), classes,
PHAR (`ost-workflow-web-v<version>-<sha12>.phar`), route (`/workflow-web/v1`) and plumbing table (`<prefix>workflow_web_ledger`).
V1 is not modified and is not required; both plugins coexist.

* Authentication: the agent's native osTicket staff session (the one `/scp/` uses; 2FA, idle timeout, IP binding, forced
  password change, helpdesk offline). Writes need `X-CSRFToken` (403 `csrf_invalid`) and an `Idempotency-Key`.
  There is no login route and no Bearer token.
* Transport: `GET|POST /api/wfweb.php?route=/<path>` (shim `api/wfweb.php` in the osTickets repo; deliberately outside the `/api/(tickets|tasks|mobile|workflow)` prefixes that the ost-API nginx conf routes; nginx unchanged), or
  `/api/workflow-web/v1/<path>` where the nginx routes it.
* Data authority: osTicket (core APIs). The only own table is the plumbing ledger (idempotency, file ownership, throttle);
  uninstalling the plugin keeps it; dropping it is a manual step (see "Retirement" below).
* Source: generated from V1 (`ost-workflow@60ad13e`) by `tools/gen-from-v1.sh` (whitelist + mechanical rewrite + asserted
  patches) plus the hand-maintained `tools/overlay/`. Never edit `lib/` by hand: change the generator or the overlay and run
  `tools/gen-from-v1.sh`. `--check` (part of `tools/ci-check.sh`) compares the regenerated tree with the working tree and fails on
  drift, on a stray file, and on a generated file that git ignores or does not track; `--check-head` compares with the commit
  (`git archive HEAD`) and requires a clean tree. The repo's root `.gitignore` has `**/lib`: this plugin re-includes its own
  `lib/` and `tools/overlay/lib/` explicitly (same as `ost-workflow`).
* Build: `tools/build-phar.sh` builds from `git archive HEAD` (only what is committed), refuses a dirty tree (`ALLOW_DIRTY=1`
  builds from the working tree and stamps `<sha>-dirty`), stamps the commit into `Build::SHA` and writes
  `dist/ost-workflow-web-v<version>-<sha12>.phar` (+ `.sha256`, `build.json`). The version is the manifest version (`1.0`).
  `dist/` is never committed.

## Install / update / retire (osTicket admin or the PluginManager API; probed in sandbox :8492)
1. **Install**: copy `ost-workflow-web-v<ver>-<sha>.phar` to `include/plugins/`, copy the shim `api/wfweb.php`, Admin -> Plugins -> Add
   -> enable the plugin and add + enable one instance (settings: default department/topic, `installed_equipment_list_id`,
   `modules`, `trusted_proxies`, limits). `enable()` creates `<prefix>workflow_web_ledger`.
2. **Deactivate / activate**: toggles the plugin; the ledger is kept and is **not** recreated by an activation (only `enable()` of an
   install creates it). If the table was deleted, reads still work but writes answer 500 `internal_error`; restore it from the dump
   (below) or reinstall.
3. **Update**: never overwrite a live phar (opcache with `validate_timestamps=0` keeps serving the old build until php-fpm is
   reloaded, and two phars with the same manifest id loaded together fatally collide, PP-01). Put the NEW file next to the old
   one, uninstall the old row (the ledger is kept), install the new file, re-enter the instance settings, then delete the old file.
4. **Retire** (reversible): uninstall in admin (ledger kept), delete the phar, delete the shim, and put back the previous
   `/workflow/` bundle (`git revert` of the bundle commit in the osTickets repo, or restore the previous `workflow/` folder).
   V1 and `mobile-api` are untouched by all of this.
5. **Retire the data** (only on written order): FIRST take a full dump of the table only:
   `mysqldump --no-tablespaces --single-transaction --skip-add-drop-table --no-create-db --skip-comments <db> <prefix>workflow_web_ledger > ledger.sql`,
   inspect it (`grep -Ei '^(USE|CREATE DATABASE|DROP )' ledger.sql` must be empty), then `DROP TABLE <prefix>workflow_web_ledger`.
   Restore: `mysql <db> < ledger.sql` into a missing table (drop an empty re-created one first). `<prefix>workflow_idempotency`
   (V1) is never touched.
6. **After replacing a phar in place anyway** (not recommended): reload php-fpm (`kill -USR2` of the master).

## Accepted risks (documented, not fixed)
* An idempotent **replay is answered before the permission check** of the route: it is scoped to the same agent + same key, and
  returns only what that agent already received; a permission revoked in between does not invalidate a stored answer for that key.
* **Route enumeration**: an anonymous caller can tell existing routes (401) from unknown ones (404).
* The login attempt limit is the native one of `/scp/` (the plugin has no login route).
