# Testing the bundle

This bundle ships a real test suite plus the usual static-analysis and
code-style tooling. All commands are exposed as Composer scripts, mirroring the
other jonasarts bundles.

## Requirements

- PHP 8.3+
- Composer
- For the **integration** suite only: the `redis` PHP extension (phpredis) and a
  reachable redis server (a ready-to-use `compose.yaml` is provided, see below),
  and for the Doctrine part `pdo_mysql` / `pdo_pgsql` plus a throwaway MariaDB or
  PostgreSQL database. Each part skips automatically when its backend is not
  available.

## Install the dev dependencies

From the bundle root:

```bash
composer install
```

This pulls in PHPUnit, PHPStan, Rector and PHP-CS-Fixer (see `require-dev`).

## Composer scripts

| Command | What it runs |
|---------|--------------|
| `composer test` | PHPUnit – **unit** suite (default suite) |
| `composer test-integration` | PHPUnit – **integration** suite (live redis / database) |
| `composer phpstan` | Static analysis (`phpstan.dist.neon`) |
| `composer cs-check` | PHP-CS-Fixer dry-run (report only) |
| `composer cs` | PHP-CS-Fixer – apply fixes |
| `composer rector-check` | Rector dry-run (report only) |
| `composer rector` | Rector – apply changes |
| `composer fix` | Rector, then PHP-CS-Fixer – apply all cleanups |
| `composer check` | All local gates, report only (validate, normalize, cs, rector, phpstan, both suites, audit) |
| `composer hooks` | Activate the repository's git hooks (`.githooks/`) |

CI only *reports* (dry-runs); it never pushes fixes back. Cleanups are applied
and reviewed locally:

```bash
composer fix      # Rector + PHP-CS-Fixer
git diff          # review the cleanups
composer check    # full local check before committing / tagging
```

`composer-require-checker check --config-file=composer-require-checker.json` and
`composer-unused` are global tools and are run separately (CI runs them too).

### Pre-commit hook

`.githooks/pre-commit` runs `cs-check`, `rector-check` and `phpstan` when a
commit touches PHP files, `composer.json` or `phpstan.dist.neon`, and aborts the
commit if anything needs cleaning. It never changes files itself: run
`composer fix`, review with `git diff`, stage and commit again. Activate it once
per clone with `composer hooks` (`git config core.hooksPath .githooks`). The
checks run against the working tree, not only the staged content.

## Test suites

The suites are defined in `phpunit.dist.xml`, which reports every PHP error
level (`error_reporting=-1`) and fails on warnings, deprecations and risky
tests.

### unit — `tests/Unit/`

Pure unit tests; no external service is required. The registry engines are
exercised with mocked clients, so the suite is DB- and Redis-independent:

- `AbstractRegistryTest` — shared key/value behaviour across engines.
- `DoctrineRegistryEngineTest` / `RedisRegistryEngineTest` — the two engine
  implementations against mocked backends.
- `RedisRegistryEngineScriptTest` — how the Redis engine calls its Lua scripts
  (recorded `rawCommand()`, reply mapping, unexpected replies) and the
  step-by-step path of `RedisCluster` and clients without `rawCommand()`.
- `ResolvingRegistryTest` — `registryResolve()` / `registryResolveMany()`, their
  `*Default()` variants with the caller's default, the write clean-up by
  stored form, `registryNames()` (only the user's own names of exactly this
  key, user 0 without fallback, byte order, each name once) and
  `systemNames()` (only system names, no user values) on the Redis
  registry (in-memory client)
  and on an engine with only `RegistryEngineInterface` (the step-by-step path);
  the scenarios live in `tests/Support/ResolvingRegistryTestCase.php`, the
  Doctrine sweep is in the integration suite.
- `ValueCodecTest` — the stored form (`ValueCodec::encode()` / `decode()`),
  incl. `json_objects`. `RedisRegistryEngineTest` also
  sweeps delimiters (single/multi-character, prefixes containing them), names
  and keys containing the delimiter, and unparsable entries through the
  listings, delete and write (against the in-memory fake client), and that
  `registryNames()` / `systemNames()` read one hash with `HKEYS` (or `HGETALL`
  without `hKeys()`), never `KEYS`.
- `EntityTest` / `EditableValueTest` — entity and value-object behaviour;
  `EditableValueTest` sweeps date/time timestamps across time zones and checks
  that the edit form's string reads back as the same timestamp.
- `RegistryExtensionTest` — the DI layer (`configure()` + `loadExtension()`):
  default and overridden configuration, engine selection and the
  `RegistryInterface`, `ResolvingRegistryInterface` and
  `ListingRegistryInterface` bindings.
- `FinalityConventionTest` — every concrete class in `src/` is final, marked
  `@final` or a listed exception (Doctrine entities, the bundle class).
- `ExceptionContractTest` — sweeps `src/`: every `throw new` throws one of the
  bundle's own exceptions (base interface `RegistryException`), and each of
  them is final and extends the SPL exception of the same name.

Run only the unit suite:

```bash
composer test
# or
vendor/bin/phpunit --testsuite unit
```

### integration — `tests/Integration/`: kernel tests (no external service)

`BundleWiringTest` and `CrudUiTest` boot `tests/Support/TestKernel.php`
(FrameworkBundle, DoctrineBundle on in-memory SQLite; for the UI also Twig and
Security). The kernel is configured per test scenario (engine, UI on/off,
`globals.delimiter`, form CSRF on/off, a form type extension that turns the
`csrf_protection` default off) and
keeps its cache in a temp dir unique per checkout, PHP version, dependency set
and scenario.

- `BundleWiringTest` — the bundle in a compiled container: Doctrine is the
  default engine, the entities are picked up by DoctrineBundle's auto-mapping,
  an application service gets `RegistryInterface` through autowiring, write /
  read / delete work through it (incl. `PHP_INT_MAX` user ids), the defaults
  file is the last fallback, `ResolvingRegistryInterface` and
  `ListingRegistryInterface` autowire the same registry service and resolve
  and list through it (both engines), the Redis engine
  uses the configured client
  service (an in-memory fake) and needs no Doctrine, and the CRUD controllers
  are off by default; swept over delimiters (`:`, `|`, `::`) and both engines,
  a name containing the configured delimiter is rejected with the facade's
  `Exception\RuntimeException` (exact class and message, an SPL
  `RuntimeException`) and nothing is written, any
  other name (incl. `:` with another delimiter) and a key containing the
  delimiter round-trip through write, read, listing and delete.
- `CrudUiTest` — `registry.ui.enabled: true` with the documented route import:
  anonymous requests get 401, users without the configured role 403; the admin
  creates, edits and deletes registry and system keys through the forms; delete
  requires POST (405 otherwise) and a valid CSRF token (403 otherwise); new and
  edit require the form's CSRF token (422 otherwise), also when an application
  form type extension turns the `csrf_protection` default off for every form,
  and refuse to build when the application disabled form CSRF or a caller
  passes `csrf_protection: false` (`Exception\LogicException`, both form types);
  malformed and unknown key references are 404 on GET and on POST (with a valid
  CSRF token) and write nothing; a tampered edit POST writes only the key named
  in the URL; empty or negative user ids, names containing the configured
  delimiter (swept over `:`, `|`, `::` and both engines; `:` is an ordinary
  name character with another delimiter), and values that do not match their
  type (swept per type, incl. `1e999` for floats and the edit form's pre-filled
  values) are form errors (422) that write nothing. Entries whose name contains
  the delimiter (stored directly in the fake redis or with DBAL, as before 8.2)
  are listed without an edit link, edit is 404 on GET and POST, and delete
  works. Opening the edit form and saving it unchanged reads back the identical
  value, swept per type (dates and times with a time of day on fixed days,
  written as `DateTime` objects; `PHP_INT_MIN` / `PHP_INT_MAX`; large, small
  and negative floats; booleans; strings with whitespace; arrays) for registry
  and system keys with both engines.

### integration — `tests/Integration/`: Doctrine on in-memory SQLite (no external service)

These boot an EntityManager (`tests/Support/TestEntityManagerFactory.php`),
whose lowest dependencies raise vendor deprecations on PHP 8.4+, so they belong
to the integration suite:

- `DoctrineRegistryEngineSqlTest` — the Doctrine engine on in-memory SQLite:
  writes and deletes through DBAL (upsert, stored forms, `registryWriteRaw()`
  outcomes against user 0 and the defaults-file fallback, an open transaction),
  no flush of other pending EntityManager changes, the detach of a stale
  managed entity, `registryReadRaw()` in one query (counted with the DBAL
  logging middleware, chunks of 500), 64-bit user ids, and the generic
  UPDATE/INSERT path of other platforms (DB2 SQL against SQLite).
- `ResolvingDoctrineRegistryTest` — the scenarios of `ResolvingRegistryTest`
  on the Doctrine registry and on the Doctrine engine behind only
  `RegistryEngineInterface`, plus `registryResolveMany()`, `registryNames()`
  and `systemNames()` in one query each.

### integration — `tests/Integration/`: live services (`RegistryTest`, `DoctrineRegistryIntegrationTest`, `DoctrinePostgreSqlIntegrationTest`)

`RegistryTest`: end-to-end test of `RedisRegistry` against a **real** redis
server, incl. a prefix and a key containing the delimiter through the listings
and delete, the Lua scripts of the atomic write and the resolution (also
with the caller's default), and `registryNames()` / `systemNames()` (one
`HKEYS`, no `KEYS`, counted with `INFO commandstats`). It is
opt-in: it runs only when `REDIS_HOST` is set (port `REDIS_PORT`, default
`6379`), so a local run never writes to a redis it was
not pointed at. It skips when `REDIS_HOST` is unset, the phpredis extension is
missing or the server is not reachable; CI sets `REDIS_HOST` and runs it in a
separate step with `--fail-on-skipped`, so an unreachable redis fails the job.
**It deletes all keys under its prefix `bundle-test/`**, so point it at a
throwaway redis.

The bundle ships a `compose.yaml` that starts redis, MariaDB and PostgreSQL
like the CI services. Their ports are deliberately not the defaults (`16379`,
`13306`, `15432`, bound to `127.0.0.1`), so the tests never reach a server of
another project that listens on the default port:

```bash
docker compose up -d --wait                                       # start redis, MariaDB, PostgreSQL
REDIS_HOST=127.0.0.1 REDIS_PORT=16379 composer test-integration   # integration suite incl. live redis
docker compose down                                               # stop
```

`DoctrineRegistryIntegrationTest`: the Doctrine engine against a **real**
MariaDB or PostgreSQL database, incl. 64-bit user ids (`2^31`, `2^62 + 1`,
`PHP_INT_MAX`) and a schema-in-sync check (the equivalent of
`doctrine:schema:validate`), plus the 8.4 write path on the real platform: the
native upsert, the clean-up against user 0 with its shared lock, the savepoint
inside an open transaction, `registryResolveMany()` in one query, no flush of
other pending changes, and `registryNames()` / `systemNames()`: only the
names of that scope, each in one query that `EXPLAIN` shows as a lookup on
the unique index (PostgreSQL with sequential scans turned off, since the test
tables are tiny). It runs unchanged on both platforms (CI runs it with
`--fail-on-skipped`); the PostgreSQL-only case, a sequence id generator, is in
`DoctrinePostgreSqlIntegrationTest`, which skips on any other platform. Both
skip unless `REGISTRY_DATABASE_URL` is set. **The `registry` and `system`
tables of that database are dropped and recreated**, so use a throwaway
database:

```bash
REGISTRY_DATABASE_URL='pdo-mysql://root:root@127.0.0.1:13306/registry_test' \
    composer test-integration -- --filter DoctrineRegistryIntegrationTest
REGISTRY_DATABASE_URL='pdo-pgsql://postgres:postgres@127.0.0.1:15432/registry_test' \
    composer test-integration -- --filter 'DoctrineRegistryIntegrationTest|DoctrinePostgreSqlIntegrationTest'
```

SQLite is not a meaningful target: its `INTEGER` is always 64 bit, so it cannot
reveal a too-narrow column mapping.

## Running a single test

```bash
vendor/bin/phpunit --testsuite unit --filter testSetAndGet
```

## Coverage

Coverage needs Xdebug or PCOV. With one of them enabled:

```bash
XDEBUG_MODE=coverage vendor/bin/phpunit --testsuite unit --coverage-text
```

The covered sources are restricted to `src/` (see the `<source>` block in
`phpunit.dist.xml`).

## Continuous integration

`.github/workflows/ci.yml` runs the unit suite on PHP 8.3 – 8.5 with highest
and lowest dependencies, and the integration suite (live redis, MariaDB 11 and
PostgreSQL 17 services; the Doctrine test runs once per database) on PHP
8.3 – 8.5 with highest and on 8.3 with lowest dependencies (the lowest
`symfony/cache-contracts`, `symfony/var-dumper` and `doctrine/persistence`
raise deprecations inside `vendor/` on 8.4+). The quality gates (PHPStan on
level `max` over `src/` and `tests/`, `composer rector-check`,
`composer cs-check`, …) run on PHP 8.4; the PHP 8.3 language level is enforced
by Rector's `php83` set and PHPStan's `phpVersion: 80300`. The `bc` job compares
the public API with the latest release tag (`roave/backward-compatibility-check`)
and fails on any break, unless `CHANGELOG.md` announces the next major
(`Next release: X.0.0`). A green pipeline is the release gate.

[Return to the index.](index.md)
