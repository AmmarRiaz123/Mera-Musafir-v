# Phase 12 — Polish, Performance & Testing

**Goal (master plan):** production-ready quality — automated tests, database indexes, a response-time budget, error-handling and security audits.

**What shipped:** 181 backend tests (635 assertions) and 15 Cypress E2E tests, plus the fixes they surfaced. Five of those fixes were live bugs, one of which would have taken the whole platform down whenever the WebSocket daemon died.

---

## 1. The test suite

Before this phase `backend/tests/` held nothing but Laravel's two stock `ExampleTest.php` files — and **both CI and the deploy workflow gated on `php artisan test`**, so the pre-deploy safety check passed vacuously. Every push to `main` deployed on a green tick that meant nothing.

| Suite | Tests | Covers |
|---|---:|---|
| `AdminConsoleTest` | 21 | Role gating on all six surfaces, suspend/reinstate, verification, report resolution, destination visibility |
| `TripJoinTest` | 16 | The join gate: visibility, approval, capacity, gender, blocking, removal-then-rejoin |
| `MatchingServiceTest` | 16 | Scoring weights, women-only gating on live data (not the cache), cache invalidation |
| `TripToolsTest` | 13 | Member-only access, chat, itinerary, checklist, and the expense net-settlement maths |
| `SecurityTest` | 13 | Login throttling, headers, injection, mass assignment |
| `PaymentServiceTest` | 11 | Commission, webhook idempotency, subscription term arithmetic |
| `BookingServiceTest` | 11 | 48-hour window, confirm idempotency, seat release, expiry sweep |
| `ErrorHandlingTest` | 11 | Every failure shape is JSON with the right status |
| `BookingPaymentTest` | 11 | Vet-then-pay lifecycle end to end, including refunds |
| `CommunityTest` | 10 | Post/like/comment permissions, feed visibility |
| `AuthTest` | 10 | Register, login, suspension, token revocation |
| `SafetyTest` | 9 | Blocking both ways, reporting, suspended-account disappearance |
| `PaymentGatewayTest` | 8 | Unconfigured gateways are never offered and never settle |
| `AgencyTierTest` | 8 | Basic/Pro/Premium gating — the business model |
| `ResponseTimeAuditTest` | 7 | Query-count ceilings on every list endpoint |
| `BroadcastResilienceTest` | 6 | A dead Reverb must not break writes |

**Cypress** (`frontend/cypress/e2e/`) covers the three flows the master plan names: `auth` (7), `trip-creation` (4), `booking` (4) — the booking spec drives request → agency approval → payment → receipt.

### Why the tests run on MySQL

`phpunit.xml` shipped pointing at sqlite `:memory:`, which never worked — five migrations used MySQL-only raw `ALTER TABLE ... MODIFY COLUMN`, so `migrate` failed outright on any other driver.

Those migrations are now driver-portable (the "needs doctrine/dbal" comments predated Laravel 11; native `change()` handles enums). But the suite still deliberately runs on **MySQL**, because two hot paths are written to MySQL and only MySQL:

- the admin revenue breakdown (`DATE_FORMAT`)
- the Phase 9 feed ranking (`TIMESTAMPDIFF`, `GREATEST`, `LEAST`)

Running on sqlite would silently skip exactly the queries most worth covering. `deploy/test-db.sql` creates `mera_musafir_test`, which is never the dev database — `php artisan test` can't wipe your seeded data.

---

## 2. Bugs the tests found

**`GET /api/v1/user` was a 500.** The route pointed at `AuthController@user`, a method that was never written. Nothing in the frontend called it, so nobody noticed. Implemented.

**Registration 500s on a fresh install.** `AuthService::register()` called `assignRole()`, which throws `RoleDoesNotExist` if the roles seeder never ran. On a deployment where someone skipped `db:seed`, the single most important endpoint would hard-fail. Now `Role::findOrCreate` first.

**A dead Reverb took down every write.** This is the significant one. Every broadcast in the app is `ShouldBroadcastNow` and there is no queue worker, so the push to Reverb happens *inside* the user's request. When the socket server was unreachable, the `BroadcastException` propagated and the action returned **500 — after the database write had already committed**. Booking a package wrote the booking, took the seat, notified the agency, and then told the traveller it had failed.

That affected 16 call sites: bookings, trip joins, chat, DMs, itinerary, expenses, checklist, posts, likes, comments. It contradicted the Phase 9.5 design note, which promised that without a socket "worst case is a dot that appears within 45s instead of instantly".

All broadcasts now go through `App\Support\Realtime`, which logs and continues. Verified against a live server with Reverb genuinely stopped: booking went from **500 → 201**. `BroadcastResilienceTest` locks it in with a deliberately exploding broadcaster — the rest of the suite runs `BROADCAST_CONNECTION=null`, where broadcasts are silently discarded, so nothing else would ever catch this.

**Login throttling locked out legitimate users.** The first cut used the `throttle` middleware, which counts *every* attempt — so five successful sign-ins from one address locked it out. In a market where offices, campuses and cafés share a NAT address, that is a self-inflicted outage. Limiting moved into `LoginRequest`: only failures accumulate, and a success clears the counter.

---

## 3. Performance

### N+1 queries

Four list endpoints resolved per-row data inside their API Resources, so cost scaled with page size:

| Endpoint | Queries before | After | Cause |
|---|---:|---:|---|
| `GET /trips` | 19 | **9** | `TripResource` looked up the viewer's membership per card |
| `GET /packages` | 28 | **6** | `PackageResource` lazy-loaded `trip`; `AgencyResource` ran an EXISTS per card |
| `GET /community/posts` | 17 | **7** | `isLikedBy` per post, plus the author's agency per post |
| `GET /trips/{id}` (21 members) | 27 | **9** | `UserResource.is_admin` called `hasRole()` per member |

All four now eager-load, with a per-row fallback so single-item endpoints keep working unchanged. `ResponseTimeAuditTest` asserts a query ceiling per endpoint — the count is the real tripwire, because it's the number that stops being constant the moment someone drops an eager load.

One subtlety worth recording: `withExists()` must be applied **after** `->select()` in `FeedService`, because `select()` replaces the whole select list and silently drops the subquery.

### Indexes

`2026_07_29_000100_add_performance_indexes` adds indexes on the non-FK columns the app filters and sorts on (Laravel already indexes every foreign key). The one that mattered most: `BookingService::expireUnpaid()` runs hourly *and* on every package view, and matched three unindexed columns — a full scan of every booking ever made. Now a range scan.

Two things learned and written into that migration:

- **Not every index earns its keep.** `trip_members(user_id, status)` and `expense_shares(expense_id, is_settled)` were tried and removed: a trip has tens of members and an expense a handful of shares, so the existing key already narrows to a shorter scan than the index lookup would cost.
- **A composite that leads with a foreign key gets adopted by InnoDB** as the index backing that constraint, and then can't be dropped while the constraint exists (error 1553). `down()` restores the plain index first. Full `up`/`down`/`up` verified on both MySQL and sqlite.

### Response times

Every list endpoint returns well inside the 300ms target at seeded volume (22–113ms locally).

---

## 4. Security

There was **no rate limiting anywhere** — Laravel 11 dropped the default API throttle and it was never added back, leaving every endpoint including login unlimited.

| Limiter | Budget | Keyed on |
|---|---|---|
| `api` (global) | 120/min | user id, else IP |
| login | 5 failures/min | email + IP, cleared on success |
| register | 10/hour | IP |
| `writes` (posts) | 20/min | user id, else IP |
| `uploads` | 10/min | user id, else IP |
| `flags` (reports, message requests) | 30/hour | user id, else IP |

Login is keyed on email **and** address together: email alone lets an attacker lock a known victim out of their own account on purpose; address alone is sidestepped from a handful of hosts.

`SecurityHeaders` middleware sets `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and `Permissions-Policy` on every response, and HSTS only over real TLS (setting it in dev would pin the browser to `https://localhost`). `nosniff` matters most here: uploads are served from `/storage`, and that header is what stops a `.jpg` full of HTML becoming stored XSS.

Verified by test: parameterised queries treat an injection payload as data; a user cannot promote themselves to admin, grant themselves a verified badge, or edit another user's profile by posting extra fields.

---

## 5. Known gaps, deliberately

- **The CI E2E job has not been executed.** `.github/workflows/ci.yml` gains an `e2e` job that boots both servers and runs Cypress. It reads correctly and mirrors what was run locally, but GitHub Actions can't be exercised from here — it needs one push to confirm.
- **`requires_approval` is not persisted for invite-only trips.** The wizard shows the toggle forced on and disabled, but never writes it to the model, so the stored flag is `false`. Behaviour is still correct — `TripController::join` derives approval from `visibility` — so this is a cosmetic disagreement between what the UI showed and what the row says.
- **Checkout renders before it validates.** Opening `/#/checkout` for an unapproved booking shows the payment form; the refusal only lands when Pay is pressed. The API is authoritative and no money can move, but the page could refuse earlier.
- **Revenue and feed ranking remain MySQL-coupled.** Documented rather than refactored: rewriting Phase 9's tuned ranking SQL to be portable is real risk for no production benefit.
- **No frontend unit tests.** Cypress covers the three critical journeys; component-level tests (Vitest) would be the natural next layer.

---

## 6. Running it

```bash
# Backend — needs docker compose up -d for MySQL
docker exec -i mera-musafir-mysql mysql -uroot -proot < deploy/test-db.sql   # once
cd backend && php artisan test

# E2E — needs the API on :8000 and the app on :9000
cd frontend && npm run test:e2e
```
