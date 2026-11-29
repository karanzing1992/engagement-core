# Engagement Core — native GA4 behavioural reporting candidate
Date: 2026-11-30 IST. Status: **SOURCE CANDIDATE / SYNTHETIC QA PASS / NOT DEPLOYED / GOOGLE OAUTH NOT CONNECTED**.

## Scope and baseline
Owner requested historical GA4 behavioural reporting, funnel/path/user exploration and existing export discovery in Engagement Core only, before installing other analytics. Live plugin reports 0.9.19; default branch declares 0.9.15. Candidate is isolated from release/grec-0.9.18-moksha-media-20261024, whose source declares 0.9.19. Exact installed package checksum still requires reconciliation. No version bump, production install, Google property changes, tag changes, consent changes, new subscriptions or new BigQuery resources.

## Implemented in candidate
- New class-grec-ga4.php and admin submenu: separately configured encrypted Google read-only OAuth, PKCE, owner-bound expiring callback state, fixed property ID; revalidate exclusive same-origin web data-stream binding on every reporting operation.
- Four read-only WP abilities (wp-control/ga4-status, ga4-discover, ga4-report, ga4-funnel), admin capability required; existing GSC and Site Kit unaffected.
- Bounded 91-day inclusive report presets, 250-row pages, exact event filters, custom dimension metadata checks; no arbitrary API URLs/property overrides/SQL, no raw user IDs; strip query strings/fragments, redact operational and external links. Redacted rows are not reaggregated.
- Metadata, retention and existing BigQuery link discovery through official Google APIs. A link is not evidence of retained tables; no BigQuery queries or provisioning.
- Native closed homepage booking funnel with intervening events allowed; not a same-session-only cohort, not bank or WooCommerce reconciliation.
- Path Exploration and User Explorer remain native Google UI workflows. No unsupported API claims. Historical raw-event path reconstruction requires a pre-existing authorized export and separate scoped access. No backfill of uncollected events.
- Existing Google GA4 property 554743264 was independently observed on 13 Oct 2026 in Master health runbook; verify current property and web stream during activation, do not hard-code it in generic code.

## Reuse / cost / security
Reuse existing GREC_Secrets (AES-256-GCM), GREC_GSC admin/Abilities design, and native Google Analytics Data API v1beta/v1alpha and Admin API v1beta/v1alpha, using existing WordPress HTTP transport; no extra package or subscription. Official API docs: https://developers.google.com/analytics/devguides/reporting/data/v1 ; https://developers.google.com/analytics/devguides/reporting/data/v1/funnels ; https://developers.google.com/analytics/devguides/config/admin/v1/rest . No copying vendor code, no new dependency license obligations. Existing API quotas apply; any paid export or query resource requires explicit owner decision. Independent scope analytics.readonly; no reuse of Site Kit/GSC private tokens. OAuth settings require separate owner-controlled configuration and exact redirect URI https://mokshagoa.com/wp-admin/admin-post.php?action=grec_ga4_callback after authorized installation.

## QA evidence
Exact candidate commit ffb8b2c21c47e436811181790b7dc1a71b87b592 was fetched via existing Dell GH authorization; task e3a24a8859184455a366320319282e2a completed exit 0. PHP 8.3.6 lint 4/4; synthetic fixture 28/28 passed; no actual Google requests or real OAuth credentials in fixture. GA4 class blob 937e36cc4a76b5251ee1969576a974b817f5778c; bootstrap 64f40a1c441f6595c99f1a897688a235ccb851a8; test fbe4973f44415dc99f95c2e06d3a355e3209933e. Mac PHP unavailable, Dell verified instead. First shell wrapper failed before execution (sh does not support pipefail), explicit bash rerun passed.

## Mandatory remaining gates
1. Reconcile exact live 0.9.19 package and canonical release lineage; review and test candidate on isolated WP environment (not Moksha production). Verify existing GSC, media, publishing and admin functions unchanged; PHP 7.4 minimum compatibility.
2. Independent review OAuth state replay/races, callback and disconnect, role boundaries, same-site binding and metadata sanitization. Actual WordPress admin + abilities E2E required; synthetic fixture does not test OAuth browser flow.
3. Owner enable Google Analytics Data API and Admin API if not already enabled, register exact redirect, use existing approved Google Cloud project/client or separate read-only client if required. Save client secret only through authorized WordPress admin; no chat secrets. Explicit Google consent for analytics.readonly. Verify property web streams belong exclusively to this site.
4. Genuine Google report, metadata, retention, export-link and alpha funnel receipts; check quotas, errors and report agreement against existing Site Kit. Custom parameters may remain unavailable if not registered historically. Do not alter retention or register custom dimensions without separately approved Google property configuration change.
5. Determine existing BigQuery linkage/table history and cost/permission gate before any raw query. If no export, disclose missing historical paths. Direct Google UI for Path/User Explorer subject to retention. Do not introduce tracking tools or fabricate journeys.
6. Approve release after full regression and rollback rehearsal. Preserve pre-release plugin package and database; local disconnect clears only new GA4 grant. Existing GSC and Site Kit remain authoritative during rollback.
7. Master Stack synchronization after approved canonical commit; this isolated source candidate is not a verified live capability.
