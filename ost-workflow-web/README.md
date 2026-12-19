# ost-workflow-web

Session-authenticated JSON API for the BestCare Workflow **web** client (`/workflow/` inside osTicket).
Independent from `ost-workflow` (V1): its own manifest id (`ost:workflow-web`), namespace (`OstWorkflowWeb\`), classes,
PHAR (`ost-workflow-web.phar`), route (`/workflow-web/v1`) and plumbing table (`<prefix>workflow_web_ledger`).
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
  `tools/gen-from-v1.sh`; `tools/gen-from-v1.sh --check` (also part of `tools/ci-check.sh`) fails on any drift.
* Build: `tools/build-phar.sh` -> `dist/ost-workflow-web.phar` (stamps the commit into `Build::SHA`).
