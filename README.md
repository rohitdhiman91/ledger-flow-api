# ledger-flow-api

A Symfony 7.4 / PHP 8.4 fund-transfer API built on a double-entry ledger, pessimistic row locks, and Redis serving both as the idempotency reservation store and the shared application cache. The goal is correctness under contention and clear DDD boundaries — not raw throughput. Throughput notes are in **Production Readiness** below.

---

## About this build

- **AI tool used:** Claude Code (Anthropic, model `claude-opus-4-7`). The exact prompts that drove each phase are listed in [AI prompts used for this assignment](#ai-prompts-used-for-this-assignment) below.
- **Time spent:** ~10 hours end-to-end (bootstrap → domain model → infra helpers → use case → HTTP + idempotency → auth, tests, docs → Dockerfile + compose stack verified end-to-end → Redis-backed `cache.app` ready).

---

## Stack

- **PHP 8.2+**, `ext-bcmath`, `ext-intl`
- **Symfony 7.4** (FrameworkBundle, Security, Validator, Serializer, Monolog)
- **Doctrine ORM 3** on **MariaDB 10.4+** (BINARY(16) UUIDv7 PKs, `DECIMAL(20,4)` money)
- **Predis** against **Redis 7+** for idempotency reservations
- **PHPUnit 11** via `symfony/phpunit-bridge`

---

## Architectural approach

### Bounded context: `Ledger`

One bounded context, four DDD layers:

```
src/Ledger/
    Domain/           pure business rules, no framework imports
        Account/      Account aggregate, AccountStatus, exceptions
        Transaction/  Transaction aggregate (root) + Entry (child), enums, repository INTERFACE
        ValueObject/  Money (bcmath, scale 4), CurrencyMismatchException
        LedgerDomainException  (abstract base for all ledger errors)
    Application/      use-case orchestration, framework-agnostic
        Service/      TransferService
        Exception/    DuplicateTransactionException
    Infrastructure/   adapters that fulfil Domain ports
        Service/      LockingService (Doctrine), IdempotencyService (Predis)
        Persistence/Doctrine/  DoctrineTransactionRepository
    UI/               Symfony framework entry points
        Http/         TransferController, Dto, EventListener
        Security/     ApiKeyAuthenticator — `X-API-KEY` firewall guard for `^/api`
        Console/      LedgerSmokeTransferCommand — end-to-end CLI smoke test for TransferService
```

Dependency direction is strictly **UI → Application → Domain ← Infrastructure**. The `Domain` layer has zero Symfony or Doctrine imports.

### Double-entry ledger

Each posted transfer writes:

- **1 row** in `ledger_transactions` (the financial event — type, status, idempotency reference, timestamps).
- **2 rows** in `ledger_entries` (a `debit` + a `credit`, each carrying `amount`, `currency`, and a `balance_after` snapshot of the affected account).
- Account `balance` columns updated in the same DB transaction.

The ledger is **append-only**. Reversals are modeled as new `type=reversal` transactions referencing the original — original rows are never mutated.

`Money` is a `final readonly` value object wrapping a `string` amount (kept as a string because PHP floats can't represent decimal cents exactly) and an ISO 4217 currency. All arithmetic goes through **bcmath at scale 4**, matching the DB's `DECIMAL(20, 4)`.

### Pessimistic locking strategy

`Infrastructure\Service\LockingService::withLockedAccounts(...)` is the single chokepoint for two-account row locks:

1. Wraps the closure in `EntityManager::wrapInTransaction(...)` — auto-flush on success, rollback on any throw.
2. Stringifies and **`sort()`s both account ids** before issuing `find(..., LockMode::PESSIMISTIC_WRITE)` on each. Deterministic acquisition order kills the classic AB/BA deadlock window when two concurrent transfers move funds in opposite directions between the same pair of accounts.
3. Hands the locked accounts back to the caller **in original argument order** — sorting is invisible to the use case.

This was a deliberate v1 choice over optimistic (`#[Version]`) locking: financial money-movement is high-stakes and modest-throughput, and a strict serial queue at the row level is easier to reason about than retry loops on version-mismatch errors.

### Idempotency: defense in depth

Two layers behind every `POST /api/transfers`:

1. **Redis** — `IdempotencyService::acquire($key)` issues `SET idempotency:transfer:{key} 1 EX 86400 NX` before any DB work. Collision → `DuplicateTransactionException` → **409**.
2. **MariaDB** — the idempotency key is then written as `ledger_transactions.reference`, which has a `UNIQUE` constraint. Even if Redis is wiped, a duplicate cannot be persisted.

The Redis reservation is **not released on downstream failure** — a retry with the same key intentionally returns the same duplicate verdict. To re-issue a logically-different operation the caller must use a fresh key.

### Caching layer

Redis backs two **distinct** concerns in this stack, isolated by key prefix on the same instance:

| Concern | Key prefix | Lifetime | Backed by |
|---|---|---|---|
| **Idempotency reservations** | `idempotency:transfer:*` | 24 h TTL | `Predis\ClientInterface` injected into `IdempotencyService` |
| **Application cache** (`cache.app`) | Symfony's auto-prefixed namespace | per-key | `Symfony\Component\Cache\Adapter\RedisAdapter` wired in `framework.yaml` via `cache.app: cache.adapter.redis` |

The boundary is deliberate:

- **`cache.app` → Redis**: any data that benefits from being shared across PHP worker processes — Doctrine result cache, any application-level cache writes — lives in Redis. Under load with N workers, all N reuse one cached entry instead of each rebuilding their own. This is the part that scales horizontally with the worker pool.
- **`cache.system` → filesystem (unchanged)**: the compiled DI container, route table, parsed annotations — things that never change at runtime and don't need to be shared. Serving them from local disk avoids a network round-trip on every request boot.

What we deliberately **don't** cache: account balances. The whole point of the pessimistic-lock + double-entry design is that every transfer reads the freshest row before computing the new balance. Caching mutable money would be a correctness landmine.

The test environment overrides `cache.app` to `cache.adapter.array` (in-process, ephemeral) so the suite has no Redis dependency.

### Errors → HTTP

A single `GlobalExceptionListener` (scoped to `^/api/`) converts every thrown exception to the shape `{"code", "message", "violations"?}`:

| Throw | Status | Code |
|---|---|---|
| `DuplicateTransactionException` | 409 | `duplicate_transaction` |
| `InsufficientFundsException` | 400 | `insufficient_funds` |
| `CurrencyMismatchException` | 400 | `currency_mismatch` |
| `AccountNotFoundException` | 404 | `account_not_found` |
| `ValidationFailedException` (incl. via `#[MapRequestPayload]`) | 422 | `validation_failed` + `violations[]` |
| `HttpExceptionInterface` (missing header, 405, …) | passthrough | `http_error` |
| anything else | 500 | `internal_error` (message sanitized) |

Authentication failures are returned directly by `ApiKeyAuthenticator` so the firewall never falls through to Symfony's default HTML error page.

---

## Setup

```bash
composer install

# MariaDB (XAMPP) — dev DB
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction

# Local config — DATABASE_URL + API_KEY
cp -n .env.test .env.local 2>/dev/null || true   # or write your own .env.local
```

Required env vars (defaults in `.env`):

| Var | Purpose |
|---|---|
| `DATABASE_URL` | MariaDB DSN (`serverVersion` must match the running server) |
| `REDIS_URL` | e.g. `tcp://127.0.0.1:6379` |
| `API_KEY` | Static value the `X-API-KEY` header must match |
| `APP_SECRET` | Symfony secret |

### With Docker

The repo ships a `Dockerfile` and a `compose.yaml` that orchestrate the app + MariaDB 10.11 + Redis 7 end-to-end. From a clean checkout:

```bash
docker compose up -d --build

# One-time DB schema: the mariadb image auto-creates the `app` database;
# we just need to run the Doctrine migrations. Use --env=prod because the
# container is built for production and ships without dev-only bundles.
docker compose exec app php bin/console --env=prod doctrine:migrations:migrate --no-interaction
```

The app is now reachable at `http://127.0.0.1:8000` (host-port mapping is in `compose.override.yaml`, which Compose loads automatically for dev). Override `API_KEY`, `APP_SECRET`, and `MARIADB_ROOT_PASSWORD` via host env vars before deploying anywhere shared.

Notable details:
- **Multi-stage build.** Stage 1 (`composer:2`) installs prod-only deps with a cacheable layer; stage 2 (`php:8.4-cli-bookworm`) installs `bcmath`, `intl`, `pdo_mysql`, `opcache`, `zip`, then copies vendor + source and runs `composer dump-autoload --classmap-authoritative`.
- **Production opcache tuning.** `validate_timestamps=0` — cache invalidates only on image rebuild.
- **Container runs as `www-data`,** not root.
- **`depends_on: condition: service_healthy`** ensures the app only starts once MariaDB and Redis have passed their healthchecks — no race on first `up`.
- **Host port 3306 / 6379 are NOT exposed** by default to avoid colliding with a local XAMPP install. Add a `ports:` block in `compose.override.yaml` if you need direct access.
- **PHP 8.4 base** — latest stable runtime.
- **Doctrine-managed aggregates are not `final`.** Doctrine ORM 3 subclasses every entity for its proxy objects; this is the framework's documented requirement. Value objects (`Money`, exceptions), DTOs, services, controllers, the authenticator — everything not owned by Doctrine — remain `final` per project convention.
- **`APP_ENV: prod` is hardcoded** in `compose.yaml` so Compose's template substitution cannot inherit the project's Symfony `.env` (which sets `APP_ENV=dev` for the host build).

#### Verified end-to-end

> Verified end-to-end via `docker compose up` on Docker Desktop 29.5.2 / Compose v5.1.4 — three-container stack (PHP 8.4 / MariaDB 10.11 / Redis 7), migrations applied, smoke command + 7-case HTTP matrix (auth, idempotency, validation, overdraft, replay) all return the expected status codes and JSON shapes.

Boot, migrations, and the seven-case HTTP matrix were exercised against a live `docker compose up` stack (Docker Desktop 29.5.2, Compose v5.1.4):

| Check | Expected | Result |
|---|---|---|
| `docker compose build` | image builds | ✅ |
| `docker compose up -d --wait` | all three services healthy | ✅ |
| `doctrine:migrations:migrate --env=prod` | schema applied | ✅ (1 migration, 4 SQL statements) |
| `app:ledger:smoke-transfer --env=prod` (in container) | happy path + insufficient-funds rollback | ✅ |
| `POST /api/transfers` no `X-API-KEY` | **401** `unauthorized` | ✅ |
| `POST /api/transfers` wrong `X-API-KEY` | **401** `unauthorized` | ✅ |
| `POST /api/transfers` no `Idempotency-Key` | **400** `http_error` | ✅ |
| `POST /api/transfers` happy path | **201** with `transactionId` + `reference` + `postedAt` | ✅ |
| `POST /api/transfers` replay (same `Idempotency-Key`) | **409** `duplicate_transaction` (Redis NX) | ✅ |
| `POST /api/transfers` overdraft | **400** `insufficient_funds`, zero DB rows persisted | ✅ |
| `POST /api/transfers` invalid UUID | **422** `validation_failed` with `violations[]` | ✅ |
| `docker compose down` | clean teardown | ✅ |

## Running the API

```bash
# In two terminals:
redis-server --port 6379 --save "" --appendonly no    # ephemeral Redis
php -S 127.0.0.1:8000 -t public                        # built-in dev server
```

### Endpoint

`POST /api/transfers`

Headers:
- `X-API-KEY: <your key>` (required)
- `Idempotency-Key: <1–64 chars of [A-Za-z0-9_\-:.]>` (required)
- `Content-Type: application/json`

Body:

```json
{
  "fromAccountId": "019ea1fa-240c-7b72-9c0d-43e0b95bfd2d",
  "toAccountId":   "019ea1fa-240d-72ff-90a6-66952cc7f686",
  "amount":        "250.75",
  "currency":      "USD"
}
```

cURL:

```bash
curl -i -X POST http://127.0.0.1:8000/api/transfers \
  -H "X-API-KEY: dev-local-api-key-do-not-share" \
  -H "Idempotency-Key: key-demo-001" \
  -H "Content-Type: application/json" \
  -d '{
    "fromAccountId": "019ea1fa-240c-7b72-9c0d-43e0b95bfd2d",
    "toAccountId":   "019ea1fa-240d-72ff-90a6-66952cc7f686",
    "amount":        "250.75",
    "currency":      "USD"
  }'
```

201 response:

```json
{
  "transactionId": "019ea1fa-285f-71ce-bc58-67d178a180e6",
  "reference":     "key-…1228",
  "type":          "transfer",
  "status":        "posted",
  "postedAt":      "2026-06-07T14:06:26+02:00"
}
```

Replaying the same `Idempotency-Key` returns `409 duplicate_transaction`. An over-balance transfer returns `400 insufficient_funds` and **no** ledger rows are persisted (DB transaction rolls back).

There is also a console smoke command:

```bash
bin/console app:ledger:smoke-transfer
```

It wipes the dev DB, seeds two accounts, executes a happy-path transfer and an insufficient-funds attempt, and asserts the resulting balances and row counts.

---

## Tests

`tests/Ledger/Application/Service/TransferServiceTest.php` is a `KernelTestCase` suite hitting the real test DB (`ledger_flow_test`, derived from `doctrine.yaml` `when@test.dbname_suffix`).

```bash
# One-time test-DB setup:
php bin/console --env=test doctrine:database:create --if-not-exists
php bin/console --env=test doctrine:migrations:migrate --no-interaction

# Run the suite:
bin/phpunit
```

Three cases, 18 assertions:

- **`testSuccessfulTransfer`** — alice 500 / bob 100 → transfer 250.75 → asserts new balances (`249.2500`, `350.7500`), `TransactionType::Transfer`, `TransactionStatus::Posted`, two `Entry` rows with correct direction/amount/currency/`balance_after`.
- **`testInsufficientFundsThrowsException`** — attempts to overdraft, asserts `InsufficientFundsException` is thrown **and** balances are untouched **and** zero rows landed in `ledger_transactions` / `ledger_entries` (proves the Doctrine transaction rolls back cleanly).
- **`testConcurrentTransfersAreAtomic`** — 100 sequential rapid transfers of 5.00 USD, then asserts: final balances exactly `500.0000` / `500.0000`, exactly 100 transactions, exactly 200 entries, `SUM(debits) === SUM(credits)`, and no account went negative. This isn't true parallel concurrency (PHP is single-threaded per request) but it exercises the locking + atomicity invariants across many serialized transactions and verifies the bcmath math holds without drift.

Tests run against the real `TransferService` resolved from the test container — no mocks for the service-under-test, only its dependencies are wired via the standard container.

---

## Authentication

Single static API key, checked at the firewall before the controller runs.

- `^/api` firewall is `stateless: true`, uses `ApiKeyAuthenticator` as both the custom authenticator and the entry point.
- `ApiKeyAuthenticator::authenticate()` compares the `X-API-KEY` header against `%env(API_KEY)%` with `hash_equals` (constant-time, no timing leak).
- Missing header → entry-point returns `401 {"code":"unauthorized","message":"X-API-KEY header is required."}`.
- Wrong header → `onAuthenticationFailure` returns `401 {"code":"unauthorized","message":"Invalid API key."}`.
- Access control: `^/api` requires `ROLE_API`, which the authenticator attaches via a minimal in-memory `api` user.

To rotate, change `API_KEY` in environment and restart. In production this should be replaced with per-client keys (DB-backed user provider) or a proper OAuth2 / JWT layer.

---

## AI prompts used for this assignment

In order, the prompts driving each phase:

1. **Bootstrap & house style.** "Initialize CLAUDE.md for the repo." Followed by *"Follow strict PSR-12, full type-hinting, SOLID, DDD layering, secure-by-default; production-ready from the first line."* and *"Whenever a maker/CLI command exists for an artefact (entity, migration, controller…), install the package and use the command; install required packages up-front."*
2. **Phase 1 — Domain model.** *"Build a high-load, secure fund-transfer system using DDD. Propose Doctrine Entities for `Account` and a double-entry `Transaction`/`Entry` ledger. Use bcmath precision. Structures only, no logic."* Then a follow-up confirming: `holder_name` only for v1, single-currency, hard-zero overdraft, pessimistic locking (no `#[Version]`), immutable ledger with separate reversal rows.
3. **Phase 2 — Infrastructure helpers.** *"Build `LockingService` (sort the two account ids → `lockForUpdate` → run inside a Doctrine transaction) and `Money` VO (immutable, `add`/`subtract`/`isGreaterThanOrEqual`, bcmath scale 4, throw on currency mismatch)."*
4. **Phase 3 — Use case.** *"Implement `TransferService`: accepts two account ids + `Money`, uses `LockingService`, checks `isGreaterThanOrEqual`, computes new balances via `Money::subtract`/`add`, creates a `Transaction` (type `TRANSFER`) with debit + credit entries, persists new balances, throws `InsufficientFundsException` on overdraft."*
5. **Phase 4 — HTTP layer + idempotency.** *"Create `TransferController` with a `TransferRequest` DTO via `#[MapRequestPayload]`. Add `IdempotencyService` using Redis `SET NX` on the `Idempotency-Key` header. Add a `GlobalExceptionListener` returning clean JSON (400 insufficient funds, 409 duplicate). `TransferService::transfer()` now takes `string $idempotencyKey`."*
6. **Phase 5 — Hardening for senior bar.** *"Generate a `KernelTestCase` suite with `testSuccessfulTransfer`, `testInsufficientFundsThrowsException`, `testConcurrentTransfersAreAtomic`. Add `symfony/security-bundle` with an `ApiKeyAuthenticator` on `X-API-KEY` protecting `/api/transfers`. Write a README covering architecture, AI prompts, test instructions, and a Production Readiness section."*

---

## Production Readiness

What this codebase does well today: correctness, clear DDD boundaries, defense-in-depth idempotency, deterministic locking, sanitized error responses, constant-time API-key comparison, and a real test suite exercising the atomicity invariants.

What needs to change before serving real money traffic at scale:

### Move ledger processing onto a message queue

The current path is **synchronous**: the HTTP request opens a DB transaction, acquires two row locks, writes three rows, commits, and only then returns `201`. For a single endpoint at low volume this is fine. As soon as you target real throughput, the synchronous path becomes the bottleneck — every concurrent client transfer holds locks on shared rows for the full round-trip latency of the request, and the connection pool fills up under burst load.

The standard fix is **Symfony Messenger with the Redis transport** (the same Redis we already use for idempotency):

1. The HTTP controller's job shrinks to: authenticate, validate, reserve the idempotency key, **dispatch a `PostTransfer` message**, and return `202 Accepted` with the idempotency key + a polling URL.
2. A pool of worker processes (`bin/console messenger:consume`) pulls messages off the Redis stream and runs the existing `TransferService::transfer(...)` flow against the DB.
3. The status endpoint (`GET /api/transfers/{idempotencyKey}`) returns the persisted `Transaction` once the worker finishes, or a `pending`/`failed` state in the interim. The DB unique-on-`reference` constraint and the Redis reservation together make the worker side safely retryable.
4. Failures route through Messenger's retry strategy and dead-letter transport — distinguishing "transient DB deadlock" (retry) from "insufficient funds" (do not retry, surface to status endpoint).

The architectural benefits:

- **HTTP latency decouples from DB contention.** Web tier returns in milliseconds regardless of how busy the ledger writers are.
- **Backpressure becomes explicit.** When the queue depth grows, you scale workers horizontally; the web tier stays responsive.
- **Lock hold time shrinks to just the worker's transaction.** No application-layer waiting on network round-trips while holding `FOR UPDATE` locks.
- **Retries are first-class.** Transient deadlocks (very real with concurrent transfers on the same account) get retried by the framework, not by hand.

The work to get there is well-scoped: install `symfony/messenger` + the Redis transport, add `PostTransferMessage` + handler in `Application/`, refactor `TransferController` to dispatch instead of execute, add a status endpoint, and write a worker-side integration test. The `TransferService` and the domain layer don't change.

### Other production gaps worth tracking

- **AuthN** — replace static `API_KEY` with per-client credentials (DB-backed provider) and rate-limit by client.
- **Account guards** — reject transfers to/from frozen or closed accounts, and self-transfers, with dedicated domain exceptions.
- **Persisted idempotent responses** — cache the 201 body keyed by idempotency key so a retrying client gets the original `transactionId` back, not just a 409.
- **Observability** — structured logging is in place; add metrics (Prometheus) for queue depth, transfer latency p50/p99, and DB lock-wait time. Trace each transfer end-to-end with OpenTelemetry.
- **DB capacity** — for very high write rates, shard `ledger_entries` by `account_id` hash and move the running `balance` to a derived projection updated by the worker.
