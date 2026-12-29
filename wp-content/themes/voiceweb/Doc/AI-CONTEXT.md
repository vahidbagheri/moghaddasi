# AI handoff: Moghaddasi Academy on VoiceWeb

> Release 1.10.0 preserves paid rights across catalog removal. A revoked key stays revoked until explicit support action. Require actual panel cancellation before recording revocation. Never create automatically on an ambiguous result or a recovered missing row. See [SUPPORT-DESK.fa.md](SUPPORT-DESK.fa.md) for the additive history column, UI and rollback.

> Release 1.9.0 uses the main `mm-academy` admin page for student support. See [SUPPORT-DESK.fa.md](SUPPORT-DESK.fa.md) for role boundaries, scoped licenses, archives and rollback. See [TESTING.fa.md](TESTING.fa.md) for isolated WP and browser tests. The earlier order, license and support-session rules still apply.

> Release 1.8.1: [SUPPORT-SWITCH-v1.8.1.fa.md](SUPPORT-SWITCH-v1.8.1.fa.md). Administrator-only, read-only customer impersonation via real temporary WP token, encrypted original-session return proof, audit table and isolated Woo session. Never allow purchases/profile changes/REST during support; keep guards when Woo disabled, end all sessions before rollback. HTTPS and OpenSSL required; live staging pending.

> [Release 1.8.0](SPOTPLAYER-SUPPORT-v1.8.fa.md) introduced reversible checkout address handling for virtual academy carts. Preserve stored addresses. The support inbox persists one open ticket per user/course/scope. Ticket submission must never issue a key or change payment. Existing v1/v2/v3 entitlements remain authoritative.


> Version 1.6.0 supports selecting individual independent SpotPlayer courses, multiple parts, full package and completion. Read [BUNDLE-SALES.fa.md](BUNDLE-SALES.fa.md) for access schema 4, activation schema 3 and mock-only test evidence. New v3 purchases have one key per component; legacy v1/v2 keys are preserved.

## Read first
1. `README.fa.md` (Persian index and constraints)
2. `HANDOFF.fa.md` (stakeholder intent, project state, open issues)
3. `ARCHITECTURE.fa.md` (code map and rendering)
4. `DATA-MODEL.fa.md` (persistent contracts)
5. `COMMERCE.fa.md` + `SPOTPLAYER.fa.md` (money and licensing)
6. `RESTORATION-MANIFEST.fa.md` (what was restored/excluded)
7. `TESTING.fa.md` (evidence and live testing gaps).

## User requirements — do not re-interpret
- Retain the **original VoiceWeb parent theme** storefront functionality, widgets, search, product filters, home layout, account flows, and all existing plugin directories.
- Remove *old store content and imagery*, **not code modules** required for legacy compatibility.
- One WooCommerce `simple virtual` **product per course or package** with many *section/component records inside product meta*. Buyer chooses one, several, or all sections/independent courses. Do not create individual Woo products or variations for sections.
- IRR and USD prices are **manual, independent**, not exchange-converted.
- Own entitlements after paid orders; single mode updates the existing user/product key; new bundle v3 grants one key per purchased independent SpotPlayer course via license_scope. Existing shared v2 keys remain unchanged.
- Device caps `p0` total and `p1..p6` platform caps; requests for extra capacity must produce a **paid Woo order** before changing allowed devices. Do not present total allowable as consumed devices.
- My Courses and order UI: accessible course card, actual key, per-platform caps, duplicate-safe 'request again', upgrade payment flow.
- AI course advisor uses real available catalogue, validated course IDs, no invented prices.
- Five publicly reported course titles in current DB; **no real SpotPlayer private covers/IDs or prices** currently verified. Do not invent.

## Code navigation
`public/wp-content/plugins/mm-academy/{mm-academy.php,includes/{catalog,commerce,render,admin,access,license-policy,advisor,spot-guide,migration}.php,assets/*}`
`public/wp-content/themes/voiceweb/{functions.php,inc/*,template-parts/*,Doc/*,tools/*}`
`public/wp-content/themes/voiceweb-child/{front-page.php,inc/academy-bootstrap.php,template-parts/front/*,template-parts/brand/logo.php,assets/*}`

## Source-of-truth policy
- Code and schema trump prose if inconsistent.
- Current WordPress state must be verified via staging, not inferred from static ZIP files or preview HTML.
- New work requires updated docs, reproducible tests, changelog, and rollback plan.
- Never import `database/academy.sql` into a live DB with customers/orders.
- Never upload `.git`, secrets, old store media, or seeders that recreate old catalog.
- `Doc/` and `tools/` reside in the web root because that was the original structure: **deny direct HTTP access** at server level.
- Never claim production-ready, SpotPlayer live-verified, or payment-verified without evidence.
