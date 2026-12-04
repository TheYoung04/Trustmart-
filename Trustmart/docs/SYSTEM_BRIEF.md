# TrustMart — System Brief

Concise technical brief for supervisor consultation and viva reference.
Audience: examiner / PTU supervisor. Reads as a developer document, so internal
terms (evidence units, Bayesian prior) are used deliberately; every string the
*user* sees is plain Malay with no internal jargon.

| | |
|---|---|
| Build | local XAMPP, `http://localhost/Trustmart`, MariaDB `trustmart` |
| Stack | PHP 8.2 (procedural, no framework) · MySQL/MariaDB stored procedures + triggers · vanilla JS · one shared CSS design system |
| Score formula | `TM-TRUST-3.0` · risk layer `TM-RISK 1.0` |
| Brief compiled | 1 Nov 2026 · trust section revised to v3, 25 Nov 2026 · risk-layer wording aligned (no AI branding), 29 Nov 2026 |
| Presenter deck | `TrustMart_Konsultasi_SV.pptx` (13 slides, Malay) |

Every number below was read from source (`config/schema_update_v16.sql`,
`includes/trust_score.php`, `config/ai_trust.php`, `docs/uat/UAT_SUMMARY.md`) or
from an executed test run. Live row counts are deliberately **not** quoted —
they move as guards create and remove data, so a count in a document goes stale
immediately.

---

## 1. What it is

A C2C online marketplace (buyer ↔ seller ↔ administrator) where the differentiating
feature is not the shop, it is **reputation**: every seller and buyer carries an
explainable trust score computed from their own transaction record, and that score
is surfaced at the exact moments a stranger has to decide whether to trust them —
product cards, product detail, the chat header, checkout, and the admin's risk
queue. Each console also carries a pending-action badge, so the work a user has to
do is visible before they open a tab (§3.2).

Membership is open to UTHM students *and* UTHM staff; the account type changes
which identifier you sign up with, not what you are allowed to do (§3.1).

The scoring authority is the **database**, not the application: MySQL stored
procedures and triggers recompute profiles on state change, PHP only reads and
presents. That makes the score tamper-resistant from the app layer and identical
for every surface that displays it.

## 2. Problem addressed

Marketplace fraud on student-to-student trading comes from three shapes: a seller
who takes payment and never delivers, a buyer who claims non-delivery, and
collusion rings that inflate each other's ratings. A naive "average star rating"
fails on all three — one review out of one is shown as 5/5, and a handful of
planted five-star reviews looks like a good seller. TrustMart's answer is a score
built from *smoothed rates* that keep a single trade from looking conclusive,
robust to a single reviewer's weight, and penalised by resolved disputes and
negative outcomes rather than by opinion.

## 3. Roles and lifecycle

| Role | Malay | Console tabs (verified `showTab()` keys) |
|---|---|---|
| Administrator (PTU) | `pentadbir` | `admin.php` — `dash`, `pengesahan` (seller verification), `aduan`, `pengguna`, `transaksi`, `pulangan`, `barang`, `analitik`. The risk panel sits on the dashboard tab, not a separate one |
| Seller | `penjual` | `seller.php` — `dash`, `produk` (add / edit / soft-delete), `pesanan` (confirm, reject, cancel, cash-receipt confirmation) ← red action badge, `chat`, plus profile and buyer-console links |
| Buyer | `pembeli` | `buyer.php` — `explore` (catalogue), `pesanan` (pay, dispute, receipt, review) ← red action badge, `chat`, plus the profile link |

Each console's tabs are plain in-page sections toggled by `showTab()` and refilled
by AJAX, so a role never leaves its own dashboard. A seller also has a buyer
persona, which is why the seller→buyer switch is an explicit link rather than a
role rewrite.

Lifecycle: **register → email activation → login → seller PTU verification →
product listing → order → payment → confirm/dispute → completion → trust score.**
A seller who is not verified cannot be bought from, and a user's role is bound to
the session — cross-role pages and JSON APIs return `403`, anonymous APIs `401`,
anonymous pages redirect `302` to login.

### 3.1 Account type: Pelajar UTHM / Staf UTHM

Two things are independent: the **role** (which console you get) and the
**account type** (`users.user_type` — who you are in the university). Every member
is either a student (`pelajar`, carries `matric_no`) or a staff member (`staf`,
carries `staff_no`). A staff account buys, sells, chats and is scored exactly like
a student one: it is *not* a fourth role, carries no extra permission, and gets no
badge on product cards or in chat. That scope was a deliberate decision — the
requirement was "staff can also use this", not "staff can administer this".

Enforcement is a type/domain pairing checked server-side in `auth/register.php`, and
the pairing is what makes the mailbox meaningful as proof of status (there is no
separate PTU verification of employment, by design):

| Type | Identifier | Mailbox | Unit field |
|---|---|---|---|
| `pelajar` | `matric_no` — `^[A-Z]{1,2}\d{6,7}$` | `@student.uthm.edu.my` | 6 faculties; PTU not selectable |
| `staf` | `staff_no` — 3–30 chars, `^[A-Z0-9][A-Z0-9\-\/.]{2,29}$` | `@uthm.edu.my` | the 6 faculties **+ PTU** |

`@student.uthm.edu.my` does not *end with* `@uthm.edu.my` (the character before
`uthm` is a dot), so `str_ends_with()` on the two domains is mutually exclusive and
both mismatches are separate `422`s: "staf + a student mailbox" and "pelajar + a
staff mailbox". The staff-number pattern is deliberately permissive because UTHM
publishes no single format — an over-strict one would reject real officers, and it
is the domain pairing, not the pattern, that carries the claim. The identifier is
unique per column, and the account type is chosen at registration and **not
editable afterwards**: the identifier, the mailbox and all the trust history under
the account depend on it, and flipping it would silently re-attribute a staff
member's record as a student's.

Display: every surface that used to print a matric number now prints one projected
column — `COALESCE(NULLIF(x.matric_no, ''), x.staff_no) AS ident_no`, plus
`buyer_ident` / `seller_ident` in the two-party views (receipt, disputes, the admin
transaction table and its CSV export) — so a staff row can never render blank, and
the type-aware wording (`Jenis Akaun`, `Staf UTHM`, `No. Pegawai`,
`Fakulti / Pusat`, an admin `NO. IDENTITI` column that also searches `staff_no`)
sits on top of it. The session carries `ident_no` / `user_type` / `staff_no`,
backfilled once for pre-existing sessions by a shim in `includes/auth_check.php`
rather than nine fallbacks across nine templates.

`config/schema_update_v14.sql` applies it (`user_type` + `staff_no`, `matric_no`
made nullable, both index creations guarded so re-running is safe) and backfills the
one real staff row in the database — the PTU admin, which had been storing
`PTU-001` in `matric_no`, i.e. a matric number that never existed.

### 3.2 Pending-action notifications (buyer, seller, admin)

There is **no notification table, no bell and no polling**. The admin console never
had one: its count is derived at page load from the live state, shown as a red chip
on the sidebar item and a clickable topbar pill that jumps straight to the tab
holding the work, with a muted "system normal" sentence when the count is zero.
Buyer and seller now use that same pattern, through one shared helper —
`includes/notifications.php` — so the chip, the pills, the empty state and the
seller's AJAX payload all come from a single `pending_actions()` call. Wiring the
consoles up also exposed a small pre-existing admin bug: the dispute card printed
"N mendesak" twice on one card (corner chip *and* subtitle), so the subtitle is now
the static "Menunggu keputusan PTU".

The red number counts **only what that user can act on right now**:

| Console | Inside the red count | Reported separately (quieter pill) |
|---|---|---|
| Seller | `Menunggu` + online + *paid* → "Sahkan" · `Menunggu` + cash + `unpaid_cash` → "Sah Terima Tunai" | blue: own disputes under PTU review |
| Buyer | `Menunggu` + online + `unpaid`/`pending`/`failed` → "Bayar" · `Disahkan` → "Selesai Terima" | gold: completed orders not yet reviewed · blue: own disputes under PTU review |

Two exclusions are deliberate. An unpaid online order is **not** a seller action,
because the server refuses the confirmation with `422 action_required` (§5); putting
a badge on it would train the seller to ignore badges that no click of theirs can
clear. And neither disputes nor reviews are folded into the red total: a dispute is
resolved by PTU and a review is optional, so both get their own colour and wording
instead of inflating an "action needed" count.

Because the seller badge exists as a PHP render *and* as an AJAX re-read (§4 rule 3),
wording lives only in PHP (`notify_topbar_html()`); the JS updater
`renderPendingNotify()` is permitted to set numbers and toggle `style.display` and
nothing else, and the zero-state markup still emits hidden nodes so the updater has
something to write into.

The one side effect worth reporting honestly: adding pills to the topbar cluster
collided with the shared stylesheet's `@media (max-width: 860px)` cap on that
cluster (`overflow: hidden; max-width: 42vw`), which truncated the trust chip and
the identity line. Hiding the pills at that width was tried and rejected — it threw
away the notification and still clipped. The two consoles now opt in to a
`.console-topbar` class that lets the bar wrap onto a second row, scoped on purpose:
on the public `product.php` the same 42vw cap is what stops a long title from
pushing the buy button off screen, and that behaviour must not change.

## 4. Architecture

```
auth/          register, login, activate, forgot/reset password
dashboard/     the three role consoles (SPA tabs, AJAX refresh in place)
payment/       pay, callback, return, gateway simulator, expiry job
config/        db, env, payment (shared writer), ai_trust, migrations (.sql)
includes/      header/footer, csrf, trust_score + ai_trust helpers, notifications,
               mail helper
product.php    public detail page (risk breakdown)
chat_api.php   messaging; trust displayed in the chat header
receipt.php    payment receipt
scratch/       regression guards and one-off DB tooling
tests/uat/     the three role suites + run_all.php
docs/uat/      UAT plan, results, defect log
```

Five design rules worth stating to the supervisor, because they are what kept the
system consistent while features were added:

1. **The DB is the only scorer.** `includes/trust_score.php` never reconstructs
   component mathematics; it reads `trust_profiles` + `trust_score_components`.
2. **One writer for terminal payment state.** Both the simulator and the real
   ToyyibPay callback route through `apply_payment_gateway_result()`
   (`config/payment.php`) — idempotent, locks the row `FOR UPDATE`, and never
   downgrades a completed payment.
3. **Server-rendered and AJAX renderers must agree.** Tables are keyed by
   `data-order-row="<txn>"` so one update refreshes both the dashboard quick-view
   and the tab list. (This rule exists because violating it caused a real defect —
   see §10.) The account-type work is where it bit again: the admin verification
   list and the seller order list each exist as a PHP render *and* a JS render, and
   both had to be patched in the same change. The notification badge is the rule
   applied preventively: one helper computes the count, and the JS half of the
   seller console is only allowed to write numbers into the markup the PHP half
   produced, never to restate a label.
4. **Money decisions default safe.** An unknown/blank refund amount resolves to
   the *full* order value, never to zero.
5. **A hidden control is not enforcement.** The register and profile forms hide or
   disable whatever does not belong to an account type, but the server re-checks all
   of it: a student posting `faculty=PTU` to `profile.php?action=update_profile` is
   refused by the same type-aware allow-list that refuses a student claiming a staff
   mailbox at registration.

## 5. Order and payment lifecycle

States: `Menunggu → Disahkan → Selesai`, with `Dibatalkan` as the cancel terminal.
Only the buyer may mark `Selesai`; a buyer may self-cancel only while `Menunggu`
(a `Disahkan` order is routed to a dispute instead); a seller cannot confirm an
unpaid online order; stock is restored **exactly once** on every cancel path,
including expiry.

Two payment rails, one state machine:

- **Online** — `payment_type = online`, buyer picks the real channel (FPX /
  e-wallet) at the gateway; `payments.payment_status = paid`. In local demo mode
  `payment/gateway_sim.php` stands in for ToyyibPay; the environment and ownership
  gating on that simulator keeps it unreachable in production and to other users.
- **Cash** — `payment_type = cash`, `payment_status = unpaid_cash` until the seller
  records receipt via "Sah Terima Tunai" (`seller.php?action=confirm_cash_payment`,
  amount validated to within RM0.01, persisted in `cash_payments`), which flips it
  to `paid_cash`. Until then "Sahkan" is disabled and the server returns
  `422 action_required: confirm_cash_payment`. A cash order with the money in the
  seller's hand but no receipt recorded is stranded by design — that is the point.

Unpaid orders auto-expire 30 minutes after creation (`PAYMENT_TIMEOUT_MINUTES`,
`payment/expire_unpaid.php`), which restocks; an abandoned *failed* payment
reclaims stock too. Refunds are gated: a buyer-favourable ruling that requires a return
lands in `pending_return` and cannot be paid back until the admin verifies the
returned goods (`scratch/test_e2e_refund_gate.php`, 13/13).

## 6. Trust score — `TM-TRUST-3.0`

Applied by `config/schema_update_v16.sql` (local + alwaysdata, 15 Nov 2026).
A retune inspired by TikTok Shop's Shop Performance Score: three operational
pillars plus an identity bonus, a rolling 90-day window, and **no confidence
multiplication** — v2's `raw × confidence` discount was retired because it
crushed good small sellers (a seller with three clean trades scored ~50; under
v3 the same record scores ~90). The procedure names are unchanged from v5, so
the existing triggers keep working; the migration is idempotent and backfills
every profile under v3.

Seller pillars (`recalculate_trust_score`):

| Pillar | Max | UI label | Metric |
|---|--:|---|---|
| Fulfilment | 40 | Kebolehpercayaan pesanan | `(completed + 2) / (completed + seller_cancelled + 3) × 100` — Beta(2,1) prior; only `Selesai` and *seller-caused* `Dibatalkan` count |
| Service | 30 | Respons pantas | `(timely + 2) / (decisions + 3) × 100`, timely = order decided (confirm or cancel) within **24 h** |
| Quality & safety | 25 | Kualiti & keselamatan | defect rate `(adverse_disputes + negative_reviews + 0.5) / (completed + seller_cancelled + 10)`; metric `100 × (1 − min(1, rate / 0.25))` — a 25 % defect rate exhausts the pillar |
| Identity (PTU) | 5 | Pengesahan identiti PTU | flat `5` if verified, else `0` |

Two deliberate changes from v2 worth stating: **star averages are gone** — only
1–2★ reviews on *completed* (verified-purchase) orders count, as a negative
signal inside the quality pillar (TikTok's NRR signal), so planted five-star
reviews carry no weight at all; and the priors are now *light* Beta(2,1) — one
clean trade yields 75 % of a pillar, not 100 %, which keeps a single trade from
looking conclusive without punishing a genuinely good thin record. Being staff
does not change any of this: the identity pillar rewards *seller verification by
PTU*, which a staff seller goes through like anyone else.

Buyers are scored by a separate procedure (`recalculate_buyer_trust_score`) with
its **own pillars and weights**, because the risk a seller faces from a buyer
is different in kind:

| Pillar | Max | UI label | Metric |
|---|--:|---|---|
| Order completion | 70 | Penyelesaian pesanan | `(completed + 2) / (completed + buyer_cancelled + 3) × 100`, same Beta(2,1) prior |
| Dispute safety | 25 | Keselamatan pertikaian | adverse = disputes resolved *in the seller's favour*; `(adverse + 0.5) / (trials + 10)`, same defect-rate curve |
| UTHM identity | 5 | Identiti UTHM aktif | flat `5` while the account is active |

A buyer leaves no star rating and does not answer orders, so those pillars
disappear; what is measured instead is whether orders placed are orders completed.

**Rolling 90-day window.** Both procedures count terminal events from the last
90 days (`Selesai` by `completed_at`, own-fault `Dibatalkan` by `cancelled_at`).
When the window holds no terminal events, the computation falls back to the full
record (an eBay-style low-volume rule), so recent behaviour leads but sparse
history still scores. Which window was used is narrated in every component's
details: `90 hari terkini` vs `semua rekod`.

**Confidence is an information label, never a multiplier:**

```
E           = Σ per-counterparty min(terminal_events_with_that_counterparty, 3)
confidence  = min(100, 100 × ln(1 + E) / ln(11))
score       = clamp(raw_score, 0..100)        (E = 0 → stored 0, badge "Baharu")
```

Qualifying events for a **seller** are `Selesai` orders plus orders *the seller*
cancelled: a buyer walking away neither helps nor hurts the seller, and a seller
cancelling counts against the seller. The **buyer** rule is the mirror image
(`Selesai` plus orders the buyer cancelled), so each side is judged only on what it
controlled. The 3-unit cap per counterparty is the anti-collusion lever: one willing
partner cannot carry a profile. The curve is steep where it matters and saturates:
E=1 → 28.9 %, 2 → 45.8 %, 3 → 57.8 %, 5 → 74.7 %, 10 → 100 %. Confidence labels:
`Tiada` 0, `Rendah` <40, `Sederhana` <80, `Tinggi` ≥80. None of these numbers
touches the score — the UI explicitly says the confidence figure is
*"bukan potongan skor"* (not a score deduction).

Zero evidence still stores score **0** (the raw pillar sum is kept separately),
so brand-new accounts never look trusted on legacy surfaces; all three display
surfaces (catalogue cards, product detail, chat header) render the grey
**"Baharu"** badge instead of a misleading 0/100, via the shared
`trust_display_from_row()` helper. Trust bands: `Baharu` (no evidence), `Awal`
(confidence <40), `Membina` (score <50), `Sederhana` (<70), `Dipercayai` (<85),
`Sangat Dipercayai` (≥85).

**Explainability:** each pillar is persisted as its own
`trust_score_components` row (code, label, max points, metric, points, evidence
count, details including the window used), so the UI and the admin can show *why*
a score is what it is, and `TM-TRUST-3.0` is stored on the profile.
`trust_explained_html()` (`includes/trust_score.php`) narrates the pillars, the
window and the confidence-is-information rule in plain Malay, with a
"Cara menaikkannya" (how to improve) section; the copy guard
`scratch/test_trust_explained.php` (15 checks) asserts the v3 wording across all
three evidence states and the live dashboards, and that no v2 formula language
survives anywhere.

## 7. Risk layer — `TM-RISK 1.0` (beyond-proposal enhancement)

A deterministic heuristic overlay, **not** the core deliverable, and it cannot
overrule the Bayesian baseline:

| Signal | Max penalty |
|---|--:|
| Circular trading / collusion loops | 30 |
| Low review credibility | 20 |
| Scam language in chat | 15 |
| Duplicated review text across buyers | 10 |

Total penalty is hard-capped at 50 (`AI_TRUST_MAX_PENALTY`) and dampened toward
zero below 3 units of evidence (`AI_TRUST_MIN_EVIDENCE`) — small-sample safety.
An optional LLM pass is **off unless an API key is set**, so the system deploys
identically on XAMPP and shared hosting with no external service. When
`fraud_risk ≥ AI_TRUST_HOLD_RISK` **and** `ai_hold = 1`, checkout from that seller
is held for admin review; the hold is released by an explicit admin decision that
is stamped with who and when. The layer fails open: if it cannot compute, the
deterministic score still serves the request.

## 8. Disputes and settlement

A buyer opens a dispute on a `Disahkan`/`Selesai` order (severity `Mendesak` /
`Sederhana` / `Rendah`). The admin resolves it as *Memihak Pembeli*, *Memihak
Penjual* or *Neutral*, and a buyer-favourable closure records an explicit,
persisted settlement — refund amount (clamped to the order total), whether goods
must be returned, and the fulfilment decision (`Kekal Selesai` or `Dibatalkan`).
It is **idempotent** via `settlement_status` (a replay is rejected `422`) and
**never auto-restocks**, because the goods may already be delivered. Resolved
disputes feed the dispute-safety component, so the reputation consequence is
automatic rather than manually applied.

## 9. Security and data-safety conventions

Prepared statements throughout, CSRF token on every mutating request (meta tag +
per-form field, rejected `403` without it), object-level ownership checks (a seller
cannot edit another seller's product, or order their own listing), soft-delete on
products, session role binding, `.env`-driven config with safe defaults and env
templates excluded from version control, no secrets in code, and a payment callback
that authenticates by reference and locks before writing.

## 10. Verification evidence

| Layer | Result |
|---|---|
| UAT role suites (`tests/uat/run_all.php`, run 2026-10-13) | **64 assertions, 0 failures** — buyer 19, seller 23, admin 22 |
| Defect log (`docs/uat/DEFECTS.md`) | DEFECT-001 (returns page 500 + orphaned) and DEFECT-002 (refund completed before return verified) both **resolved**, each with a regression guard |
| Automated guard suite (`scratch/demo_preflight.php`) | **11 guards / 267 assertions, all green** (receipt 12, receipt-unavailable 9, catalogue 12, trust-language 14, risk-hold copy 11, risk gate 6, refund gate 13, cash 29, dispute modal 31, staff accounts 67, notification badges 63) — exit 0 = GO |
| Browser walkthroughs | cash-receipt flow 13 steps; dispute-modal flow on both render paths; staff-account flow (register → activate → log in → buyer/seller/profile/admin) 19 steps, plus the student/staff profile-label split 11 assertions; notification badges 3 runs (seller, buyer, quiet buyer, admin card) at narrow *and* desktop widths — real clicks, **zero console errors**, the only non-2xx being the intentional `422` |

Three defects are worth presenting as *method* rather than hiding, because all were
invisible to the tests that existed at the time:

- An endpoint (`confirm_cash_payment`) that was fully implemented and fully tested,
  with **no UI control to reach it** — a seller faced a `422` with nowhere to go.
  Endpoint-level tests cannot see a missing affordance, so the guard now asserts on
  rendered HTML.
- The dispute modal opened from the dashboard quick-view read `Pesanan #undefined`
  and prefilled the refund with `0.00`, because that one caller passed one argument
  where the function took three. Cosmetic wording, but the server clamps refunds to
  `min(order_total, submitted)` — accepting the prefill would have booked a RM0.00
  refund against a real order.
- The staff identifier reached the database correctly but would have rendered as a
  blank in eight display sites, because each one read `matric_no` directly. The same
  class of bug as the modal: two render paths, one patched. `scratch/verify_staff_accounts.php`
  is written to catch it — it registers throwaway accounts over real HTTP, logs in,
  and asserts on rendered pages and admin JSON payloads, and it fails when the
  identifier is missing rather than merely absent.

Each of the last two was verified with a **negative control**: the bug was
re-introduced deliberately, the guard failed exactly the checks that should catch it
(2 of them, then 1), exit code 1, then the fix was restored and the suite went green.
The notification guard got the same treatment twice — widening the seller predicate
to count unpaid online orders failed 5 checks, deleting the seller pill group failed
7, both exit 1, both restored — which is also how the two halves of that guard are
shown to be independent: the SQL predicate checks and the rendered-HTML checks fail
separately. Its count oracle does not reuse the helper's own wording; it recomputes
each figure as a **complement** (`all Menunggu` minus everything the predicate
excludes), so an over- or under-inclusive predicate cannot agree with itself.
Read-only verification is a standing rule: guards craft their own rows and remove
them, assert a page-identity marker before asserting content (so a redirect to the
login page cannot pass a text check), and browser checks never press a submit control.
That rule earned an exception worth recording: one browser run described as
read-only still advanced three of a demo seller's orders ("Sahkan" / "Sah Terima
Tunai"). The damage was dated from `transactions.updated_at`, confirmed to have
touched no review/dispute/payment rows, and reverted by a transactional, idempotent
one-off script that only rolls back rows still in exactly the drifted state; the
next browser brief spelled out the forbidden endpoints, and the agent re-read the
seller's orders at the end to prove nothing had moved.

## 11. Known limits and open items

- Single-file PHP pages with inline JS: fast to build and demo, but no MVC/routing
  layer — the natural next step is extracting the console endpoints into a router.
- Email activation and the password-reset mail use the local mail helper; in
  production they need real SMTP credentials in `.env`.
- The risk heuristics are keyword/pattern-based (`AI_SCAM_PATTERNS`); they are auditable
  but not a trained model, which is why the layer is capped and advisory.
- Staff status rests on the `@uthm.edu.my` mailbox plus a permissive number format.
  That is enough for a campus marketplace and was an accepted scope decision, but it
  is not an employment check — a real deployment would want PTU to verify staff
  accounts the way sellers are verified.
- The account type cannot be changed by the user afterwards, so a staff member who
  registered as a student before v14 has to be corrected in the database; no
  self-service or admin-side switch exists.
- The deck's demo-prep checklist on slide 9 and parts of `docs/uat/*` still carry
  pre-fix wording and need a pass for the current trust vocabulary.
- Two seeded product photos share a backdrop and should be regenerated on different
  backgrounds before the presentation.
- Demo fixtures installed by `scratch/seed_demo_scenes.php` must be rolled back with
  its `--restore` flag after a session.
- `public/assets/css/trustmart-ui.css` is served without a `Cache-Control` header, so
  a stale stylesheet survives normal navigation. Any layout change (the notification
  wrap included) needs a hard refresh — Ctrl+F5 — before it can be seen or shown.

## 12. Running it

```powershell
# stack: start Apache + MySQL from the XAMPP Control Panel
& C:\xampp\php\php.exe Trustmart\scratch\demo_preflight.php    # GO / NO-GO + all guards
& C:\xampp\php\php.exe Trustmart\scratch\verify_cash_ui.php      # cash-receipt UI render
& C:\xampp\php\php.exe Trustmart\scratch\verify_dispute_modal_ui.php
& C:\xampp\php\php.exe Trustmart\scratch\verify_staff_accounts.php   # staff accounts, creates + removes its own rows
& C:\xampp\php\php.exe Trustmart\scratch\verify_notifications.php    # badge counts vs the database, both consoles
& C:\xampp\php\php.exe Trustmart\tests\uat\run_all.php http://localhost:8080
```

App: <http://localhost/Trustmart/> · every demo account uses the password `password123`
(set by `scratch/seed_demo_scenes.php`, `db_reset_demo.php` and `db_reset_passwords.php`).
For the staff path, the demo account is **Pegawai Demo UTHM** ·
`pegawai.demo@uthm.edu.my` · No. Pegawai `PTU-9001` · Pembeli · unit PTU — it was
created through the real registration form, not inserted into the database.
Migration history is the numbered `config/schema_update_v*.sql` set, applied by
`config/migrate.php` (`--dry-run`, `--only=N`; v14 has been re-run and is idempotent).
