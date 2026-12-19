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

## Install / update / retire

Two environments, two procedures. Probed in sandbox :8492 (PHP 8.0.30, OPcache, nginx, osTicket admin UI); the ECS procedure below is
**written from the repo (`.github/workflows/deploy.yml`, `docker/*`), NOT rehearsed on ECS**.

### A. Production = immutable image on ECS (the real target)
Production does not copy files onto a server: `.github/workflows/deploy.yml` (manual dispatch) runs `php manage.php deploy --setup` on a
fresh checkout, so **only files versioned in git reach the image**, builds `docker/build.dockerfile` on the moving base tag
`dicomserver-php:debian-latest`, pushes `ostickets:master-<run_id>` and force-deploys the ECS service. There is no cron and no shell in
the loop (supervisord runs only php-fpm and nginx). nginx is the ost-API conf (`^/api/(?:tickets|tasks|mobile|workflow)`); `api/wfweb.php`
matches neither that nor the `main` conf, so no nginx change is needed.
1. **The PHAR must be versioned** in `include/plugins/` of the branch that is deployed. Branch `feat/workflow-web` (base ost-API
   `35d46bb`) has the shim `api/wfweb.php` and the `workflow/` bundle but **not** the PHAR. Add it with its own commit on that branch
   (`git add include/plugins/ost-workflow-web-v1.0-<sha12>.phar`; check the sha256 first); never touch `ost-workflow.phar` or
   `mobile-api.phar`. `.gitignore` does not exclude plugin phars.
2. **Before deploying record** the running image tag `master-<run_id>`, its ECR digest and the current ECS task-definition revision.
   **Rollback = redeploy that previous image** (a new deployment of the recorded tag/digest).
3. **Plugin row**: deploying the image only puts the file in `include/plugins/`; it is inert (osTicket loads only `ost_plugin` rows).
   Create the row (Admin -> Plugins -> Add New -> Install -> Enable -> add + enable an instance) **only when every running task already
   runs the new image** (check the service has no old-revision tasks); otherwise a task without the file fails on the row.
4. **Update**: (i) take the notes in 7 below; (ii) image N+1 carries the OLD and the NEW phar side by side (new file name; harmless, only
   rows load); deploy; (iii) in admin uninstall the old row (ledger kept), install the new file, re-enter the instance settings;
   (iv) a LATER image N+2 removes the old phar. Never remove the old file in the same image that still has its row (a missing file with an
   active row is the 30-Oct "missing" incident). Never overwrite the same file name (OPcache can keep serving the old build).
5. **Emergency, PP-01** (two active rows with the same manifest id = site-wide fatal `Cannot declare class OstWorkflowWebConfig`): in ECS
   there is no practical `kill -USR2`. Recovery is the SQL delete of the duplicate row (`ost_plugin_instance`, `ost_config` namespace
   `plugin.<id>.%`, `ost_plugin`); sandbox result (t41): after the duplicate row was deleted by SQL **with no php-fpm reload**, the very next requests were all 200 and stayed
   so (the fatal happens per request while the row exists; nothing stays poisoned). Needs direct DB access because /scp is down while the
   fault lasts. Fallback if a task still misbehaves: "force new deployment" of the same image.
6. **Ledger housekeeping**: there is no cron, so the `cron` signal never fires; purge is opportunistic (each idempotent write has a ~1 %
   chance, `Pipeline.php`, to delete up to 500 expired rows). Do not rely on cron for purge in production.
7. **Before uninstalling or updating**: write down the instance configuration (default department/topic, `installed_equipment_list_id`,
   `modules`, `trusted_proxies` = the ALB addresses, limits) and take a full `mysqldump` of the ledger table (command in "Retire the data")
   **on every update**, not only when retiring data.

### B. Sandbox / classic server (file copy; what :8492 does)
1. **Install**: copy `ost-workflow-web-v<ver>-<sha>.phar` to `include/plugins/`, copy the shim `api/wfweb.php`, Admin -> Plugins -> Add
   -> enable the plugin and add + enable one instance. `enable()` creates `<prefix>workflow_web_ledger`.
2. **Deactivate / activate**: toggles the plugin; the ledger is kept and is **not** recreated by an activation. If the table was deleted,
   reads work but writes answer 500 `internal_error`; restore it from the dump or reinstall.
3. **Update**: never overwrite a live phar (OPcache with `validate_timestamps=0` keeps serving the old build until php-fpm is reloaded,
   and two phars with the same manifest id loaded together fatally collide, PP-01). New file next to the old one, uninstall the old row,
   install the new file, re-enter the instance settings, delete the old file.
4. **Retire** (reversible, single definition for A and B): uninstall in admin (ledger kept); remove the phar and the shim
   `api/wfweb.php`; put back the previous `workflow/` bundle (revert the bundle commit / previous image). The retired bundle is then
   gone, not left inert. V1 and `mobile-api` are untouched.
5. **Retire the data** (only on written order): FIRST a full dump of the table only:
   `mysqldump --no-tablespaces --single-transaction --skip-add-drop-table --no-create-db --skip-comments <db> <prefix>workflow_web_ledger > ledger.sql`,
   inspect it (`grep -Ei '^(USE|CREATE DATABASE|DROP )' ledger.sql` must be empty), then `DROP TABLE <prefix>workflow_web_ledger`.
   Restore: `mysql <db> < ledger.sql` into a missing table. `<prefix>workflow_idempotency` (V1) is never touched.
6. **After replacing a phar in place anyway** (not recommended): reload php-fpm (`kill -USR2` of the master).

## Accepted risks (documented, not fixed)
* An idempotent **replay is answered before the permission check** of the route: it is scoped to the same agent + same key, and
  returns only what that agent already received; a permission revoked in between does not invalidate a stored answer for that key.
* **Route enumeration**: an anonymous caller can tell existing routes (401) from unknown ones (404).
* The login attempt limit is the native one of `/scp/` (the plugin has no login route).
