# Engagement Core 0.9.20 R4 — certification record

Status: code-only draft, production HOLD. Frozen source `4c26837b44776075b9978a7e9d261711d2670aa7` (PR #326), superseding R3 PR #324. Reconciled GA4 implementation and test blobs `8155225957a2dd5f23bf652019ec9e47268624b0` and `be997af7e29cba14beff371c3a6b875f02d3607b` match frozen source. No main merge.

## Scope

Shared bounded decoder for sensitive-value and numeric path checks: encoded 4–6 digit IDs denied through four encoding depths; prior year exemptions remain. Reject array-valued save inputs and callback state/code without PHP coercion, provider calls or grant/config mutation. Prior R3 hardening retained. No header changes; exact source retrieved and real WordPress parser validates full metadata (Engagement Core 0.9.20, KaranBiz, WP 6.9/PHP 7.4, description and text domain). Header byte-identical to R3. WordPress 7.1.3/PHP 8.2.35/MariaDB 11.4.13 isolated QA; read-only production environment reports WordPress 7.1.5/PHP 8.2.36/MariaDB 11.8.9. MySQL-specific BINARY deprecation does not apply to current production DB. Keep exact hostname equality; verify real GA4 defaultUri before connection. Redaction is heuristic.

## Verified receipts

- `95909177e6814ee78a89740b0d5103cb` exit 0: full header, 34 PHP lint, 11 suites, 112/112 fixture assertions.
- `d7c73f8443724f889e3aed90ace452e8` exit 0: actual WP metadata, 23 runtime +26 reporting checks, R3 target matrix, REST 200 admin and 401 anonymous. Google synthetic responses only.
- `af3c80729bbc41fe96dfee63feae1787` partial timeout: 5/5 malformed handler inputs (warnings fatal; no config/grant mutation), actual two-process CAS exactly one winner, stale reject, fresh config, save/connect/callback/replay/nonce passed. Disconnect cleanup independently completed in `0ae50dd6fe884f2fb62b18b69953933e` exit 0.
- `8872857dcd2946799f04ae6f4f810807` exit 0: actual concurrent callback/disconnect interleaving with mocked token endpoint barrier; callback AUTHORIZATION_SUPERSEDED and disconnected final state.
- `c15ccc8472ac4fa58ef6c00417df4c2a` exit 0: exact R4 distribution commit `252aace9dec05bfe506cbdc5c66cc4468fc8d730`, ZIP SHA256 `faa3c1181e2dea417b65fff668b0581e7ff9f17f4fa3c897030feb3f10469dbd`, 28 runtime files byte-identical; docs/tests excluded; unsigned.

## Release gates and rollback

PHP 7.4 real runtime check not yet certified at record creation (task `5edf48b0373649e8bbe62a95cf37be08` queued; no local PHP7.4 image initially). Independent R4 review, exact installed production 0.9.19 hash reconciliation, real isolated Google OAuth/Data/Admin API and stream defaultUri match, signed package and authorized native updater remain open. Prior signed rollback 0.9.19 ZIP SHA256 `9522e1cabf14ab24d7fc72b86f9efb6ffd18dabcbb93a210a137c07a7fad763c` and Git backup branch `backup/grec-0.9.19-pre-0.9.20-20261130` preserved; owner attests hosting backup. No production or unrelated stack changes, no paid resources, no live credentials or PII in QA. Prior distributions superseded; never deploy main. Central registry submission is code-only; not a live deployment claim.
