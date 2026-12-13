# Contributing

This bundle follows the shared jonasarts Symfony-bundle conventions. **registry2
is the canonical template**; the other bundles (`google-authenticator`,
`phpqrcode`, `tcpdf2`) are kept aligned with it (see [Drift lint](#drift-lint)).

This file and `CLAUDE.md` are `export-ignore`d — they live in the repository, not
in the Composer dist.

## Requirements

- PHP 8.3+ (the CI matrix runs 8.3, 8.4 and 8.5)
- Composer 2
- For the integration suite: a redis server (a `compose.yaml` is provided)

## Local workflow

```bash
composer install
composer hooks                  # once per clone: activate .githooks/pre-commit
docker compose up -d            # redis for the integration suite
composer cs-check               # PHP-CS-Fixer (report)
composer rector-check           # Rector (report)
composer phpstan                # PHPStan
composer test                   # unit suite
REDIS_HOST=127.0.0.1 composer test-integration  # integration suite (live redis only with REDIS_HOST, DB only with REGISTRY_DATABASE_URL)
docker compose down
```

Apply all autofixes with `composer fix` (Rector, then PHP-CS-Fixer; or
individually with `composer rector` / `composer cs`), review them with
`git diff`, and run `composer check` before committing. CI only reports — it
never pushes fixes back. The pre-commit hook (`.githooks/pre-commit`) blocks
commits that fail `cs-check`, `rector-check` or `phpstan`. Always run
`composer normalize` after editing `composer.json`.

## Gold standard (all active bundles)

- **composer.json**
  - No `version` field (Packagist derives it from the VCS tag).
  - `type: "symfony-bundle"`, `minimum-stability: "stable"`, `prefer-stable: true`,
    `config.sort-packages: true`.
  - `require`: `php: ">=8.3"`, all `ext-*` explicit, individual `symfony/*`
    components at `^7.0 || ^8.0` (never `symfony/symfony`).
  - `require-dev`: PHPUnit `^12.0 || ^13.0`, php-cs-fixer `^3.95`,
    phpstan `^2.0`, rector `^2.0`.
  - Optional integrations belong in `suggest` (+ `require-dev` for tests), not in
    `require`.
  - Field order and formatting are owned by `composer normalize`; every bundle
    must pass `composer validate --strict` and `composer normalize --dry-run`.
- **Layout / naming**
  - Test directory is `tests/` (lowercase); PHPUnit config is `phpunit.dist.xml`.
  - PSR-4: `…\<Bundle>\` → `src/`, `…\<Bundle>\Tests\` → `tests/`.
  - Test suites are `unit` and `integration` (a bundle without integration tests
    omits the latter).
  - A test kernel (`tests/**`, `extends Kernel`) overrides `getProjectDir()`,
    `getCacheDir()` and `getLogDir()` to paths under
    `sys_get_temp_dir().'/<bundle-name>/<key>'`, where `<key>` hashes the checkout
    path, `PHP_VERSION` and the mtime of `vendor/composer/installed.json`.
    Nothing may be written into the bundle root: with the bundle root as project
    dir, FrameworkBundle's debug-mode dump writes `config/reference.php` into the
    repo (and the dist) whenever a `config/` directory exists. A shared temp dir
    would let one checkout load a container compiled by another (other PHP or
    Symfony version) and fail with missing classes.
  - `phpunit.dist.xml` sets `failOnWarning`, `failOnDeprecation` and
    `failOnRisky`.
  - Where a bundle promises public services, an integration test checks them
    against the real container (`self::$kernel->getContainer()`), not the test
    container (which also exposes private services).
- **Scripts**: `cs`, `cs-check`, `rector`, `rector-check`, `phpstan`,
  `test` (= `phpunit --testsuite unit`), and `test-integration` where applicable;
  plus `fix` (Rector, then PHP-CS-Fixer), `check` (all local gates, report only)
  and `hooks` (`git config core.hooksPath .githooks`) with `scripts-descriptions`,
  and a versioned, executable `.githooks/pre-commit` (POSIX sh, report only).
- **Docs**: `docs/index.md`, `01-install.md`, `02-configuration.md` (only where the
  bundle has configuration) → otherwise `02-basic-usage.md`, further `NN-*.md`
  topics as needed, and `docs/test.md`. The changelog is the root `CHANGELOG.md`
  ([Keep a Changelog](https://keepachangelog.com/) + [SemVer](https://semver.org/)).
  Numbered doc sequences are contiguous (no gaps).
- **Class finality**: new classes are `final` (DTOs / value objects `final
  readonly`), except abstract bases, documented extension points and Doctrine
  entities (and the bundle class). Existing non-final public classes get `@final`
  in a minor and become `final` in the next major; a service gets an interface +
  service alias first so it stays mockable. Rector's
  `FinalizeClassesWithoutChildrenRector` stays off. A test sweeps `src/` and
  fails on a concrete class that is neither final, `@final` nor a listed
  exception.
- **Dist hygiene**: `tests/`, `docs/`, CI configs, tooling configs,
  `CONTRIBUTING.md`, `CLAUDE.md` and the dev tooling are kept out of the Composer
  dist via `.gitattributes export-ignore`. `composer.lock` is git-ignored
  (libraries don't commit it).
- **Security policy**: `SECURITY.md` (supported versions, how to report a
  vulnerability) is user documentation and ships in the dist (not
  `export-ignore`d).

## CI gates

`.github/workflows/ci.yml` enforces, on every push/PR:

- `composer validate --strict` and `composer normalize --dry-run`
- `cs-check`, `rector-check`, `phpstan`
- `composer-require-checker` and `composer-unused`
- `composer audit` (fails on known CVEs)
- the unit and integration suites (the latter with live redis, MariaDB,
  PostgreSQL) on PHP 8.3/8.4/8.5 with highest and on PHP 8.3 with lowest
  dependencies; lowest deps (Symfony 7.0, old contracts) predate PHP 8.4 and
  raise deprecations inside `vendor/` there, which the strict PHPUnit config
  rightly fails on. A suite that loads no Symfony code (e.g. a pure unit suite)
  may also run lowest deps on 8.4/8.5

GitHub Actions are pinned to commit SHAs (version in a trailing comment) and
the CI tools to exact versions, Composer included (`tools: composer:X.Y.Z`, not
`composer:v2`: setup-php installs Composer in every job). Renovate keeps the pins
current — `helpers:pinGitHubActionDigests` for the actions, one regex
`customManagers` entry per setup-php tool (`composer`,
`composer-require-checker`, `composer-unused`) — and waits 3 days
(`minimumReleaseAge`) before it auto-merges an update. Every `actions/checkout`
step sets `persist-credentials: false`: `composer update` runs third-party
plugin code after the checkout, which must not find the `GITHUB_TOKEN` in
`.git/config`.

`composer-require-checker` is configured via `composer-require-checker.json`,
which whitelists the symbols of the **optional** CRUD-UI / Doctrine integrations
(declared in `suggest` + `require-dev`).

## Drift lint

`tools/drift-lint.sh` diffs every active bundle against this template: required
files, forbidden process docs, composer scripts (incl. `fix` / `check` / `hooks`
with descriptions), pinned dev-tool versions, the PHP floor with the matching
Rector set and PHPStan `phpVersion`, the strict PHPUnit config (no
`ignoreIndirectDeprecations`), SHA-pinned CI actions and exact CI-tool versions
(Composer included), `persist-credentials: false` on every checkout, the
Renovate pin preset, the CI-tool custom managers and `minimumReleaseAge`, a
shipped `SECURITY.md` with both sections, an executable, export-ignored
`.githooks/pre-commit`, a finality sweep test, lowercase `tests/`, and the test
kernel's `getProjectDir()` override and per-checkout (`xxh128`) temp dir.
Documented per-bundle deviations live in `DEV_OVERRIDES` / `PHP_OVERRIDES`
(currently: tcpdf2-bundle stays on PHP 8.2). Run it from the directory that holds all the bundle repos:

```bash
bash registry2-bundle/tools/drift-lint.sh
```

## Releasing

1. Update `CHANGELOG.md` (move the `Unreleased` section to the new version).
2. Ensure CI is green (all gates above).
3. Before tagging a new major, check backward compatibility
   (e.g. `roave/backward-compatibility-check`) and bump SemVer accordingly.
4. Create the annotated tag on the release commit and push it; Packagist syncs
   via webhook. No GitHub release is created — the tag and `CHANGELOG.md` are
   the release record:
   `git tag -a vX.Y.Z -m "Release X.Y.Z" <commit> && git push origin vX.Y.Z`
5. Spot-check the dist: `composer archive` must not contain `tests/`, `docs/`,
   CI/tooling configs, `CONTRIBUTING.md` or `CLAUDE.md`.
