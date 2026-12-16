# Contributing

This bundle follows the shared jonasarts package conventions. **registry2 is the
canonical template**: the gold standard below is the only full description of
them. The other packages (`google-authenticator-bundle`, `phpqrcode-bundle`,
`tcpdf2-bundle` and the library `swiss-qr-bill`) link here, list only their
deviations in their own `CONTRIBUTING.md`, and are kept aligned by the
[drift lint](#drift-lint).

This file and `CLAUDE.md` are `export-ignore`d — they live in the repository, not
in the Composer dist.

## Requirements

- PHP 8.3+ (the CI matrix runs 8.3, 8.4 and 8.5)
- Composer 2
- For the integration suite: redis, MariaDB and PostgreSQL (a `compose.yaml`
  is provided; its ports are `16379`, `13306` and `15432`)

## Local workflow

```bash
composer install
composer hooks                  # once per clone: activate .githooks/pre-commit
docker compose up -d --wait     # redis, MariaDB, PostgreSQL for the integration suite
composer cs-check               # PHP-CS-Fixer (report)
composer rector-check           # Rector (report)
composer phpstan                # PHPStan
composer test                   # unit suite
REDIS_HOST=127.0.0.1 REDIS_PORT=16379 composer test-integration  # integration suite (live redis only with REDIS_HOST, DB only with REGISTRY_DATABASE_URL)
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
    components at `^7.4 || ^8.0` (never `symfony/symfony`).
  - `require-dev`: PHPUnit `^12.0 || ^13.0`, php-cs-fixer `^3.95`,
    phpstan `^2.0`, rector `^2.0`.
  - Optional integrations belong in `suggest` (+ `require-dev` for tests), not in
    `require`.
  - Field order and formatting are owned by `composer normalize`; every bundle
    must pass `composer validate --strict` and `composer normalize --dry-run`.
- **Layout / naming**
  - The bundle class (`AbstractBundle`) sits in the `src/` root and returns the
    package root from `getPath()`; `config/`, `templates/` and `assets/` (each
    only if needed) live at the package root.
  - Services are configured in PHP: `config/services.php`
    (`ContainerConfigurator`, imported in `loadExtension()`) or programmatically
    in the bundle class. No YAML or XML service files (a YAML file would make
    `symfony/yaml` a runtime dependency only for the container).
  - Test directory is `tests/` (lowercase); PHPUnit config is `phpunit.dist.xml`.
  - PSR-4: `…\<Bundle>\` → `src/`, `…\<Bundle>\Tests\` → `tests/`.
  - Tests live in `tests/Unit`, `tests/Integration`, `tests/Support` (kernels,
    fakes, helpers; no tests) and `tests/fixtures` (data files); the namespace
    follows the directory.
  - Test suites are `unit` (`tests/Unit`) and `integration`
    (`tests/Integration`), selected by `<directory>`, never by per-file lists (a
    package without integration tests omits that suite).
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
  Numbered doc sequences are contiguous (no gaps). Every Markdown heading is ATX
  (`#`), never Setext (`===` / `---` underlines).
- **README**: title, one-paragraph description, the four badges (version,
  downloads, license, CI), the requirements line (`Requires PHP 8.3+ and Symfony
  ^7.4 || ^8.0.`), then `## Installation` (pointer to the docs),
  `## Documentation` (docs index, upgrade guides, change log) and `## License`.
- **Upgrade guides**: one `UPGRADE-X.0.md` per major at the package root,
  shipped in the dist and linked from the README and `docs/index.md`. A planned
  major is announced in `CHANGELOG.md` under `[Unreleased]` with the line
  `Next release: X.0.0` (the BC check reads it).
- **File header**: every PHP file in `src/` and `tests/` starts, after
  `declare(strict_types=1);`, with the shared header ("This file is part of the
  jonasarts/<package> package.", copyright, MIT), kept by PHP-CS-Fixer's
  `header_comment` rule; `composer cs` adds it to new files.
- **PHP syntax floor**: the tool configs (`.php-cs-fixer.dist.php`,
  `rector.php`) run on PHP 8.3 too, so `(new X())->` keeps its parentheses there
  as in `src/` and `tests/`. Rector skips `RenameMethodRector` in `tests/`: the
  PHPUnit set would rewrite calls to PHPUnit-13-only API, which the PHPUnit 12
  jobs on PHP 8.3 lack.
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
- the unit suite on PHP 8.3/8.4/8.5 with highest and lowest dependencies
- the integration suite (here with live redis, MariaDB, PostgreSQL) on PHP
  8.3/8.4/8.5 with highest and on PHP 8.3 with lowest dependencies, unless its
  lowest dependencies are deprecation-free on 8.4/8.5 too; here the kernel tests
  pull in lowest `symfony/cache-contracts`, `symfony/var-dumper` and
  `doctrine/persistence`, which raise PHP 8.4 deprecations inside `vendor/` that
  the strict PHPUnit config rightly fails on. Every exclusion carries that
  reason as a comment
- backward compatibility: `roave/backward-compatibility-check` compares HEAD
  with the latest `vX.Y.Z` tag (with development dependencies installed, so
  optional integrations resolve) and fails on any break. While `CHANGELOG.md`
  announces a higher major (`Next release: X.0.0`), the job skips the
  comparison: the breaks are the point of that release and `UPGRADE-X.0.md`
  documents them

GitHub Actions are pinned to commit SHAs (version in a trailing comment) and
the CI tools to exact versions, Composer included (`tools: composer:X.Y.Z`, not
`composer:v2`: setup-php installs Composer in every job). Renovate keeps the pins
current — `helpers:pinGitHubActionDigests` for the actions, one regex
`customManagers` entry per setup-php tool (`composer`,
`composer-require-checker`, `composer-unused`,
`backward-compatibility-check`) — and waits 3 days
(`minimumReleaseAge`) before it auto-merges an update. Every `actions/checkout`
step sets `persist-credentials: false`: `composer update` runs third-party
plugin code after the checkout, which must not find the `GITHUB_TOKEN` in
`.git/config`.

`composer-require-checker` is configured via `composer-require-checker.json`,
which whitelists the symbols of the **optional** CRUD-UI / Doctrine integrations
(declared in `suggest` + `require-dev`).

## Drift lint

`tools/drift-lint.sh` diffs every active package (the bundles and the library
`swiss-qr-bill`) against this template: required files, forbidden process docs
and YAML/XML service files (and any service file under `src/Resources/config/`), the files that must be byte-identical to
registry2's copy (`.editorconfig`, `.gitignore`, `renovate.json`,
`.claude/settings.json`, `.githooks/pre-commit`), composer scripts (incl.
`fix` / `check` / `hooks` with descriptions), pinned dev-tool versions, the PHP
floor with the matching Rector set and PHPStan `phpVersion`, the Symfony floor
of every `symfony/*` constraint (packs, contracts and polyfills aside; a
library requires none at runtime), the strict PHPUnit config (no
`ignoreIndirectDeprecations`), the `tests/` layout (`Unit`, `Integration`,
`Support`, `fixtures`) with suites selected by directory, the shared file header
in every PHP file, no PHP 8.4 `new X()->` in the tool configs and the Rector
`RenameMethodRector` skip, ATX headings in every tracked Markdown file, upgrade
guides as shipped root `UPGRADE-X.0.md` files linked from README and
`docs/index.md` (and present for an announced `Next release: X.0.0`),
SHA-pinned CI actions and exact CI-tool versions (Composer included), the
backward-compatibility job, `persist-credentials: false` on every checkout, the
Renovate pin preset, the CI-tool custom managers and `minimumReleaseAge`, a
shipped `SECURITY.md` with both sections, an executable, export-ignored
`.githooks/pre-commit`, a finality sweep test, lowercase `tests/`, and the test
kernel's `getProjectDir()` override and per-checkout (`xxh128`) temp dir.
Documented per-package deviations live in `DEV_OVERRIDES` / `PHP_OVERRIDES`
(currently none), for the library in `LIBRARIES`, and vendored third-party files
that keep their own copyright header in `HEADER_EXEMPT`. The script stays
compatible with the bash 3.2 of macOS. Run it from the directory that holds all
the package repos:

```bash
bash registry2-bundle/tools/drift-lint.sh
```

## Releasing

1. Update `CHANGELOG.md` (move the `Unreleased` section to the new version).
2. Ensure CI is green (all gates above).
3. The CI's backward-compatibility job decides the SemVer bump: a minor or
   patch needs it green; a major is announced with `Next release: X.0.0` and
   its `UPGRADE-X.0.md` exists before the tag. Remove the `Next release` line
   when the section becomes `## [X.0.0] - <date>`.
4. Create the annotated tag on the release commit and push it; Packagist syncs
   via webhook. No GitHub release is created — the tag and `CHANGELOG.md` are
   the release record:
   `git tag -a vX.Y.Z -m "Release X.Y.Z" <commit> && git push origin vX.Y.Z`
5. Spot-check the dist: `composer archive` must not contain `tests/`, `docs/`,
   CI/tooling configs, `CONTRIBUTING.md` or `CLAUDE.md`.
