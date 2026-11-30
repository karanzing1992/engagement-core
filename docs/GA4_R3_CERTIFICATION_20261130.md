# Engagement Core 0.9.20 R3 — certification record

Status: code-only, draft release HOLD. Production remains 0.9.19. Frozen R3 source `382f571df8f80552fa734bbac4b7402a0c46c6e5` (PR #324). Reconciled GA4 class and fixture exactly match frozen blob IDs `1919e7a50386d2f380132e677a1d9412e88cdde2` and `2c7c4e971aff329170a9acb938d37baabbb4ca0a`. Existing R2 reconciliation scope retained; no main merge.

## Scope and compatibility

Preserve ordinary long lowercase hyphenated slugs and constrained leading year date permalinks; retain UUID/hex/phone and opaque token redaction. Redaction remains heuristic, not proof of complete PII suppression. Use 8s HTTP per-request cap, 20s shared monotonic budget (no grant/origin cache), fresh config/grant checks before and after report requests. Known status notices only, defensive stream type validation, date schema patterns and retained form selections. Preserve CAS SQL for MariaDB, existing read-only OAuth, explicitly Moksha-scoped presets. Plugin header unchanged (WP >=6.9 PHP >=7.4); actual test environment WordPress 7.1.3 PHP 8.2.35 MariaDB 11.4.13; exact production parity not established.

## Verified receipts

- `544afd90aad043eca0c4babaf86b0640`: 34 PHP lint, 11 regression suites including 231MB stress, 97 GA4 fixtures.
- `b6cc4d77bcd5436398c19c33a3dd7dc7`: Git distribution commit `17bf8793bb684ed0b4ec76bce6ca35d9dab243ef`, ZIP SHA256 `6ccbfb7ab3d01afd555f1bc61f885cd7d9bfd6080e19d7511294c7a7f5c571ee`, 28/28 files byte-identical to R3 source. Docs/tests excluded; unsigned.
- `8ae52b65d2e647ca83781ae1cfbe68bb`: 23/23 runtime and 26/26 report integration checks, administrator REST 200, anonymous 401. Earlier snapshot failure traced to WP_INSTALLING flag (receipt `065ff14107444b8c8152852cd1b8e482`); corrected isolated environment only, no plugin modification.
- `693934638462408285c678bcbc9793ff`: actual concurrent MariaDB CAS exactly one winner, stale rejected, uncached config, admin-post save/connect/callback/replay/nonce-negative/disconnect; synthetic Google only.
- `a9716da6ae574aeab06060b18a3344dc`: R3 targeted runtime checks passed: long slug and dated permalink, malformed streams, date pattern, unknown status suppressed, known notice, preset/date retention, report called, expired budget blocks network, fixture cleanup.

## Release controls

Previous signed 0.9.19 baseline commit `8968680da0aa8209e6ff677918d64960af1b052f` and backup branch `backup/grec-0.9.19-pre-0.9.20-20261130` retained; owner attests hosting backup. Independent R3 verdict, exact installed baseline, actual live Google OAuth, signed installer route and release signing remain pending. Do not deploy R2 or sync main. No new paid service, no tracking/checkout/theme/Site Kit/WP Manager changes. No Google credentials, real user data or production database copied into QA. Registry event denotes staged code only, not deployment.
