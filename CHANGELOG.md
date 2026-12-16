# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [9.1.0] - 2026-12-16

### Added

- `Registry\ListingRegistryInterface` (extends `ResolvingRegistryInterface`,
  aliased to the configured registry): `registryNames($user_id, $key)` lists
  the names of the values stored for exactly this user under this key, sorted
  by byte order, each once. No fallback to user 0, no defaults file, no system
  values. `systemNames($key)` does the same for the system scope. Doctrine:
  one query on the unique index; Redis: one `HKEYS`, no `KEYS`. See
  [Resolving values](docs/07-resolving.md#list-a-users-own-names).
- `Engine\ListingRegistryEngineInterface`, implemented by both engines; a
  custom engine without it is listed through `registryAll()` /
  `systemAll()`.

## [9.0.0] - 2026-12-16

**Breaking** (see [UPGRADE-9.0.md](UPGRADE-9.0.md)):

- `ResolvingRegistryInterface` has three new methods (below), and
  `DoctrineRegistryInterface` / `RedisRegistryInterface` extend it. Classes of
  your own that implement one of them without extending `AbstractRegistry`
  must add the missing methods.
- The classes marked `@final` since 8.2 are `final`: `DoctrineRegistry`,
  `RedisRegistry`, `DoctrineRegistryEngine`, `RedisRegistryEngine`,
  `RegistryKey`, `SystemKey`, `RegistryController`, `SystemController`,
  `RegistryType` and `SystemType`.

### Added

- A default from the caller in place of the defaults file:
  `registryWriteDefault()` cleans up against user 0's value, else the given
  default (atomically, like `registryWrite()`); `registryResolveDefault()` /
  `registryResolveManyDefault()` resolve with it and report it as
  `RegistryValueSource::CALLER_DEFAULT`. In `registryResolveManyDefault()` the
  default is an optional fourth element per entry. A default of `null` is a
  real default. See [Resolving values](docs/07-resolving.md#a-default-from-the-caller).

### Changed

- `DoctrineRegistryInterface` and `RedisRegistryInterface` extend
  `ResolvingRegistryInterface` (was `RegistryInterface`), so the final
  registries can be mocked through their interface.

## [8.4.0] - 2026-12-16

**Potentially breaking** (behaviour only, no API change):

- Doctrine engine: writes and deletes no longer flush the EntityManager. Code
  that relied on `registryWrite()`, `rd()`, `registryReadOnce()`,
  `systemWrite()` or `systemDelete()` flushing its own pending changes must
  flush itself; Doctrine lifecycle events no longer fire for these writes.
- The clean-up of `registryWrite()` compares the stored form: `true` / `'1'`
  and `1.0` / `1` now count as equal, `{}` / `[]` no longer do.

### Added

- `Registry\ResolvingRegistryInterface` (aliased to the configured registry):
  `registryResolve()` / `registryResolveMany()` return a
  `Value\RegistryResolvedValue` with the effective value, its origin
  (`Value\RegistryValueSource`) and the stored values of the user and of
  user 0, in one SQL query or one Lua script. Option `json_objects` keeps `{}`
  apart from `[]` (`\stdClass`). See [Resolving values](docs/07-resolving.md).
- `Value\ValueCodec`: encodes and decodes the stored form of a value.
- `Engine\AtomicRegistryEngineInterface` (`registryReadRaw()`,
  `registryWriteRaw()` → `Engine\RegistryWriteOutcome`), implemented by both
  engines; custom engines without it keep working step by step.
- `compose.yaml`: MariaDB and PostgreSQL next to redis, on non-default ports.

### Changed

- Doctrine engine: writes and deletes go through DBAL (native upsert on
  PostgreSQL, MySQL/MariaDB and SQLite, else `UPDATE` + `INSERT`); a managed
  entity of the written entry is detached.
- `registryWrite()`: comparison with the shared default (user 0, else the
  defaults file) and the write are one atomic step (Doctrine: one transaction
  with a shared lock on user 0's row; Redis: one Lua script, not on
  `RedisCluster`).
- Docs: phpredis is the one supported redis client; Predis and symfony/cache
  adapters, which the engine always rejected, are no longer named. `suggest`
  lists `ext-redis` instead of `predis/predis`.
- Tests: Doctrine write tests on in-memory SQLite instead of a mocked
  EntityManager; the integration suite covers upserts, clean-up and
  resolution on MariaDB/PostgreSQL (64-bit ids) and the Lua scripts on live
  redis.

## [8.3.0] - 2026-12-14

### Added

- Own exceptions under one base interface, `Exception\RegistryException`:
  `InvalidArgumentException`, `RuntimeException` and `LogicException`; one
  `catch` handles everything the bundle throws.
- `SECURITY.md` (supported versions, private reporting); it ships in the dist.

### Changed

- The bundle throws its own exceptions: `Exception\RuntimeException` (name
  contains the delimiter), `Exception\LogicException` (CRUD UI forms without
  CSRF protection), `Exception\InvalidArgumentException` (constructors, Redis
  engine). Each extends the SPL exception thrown before, with the same
  message; only code that compares the exact class notices.
- Symfony `^7.4 || ^8.0` (was `^7.0 || ^8.0`): 7.0–7.3 are out of support.
- `config/services.yaml` is gone (it held only `_defaults`); applications are
  not affected.
- `UPGRADE-8.0.md` moved to the root (was `docs/UPGRADE-8.0.md`) and ships in
  the dist.
- Quality gates: PHPStan on level `max` over `src` and `tests` (was `src` on
  level 8), with `@throws` checks for the `RegistryException`s; PHPUnit
  reports every error level; CI checks backward compatibility against the
  latest release and runs the unit tests with lowest dependencies on PHP 8.4
  and 8.5 too.
- CI hardening: checkouts without persisted credentials; Composer and the CI
  tools pinned to exact versions, kept current by Renovate.
- House conventions: tests in `tests/Unit`, `tests/Integration` and
  `tests/Support` with suites by directory, a shared file header, ATX headings
  in the docs. `tools/drift-lint.sh` checks these and the other conventions in
  every bundle.

## [8.2.0] - 2026-11-29

**Potentially breaking** (security fixes, see *Fixed* and *Security*):

- CRUD UI: the new/edit forms throw a `LogicException` when the application
  disabled form CSRF protection (`framework.form.csrf_protection: false`),
  instead of accepting POSTs without a token.
- CRUD UI: invalid submissions answer HTTP 422 (was 200), editing an unknown
  key 404.
- Names: only the configured `globals.delimiter` is forbidden (was: always
  `:`), for both engines, the CRUD UI and the facade (`RuntimeException`,
  message unchanged). With another delimiter, names containing `:` are now
  allowed and names containing the delimiter rejected, by the Doctrine engine
  too. Existing entries with such names stay readable and deletable, but are
  not editable in the CRUD UI.
- The defaults file is read with the configured delimiter (as documented); a
  file that still uses `:` with another delimiter must be migrated.

### Changed

- PHP 8.3 minimum (was 8.4); on PHP 8.3 Composer resolves Symfony 7.x. CI
  covers PHP 8.3–8.5.
- Development: `composer fix` / `check` / `hooks` with a versioned pre-commit
  hook; PHPUnit fails on warnings, deprecations and risky tests;
  lowest-dependency jobs; pinned GitHub Actions and CI tools;
  phpstan-doctrine.
- Tests: a test kernel covers the bundle wiring for both engines and the CRUD
  UI end to end; the live redis test runs only when `REDIS_HOST` is set.

### Fixed

- CRUD UI: adding a key (since 8.0.0; the type field is now an `EnumType`),
  saving an edited key, adding a registry key without a user id (now
  required, `>= 0`) and saving an empty value (stored as `''`) failed with
  HTTP 500.
- CRUD UI: editing an unknown key showed an empty form that created the key on
  save; it now answers 404.
- CRUD UI: a name containing the delimiter failed with HTTP 500; it is now a
  form error (controllers receive `$delimiter`, the form types the option
  `name_delimiter`). Stored entries with such a name are listed without an
  edit link (new template variable `delimiter`).
- CRUD UI: values are checked against their type (e.g. `abc` is no longer
  saved as integer `0`); dates and times are shown losslessly (ATOM), and
  values are no longer trimmed, so an unchanged save changes nothing. A typed
  value with surrounding whitespace (`" 42"`) is rejected.
- Docs: the CRUD UI route import is `@RegistryBundle/src/Controller/`; the
  documented `@RegistryBundle/Controller/` does not exist since 8.0.0.
- Doctrine engine: deleting a key failed on older doctrine/orm 3.x (e.g. 3.0)
  with "Cannot assign null to property ...::$id"; `id` is now nullable, the
  schema is unchanged.
- Redis engine: a name containing the delimiter broke `registryAll()` /
  `systemAll()` (CRUD list 500) or listed the field under a wrong name and
  type, so deleting it hit another key. The listings split the type off at
  the end and skip entries the engine cannot have written; the engine itself
  rejects such names (`InvalidArgumentException`). Keys may still contain the
  delimiter.
- Defaults file: its paths were split at `:` regardless of `globals.delimiter`
  (new optional constructor argument `$delimiter` on `AbstractRegistry` /
  `DoctrineRegistry`).

### Deprecated

- Extending these classes (`@final`, `final` in 9.0): `RegistryController`,
  `SystemController`, `DoctrineRegistryEngine`, `RedisRegistryEngine`,
  `RegistryKey`, `SystemKey`, `RegistryType`, `SystemType`,
  `DoctrineRegistry`, `RedisRegistry`. Type-hint the interfaces instead.

### Security

- CRUD UI: the edit form wrote to the key named in the submitted fields, not
  to the one in the URL, so a crafted POST could overwrite any key (with the
  Doctrine engine also changing its type). The identity fields are now
  `disabled` and the write uses the validated URL parameters (registry and
  system form).
- CRUD UI: CSRF protection depended on the application's form defaults. Both
  form types now enforce it with their own token ids (`registry_key_form`,
  `system_key_form`) and show form-level errors such as an invalid token.

## [8.1.0] - 2026-11-21

> **WARNING — schema change.** Every application using the Doctrine engine
> (the default) must migrate the `registry` table, see
> [Database migrations](docs/04-migration.md):
>
> - MariaDB/MySQL: `ALTER TABLE registry MODIFY userid BIGINT NOT NULL;`
> - PostgreSQL: `ALTER TABLE registry ALTER COLUMN userid TYPE BIGINT;`
>
> The unique index `uix_userid_key_name` is kept and existing data stays valid.
> The PHP API is unchanged, hence a minor release.

### Fixed

- `registry.userid` is mapped as `bigint` (was `integer`), so user ids up to
  `2^63−1` (e.g. UUID-derived) work with the Doctrine engine. Ids `>= 2^31`
  failed on PostgreSQL and MariaDB strict mode and were clamped to
  `2147483647` in non-strict mode, so such users shared one row. The Redis
  engine was not affected.

### Added

- 64-bit user-id tests for both engines, and `DoctrineRegistryIntegrationTest`
  against a real MariaDB/PostgreSQL (`REGISTRY_DATABASE_URL`), run in CI.

## [8.0.1] - 2026-06-28

### Fixed

- CI: `composer normalize` uses a project-local `ergebnis/composer-normalize`
  instead of a global tool.
- The extension test passes on the lowest supported Symfony (7.0).

## [8.0.0] - 2026-06-28

### Added

- Full unit-test suite (engine clients mocked) plus a skippable real-redis
  integration suite; CI with Rector and PHP-CS-Fixer gates.

### Changed

- Requires PHP 8.4, Symfony `^7.0 || ^8.0`, Doctrine ORM `^3` / DBAL `^4`
  (Doctrine engine).
- The engine is chosen by configuration (`registry.engine`); the active
  implementation is registered automatically and bound to
  `RegistryInterface`.
- The CRUD UI is **off by default** (`registry.ui.enabled`) and hardened:
  delete is POST + CSRF only, access requires a configurable role
  (`registry.ui.role`), edit/delete use validated parameters instead of a
  client-supplied entity, templates extend a configurable base template
  (`registry.ui.base_template`).
- Current bundle layout: `config/` and `templates/` at the package root, a
  single-class `AbstractBundle` (no separate Extension/Configuration
  classes); `symfony/http-kernel` is an explicit dependency.

### Removed

- `snc/redis-bundle` from `require`: the Doctrine engine is the default; the
  Redis engine is selected with `registry.engine: redis` and takes its client
  from `registry.redis.client_service` (e.g. `snc_redis.registry`).
- The empty `AbstractRegistryKey` base class; the engines share one
  `stringify()` helper (trait).

### Fixed

- The `value` column is `NOT NULL DEFAULT ''` (was nullable while the property
  was a non-nullable string → `TypeError` on NULL). See the
  [migration guide](docs/04-migration.md).

See [UPGRADE-8.0.md](UPGRADE-8.0.md) for migration steps.

## [7.0.5]

- Deprecation code cleanup for configuration.

## [7.0.4]

- Bugfixes for bugs introduced by the `RegistryKeyType` enum.

## [7.0.3]

- Added an enum for the registry-key type.
  - WARNING: eventually needs a data migration for the type string of existing
    registry keys in the registry database. Use the short version as type string
    (b, i, f, s, d, t, a). See the `RegistryKeyType` enum.
- Breaking change in `SystemKeyInterface::getType()` and `setType()`.
- Code cleanup.
- Added more tests.

## [7.0.0]

- Requires PHP 8.2.
- Updated for the Symfony 7.0 branch.

## [6.3.0]

- Requires PHP 8.1.
- Updated for the Symfony 6.3 branch.

## [6.0.0]

- Update for PHP 8.* compatibility.
- Update for Symfony 5.* compatibility.
- Test release for Symfony 6.x (not ready for production).

## [4.1.3]

- Updated `TreeBuilder` to support Symfony 5.0.

## [4.1.0]

- Simplified registry behavior.
- Removed the factory.
- Removed engine switching.
- Use explicit constructors for the different engine types.

## [4.0.0]

- Release for Symfony 4.x.
- Introduces some BC; no longer switches engines.

## [2.1.0]

- Release for Symfony 3.x.
- Introduces some BC for registry configuration methods:
  - `registry.switchEngine()` is now `registry.switchEngineType()`.
  - `registry.isMode()` is now `registry.isEngineType()`.

## [2.0.5]

- Stable release after the rewrite of registry-bundle as the new registry2-bundle.

## [1.x]

- Releases for Symfony 2.x.
