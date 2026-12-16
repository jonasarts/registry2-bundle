# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

**Potentially breaking** (behaviour, no API change; see *Changed*):

- The Doctrine engine no longer flushes the EntityManager when it writes or
  deletes: an application that relied on `registryWrite()` (or `rd()`,
  `registryReadOnce()`, `systemWrite()`, `systemDelete()`) flushing its own
  pending changes as a side effect must flush them itself. Doctrine lifecycle
  events no longer fire for these writes.
- The clean-up of `registryWrite()` (a user's value equal to user 0's value is
  not stored) compares the stored form: `true` and `'1'` (boolean) or `1.0`
  and `1` (float) now count as equal, `{}` and `[]` (array) no longer do.

### Added

- `Registry\ResolvingRegistryInterface` (extends `RegistryInterface`, aliased
  to the configured registry): `registryResolve()` returns a
  `Value\RegistryResolvedValue` with the effective value, its origin
  (`Value\RegistryValueSource`: `USER`, `USER_ZERO`, `DEFAULTS_FILE`,
  `NONE`) and the stored form of the user's and of user 0's value, in one
  round trip;
  `registryResolveMany()` resolves several entries of one user in one SQL query
  (per 500 entries) or one Lua script.
- Option `json_objects` on the resolve methods: JSON objects of type `a` come
  back as `\stdClass`, so `{}` stays distinguishable from `[]`. Type `a` and the
  existing read methods are unchanged.
- `Value\ValueCodec`: the stored form of a value (`encode()`) and its decoding
  (`decode()`), the one place the registry uses for both.
- `Engine\AtomicRegistryEngineInterface` (`registryReadRaw()`,
  `registryWriteRaw()` with `Engine\RegistryWriteOutcome`), implemented by both
  engines. Custom engines that implement only `RegistryEngineInterface` keep
  working through the step-by-step path.
- Docs: [Resolving values](docs/07-resolving.md).
- `compose.yaml` starts MariaDB and PostgreSQL next to redis, like the CI
  services, on non-default ports (`16379`, `13306`, `15432`) so the
  destructive tests never reach another project's server.

### Changed

- Doctrine engine: `registryWrite()`, `systemWrite()`, `registryDelete()` and
  `systemDelete()` go through DBAL instead of the EntityManager: an upsert on
  the unique index (`ON CONFLICT … DO UPDATE` on PostgreSQL and SQLite,
  `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB, `UPDATE` then `INSERT` on other
  platforms) resp. a `DELETE`. Other pending changes of the EntityManager are
  not flushed; a managed entity of the written entry is detached, so the next
  read sees the stored value.
- `registryWrite()` compares a user's value with the shared default (user 0's
  value, else the defaults file's) by its stored form (`ValueCodec::encode()`),
  and comparison and write are one atomic step: one transaction that reads
  user 0's value with a shared lock (Doctrine; a savepoint inside an open
  transaction), one Lua script (Redis with `rawCommand()`; `RedisCluster` and
  clients without it run the same steps one by one). The return value is
  unchanged.
- Docs: phpredis is the one supported redis client of the Redis engine.
  README, configuration docs and `UPGRADE-8.0.md` no longer name Predis or a
  symfony/cache adapter: the engine has always rejected both ("Unsupported
  redis client"). `suggest` lists `ext-redis` instead of `predis/predis`.
- Tests: the Doctrine engine's write tests run on in-memory SQLite instead of a
  mocked EntityManager (in the integration suite: an EntityManager's lowest
  dependencies raise vendor deprecations on PHP 8.4+); the integration suite
  also covers the upserts, the clean-up
  and the one-query resolution on MariaDB and PostgreSQL with 64-bit user ids,
  and the Lua scripts on a live redis.

## [8.3.0] - 2026-12-14

### Added

- Own exceptions under one base interface,
  `jonasarts\Bundle\RegistryBundle\Exception\RegistryException`:
  `InvalidArgumentException`, `RuntimeException` and `LogicException`. Every
  exception the bundle throws implements it, so one `catch` handles them all.
- `SECURITY.md`: the supported versions and how to report a vulnerability
  (privately, by e-mail). It ships in the dist.

### Changed

- `registryWrite()` / `systemWrite()` (name contains the delimiter) throw
  `Exception\RuntimeException`, the CRUD UI forms without CSRF protection
  `Exception\LogicException`, and the constructors / the Redis engine
  `Exception\InvalidArgumentException`. Each extends the SPL exception thrown
  before (same message), so existing `catch` blocks keep working; only code
  that compares the exact class (`$e::class === \RuntimeException::class`)
  notices the change.
- PHPStan analyses `src` and `tests` on level `max` (was: `src` on level 8);
  the test code is typed accordingly.
- PHPUnit reports every PHP error level (`error_reporting=-1`).
- PHPStan checks the error surface: every method documents, with `@throws`, the
  `RegistryException`s it throws (`missingCheckedExceptionInThrows`,
  `tooWideThrowType`); the Redis engine's constructor and name check and the
  CRUD UI forms' `buildForm()` now document theirs.
- `tools/drift-lint.sh` checks PHPStan level `max` with `tests` in `paths` and
  `error_reporting=-1` in `phpunit.dist.xml` for every bundle.
- `tools/drift-lint.sh` checks `exceptions.check.missingCheckedExceptionInThrows`
  and `tooWideThrowType` in `phpstan.dist.neon` for every bundle that has
  `src/Exception/`.
- CI: every `actions/checkout` step sets `persist-credentials: false`, so the
  third-party plugin code that `composer update` runs cannot read the
  `GITHUB_TOKEN` from `.git/config`; Composer is pinned to an exact version
  (`composer:2.11.4`, was `composer:v2`). Renovate keeps the exact versions of
  Composer, composer-require-checker and composer-unused in the CI current.
- `tools/drift-lint.sh` checks, for every bundle, `persist-credentials: false`
  on each checkout, an exact Composer version in each setup-php step, a
  Renovate custom manager per CI tool, and a `SECURITY.md` with both sections
  that is not export-ignored.
- Symfony `^7.4 || ^8.0` (was `^7.0 || ^8.0`): Symfony 7.0-7.3 are out of
  support; 7.4 is the LTS line.
- `config/services.yaml` is gone: it held only `_defaults`, every service is
  registered in `RegistryBundle::loadExtension()`. Applications are not
  affected.
- The upgrade guide moved to the root: `UPGRADE-8.0.md` (was
  `docs/UPGRADE-8.0.md`); it now ships in the dist with the README.
- Docs: all headings in ATX (`#`).
- Tests: `tests/Unit`, `tests/Integration` and `tests/Support`; the PHPUnit
  suites select their tests by directory.
- Every PHP file carries the same file header (kept by PHP-CS-Fixer's
  `header_comment`).
- CI: a backward-compatibility job (`roave/backward-compatibility-check`)
  compares the public API with the latest release tag. The unit tests run with
  lowest dependencies on PHP 8.4 and 8.5 too.
- `tools/drift-lint.sh` also checks the library `swiss-qr-bill`, the files
  that must be byte-identical to registry2's copy, the Symfony floor, PHP-only
  service configuration, the `tests/` layout with suites by directory, the file
  header, the PHP syntax floor of the tool configs, ATX headings, the root
  upgrade guides and the backward-compatibility job. tcpdf2-bundle's PHP 8.2
  deviation is gone.

## [8.2.0] - 2026-11-29

**Potentially breaking** (security fixes, see *Fixed* and *Security*):

- The CRUD UI new/edit forms throw a `LogicException` when the application
  disabled CSRF for forms (`framework.form.csrf_protection: false`), instead of
  accepting POSTs without a token. Enable form CSRF protection to keep the UI.
- Invalid CRUD UI submissions answer HTTP 422 instead of 200; editing an unknown
  key answers 404.
- Names: only the configured `globals.delimiter` is forbidden in names, the
  same for both engines, the CRUD UI and the facade. `registryWrite()` /
  `systemWrite()` reject such a name with a `RuntimeException` ("delimiter is
  not allowed in name", the same type and message as in 8.1). 8.1 always
  rejected `:`, regardless of the configuration: with a delimiter other than
  `:`, names containing `:` are now allowed, and names containing the
  configured delimiter are now rejected — with the Doctrine engine too, which
  stored them before. Existing entries with such names stay readable and are
  listed and deletable, but not editable in the CRUD UI.
- With a non-default `globals.delimiter`, the defaults file is now read with
  that delimiter (as documented); a file that still uses `:` with another
  delimiter configured has to be migrated.

### Changed

- Minimum PHP version lowered from 8.4 to 8.3. On PHP 8.3 Composer resolves
  Symfony 7.x (Symfony 8 requires PHP 8.4). The code base is kept at the PHP 8.3
  language level (Rector `php83` set, PHPStan `phpVersion: 80300`); the bundle
  class no longer uses `new Foo()->bar()` without parentheses (a parse error on
  PHP 8.3). CI covers PHP 8.3 – 8.5.
- Development: `composer fix` / `composer check` / `composer hooks` and a
  versioned pre-commit hook; PHPUnit fails on warnings, deprecations and risky
  tests; lowest-dependency jobs run on PHP 8.3 (unit and integration);
  GitHub Actions and CI tools are pinned; PHPStan uses phpstan/phpstan-doctrine.
- Tests: a test kernel (FrameworkBundle, DoctrineBundle on in-memory SQLite,
  Twig, Security) now covers the bundle wiring for both engines and the CRUD UI
  end to end (authentication, role check, create/edit/delete, CSRF, 404/405).
  The live redis test is opt-in: it runs only when `REDIS_HOST` is set.

### Fixed

- CRUD UI: adding a key failed with HTTP 500 ("Expected argument of type
  RegistryKeyType, string given at property path type") since 8.0.0: the type
  field was a `ChoiceType` with string values. It is now an `EnumType`; the
  submitted values and labels are unchanged.
- CRUD UI: saving an edited key failed with HTTP 500 ("Typed property ...::$type
  must not be accessed before initialization"): the type field is disabled in
  edit mode and therefore not submitted. The edit action now takes the key's
  identity from the validated query parameters on GET and POST.
- Docs: the route import for the optional CRUD UI pointed to
  `@RegistryBundle/Controller/`, which does not exist since 8.0.0 (the bundle
  path is the package root) and failed with "Unable to find file". The correct
  resource is `@RegistryBundle/src/Controller/`.
- Doctrine engine: deleting a registry or system key failed with older
  doctrine/orm 3.x releases (e.g. 3.0) with "Cannot assign null to property
  RegistryKeyEntity::$id of type int", because Doctrine resets the identifier to
  null after a DELETE. The `id` property is now nullable; `getId()` still returns
  an `int` (0 before the entity is persisted). The database schema is unchanged.
- CRUD UI: adding a registry key without a user id failed with HTTP 500
  (`setUserId(int)` got null); the user id is now required and must be `>= 0`
  (form error). Saving an empty value failed with HTTP 500 ("Typed property
  ...::$value must not be accessed before initialization"); an empty value is
  now stored as an empty string (boolean false is stored that way), and the
  value field is no longer HTML-`required`. Invalid submissions now answer
  HTTP 422 instead of 200.
- CRUD UI: editing a key that does not exist (a well-formed but unknown
  `user_id`/`key`/`name`/`type` reference) showed an empty form, and saving it
  created the key. It now answers 404 on GET and POST, as documented.
- Redis engine: a name containing the delimiter (default `:`) broke
  `registryAll()` / `systemAll()` for good ("is not a valid backing value for
  enum RegistryKeyType", so the CRUD list answered 500) or listed the field
  under a wrong name and type (`a:b` of type `s` as name `a`, type `b`), so
  deleting it from the list hit a different key. The listings now split the
  type off at the end of the field and skip entries the engine cannot have
  written (unknown type, no type suffix, non-numeric user id); a prefix that
  contains the delimiter works too. Writing a name containing the delimiter is
  rejected by the facade (`RuntimeException`, see above); the engine's own
  `registryWrite()` / `systemWrite()` reject it as well
  (`InvalidArgumentException`), as a safeguard for direct engine use. Keys may
  still contain the delimiter.
- CRUD UI: a name containing the configured delimiter (default `:`) failed
  with HTTP 500; it is now a form error. The controllers receive
  `registry.globals.delimiter` (new optional constructor argument `$delimiter`)
  and pass it to the form types (new option `name_delimiter`, default `:`).
- CRUD UI: an entry whose name contains the configured delimiter (stored
  before 8.2) was listed with an edit link, but saving it failed with HTTP 500
  (the registry rejects the name). Such entries are now listed without an edit
  link and stay deletable; edit answers 404 on GET and POST. The list templates
  receive the new variable `delimiter`.
- Defaults file: its paths were always split at `:`, although they are
  documented as `<key><delimiter><name>` with the configured
  `globals.delimiter`; with any other delimiter no default was found (both
  engines). `AbstractRegistry`, `DoctrineRegistry` and `RedisRegistry` now use the
  configured delimiter (new optional constructor argument `$delimiter` on
  `AbstractRegistry` / `DoctrineRegistry`).
- CRUD UI: the value was not checked against the type, so e.g. `abc` was saved
  as an integer and read back as `0`. The forms now accept only values the
  registry reads back as their type: an integer literal (`i`), a finite number
  (`f`; `1e999` would be read back as `INF`),
  `1`, `0` or empty (`b`), a unix timestamp or a `strtotime()` string (`d`,
  `t`), a JSON array or object (`a`); strings are unchanged.
- CRUD UI: saving the edit form unchanged changed date and time values: the
  form showed a date as `Y-m-d` (saved as midnight) and a time as `H:i:s`
  (saved on the current day). Both are now shown losslessly with date, time and
  UTC offset (ATOM, e.g. `2026-11-29T15:45:00+01:00`). The value field is no
  longer trimmed, so strings with leading or trailing whitespace survive an
  unchanged save too; a typed value with surrounding whitespace (`" 42"` for
  an integer) is now rejected instead of silently trimmed.

### Deprecated

- Extending these classes is deprecated (`@final`, reported by Symfony's
  `DebugClassLoader`); they become `final` in 9.0: `RegistryController`,
  `SystemController`, `DoctrineRegistryEngine`, `RedisRegistryEngine`,
  `RegistryKey`, `SystemKey`, `RegistryType`, `SystemType`, `DoctrineRegistry`,
  `RedisRegistry`. Type-hint the interfaces instead.

### Security

- CRUD UI: the edit form wrote to the key named in the submitted form fields,
  not to the one in the URL. The identity fields were only HTML-`readonly`, so a
  crafted POST to `/registry/edit?user_id=3&key=app&name=color&type=s` with
  `registry[user_id]=99&registry[key]=other&registry[name]=evil` overwrote
  `(99, other, evil)` instead (with the Doctrine engine also changing its type).
  In edit mode the identity fields are now `disabled` (submitted values are
  ignored) and the write uses the validated URL parameters. Same for the system
  edit form.
- CRUD UI: CSRF protection of the new/edit forms depended on the application's
  form defaults. Both form types now set `csrf_protection: true` with their own
  token ids (`registry_key_form`, `system_key_form`), and refuse to build
  (`LogicException`) when the application disabled CSRF for forms
  (`framework.form.csrf_protection: false`), instead of accepting POSTs without
  a token. Form-level errors (such as an invalid CSRF token) are now shown on
  the new/edit pages.

## [8.1.0] - 2026-11-21

> **WARNING — schema change.** Every application using the Doctrine engine
> (the default) must migrate the `registry` table, see
> [Database migrations](docs/04-migration.md):
>
> - MariaDB/MySQL: `ALTER TABLE registry MODIFY userid BIGINT NOT NULL;`
> - PostgreSQL: `ALTER TABLE registry ALTER COLUMN userid TYPE BIGINT;`
>
> The unique index `uix_userid_key_name` is kept; the table is rebuilt, which is
> uncritical at the usual registry size. Existing data stays valid. The PHP API
> is unchanged, hence a minor release (8.1.0).

### Fixed

- `registry.userid` is now mapped as `bigint` instead of `integer`, so user ids
  across the full positive 64-bit range (`0 … 2^63−1`, e.g. UUID-derived ids)
  work with the Doctrine engine. Before, ids `>= 2^31` failed with "out of range"
  on PostgreSQL and MariaDB strict mode, and were silently clamped to
  `2147483647` on MariaDB non-strict mode (all such users shared one row and the
  second one violated `uix_userid_key_name`). The Redis engine was not affected.

### Added

- 64-bit user-id tests for both engines (round trip at `2^31` and `PHP_INT_MAX`,
  isolation of ids differing only above bit 31), plus
  `DoctrineRegistryIntegrationTest` running the Doctrine engine against a real
  MariaDB/PostgreSQL (`REGISTRY_DATABASE_URL`); CI runs it against both.

## [8.0.1] - 2026-06-28

### Fixed

- CI: the `composer normalize` gate now uses a project-local
  `ergebnis/composer-normalize` (require-dev + `config.allow-plugins`) instead of
  a global tool, so the command is reliably available.
- The extension test provides the `kernel.environment` / `kernel.build_dir`
  parameters so it passes on the lowest supported Symfony (7.0).

## [8.0.0] - 2026-06-28

### Added

- Full unit-test suite (engine clients mocked, DB/Redis-independent) plus a
  skippable real-redis integration suite; CI with Rector & PHP-CS-Fixer gates.

### Changed

- Requires PHP 8.4, Symfony `^7.0 || ^8.0` (`symfony/config`,
  `symfony/dependency-injection`, `symfony/http-kernel`), Doctrine ORM `^3` /
  DBAL `^4` (when using the Doctrine engine).
- Engine is now chosen by configuration (`registry.engine`); the active
  implementation is registered automatically and bound to `RegistryInterface`.
- Built-in CRUD UI is **off by default** (`registry.ui.enabled`) and hardened:
  delete is POST + CSRF only, access requires a configurable role
  (`registry.ui.role`), edit/delete use validated discrete parameters instead of
  deserializing a client-supplied entity, and templates extend a configurable
  base template (`registry.ui.base_template`).
- Modernized to the current bundle layout: `config/` and `templates/` at the
  package root, single-class `AbstractBundle` (configuration tree and container
  wiring in `RegistryBundle`; the separate Extension/Configuration classes are
  gone). `symfony/http-kernel` is now an explicit dependency.

### Removed

- `snc/redis-bundle` decoupled — removed from `require`. The Doctrine engine is
  the default and works without it. The Redis engine is selected explicitly via
  `registry.engine: redis` and accepts any redis client through
  `registry.redis.client_service` (native `\Redis`, Predis, a symfony/cache
  adapter, or `snc_redis.registry`).
- Removed the empty `AbstractRegistryKey` base class; deduplicated the engine
  `stringify()` helper into a shared trait.

### Fixed

- `value` column is now `NOT NULL DEFAULT ''` (was nullable while the property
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
