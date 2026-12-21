# ost-workflow-web

> **Runbook validity.** The copy of this README packed inside `ost-workflow-web-v1.0-57a85629bc3c.phar` (built from code commit 57a8562) is
> **superseded**: the PHAR is intentionally not rebuilt for documentation. The current install/update/rollback/retire procedure is the one in
> this file at the docs commits after 57a8562 (`581bd8e` and later) in branch `feat/ost-workflow-web`.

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
  `dist/ost-workflow-web-v<version>-<sha12>.phar` (+ `.sha256`, `build.json`). The version is the manifest version (`1.1`).
  `dist/` is never committed.

## Install / update / retire

Two environments, two procedures. Probed in sandbox :8492 (PHP 8.0.30, OPcache, nginx, osTicket admin UI); the ECS procedure below is
**written from the repo (`.github/workflows/deploy.yml`, `docker/*`), NOT rehearsed on ECS**.

### A. Production = immutable image on ECS (the real target)
Production does not copy files onto a server: `.github/workflows/deploy.yml` (`workflow_dispatch`, manual) runs `php manage.php deploy --setup`
on a fresh checkout, so **only files versioned in git reach the image**, builds `docker/build.dockerfile` on the moving base tag
`dicomserver-php:debian-latest`, pushes `ostickets:master-<run_id>` to ECR and deploys it to ECS (cluster `dicomserver`, target `ostickets`). It
**always builds a NEW image**: there is no «deploy the old image» button in the workflow. There is no cron and no shell in the loop
(supervisord runs only php-fpm and nginx). nginx comes from the BASE image (`docker/base.dockerfile`), not from the deployed branch, so which regex production runs is **NOT VERIFIED**
(probably the `main` one, `^/api/(?:tickets|tasks)`); `api/wfweb.php` matches neither that nor the ost-API one, so no nginx change is needed
either way. Production has no `client_max_body_size` (nginx default 1 MB; the sandbox uses 8m): web attachments > 1 MB may fail (risk, see the report). Commands below use the names from `deploy.yml`; **confirm the real
service/task-definition names once with `aws ecs describe-services`** (not rehearsed on ECS).

**1. Which branch is dispatched.** `workflow_dispatch` builds the ref you choose (`gh workflow run deploy.yml --ref <branch>`). Production
follows `ost-API`. Two options: (a) integrate the three web commits (shim, bundle, PHAR) onto a branch cut from the CURRENT `origin/ost-API`
and dispatch that; or (b) dispatch `feat/workflow-web` (cut from ost-API `35d46bb3`) directly. Either way, **at deploy time run a fresh
`git fetch origin` and verify the branch contains the current `origin/ost-API` head**: `git merge-base --is-ancestor origin/ost-API <branch>`
must succeed; if not, merge/rebase first, otherwise the deploy silently rolls production BACK to older code.

**2. The PHAR must be versioned.** `feat/workflow-web` has the shim `api/wfweb.php` and the `workflow/` bundle but **not** the PHAR. Add it
with its own commit on the branch to dispatch (`git add include/plugins/ost-workflow-web-v1.0-<sha12>.phar`; verify the sha256 first); never
touch `ost-workflow.phar` or `mobile-api.phar`. `.gitignore` does not exclude plugin phars.

**3. Record the current production state BEFORE dispatching** (the rollback target). The CI **deregisters the previous task-definition revision on every
deploy** (so an old revision becomes INACTIVE and `update-service` refuses it): do NOT plan to «go back to the old revision number». Capture it as files now:
```
aws ecs describe-services --cluster dicomserver --services ostickets          # taskDefinition = ostickets:<REV>, deployments, desiredCount
aws ecs describe-task-definition --task-definition ostickets:<REV> --query taskDefinition > td-prev.json
aws ecr describe-images --repository-name ostickets --image-ids imageTag=master-<RUN> --query 'imageDetails[0].imageDigest'   # <RUN> from td-prev.json image
```
Keep `td-prev.json`, the tag `master-<RUN>` and the `<DIGEST>`. Check the ECR lifecycle policy will not expire that tag/digest.

**4. Rollback (main path: register a NEW revision pinned by digest).** Right after the deploy (or now, from `td-prev.json`) prepare `td-rb.json`:
```
jq 'del(.taskDefinitionArn,.revision,.status,.requiresAttributes,.compatibilities,.registeredAt,.registeredBy,.deregisteredAt)
    | .containerDefinitions[0].image="167343142767.dkr.ecr.us-east-1.amazonaws.com/ostickets@sha256:<DIGEST>"' td-prev.json > td-rb.json
```
Rollback is then three commands:
```
aws ecs register-task-definition --cli-input-json file://td-rb.json                        # prints the NEW revision <REV_NEW>
aws ecs update-service --cluster dicomserver --service ostickets --task-definition ostickets:<REV_NEW>
aws ecs wait services-stable --cluster dicomserver --services ostickets
```
`--force-new-deployment` is only for relaunching the SAME definition. After it: `describe-tasks` must show only `<REV_NEW>`; smoke with `curl`:
`/`, `/scp/login.php`, mobile ping, `/api/workflow.php?route=/ping`, `/workflow/version.json`. Do ONE replacement and wait 10-15 min (the CI uses
`timeout: -1`; a second change while one is in flight makes it worse). Do it in a low-traffic window: a 503 during the swap is expected.
**Only the digest returns the exact previous image**: the base `dicomserver-php:debian-latest` is rebuilt (monthly, on day 1), so re-running the
workflow on an old branch does NOT reproduce the old image. **Rollback without AWS access** = dispatch `ost-API` at `35d46bb` (code as before, but
with the base image of the moment; not the previous image). **Order:** if the plugin row is already installed, **uninstall the new row in admin
FIRST**, then roll back (see 5).

**5. Plugin row.** Deploying the image only puts the file in `include/plugins/` (inert: osTicket loads only `ost_plugin` rows). Create the row
(Admin -> Plugins -> Add New -> Install -> Enable -> add + enable an instance) **only when every running task already runs the new image**
(`describe-services` shows a single deployment and `describe-tasks` shows only the new revision). If a row exists and the file is missing (a task
on an older image, or a rollback with the row still installed), the expected effect is a **defunct/«missing» plugin row and the web API down while
the site stays up** (osTicket `class.plugin.php`), not a crashing task, and it repeats the 30-Oct «missing» incident: so uninstall the row first.

**6. Update.** (i) Take the notes of step 9. (ii) Image N+1 carries the OLD and the NEW phar side by side (new file name; harmless, only
rows load); dispatch. (iii) In admin uninstall the old row (ledger kept), install the new file, re-enter the instance settings. (iv) A LATER
image N+2 removes the old phar. Never remove the old file in an image that still has its row. Never overwrite the same file name.

**7. Retire, in ECS terms (single definition).** (i) Uninstall the row in admin (ledger kept) and confirm nothing else uses the web client.
(ii) Only AFTER that, one commit on the dispatched branch that removes the PHAR, the shim `api/wfweb.php` and the `workflow/` bundle (restore the
previous bundle if there was one); dispatch it, so a NEW image goes out without them. The bundle is removed, not left inert. Never the reverse
order (file gone while the row is active).

**8. Emergency PP-01** (two active rows with the same manifest id = site-wide fatal `Cannot declare class OstWorkflowWebConfig`): in ECS
there is no practical `kill -USR2`. Sandbox result (t41): after the duplicate row was deleted by SQL **with no php-fpm reload**, the very next
requests were all 200 and stayed so (the fatal happens per request while the row exists; nothing stays poisoned). It needs direct DB access
because /scp is down while the fault lasts. Fallback: «force new deployment» of the same task definition.

**9. Notes and dump before uninstalling or updating** (every update, not only when retiring data): write down the instance configuration
(default department/topic, `installed_equipment_list_id`, `modules`, `trusted_proxies` = the ALB addresses, limits) and take a full
`mysqldump` of the ledger table (command in "Retire the data"). Run it from a host that has a network path to RDS (a bastion/jump host or
another machine inside the VPC/security group that allows the DB port), with the DB credentials taken from the production `ost-config.php`
(never printed); a laptop only if RDS is reachable from it. If ECS Exec is enabled on the service it can be used instead (verify; not assumed).
Keep the dump outside the container (it is ephemeral).

**10. Ledger housekeeping.** There is no cron, so the `cron` signal never fires; purge is opportunistic (each idempotent write has a ~1 % chance,
`Pipeline.php`, to delete up to 500 expired rows). Do not rely on cron for purge in production.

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


## Revision 1.1 — "Workflow" in the SCP menu (no core change)

`bootstrap()` calls `OstWorkflowWebPlugin::registerStaffEntry()`, which registers one staff app through the core's own
`Application::registerStaffApp()` (include/class.app.php, an instance method; the list is private static). The core then shows the
native **Applications** tab (`apps.php`) with **Workflow** in its submenu, linking to `<ROOT_PATH>workflow/` (same tab, native staff
session, no second login; subfolder installs resolve through `ROOT_PATH`). It never throws and does nothing if the registry is
unavailable. Disabling the plugin removes the entry; other plugins' apps are untouched. No setting. Rollback: reinstall the 1.0 PHAR
(byte-identical, kept in `dist`/evidence). Test: `tools/test-staff-entry.php` (run by `ci-check.sh`).
