# Enterprise readiness audit — Phase 1 baseline and remediation plan (Dot.Ehail)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run on Dot.Ehail on 2026-12-01. Structure copied from
InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design runs; findings measured afresh.

Audited: `main` at `370bb4f` (default branch confirmed with `gh repo view`; `main` is the trunk, R-46 landed on it as #33).
Live site: `https://ehail.infodot.co.za`. Deploys are manual only (`deploy.yml`, `workflow_dispatch` with `confirm=deploy`),
so merging does not deploy.

Method:
- Three read-only code audits in parallel: (1) security, isolation, money, safety and privacy; (2) functional correctness,
  performance, code and CI/operations, including a full inventory of scheduled work; (3) email, notifications, UX/UI,
  accessibility and privacy-facing content.
- The full PHPUnit suite, Pint, `composer audit`, `npm audit`, the JS suite and the Vite build, run locally.
- Live checks from a normal client outside GitHub's runners (status codes, headers, TLS, the SSO sign-in path, DNS).
- Every High finding was re-read in the code by the coordinator. Two (X-01, M-01) were also reproduced with throwaway local tests
  that are not in the repo.

Nothing in production was changed and no real data was touched. Ehail's production cron is **paused by the owner** (InfoDot
cron runner, `disable`); this audit records what that stops and does not re-enable it. This repository is public, so
reproduction steps for security findings are kept in the owner's private audit folder (`~/Dot/ehail-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 780 PHP files in `app/` across 20 domain contexts and 16 Ehail service providers; 455 routes (144 operator routes) | file counts, `route:list` |
| Framework | Laravel 13 (`laravel/framework ^13.8`), Livewire 3, PHP 8.4 in CI | `composer.json` |
| Tests | **1,835 tests: 1,827 pass, 8 skipped, 312,917 assertions**, 6.6 min (PHP 8.5, SQLite). CI also runs them on PostgreSQL 16, an upgrade rehearsal on a populated pre-R-46 database, and a production-mode signed-in smoke test | `phpunit`, `ci.yml` |
| JS | 125 pass; Vite build OK | `npm run test:js`, `npm run build` |
| Static analysis | PHPStan level 5 is configured but **not run in CI**. Locally it exits silently on PHP 8.5 with no result: **not measured** | `phpstan.neon.dist`, `ci.yml` |
| Style | `pint --test` **fails on 32 files**; not run in CI | `pint` |
| Dependencies | `composer audit`: **6 advisories in 4 packages** (symfony/mailer ×2 incl. STARTTLS bypass, symfony/routing ×2, symfony/http-kernel, laravel/framework low). `npm audit`: 2 moderate (postcss-selector-parser, dev only). CI runs `npm ci --no-audit` and no composer audit | audits |
| Live health | `/up` 200. **`/up/realtime` 503 `{"status":"degraded","mode":"polling"}`** — the per-minute dispatch tick has not run, consistent with the paused cron. R-46 left it at "ok" | `curl` |
| Live sign-in | `/login`, `/register`, `/forgot-password` → `/sso/login` → InfoDot `/oauth/authorize` with PKCE S256, state and nonce. `/ride`, `/drive` → `/login`. `/api/user` 401 | `curl` |
| Live headers | Enforced nonce CSP (`/fares` uses a weaker `script-src 'unsafe-inline'`), HSTS 180 days, nosniff, `X-Frame-Options: SAMEORIGIN`, Referrer-Policy, Permissions-Policy. Session cookie `secure; httponly; samesite=lax` | `curl -I` |
| Live TLS | TLS 1.0/1.1 refused; Let's Encrypt certificate valid to 2027-02-20 | `openssl` |
| Live exposure | `.env`, `.git/config`, `storage/logs/laravel.log` → 403; `phpinfo.php` 404; `POST /up` 405. **No `security.txt`** (404 on both paths) | `curl` |
| Legal pages | `/privacy-policy`, `/terms-of-service` 200 (policy last updated 2026-08-06, before R-46); `/contact`, which both link to, is 404 | `curl` |
| Mail DNS (infodot.co.za) | SPF `~all`; DMARC `p=none` with no reporting address | `dig` |
| Accessibility | R-46 recorded an axe sweep of 746 page states with 0 violations; token contrast recomputed here and all text pairs pass AA in both themes. **No accessibility check runs in CI** | `docs/R46_A11Y.md`, `tokens.css` |
| Bookability | Nobody can book in production until the owner supplies a routing key, Paystack keys and a payment method, a published tariff, an operator, and approves driver documents (R46_REPORT §16). The app says so honestly | `docs/R46_REPORT.md` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **6.5** | No Critical and no cross-user record access found. Strong base: Paystack webhooks verified (HMAC-SHA512, constant time, size cap, de-duplicated, re-confirmed with Paystack), charges exactly once, signed single-use quotes, strict SSO client, layered operator authorisation, careful location and trip-share privacy, encrypted identifiers, enforced CSP. Lost on: drivers can claim rides without the eligibility re-check (X-01, High); safety escalation and money work stopped by the paused cron and queue (X-02, M-02, High in today's state); the privacy policy predates R-46 (D-01, High); fee evasion via an outdated status list (M-01); single-operator large money actions (M-03); retention purges not running (D-02); no self-service account closure for SSO users (D-04); unpatched mailer/routing advisories (S-01). |
| Functional correctness and regression stability | 15% | **6.5** | 1,827 green tests on two engines plus upgrade rehearsal and smoke. The ride lifecycle is well built: one writer for status, database uniqueness and compare-and-swap close double-accept, cancel-vs-accept and double-completion races even on SQLite (probe confirmed). Lost on: with cron paused, completed rides are never settled and scheduled rides never dispatch, and nothing on the request path covers them (F-01); online drivers with expired documents stay dispatchable (F-02); polls can 500 on a SQLite lock (F-03); drivers are never told their application decision (E-02); nothing has completed end to end in production. |
| UX/UI quality and usability | 15% | **6.5** (partially verified) | Route Line surfaces are consistent; "unavailable" states are honest (booking readiness checklist, route pricing unavailable, offline and no-JS banners). Lost on: the profile page is a dead end for SSO users yet advertised (U-01, High); old-design `/rides*` and `/drivers/{id}` pages are still live and every ride/payment notification links to them (U-02); three overlapping "team" models (U-03); dead `/contact` link (U-05). Code and public pages only; no signed-in render in this pass. |
| Accessibility | 10% | **7.0** (partially verified) | Skip links, focus rings, modal offer and SOS, throttled live announcements, reduced motion including maps, contrast passes. Lost on: no a11y check in CI (A-01); the guest fare calculator cannot set a destination by keyboard (A-02, fails 2.1.1); old pages outside the tokens (A-03); no real screen reader or device test (A-04). |
| Email and notification reliability | 10% | **5.0** | The design is good (outbox with leased claims and backoff, duplicate-proof keys, honest channel status, locked safety preferences, double opt-in contacts). Production state is poor: the queue worker runs from cron, so with cron paused all non-urgent deliveries, Dot.Notify mail and the health alert are stalled (E-01); no driver-decision or suspension notices (E-02, E-03); SOS contact mail is synchronous with no SMTP timeout (E-04); eight mail paths bypass the pipeline and can 500 after a write (E-05). Production mail itself not verified in this pass. |
| Performance and scalability | 10% | **5.5** | Hot queries indexed, sweeps bounded, per-request cost measured locally (feeds 1–2 ms, tick 5 ms at 500 drivers in-memory). Lost on: production is one SQLite file carrying data, sessions, cache, limiters and queue under 2–3 s polling (P-02); WAL/busy_timeout/IMMEDIATE are not defaults (P-01); no response time measured on the host (P-03). |
| Code quality and architecture | 10% | **6.5** | Clean domain contexts with explicit seams, idempotent handlers, documented recovery sweeps, very good docs. Lost on: provider-order-dependent bindings and a duplicated interface name (Q-01); duplicated expiry logic (Q-02); large classes (Q-03); PHPStan not in CI and not measurable locally, Pint failing 32 files (Q-04). |
| Infrastructure and operational reliability | 10% | **5.0** | The deploy pipeline is above average (typed confirm, CI gate, integrity-checked SQLite backup and rollback copy, maintenance mode, preflight, HTTP smoke, flock'd crontab). Lost on: every background process stopped and nothing alerts — the only alert runs on the paused cron, `/up` stays green (O-01, High); deploy resets to `origin/main`, not the tested SHA (O-02); no Pint/PHPStan/audit/a11y gates or Dependabot (O-03); backups only at deploy time in-repo (O-04); logs unrotated by default (O-05); no SECURITY.md/security.txt (O-06). |
| **Weighted total** | 100% | **6.2 / 10** | 0.2×6.5 + 0.15×6.5 + 0.15×6.5 + 0.1×7.0 + 0.1×5.0 + 0.1×5.5 + 0.1×6.5 + 0.1×5.0 = 6.15 |

**Gate:** no Critical finding is open, so the score stands. Per the brief, a high score cannot compensate for a broken core
workflow: while cron and the queue stay paused, **completed card rides are never settled and SOS incidents never escalate**.
That must be resolved (by the owner resuming cron, or by the EA-2 request-path fallbacks) before any booking is opened.

Accepted owner decisions (recorded, not scored as defects):
- Ehail cron is fully paused through the InfoDot cron runner. Resuming it is the owner's call; section 6 lists exactly what it stops.
- Branch-protection rules, DNS, host `.env`, Paystack and routing keys are owner items.

## 3. Findings register

Severity per the brief. "Owner" means the item needs the owner's access, credentials, DNS or a decision. "Latent" means the
issue goes live with the first booking.

### Security, safety and money
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| X-01 | **High** | A driver who is already online can claim board rides and accept offers without the document/vehicle eligibility check being re-run; that check only runs when going online. With cron paused, expired documents never take a driver offline. Reproduced locally | `RidePolicy.php:57-93`, `Dispatcher.php:220-228, 491-520`, `EhailSafetyServiceProvider.php:135-157` |
| X-02 | **High** (current state) | Unacknowledged SOS incidents never escalate to the on-call lead or safety manager and unanswered check-ins never time out: both run only from `ehail:safety-sweep` on cron (or when an operator opens the incident queue). The first alert to operators and contacts still goes out | `SafetySweep.php:16-24`, `IncidentService.php:152-182`, `OpsIncidentController.php:28` |
| M-02 | **High** (current state) | `queue:work` runs only from cron. With it paused, completed card rides are not settled (no charge, no driver earning), cancellation fees are not charged, Paystack webhooks are stored but never applied, and `money:sweep` retries do not run | `deploy.yml:651-652`, `MoneyRideListener.php:23-57`, `PaystackWebhookInbox.php:51-56` |
| M-01 | Medium | A passenger can change the payment choice after a cancellation or no-show and so avoid the cancellation fee: the guard uses a pre-R-46 status list. Reproduced locally | `PaymentMethods.php:199`, `RideSettlement.php:87-122` |
| M-03 | Medium | One operator alone can complete a stuck ride at any fare (no bound vs the quote, charged to the saved card), refund, waive, mark payouts paid and post ledger adjustments; all audited, none needs a second approver | `OperatorRideController::complete`, `OpsMoneyController.php` |
| S-01 | Medium | 6 composer advisories, incl. two symfony/mailer STARTTLS-bypass issues on the mail path that carries SOS alerts and receipts | `composer audit` |
| S-02 | Low | An operator with no role assigned gets full admin (decision D-1001, fail-open) | `OpsAccess.php` |
| S-03 | Low | Older state-changing routes have no rate limit (accept, advance/PIN, cancel, pay, rate, toggle-online, document and vehicle writes, desk actions) | `routes/web.php:91-124` |
| S-04 | Low | CSV formula guard misses leading TAB/CR; some cells are user-supplied | `DriverMoneyController.php:152`, `InsightsController.php:80`, `Statements.php` |
| S-05 | Low | `/auth/ecosystem` accepts any same-site request when Origin and Referer are both absent | `EcosystemAuthController.php:54-62` |
| S-06 | Low | Ledger and audit-log immutability is enforced at model level only (no trigger or hash chain) | `LedgerEntry.php:26`, `AuditLog.php:25` |
| X-03 | Low | Trip PIN is 4 digits with a resetting 10-minute lockout (~720 guesses per ride per day; every miss audited) | `TripPin.php:54-75` |
| M-04 | Low | Promotions are limited per account; auto-provisioned accounts allow repeat use by one person | `PromotionRedeemer.php:42-45` |

### Data protection and privacy (POPIA)
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | **High** | The live Privacy Policy (2026-08-06) predates R-46. It omits Paystack, trusted contacts and SOS/trip-share disclosures, SA ID and PrDP documents (special personal information, s26/s27), driver location while online, incident snapshots, employer visibility of business trips, processors and cross-border transfers (OSM tiles/Nominatim, push services, SMS, Dot.Notify, Dot.Analytics) and retention periods (POPIA s18) | `resources/markdown/policy.md`; `docs/R46_PRIVACY.md` already lists it all |
| D-02 | Medium | Retention periods exist in code (trip points 90 d, latest location 7 d, incidents 5 y, audit 6 y) but the purges run only from the paused cron, so data is kept past them (s14) | `EhailGeoServiceProvider.php:88`, `EhailSecurityServiceProvider.php:35`, `config/ehail_security.php` |
| D-03 | Medium | No named Information Officer, PAIA manual or ECTA s43 details; the responsible party name needs the owner's confirmation | `policy.md:3,7`, `terms.md:3` (**Owner**) |
| D-04 | Medium | SSO users cannot close their own account or enable 2FA here: both need a local password they never had (s24) | `ProvisionUserFromInfoDot.php:85`, `R46_PRIVACY.md` §6 |
| D-05 | Medium | The Terms describe a white-label operator model; they say nothing on cancellation/no-show fees, the card-verification charge, refunds, cash, business credit, driver commission or payouts | `terms.md:19,36` |
| D-06 | Low | Cookie Policy names the wrong session cookie and omits the 400-day `eh_device` cookie and storage keys | `/cookies`, `KnownDevices.php:20` |
| D-07 | Low | Landing FAQ says nothing loads from other sites; map tiles come from tile.openstreetmap.org | live `/` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | High (latent) | With cron paused: scheduled rides are never reminded, dispatched or expired; stuck trips are never flagged; settlement, retries, safety timeouts and escalation stop; nothing on the request path covers them, and booking a scheduled ride does not check scheduler health | `DispatchTick.php:25`, `Dispatcher.php:101`, `PassengerRideController.php:72` |
| F-02 | Medium | Dispatch candidate filtering does not re-check document expiry for online drivers (same root as X-01) | `Dispatcher.php:491-520` |
| F-03 | Medium | Poll endpoints call `tick()` outside the `attempt()` wrapper, so a SQLite lock from a global tick returns 500 instead of 409 + Retry-After | `PassengerRideController.php:64-79`, `DriverSyncController.php:93-97` |
| F-04 | Low | A webhook claimed as "processing" is stranded if its worker dies; `money:sweep` re-runs only received/failed rows | `ProcessPaystackWebhook.php:29-31` |
| F-05 | Low | `claimFromBoard` lets a driver with a lapsed-but-unexpired offer claim without the expiry check `accept` applies | `Dispatcher.php:220-228` vs `333-336` |
| F-06 | Low | Quote consumption is a plain save; `ride_fares.fare_quote_id` is not unique (defence in depth only) | `QuoteBinder.php:33,73` |
| F-07 | Low | Preflight and docs misstate what stops without the scheduler and say 18 tasks (there are 20) | `EhailPreflight.php:707`, `deployment.md:106` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | **High** | Account pages advertise "Profile and password: password, two-step sign-in, signed-in devices" and link to the Jetstream profile, where every control needs a local password SSO users never had | `passenger/account.blade.php:55`, `driver/account.blade.php:64` |
| U-02 | Medium | Old-design `/rides*` and `/drivers/{id}` pages (131 hard-coded colours, theme ignored) are still live and linked from the driver console, the dashboard, the no-JS booking fallback and every ride/payment notification | `RideNoticeNotification.php:84`, `RidePaymentNotification.php:40`, `driver/console.blade.php:123` |
| U-03 | Medium | Three overlapping team models (Jetstream teams, business accounts, InfoDot company entitlement); a Jetstream team invite grants nothing and claims an email was sent when mail only logs | `config/jetstream.php:66`, `team-member-manager.blade.php` |
| U-04 | Medium | Name and email are editable locally under SSO; an email change drifts from InfoDot, clears verification (business invites rely on it) and sends no notice | `UpdateUserProfileInformation.php:20-41` |
| U-05 | Medium | Privacy and Terms link to `/contact`, which is 404 | `policy.md:70`, `terms.md:52` |
| U-06 | Low | `/up` loads CDN CSS/fonts blocked by the CSP (unstyled); `/up/realtime` returns 503 by design in polling mode, so it cannot back an uptime monitor | live |
| U-07 | Low | No `security.txt` | live |
| U-08 | Low | `/fares` sends `script-src 'unsafe-inline'` instead of the nonce policy | `PassengerContentPolicy.php` |
| A-01 | Medium | No accessibility check in CI; the 0-violation sweep is a one-off dev result | `ci.yml`, `scripts/dev/a11y/` |
| A-02 | Medium | Guest fare calculator: destination can only be set by clicking the map (WCAG 2.1.1) | `fares.blade.php:33-45`, `js/geo/map.js:121` |
| A-03 | Low | Old-design pages sit outside the token system with no automated contrast guard | `rides/*.blade.php` |
| A-04 | Low | No real screen-reader, physical phone, Safari/Firefox or zoom test (matters for live ride status and the 15 s offer) | `R46_A11Y.md` §6 |
| A-05 | Low | `lang="en-ZA"` on the landing page, `lang="en"` elsewhere | live |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | The paused cron also stops `queue:work`: non-urgent fan-out and its fallback `ehail:comms-deliver`, Dot.Notify mail, document-expiry notices, statements and reminders, payout drafting and the `ehail:health --alert` mail are all stalled. Urgent safety fan-out, synchronous mail and in-app rows still work | `FanOut.php:185-190`, `deploy.yml:651-652`, `EhailCommsServiceProvider.php:64` |
| E-02 | **High** | A driver is never told their application was approved or rejected: no in-app row or mail; only a queued Dot.Notify event that needs `NOTIFY_INGEST_*` | `Fleet/DriverApplications.php:70`, `EhailNotifyEvents.php:48-60` |
| E-03 | Medium | Suspension, lifting a suspension and appeal decisions notify nobody | `SuspensionService.php:40,91,127` |
| E-04 | Medium | SOS contact mails are sent synchronously in the SOS request with `mail.smtp.timeout` null; a hung SMTP delays the confirmation and can starve later contacts and SMS (the ops alert goes first) | `IncidentNotifier.php:57-87`, `config/mail.php:48` |
| E-05 | Medium | Eight mail paths bypass the comms pipeline (business approvals ×2, statements, overdue reminders, member invites, Jetstream invites, security notices, SSO claim code): synchronous, no try/catch, no delivery record; an SMTP error 500s after the write | `Approvals.php:54,98`, `Statements.php:175`, `KnownDevices.php:52` and others |
| E-06 | Medium | Only two security notices exist (new device, payout account); none for email change, card added/removed, 2FA change, account closure or data export | `SecurityNoticeNotification` usages |
| E-07 | Low | Email and Dot.Notify have no staleness cut-off: when cron resumes, "driver assigned" mails go out days late | `DeliveryWorker.php:121-126` |
| E-08 | Low | A failed receipt email is neither retried nor recorded | `ReceiptIssuer.php:28-58` |
| E-09 | Low | Plain-text safety and SSO mails HTML-escape `&` and `'` | `resources/views/safety/mail/*` |
| E-10 | Low | Bell count never refreshes on long-lived live pages; `HealthAlertMail` has no text part | `bell.blade.php:2`, `HealthAlertMail.php:26` |
| E-11 | Medium | Production mail is not verified in this pass (host `MAIL_*` not visible); DMARC `p=none` | **Owner**: confirm host mail, one controlled send, DMARC |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | SQLite is not tuned by default: no WAL, no busy_timeout, DEFERRED transactions unless the host `.env` overrides; preflight only warns | `config/database.php:43-46`, `EhailPreflight.php:391` |
| P-02 | Medium | Sessions, cache (rate limiters, tick lock, unique-job locks) and queue share the one SQLite file under 2–3 s polling | `.env.example:35,42,43` |
| P-03 | Medium | No response time has been measured on the host; R46_PERF's figures are laptop-measured and labelled so | `R46_PERF.md` |
| P-04 | Low | Without cron, dispatch drains only through polls (5 rides per 2 s globally) | `config/ehail_dispatch.php:111` |
| P-05 | Low | Some fleet and ops lists are unbounded | `FleetOverviewController.php:40`, `FleetDriverController.php:33` |
| P-06 | Low | Ops live feed ~110 KB per 10 s at 500 drivers (documented) | `R46_PERF.md:215` |

### Code quality
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Medium | Binding outcome depends on service-provider order (`DriverLocator`, two interfaces both named `DriverEligibility`), guarded only by a "must stay last" comment |
| Q-02 | Low | Ride-expiry rule implemented twice (cron and tick) |
| Q-03 | Low | Large classes: EhailPreflight 1,081 lines, Dispatcher 547, VerificationService 494, RidePayments 443 |
| Q-04 | Medium | PHPStan (level 5) and Pint are configured but not in CI; Pint fails 32 files; PHPStan result not measurable locally |
| Q-05 | Low | Legacy decimal `final_fare` beside `final_fare_minor`, with float-to-minor rounding at the edges |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | **High** | Nothing detects that cron and the queue have stopped: the only alert (`ehail:health --alert`) runs on cron, and `/up` is a static boot check that stays green | partly (**Owner**: outside uptime monitor) |
| O-02 | Medium | Deploy runs CI on the dispatched commit but the host does `git reset --hard origin/main`; a merge in between ships untested code | |
| O-03 | Medium | CI lacks Pint, PHPStan, composer audit, npm audit and an a11y check; no Dependabot | |
| O-04 | Medium | The only in-repo SQLite backup is the deploy-time copy; nightly InfoDot `backups.yml` coverage and an off-host copy must be confirmed; no restore drill recorded | **Owner**: off-host copy, restore drill |
| O-05 | Low | Logging defaults to one unrotated `laravel.log` | |
| O-06 | Low | No `SECURITY.md` or `security.txt` | |
| O-07 | Low | `.env.example` defaults `APP_ENV=local`, `LOG_LEVEL=debug` (deploy forces production and debug off) | |

## 4. Verified sound (positive evidence)

- **Payments.** Paystack webhook: HMAC-SHA512 over the raw body, constant-time compare, 256 KB cap, stored once per event key,
  card data stripped, every state change re-confirmed with Paystack. Reference, amount and currency checked against our own row;
  each charge once under a ride lock with an idempotency key; a late duplicate success is held for refund and raises a finance issue.
  Refunds capped at what remains refundable; ledger journals must balance. Money in minor units throughout.
- **Quotes.** Stored server-side, HMAC-signed, owned by the passenger, single use under a row lock, expiring, route-matched within 75 m.
- **SSO.** PKCE S256, single-use state, nonce, RS256 only, issuer/audience/azp/expiry/iat/max-age checks, single-use back-channel logout
  tokens; claim codes stored as HMAC, attempts counted before compare, throttled; local login/register/reset refused while SSO is on;
  post-login redirects restricted to safe local paths. Verified live.
- **Isolation.** Ride visibility plus permission checks; a `Gate::before` narrowing operator shortcuts (a finance-only operator got 403 on
  driver ID documents); all 144 operator routes behind operator middleware; 30+ controllers spot-checked bind records to their owner.
- **Location privacy.** Passenger sees the driver only while tracking; driver sees a masked rider phone only while assigned; operator
  looks are audited; GPS collected only while online or on a trip.
- **Trip sharing.** 256-bit token stored hashed; ends on revoke, after 6 h, 30 min after the trip, or when the sharer leaves; approximate
  position and first names only; no cookie, no-store, noindex (checked live by the deploy smoke).
- **Encryption at rest** for ID and licence numbers (with lookup hash), card auth codes, bank details, phones, trusted contacts, push keys,
  trip PIN. Documents on a private disk, type-checked, re-encoded, location metadata stripped.
- **Concurrency.** One writer for ride status; nullable-unique guards make two drivers per ride, two active rides per person and two
  in-flight offers per ride impossible at database level; accept is a compare-and-swap; a SQLite probe confirmed no lost update.
- **Comms design.** Outbox with leased claims and backoff, duplicate-proof keys, honest channel status, safety preferences locked,
  double opt-in trusted contacts with opt-out, branded HTML + text template.
- **Deploy pipeline.** Typed confirmation, CI gate (SQLite + PostgreSQL + upgrade rehearsal + JS + production-mode smoke), integrity-checked
  online SQLite backup and rollback copy before maintenance mode, debug forced off, preflight, HTTP smoke, exposure checks, flock'd crontab.
- **Honesty.** No routing key means no price; preflight lists every missing owner step; R46_PERF labels estimates as estimates.

## 5. Remediation plan (one PR per phase, merged on green CI, deployed only on the owner's instruction after a verified backup)

Order follows the brief's Phase 11 priorities. Each phase adds regression tests and re-runs the full suite on SQLite and PostgreSQL.
Before every deploy: InfoDot `backups.yml` mode=run then mode=verify (key confirmed with mode=inventory first), one Dot deploy at a time.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Safety and money integrity** | Re-run driver eligibility on claim, offer accept and candidate selection, taking the driver offline with a reason; freeze payment choice on every terminal status; bound operator completion fare to the quote with a reason and a second approver above a threshold (also for large refunds and ledger adjustments); fail-closed operator roles; rate limits on the older write routes; CSV guard for TAB/CR; strict `/auth/ecosystem` origin; longer trip-PIN lockout; symfony/laravel advisory updates | X-01, F-02, M-01, M-03, S-01..S-05, X-03, M-04 |
| **EA-2 Cron independence and watchdog** (does not re-enable cron) | Escalate unacknowledged SOS and time out check-ins from the request path (incident, ride and ops polls, throttled); run ride settlement and cancellation fees after the response with the existing unique lock when no worker is alive; refuse scheduled bookings with an honest message while the scheduler is stale; a `/up/ready` check covering scheduler heartbeat, queue age and stuck webhooks, safe for an outside monitor; tick inside `attempt()`; reclaim stranded webhooks; offer-expiry check in `claimFromBoard`; unique quote consumption; correct preflight/docs | X-02, M-02, F-01, F-03..F-07, O-01, U-06 |
| **EA-3 Communication** | Driver application decision, suspension and appeal notices; SOS contact mail after the response with an SMTP timeout; route the eight direct mail paths through the comms pipeline with delivery records; security notices for email change, card, 2FA, closure and export; staleness cut-off; receipt retry and record; text-part escaping; bell refresh; `mail-config` copy of InfoDot's mail settings (as on Files/Design) and one controlled test send with the owner's OK | E-01..E-11 |
| **EA-4 Privacy and legal (POPIA)** | Rewrite Privacy Policy, Terms and Cookie Policy from `R46_PRIVACY.md` and the code (wording needs the owner's approval before deploy); SSO-safe account closure and 2FA (re-authenticate via InfoDot); lock name and email under SSO; FAQ correction; retention purges also triggered when overdue on request (throttled) so they do not depend solely on cron | D-01..D-07, D-02, U-04 |
| **EA-5 UX and accessibility** (through the installed design skills; Impeccable before done) | Retire the old-design `/rides*` and `/drivers/{id}` pages to Route Line equivalents and repoint every notification link; SSO-honest profile page; collapse or hide the Jetstream team UI; `/contact` page; `/up` styling; `security.txt`; nonce CSP on `/fares`; keyboard address search on the guest calculator; consistent `lang`; axe + keyboard check as a CI job | U-01..U-08, A-01..A-05 |
| **EA-6 Performance** | WAL, busy_timeout and IMMEDIATE as defaults with a preflight failure when off; sessions, cache and limiters off the main database; bounds on fleet and ops lists; a measured, low-rate host response-time sample (owner's OK, off-peak) | P-01..P-06 |
| **EA-7 Quality, CI and operations** | Deploy pinned to the tested SHA; Pint, PHPStan (on PHP 8.4), composer audit and npm audit as CI gates; Dependabot; `SECURITY.md`; daily log rotation and production-safe `.env.example`; provider-order binding test and the duplicate interface renamed; one expiry rule | O-02..O-07, Q-01..Q-05 |
| **EA-8 Independent re-score** | Three fresh reviewers re-score on the merged head without seeing this report's conclusions; fix what they find; check that no fix added a new problem (for example a lock held across a SQLite write); `docs/programme/EA_FINAL_REPORT.md` | all |

## 6. What the paused cron stops (owner decision, not re-enabled by this audit)

Twenty scheduler tasks plus the queue worker (`queue:work` every 2 minutes, also a cron line) are stopped. Nobody can book yet, so
the money and dispatch effects wait for the first booking; the retention and alerting effects are live now.

| Job | Schedule | Effect while paused | Covered on request? |
| --- | --- | --- | --- |
| `ehail:dispatch-tick` | every min | Scheduled rides never reminded, dispatched or expired; idempotency keys not purged; `/up/realtime` 503 | On-demand dispatch partly (polls tick, 5 rides per 2 s); scheduled rides no |
| `ehail:expire-rides` | every min | Stuck in-progress trips never flagged | Searching-ride expiry yes when ticked; stuck trips no |
| `ehail:safety-sweep` | every min | Check-ins never time out; unacknowledged SOS never escalates | First SOS alert yes; escalation only when ops open the queue |
| `money:sweep` | every min | No pending-charge verification, retries, webhook reprocessing, refund submission or payout sync | Paystack return URL only |
| `ehail:settlement-sweep` | every 5 min | Unsettled completed rides not re-queued | No |
| `business:sweep` | every min | Held spend not released, rider phones not purged | Approval expiry yes (lazily) |
| `ehail:comms-deliver` | every min | Non-urgent notifications and all retries stop | Urgent safety fan-out yes |
| `ehail:verification-expiry` | daily 05:00 | No expiry warnings; expired documents stay approved; online drivers stay dispatchable | Only when a driver next goes online |
| `ehail:geo-purge` / `ehail:privacy-purge` | daily 02:40 / 03:10 | Location trails and personal data kept past retention | No |
| `ehail:health --alert` | every 5 min | **No alert of any kind, including that cron stopped** | No |
| `ehail:comms-prune`, `pricing:prune-quotes` | daily / hourly | Tables grow | Quote expiry enforced on use |
| `money:reconcile`, `money:draft-payouts`, `money:evaluate-incentives` | daily / daily / hourly | No reconciliation, payout batches or incentives | Payouts catch up later |
| `business:statements`, `ehail:support-sla`, `ehail:cancellation-patterns`, `ehail:publish-metrics` | daily / 5 min / hourly / daily | No statements, SLA flags, abuse scan or analytics snapshot | No |
| `queue:work` | every 2 min | Settlement, cancellation fees, Paystack webhooks, Dot.Notify mail, queued notifications | No |

**Recommendation to the owner:** before opening bookings, resume at least `queue:work`, `ehail:safety-sweep`, `money:sweep`,
`ehail:settlement-sweep` and `ehail:health --alert` (or accept EA-2's request-path fallbacks as the interim cover).

## 7. Owner items (not done by this audit)

1. Decide on Ehail cron (section 6); not re-enabled here.
2. Booking prerequisites from R46_REPORT §16: routing key (Google or ORS), Paystack live keys and webhook URL, a published tariff,
   `php artisan ehail:operator`, approval of existing drivers' documents.
3. Confirm host `MAIL_*` (or approve copying InfoDot's settings), a controlled test send, and DMARC beyond `p=none` (DNS).
4. Responsible-party legal name, Information Officer, PAIA manual and ECTA details; approve the rewritten Privacy Policy and Terms (EA-4).
5. An outside uptime monitor on the new readiness check (EA-2).
6. Confirm nightly `backups.yml` covers Ehail with an off-host copy; run a restore drill.
7. Host `.env`: SQLite WAL/busy_timeout/IMMEDIATE (or move to PostgreSQL), `APP_ENV=production`, VAPID keys and SMS provider if wanted.
8. Branch protection on `main`.
