# AI handoff: Moghaddasi Academy on VoiceWeb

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
- One WooCommerce `simple virtual` **product per course** with many *section records inside product meta*. Buyer chooses one, several, or all sections. Do not create individual Woo products or variations for sections.
- IRR and USD prices are **manual, independent**, not exchange-converted.
- Own section entitlements after paid orders; one SpotPlayer key per **user/course**. New paid sections modify the existing key.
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
