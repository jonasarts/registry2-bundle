# AGENTS.md — rules for AI changes to this bundle

This is a jonasarts Symfony bundle. **registry2 is the canonical template**; keep
all bundles aligned. This file and `CONTRIBUTING.md` are `export-ignore`d.

## Always

- After editing `composer.json`, run `composer normalize` and
  `composer validate --strict`. `composer normalize` owns field order/format —
  never hand-sort.
- Keep `require` minimal and correct: `php` + explicit `ext-*` + the
  `symfony/*` components actually used at runtime, all at `^7.4 || ^8.0`.
  Optional integrations go in `suggest` (+ `require-dev` for tests), never in
  `require`.
- Services are configured in PHP: `config/services.php` (imported in
  `loadExtension()`) or programmatically in the bundle class, as here. Never a
  YAML/XML service file. (`symfony/yaml` is in `require` here only because
  `AbstractRegistry` parses the defaults file with it.)
- Before claiming done, all gates must pass: `composer validate --strict`,
  `composer normalize --dry-run`, `composer cs-check`, `composer rector-check`,
  `composer phpstan`, `composer test`, `composer test-integration` (with `REDIS_HOST` set),
  `composer audit`, plus `composer-require-checker check
  --config-file=composer-require-checker.json` and `composer-unused`.
- The integration suite boots a test kernel (in-memory SQLite, no service needed);
  its live-redis / database parts are opt-in and skip unless `REDIS_HOST` or
  `REGISTRY_DATABASE_URL` is set (never point them at a redis or database
  holding real data). The CRUD UI test uses exactly the route
  import documented in docs/ — keep both in sync.

## Never

- Never add a `version` field to `composer.json` (Packagist uses the VCS tag).
- Never use `symfony/symfony`; depend on individual components.
- Never commit `composer.lock` (it is git-ignored; libraries don't ship a lock).
- Never rename the test dir away from lowercase `tests/`, or the config away from
  `phpunit.dist.xml`.
- Never delete user docs. `UPGRADE-*.md` / migration guides are durable user
  docs, **not** process docs. Process docs (`MODERNIZATION.md`,
  `EXECUTION_PLAN.md`, `HANDOFF-*.md`, `handoffs/`, `docs/changes.md`) must not
  exist here.
- Never weaken a CI gate to make it pass; fix the cause.

## Conventions

- Tests: `tests/Unit`, `tests/Integration`, `tests/Support` (kernel, fakes, no
  tests) and `tests/fixtures`; the namespace follows the directory. Suites `unit`
  and `integration` select their directory in `phpunit.dist.xml` (never per-file
  lists). `composer test` = `phpunit --testsuite unit`; `composer
  test-integration` = `phpunit --testsuite integration`.
- Docs: `docs/index.md`, numbered topics (contiguous, no gaps),
  `02-configuration.md` only if the bundle has configuration, plus `docs/test.md`.
  Every Markdown heading is ATX (`#`). Upgrade guides are `UPGRADE-X.0.md` at the
  root (shipped, linked from README and `docs/index.md`). Changelog is the root
  `CHANGELOG.md` (Keep a Changelog + SemVer); the top section is `Unreleased`
  until tagged; a planned major adds `Next release: X.0.0` there.
- Every PHP file starts with the shared file header (package name, copyright,
  MIT), kept by PHP-CS-Fixer's `header_comment`; `composer cs` adds it to new
  files. The tool configs run on PHP 8.3 too: `(new X())->` keeps its
  parentheses everywhere. Rector skips `RenameMethodRector` in `tests/`
  (PHPUnit-13-only rewrites would break the PHPUnit 12 jobs).
- New dev/test/doc artifacts must be added to `.gitattributes` as `export-ignore`.
- CI: GitHub Actions are pinned to commit SHAs (`uses: owner/action@<sha> # vX.Y.Z`),
  CI tools to exact versions, Composer included (`tools: composer:X.Y.Z`, never
  `composer:v2`; setup-php installs Composer in every job); Renovate keeps them
  current (`helpers:pinGitHubActionDigests` for actions, one regex
  `customManagers` entry per setup-php tool) with a 3-day `minimumReleaseAge`
  before auto-merge. Never switch back to floating tags.
- CI: every `actions/checkout` step has `with: { persist-credentials: false }`
  (`composer update` runs third-party plugin code after the checkout; it must
  not find the `GITHUB_TOKEN` in `.git/config`).
- `SECURITY.md` (supported versions, reporting route) is user documentation:
  shipped in the dist, never `export-ignore`d.
- Class finality: new classes are `final` unless built for extension (abstract
  bases, documented extension points) or Doctrine entities (proxies subclass
  them). DTOs / value objects are `final readonly`. An existing non-final public
  class is never made `final` in a minor: mark it `@final` (docblock; Symfony's
  DebugClassLoader reports extensions as deprecations) and make it `final` in the
  next major. Give a service an interface (and a service alias) before it becomes
  final, so users can still mock it. Never enable Rector's
  `FinalizeClassesWithoutChildrenRector`: it finalizes public API without a
  deprecation period. The bundle class is exempt too. Guard it with a test that
  sweeps `src/` (see `tests/Unit/FinalityConventionTest.php`).
- A test kernel must override `getProjectDir()` (plus `getCacheDir()` /
  `getLogDir()`) to a `sys_get_temp_dir()` path, so nothing (e.g. FrameworkBundle's
  debug dump `config/reference.php`) is written into the bundle root. The path is
  unique per checkout, PHP version and dependency set
  (`sys_get_temp_dir().'/<bundle>/'.hash('xxh128', root|PHP_VERSION|mtime(installed.json))`),
  so no checkout loads a container compiled by another.
- `phpunit.dist.xml` sets `<ini name="error_reporting" value="-1"/>` and fails
  on warnings, deprecations and risky tests. Never relax that (e.g.
  `ignoreIndirectDeprecations` also hid deprecations of the bundle's own API);
  instead run lowest-deps jobs only where the old dependencies are
  deprecation-free (PHP 8.3).
- PHPStan runs on `level: max` over `src` and `tests`. Never add a baseline or
  lower the level; fix findings. An `ignoreErrors` entry is allowed only for a
  finding that is correct by design (e.g. a lowest-deps `method_exists()`
  shim), scoped by `identifier` and `path`, with the reason as a comment.
- Exceptions: the bundle throws only its own exceptions, all under one base
  interface (`Exception\RegistryException extends Throwable`). Each concrete
  class is `final` and extends the SPL exception it replaces
  (`Exception\RuntimeException extends \RuntimeException`), so existing
  `catch` blocks keep working. `tests/Unit/ExceptionContractTest.php` sweeps every
  `throw new` in `src/`; never throw `\Exception` or a bare SPL exception.
- Error surface: PHPStan checks `@throws` (`exceptions.check.missingCheckedExceptionInThrows`
  and `tooWideThrowType: true`; `checkedExceptionClasses`: the bundle's base
  interface, plus the base interface of each dependency whose exceptions pass
  through because its types are part of the bundle's API). Fix a finding by
  documenting the exception with `@throws`. Only a checked exception that cannot
  occur by construction gets a scoped `ignoreErrors` entry (identifier
  `missingType.checkedException`, message, path) with the reason as a comment;
  tests are exempt as a whole (`path: tests/*`). drift-lint checks both flags in
  every bundle that has `src/Exception/`.
- CI: unit tests on PHP 8.3–8.5 with highest and lowest dependencies;
  integration tests on 8.3–8.5 with highest and on 8.3 with lowest (their lowest
  cache-contracts / var-dumper / doctrine-persistence raise vendor deprecations
  on 8.4+; every matrix exclusion states its reason).
- CI: the `bc` job runs `roave/backward-compatibility-check` against the latest
  `vX.Y.Z` tag and fails on any break; it skips while `CHANGELOG.md` announces a
  higher major (`Next release: X.0.0`). Never silence a finding otherwise:
  either restore compatibility or plan the major.
- Where a bundle promises public services, test them against the real container
  (`self::$kernel->getContainer()`), not `self::getContainer()`.
- Local workflow: Composer scripts `fix` (Rector, then PHP-CS-Fixer), `check`
  (all local gates, report only) and `hooks` (`git config core.hooksPath
  .githooks`), plus a versioned, executable `.githooks/pre-commit` (POSIX sh) that
  runs cs-check, rector-check and phpstan for staged PHP / composer.json /
  phpstan.dist.neon changes, never modifies files, and aborts with
  "composer fix → git diff → commit again". `.githooks` is export-ignored.
- `composer-require-checker.json` whitelists the optional CRUD-UI / Doctrine
  symbols (provided by `suggest` + `require-dev`). Extend it only for genuinely
  optional integrations.

## Releasing

- Release tags are always `vX.Y.Z` (annotated). Never create a bare `X.Y.Z` tag.
- Before tagging, run `git fetch --tags origin` and check both the remote tags
  and the Packagist version list: Packagist treats `X.Y.Z` and `vX.Y.Z` as the
  same version, so an existing tag in either form means the version is taken.
- Published stable versions are immutable on Packagist. Never move or re-create
  a published tag on a different commit; new code always gets a new version.
- Before tagging, move the `Unreleased` changelog section to `## [X.Y.Z] - <date>`
  and start a new, empty `## [Unreleased]` above it (checked by drift-lint).
- A release is the pushed annotated tag only, with the message `Release X.Y.Z`
  (`git tag -a vX.Y.Z -m "Release X.Y.Z" <commit>`); Packagist syncs via webhook.
  No GitHub release is created (no `gh` CLI / API token).

## Drift

When changing a shared convention, update this template (registry2) and then the
other bundles, and confirm with `tools/drift-lint.sh` (run from the directory
holding all bundle repos).
