# Dreafield Agri Solutions — Dealer Ecosystem

Plain-PHP + MySQL implementation of the Dreafield dealer portal and admin
portal, following the v2.0 / v2.1 system-design docs and the Plain-PHP Build
Guide. This build delivers the **finance "money path"** to production-grade
depth: authentication, the append-only ledger, atomic credit-gated ordering,
invoicing with GST, payments, reward points, the relationship-score /
credit-recommendation engine, and the credit-limit governance (maker-checker)
and audit trail around it.

Two apps share one hardened library so the rules never drift:

- **Dealer portal** → `dealers.dreafieldagrisolution.com` (docroot `public_html/dealers`)
- **Admin portal** → `dreafieldagrisolution.com/admin` (docroot `public_html/admin`)

---

## Added modules (v2) & behaviour changes

Four further modules on top of the money path, plus the behaviour changes you
specified:

- **Dealer Management & onboarding** (`admin/dealer-new.php`, `admin/dealer.php`,
  `shared/onboarding.php`): create / edit / suspend / activate / delete / reset-password,
  assign territory & category, all fields incl. pincode and opening reward credits,
  **freeze credit** and **temporary credit limit** (with expiry), auto score/category/
  risk + recommended limit. Delete is blocked for dealers with financial history (suspend instead).
- **CSV historical import** (`admin/import.php`, `shared/imports.php`): template download,
  row-level validation + error report, duplicate detection, dry-run **preview**, commit,
  and **rollback** — all reconciled to the ledger via append-only adjustments.
- **Reward Store** (`dealers/rewards.php`, `admin/rewards.php`, `shared/rewards.php`):
  dealer browse/redeem/history; admin CRUD with categories, inventory, credit cost,
  tier-gating, enable/disable; redemption fulfilment (approve → process → issue/ship →
  cancel-with-refund). **Reward credits never expire.**
- **PDF invoices** (`*/invoice.php`, `admin/invoice-templates.php`, `shared/invoice_pdf.php`):
  branded, print-ready GST invoice with configurable templates (Standard/Distributor/Dealer),
  logo, header/footer, T&C and watermark; available in both portals. Server-side PDF
  streams automatically if Dompdf is installed (`composer require dompdf/dompdf`).

- **Analytics dashboards** (`admin/analytics.php`, `dealers/analytics.php`,
  `shared/charts.php`): revenue-vs-collections trend, dealer growth, category
  distribution, outstanding ageing, redemptions, top dealers and a sales heatmap
  (admin); purchase trend, year-on-year comparison, category breakdown, credit
  utilisation ring and reward-credit flow (dealer). Charts are **server-rendered
  inline SVG** — no client JS, nothing to load, so the strict `script-src 'self'`
  CSP is untouched; they render instantly and print cleanly.

- **Seasonal catalogue control** (`admin/catalogue.php`): admin curates which
  products are live (active) for dealers, with season tags and bulk season
  set-live/offline. Dealers only ever see active products.
- **Dealer Target System** (`shared/schemes.php`, admin dealer detail + dealer
  dashboard): admin sets a monthly purchase target per dealer; the dealer sees
  achieved vs target with a progress bar.
- **Scheme Tracker** (`admin/schemes.php`, `shared/schemes.php`): time-bound
  trade promotions (units or value, optionally product/category-specific and
  tier-gated). Dealers see live schemes with progress bars; reward credits are
  awarded automatically and exactly once on completion (tracked for ROI / 194R).
- **Credit-limit self-approval**: the "different approver" (maker-checker)
  restriction has been removed — the pending-approval step + audit trail remain,
  but the same admin may approve.

Behaviour changes applied throughout: **invoices auto-generate when an order is
placed**; order statuses are **pending → approved → processing → cancelled**
(no "Delivered"); reward credits **never expire** and a **timely-payment bonus**
is awarded when an invoice is cleared within 75 days.

## Engagement & branding (v4)

- **Brand logo**: shown on both login screens and on PDF invoices
  (`public_html/*/assets/logo.svg`). Drop your real PNG at `assets/logo.png`
  in each app and point the template/`<img>` at it to override.
- **Monthly leaderboard**: top sellers ranked by month, with the #1 dealer's
  **profile photo** (dealers upload one under *Profile*; a generated initials
  avatar is the fallback). Shown on the dealer dashboard (with *your rank* +
  motivational copy) and the admin overview. The monthly top seller is awarded
  **reward credits automatically** (default **350**, editable in *Admin →
  Settings*) by `cron/cron_leaderboard.php`, once per month.
- **Dealer referral program**: dealers refer other dealers under *Refer & Earn*;
  admin approves under *Referrals* and the referrer is credited a configurable
  bonus (default 500).
- **Credit-limit usage meter**: a progress ring (Limit / Used / Available) on
  the dealer dashboard.
- **Reward history**: credits earned vs redeemed vs balance, plus the full
  credit ledger, on the dealer Rewards page.
- **Territory ranking**: each dealer sees their rank within their state.
- **Completed order status**: admins can mark a *processing* order **Completed**.
- **Avg reward credits**: the admin overview shows the network's average dealer
  credit balance (replacing the old points-liability figure).
- **Admin "New order for a dealer"**: place an order on a dealer's behalf, with a
  one-click shortcut to bulk-import that dealer's historical orders (CSV) so past
  orders and analytics populate.

## Headquarters & payments (v5)

- **Headquarters hierarchy**: each dealer belongs to one HQ. A super admin
  creates HQs and assigns an **HQ Manager** (a scoped admin login) under *Admin →
  HQs*. An HQ Manager only ever sees their own HQ's dealers, orders, payments,
  leaderboard and dashboard KPIs — enforced server-side via `hq_scope()` /
  `dealer_in_scope()` (`shared/hq.php`). Assign a dealer's HQ from the dealer
  profile or at creation.
- **QR / UTR / screenshot payments**: admins set a UPI **QR + UPI ID** (a global
  default in *Payments*, with an optional per-HQ override in *HQs*). The dealer
  Payments page shows the QR; the dealer pays, then submits **amount + UTR +
  screenshot**. The payment sits *pending* until an admin/HQ manager reviews the
  UTR and screenshot and **verifies** it — which posts the ledger credit and
  updates the dealer's outstanding immediately. Screenshots are private (served
  by a scoped same-origin endpoint); the QR is served same-origin to dealers.
- **Professionally redesigned charts** (`shared/charts.php`): soft gradient area
  fills, tabular numerals, light gridlines + axis ticks, rounded bars with value
  labels, donuts with a centre total, refined ring + legends — all still
  dependency-free inline SVG (CSP untouched).

## Folder layout

```
df/
├── app/                         ← KEEP ABOVE public_html (never web-served)
│   ├── config.php               ← secrets + DB creds (gitignored)
│   ├── config.example.php       ← template to copy for production
│   ├── shared/                  ← the single copy of the rules
│   │   ├── bootstrap.php         (config + secure session + headers + loads the lib)
│   │   ├── db.php                (PDO + q()/q_one()/q_val()/tx() helpers)
│   │   ├── helpers.php           (e(), money(), validation, flash)
│   │   ├── csrf.php · rbac.php · auth.php
│   │   ├── ledger.php            (append-only posting + ageing)
│   │   ├── credit.php            (available credit, atomic place_order, invoicing,
│   │   │                          payments, credit-limit maker-checker)
│   │   ├── points.php · scoring.php · audit.php · view.php
│   └── storage/                 ← private: kyc/, invoices/, notifications.log
├── public_html/
│   ├── dealers/                 ← dealer subdomain docroot
│   └── admin/                   ← admin docroot
├── cron/                        ← CLI jobs (overdue, score, points expiry, reminders)
├── sql/                         ← schema.sql + seed.sql
├── tests/verify.py              ← money-path verification harness
└── .gitignore
```

---

## Setup

### 1. Database (phpMyAdmin / MySQL 8 or MariaDB 10.4+)

```sql
CREATE DATABASE dreafield CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Import in order: **`schema.sql` → `seed.sql` → `schema_v2.sql` → `seed_v2.sql` → `schema_v3.sql` → `seed_v3.sql` → `schema_v4.sql` → `seed_v4.sql` → `schema_v5.sql` → `seed_v5.sql`** (all in `sql/`).
(`schema.sql`/`seed.sql` are the money-path core; the `_v2` files add Dealer
Management, CSV import, the Reward Store and PDF-invoice templates, plus the
behaviour changes below.)

> **Reusing your existing `products` table:** this script *creates* one. If you
> already have products on Hostinger, skip the `CREATE TABLE products` block
> (section 10 of `schema.sql`) and instead run the `ALTER TABLE products` block
> at the bottom (section 90) to add `hsn_code, gst_rate, pack_size, moq,
> batch_tracked`. Confirm your real column names first. The dealer catalogue
> reads net prices via the `dealer_pricing` overlay and falls back to the base
> price, so nothing in your existing product admin breaks.

### 2. Config

Copy `app/config.example.php` → `app/config.php`, set DB creds, URLs, and
generate a real `APP_SECRET` (`php -r "echo bin2hex(random_bytes(32));"`).
Keep `config.php` **outside `public_html`**. A ready-to-edit local copy is
already provided for the demo.

### 3. Hostinger

- Create subdomain `dealers.` and point its document root to `/public_html/dealers`.
- The admin portal is served from `/public_html/admin` under the main domain.
- Put `app/` in the account root (e.g. `/home/uXXXX/app`) so it is never
  web-accessible. Adjust the `require __DIR__ . '/../../app/...'` depth if you
  relocate it.
- Add the four cron jobs (see `cron/*.php` headers for suggested schedules).
- Use Composer for the Razorpay / SMS SDKs when wiring integrations.

---

## Run the demo locally

Requires **PHP 8.1+** with `pdo_mysql`, and a local MySQL with the database
imported. Start each app on its own port (matches the local `config.php` URLs):

```bash
php -S localhost:8080 -t public_html/dealers   # dealer portal
php -S localhost:8081 -t public_html/admin     # admin portal
```

In local mode, OTPs and the finance 2FA code are shown on screen (and logged to
`app/storage/notifications.log`) for convenience — in production they only go by
SMS / authenticator.

### Demo credentials

**Admin portal** — http://localhost:8081
| Role | Email | Password | Notes |
|---|---|---|---|
| Admin | `admin@dreafield.test` | `Admin@12345` | signs in directly |
| Finance | `finance@dreafield.test` | `Finance@12345` | **2FA on** — code shown on screen in local mode |
| Catalogue mgr | `catalogue@dreafield.test` | `Catalog@12345` | |
| Regional mgr | `rm@dreafield.test` | `Manager@12345` | maker-checker approver |

**Dealer portal** — http://localhost:8080 (login by mobile + OTP, or mobile + password)
| Dealer | Mobile | Password | Demo of |
|---|---|---|---|
| DLR-0001 GreenHarvest (Premium) | `9000000001` | `Dealer@12345` | healthy account |
| DLR-0003 Punjab Farm Solutions | `9000000004` | `Dealer@12345` | **overdue → ordering blocked** |
| DLR-0004 New Sprout Traders | `9000000005` | — | **first-login** (OTP then forced reset) |
| DLR-0005 Deccan Crop Care | `9000000006` | `Dealer@12345` | yellow risk |

### A full walkthrough
1. Admin → **Dealers → + New dealer** → create one (note the temp password), then
   **Import history** → upload the orders template → preview → commit.
2. Dealer DLR-0001 → **Catalogue** → add items → **Place order**. A GST invoice is
   generated immediately (download the PDF from **Orders**); outstanding rises.
3. Finance → **Orders** → Approve → Mark processing (or Cancel → reverses the
   invoice with a credit note + reverses points).
4. Dealer → **Statement** shows the running balance; **Payments** → submit a payment.
5. Finance → **Payments** → Verify (posts the ledger credit; if cleared within 75
   days the dealer earns a **timely-payment bonus**).
6. Dealer → **Rewards** → redeem credits; Admin → **Rewards → Redemptions** → issue/ship.
7. Raise DLR-0001's credit limit by a large amount → it goes **pending**; approve as a
   *different* admin (maker-checker). Everything lands in the **Audit log**.

---

## Verify the finance logic

The production code is PHP, but the critical money-path rules are mirrored in a
Python + SQLite harness and asserted (including a threaded race test that proves
why the `SELECT ... FOR UPDATE` row lock is mandatory):

```bash
python3 tests/verify.py             # 39 checks (money path)
python3 tests/verify_promotions.py  # 7 checks (schemes + targets)
python3 tests/verify_engagement.py  # 7 checks (leaderboard + referral)
python3 tests/verify_hq.py          # 6 checks (HQ scoping + QR payments)
```

It covers: auto-invoice on placement, server-side pricing + MOQ/pack rules, the
credit gate (over-limit / overdue / inactive / frozen), effective & temporary
limits, cancellation reversal (credit note + points reversal), payment +
75-day timely-payment bonus, reward redemption (credit deduction + inventory +
tier gate + refund), CSV import reconciliation + rollback, append-only ledger
running-balance integrity, the concurrency race, and the recommendation edge
cases. All 66 PHP files also pass `php -l` syntax linting.

---

## Key design decisions

- **"Credit Limit" (money) and "Reward Points" (loyalty) are separate systems** —
  separate tables, never conflated, as the design docs require.
- **Available Credit = `credit_limit − outstanding − open_order_value`.** Open
  (placed-but-uninvoiced) orders *hold* credit so a dealer can't over-commit.
  This is the correct model; the build guide's single `used_credit` is just the
  sum of those two counters.
- **The ledger is append-only.** `balance_after` is computed under the dealer
  row lock; `dealers.outstanding` mirrors the latest balance for fast, race-safe
  gating. Corrections are new entries, never edits.
- **Atomic ordering.** `place_order()` locks the dealer row, re-prices every line
  server-side, checks the gate, and holds the value in one transaction.
- **Governance.** Small credit-limit increases auto-apply; larger increases and
  *all* reductions need a second approver (maker-checker), with a mandatory
  reason and a full audit entry. Score & risk are admin-only; dealers see only
  their category.
- **Security.** PDO prepared statements everywhere, CSRF on every POST, `e()` on
  every echo, two isolated session realms, hashed/expiring OTPs, login throttling,
  TOTP 2FA for finance/admin, secure cookie flags, CSP, and secrets + KYC files
  outside the web root.

---

## Built here vs. Phase 2 (per the rollout plan)

**Included:** auth + OTP/2FA, RBAC, catalogue + dealer pricing overlay, credit-gated
ordering with auto-invoicing, the append-only ledger & statement (CSV export + ageing),
payments (submit + verify + allocate), reward credits (earning, never-expire, timely
bonus) **+ the Reward Store & fulfilment**, relationship score + risk + credit
recommendation, credit-limit maker-checker, **full Dealer Management & onboarding**,
**CSV historical import (validate/preview/rollback)**, **branded PDF GST invoices with
templates**, audit log, and the cron jobs that drive overdue/score/reminders.

**Queued (next):** the Complaint & Warranty portal (ticketing), global search +
export (CSV/Excel/PDF), and notifications + KYC document vault. Returns/RMA + batch-expiry and e-invoice/e-way
automation remain Phase 3. The data model already accommodates these so they layer
on without rework.
