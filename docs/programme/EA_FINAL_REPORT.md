# Enterprise readiness audit — final report (Dot.Ehail)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md`. Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, main `370bb4f`,
**6.2/10**). Owner instruction 2026-12-01: "merge #45, start EA-1 and continue until everything is done".

**Status at the end of this run (2026-12-01):** EA-0 to EA-8 merged (#45 to #52, #69, plus #70, a deploy workflow fix).
**Deployed** on the owner's go-ahead: `f3b48ef`, deploy run 46720919586, 2026-12-01 19:04 UTC (section 6).

## 1. Executive summary

- The independent re-score at `b10c2e4` (EA-7 merged) was **7.3/10**, up from **6.2**. It was done by three fresh reviewers who
  did not see this programme's documents or commits.
- They found three Highs. All three are fixed in EA-8 with tests:
  - **S-H1:** a closed account came back at the next InfoDot sign-in.
  - **C-01:** SOS alerts to trusted contacts were never retried.
  - **H-1:** nothing alerted when the cron stopped.
- They also found one important Medium, now fixed: **M-3**, any deploy silently undid the owner's cron pause.
- **9.5 is not claimed.** Section 4 lists what stands between this platform and it.
- The owner's cron pause stays in place.
  - The EA-2 request-driven fallback keeps safety and money work moving while there is web traffic.
  - `/up/ready` reports the pause honestly, as 503.
  - EA-8 makes sure a deploy keeps the pause.

## 2. What was done, phase by phase

| Phase | PR | Main changes |
|---|---|---|
| EA-0 | #45 | Baseline audit 6.2/10, 0 Critical, 7 High, plan |
| EA-1 | #46 | Driver eligibility re-checked at every assignment path (X-01). Payment choice frozen on terminal statuses (M-01). Operator fare cap (M-03). Escalating PIN lockout. Rate limits. CSV guard. Strict ecosystem origin. Laravel 13.44 / Symfony 8.2 (composer audit clean) |
| EA-2 | #47 | Request-driven fallback for cron-dependent safety and money work. `/up/ready`. Queue-worker heartbeat. Booking ahead refused while the cron is stale. Tick and lock safety. Stranded webhooks reclaimed. Quote compare-and-swap |
| EA-3 | #48 | Driver decision, suspension and appeal notices. SMS before email in SOS, with an SMTP timeout. Eight direct mail paths queued. New security notices. Stale trip email skipped. Plain-text mails not escaped |
| EA-4 | #49 | Privacy Policy, Cookie Policy and Terms rewritten from the code. Account and sign-in page (sign out other devices, close account) for InfoDot users. Name and email locked to InfoDot and synced at sign-in. Found and fixed: a closed account was re-inserted by logout |
| EA-5 | #50 | Notice links open each role's Route Line page. `/contact`, `security.txt`, `SECURITY.md`. Nonce CSP on passenger pages. Keyboard route on the fare calculator. `en-ZA` on every page. **Accessibility CI job** (axe over every page at 390/1440 px in both themes, plus a keyboard walk), which immediately found and fixed a label-in-name defect |
| EA-6 | #51 | SQLite WAL + IMMEDIATE + `synchronous=normal` by default, cache off the database. **Measured:** DEFERRED failed 47–76% of concurrent writes; IMMEDIATE + WAL committed 1,200/1,200 (`scripts/ops/sqlite-contention.sh`) |
| EA-7 | #52 | Deploy pinned to the tested SHA. **Quality CI job** (Pint, PHPStan, composer and npm audits) in the deploy gate. PHPStan's first ever run: 621 errors baselined, so new ones fail. Pint on the whole tree. Dependabot. Daily logs at warning. Provider-binding test |
| EA-8 | this PR | Re-score fixes: S-H1, C-01, H-1, M-3, M-1, C-05, C-06 and policy/terms wording (section 3) |

## 3. Independent re-score (three fresh reviewers, main `b10c2e4`)

| Area | Weight | Baseline | Re-score | Basis (reviewers' words, condensed) |
|---|---:|---:|---:|---|
| Security and data protection | 20% | 6.5 | **8.0** | Strict OIDC, re-verifying idempotent webhook, server-bound fares with caps, eligibility at every assignment path, router-wide stranger refusal test, nonce CSP. Held back by S-H1 (closure did not stick), traffic-dependent escalation and single-person money actions |
| Functional correctness | 15% | 6.5 | **8.0** | "Close to exemplary" lifecycle and money design, 1,872 tests on two engines. Held back by traffic dependence while the cron is paused |
| UX/UI (partially verified) | 15% | 6.5 | **7.0** | Honest copy and states, on-brand error pages. The old Jetstream pages are still reachable; no signed-in render |
| Accessibility | 10% | 7.0 | **7.5** | A real axe and keyboard gate in CI. Journey states not in CI; ops zone editor pointer-only |
| Email and notifications | 10% | 5.0 | **6.5** | Delivery ledger, retries, stale skips, notices for driver decisions. C-01 (no SOS contact retry), C-03/H-1 (no alert when the cron stops) |
| Performance and scalability | 10% | 5.5 | **6.5** | Good defaults and indexes. Single-writer SQLite and no host load test |
| Code quality | 10% | 6.5 | **7.0** | Clear domains, Pint clean. PHPStan only level 5, with a 621-error baseline |
| Infrastructure and operations | 10% | 5.0 | **7.0** | Excellent gates and pinned deploy. No alert when the cron stops (H-1), manual rollback, a deploy re-enabled the paused cron (M-3) |
| **Weighted** | | **6.2** | **7.3** | |

The fixes in EA-8 have not been re-scored. They address every High the reviewers raised. They do not change the Mediums listed
in section 4, which are what keep any area below 9.

### Fixed in EA-8 (each with a regression test or a stated check)

| ID | Sev | Fix |
|---|---|---|
| S-H1 | High | Closure severs `infodot_user_uuid`. Sign-in lookups (OIDC provisioner and the legacy hand-off) never return a closed account, and `afterSignIn` never writes to one. Test: close, then the uuid and email lookups return nothing and the name stays "Closed account" |
| C-01 | High | Failed SOS email or SMS to trusted contacts is retried by `ehail:safety-sweep` (also run by the request-driven fallback), every 2 minutes for 30 minutes, on the same row. Test with a real SMTP failure |
| H-1 / C-03 | High | `ehail:health --alert` joins the request-driven tasks (hourly; it mails ops only when health worsens) |
| M-3 | Medium | The deploy writes into `ehail.cron.disabled` when the owner has paused the app through the Cron Runner, so the pause survives a release (with a warning saying so) |
| M-1 | Medium | Request-driven work is capped at 50 s (`EHAIL_REQUEST_DRIVEN_MAX_SECONDS`) inside a web process |
| C-05 | Low | Operator safety alerts link to the incident |
| C-06 | Low | The new-device and payout-account notices go through `SecurityNotices::send` (never fail the action, never skip the audit row) |
| P-01, P-03, S-L1 | Medium/Low | The policy now says the SOS alert gives a precise location, gives Paystack's processing locations, and says the latest driver point is deleted within 7 days |
| P-04 | Low | The Terms state that SOS does not dispatch emergency services |

## 4. Outstanding risks (why this is not 9.5)

| Area | Risk | Owner of the fix |
|---|---|---|
| Ops/safety | With the cron paused, escalation, retries and purges run only when the site has traffic. Quiet nights stall them | **Owner:** resume Ehail's cron (at least the queue line and `schedule:run`) before bookings open |
| Ops | Nothing outside the app watches `/up/ready` | **Owner:** point an uptime monitor at `https://ehail.infodot.co.za/up/ready` |
| Security | No second approver for refunds, incentives, transfers or payout batches. An operator with no role is a full admin (decision D-1001) | **Owner decision:** dual control and fail-closed roles (code change of about a phase) |
| Performance | Single-writer SQLite carries rides, positions, queue and sessions. No load test on the host | **Owner:** move to PostgreSQL before real traffic; a host load test after that |
| Code | PHPStan level 5 with 621 baselined errors (193 untyped model properties) | Engineering: work the baseline down, then raise the level |
| UX | The pre-R-46 `/rides*` and `/drivers/{id}` pages are still reachable (the driver board link uses them) | Engineering: retire them once a Route Line open board exists |
| Accessibility | Live journey states (booking, offer, SOS dialog) are not in the CI sweep. The ops zone editor is pointer-only (WCAG 2.1.1/2.5.7). The shared dot-ui account button fails 2.5.3 (owned upstream in dot-ui, drift-guarded here, set aside in the sweep with that reason) | Engineering; dot-ui upstream |
| Privacy | Ride addresses and coordinates have no end date. Information Officer, PAIA manual and legal entity name not confirmed; Terms' operating-model wording | **Owner** and legal |
| Email | Production mail not verified (host `MAIL_*` unknown); DMARC `p=none` | **Owner**: confirm mail settings, one controlled send, DMARC |

## 5. Tests and gates at the end of the run

- PHPUnit: 1,875 tests (1,867 pass, 8 skipped) locally, on SQLite. CI also runs PostgreSQL 16 and an upgrade rehearsal.
- JS: 125 pass. Build and manifest check.
- CI gates, all called by the deploy:
  - PHP suites on SQLite and PostgreSQL;
  - upgrade rehearsal;
  - JS;
  - production-like signed-in smoke test;
  - **Accessibility** (new);
  - **Quality**: Pint, PHPStan with baseline, composer audit, npm audit (new).
- `composer audit`: clean. `npm audit` (production): clean.

## 6. Deployment (done 2026-12-01)

- **Backup first:** InfoDot `backups.yml` run 46718861841 and verify 46718975576, archive `ehail-20261201-184748` (integrity ok,
  94 tables, 662 rows). The deploy also took its own rollback tar and an integrity-checked SQLite restore point.
- **The first dispatch was refused by GitHub:** "Exceeded max expression length 21000". The deploy step had grown past the limit
  with `${{ }}` values in it, and CI never parses deploy.yml. #70 moved those values into the step's env and added
  `WorkflowLimitsTest`. Nothing ran.
- **Deploy run 46720919586:** success, after the full CI gate, including Accessibility and Quality. The host went from
  `370bb4f` to `f3b48ef`. No migrations pending; preflight passed.
- **Cron pause kept:** `ehail.cron.disabled` was rewritten and no crontab lines were installed. This is the EA-8 fix, proved on its
  first deploy.
- **Live, checked from outside:**
  - `/`, `/fares`, `/contact`, `/.well-known/security.txt` and the legal pages (dated 1 December 2026) answer 200;
  - `/login` goes to `/sso/login`;
  - `/up/realtime` answers `ok` (the fallback runs the dispatch tick on traffic);
  - `/up/ready` answers 503 with `cron` and `queue_worker` failing, the honest state;
  - `.env`, the SQLite file and logs answer 403;
  - `/fares` sends a nonce `script-src`.
- **Preflight warnings that are owner items:**
  - **`MAIL_MAILER=log`: no email reaches anyone.** That includes SOS alerts to trusted contacts, which are recorded as not delivered.
  - No safety escalation contacts are set.
  - No routing key and no Paystack key, so nobody can book.
  - The operator's legal details are not set.
  - Service areas are flagged approximate.

## 7. Owner items

1. **Mail:** production runs `MAIL_MAILER=log`, so no email is delivered, including SOS alerts to trusted contacts. Set real
   SMTP (or copy InfoDot's settings, as on Files and Design), do one controlled send, and set
   `EHAIL_SAFETY_ONCALL_EMAILS`/`_USER_IDS` and the safety manager contacts.
2. Decide on Ehail's cron. EA-2 and EA-8 make the pause safe and visible, but not equivalent to a running cron.
3. Point an uptime monitor at `/up/ready`.
4. Host `.env`:
   - `CACHE_STORE=file`, or remove the line;
   - leave the SQLite DB settings unset, or set them to WAL/IMMEDIATE;
   - `LOG_LEVEL=warning`;
   - `APP_ENV=production`.
5. DMARC beyond `p=none` (DNS).
6. Legal:
   - confirm the responsible party's name ("BluePin Inc" today);
   - name the Information Officer;
   - publish a PAIA manual;
   - add the ECTA s43 details;
   - review the Terms' operating model.
7. Money controls: decide on dual approval for refunds, incentives and payouts, and on fail-closed operator roles.
8. Booking prerequisites (R46_REPORT §16):
   - a routing key;
   - Paystack keys and the webhook URL;
   - a published tariff;
   - `php artisan ehail:operator`;
   - driver document approvals.
9. PostgreSQL before real traffic, then a host load test.
10. Upstream dot-ui: the account button's label must contain its visible initials (WCAG 2.5.3).
