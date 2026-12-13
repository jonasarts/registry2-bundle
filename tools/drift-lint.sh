#!/usr/bin/env bash
#
# drift-lint — keep the jonasarts packages (Symfony bundles and the
# swiss-qr-bill library) aligned with the registry2 gold standard. Run it from
# the container directory that holds all the package repositories side by side
# (registry2-bundle is the canonical template):
#
#   bash registry2-bundle/tools/drift-lint.sh
#
# It checks every active bundle for the agreed structure, composer scripts,
# pinned dev-tool versions, the PHP floor and language level, PHPStan on level
# max over src and tests (and the checked error surface where a bundle has its
# own exceptions), the strict PHPUnit config (incl. error_reporting=-1), pinned
# CI actions/tools (Composer included; checkout without persisted
# credentials) and Renovate settings (incl. the CI-tool custom managers), a
# shipped SECURITY.md, the local cleanup workflow (fix/check/hooks + pre-commit
# hook), the finality sweep test and the per-checkout test-kernel temp dir,
# the Symfony floor, PHP-only service configuration, the tests/ layout with
# suites by directory, upgrade guides at the root, ATX headings, the shared
# file header, the backward-compatibility CI job and the files that must be
# byte-identical to the template, and exits non-zero on any drift. It is a maintainer tool (cross-repository);
# it is export-ignored and never shipped in the dist.

set -uo pipefail

# Active packages to check (deprecated ones are intentionally excluded).
BUNDLES=(
  registry2-bundle
  google-authenticator-bundle
  phpqrcode-bundle
  tcpdf2-bundle
  swiss-qr-bill
)

# Packages that are libraries, not Symfony bundles: no bundle class, no
# services, no Symfony runtime dependency (their deviations are listed in
# their CONTRIBUTING.md).
LIBRARIES=(
  swiss-qr-bill
)

# Files that must be byte-identical to the template's copy.
IDENTICAL_FILES=(
  .editorconfig
  .gitignore
  renovate.json
  .claude/settings.json
  .githooks/pre-commit
)

# Vendored third-party files that keep their upstream copyright header instead
# of the shared one ("package|path"); they are also left out of PHP-CS-Fixer.
HEADER_EXEMPT=(
  "google-authenticator-bundle|src/Encoder/Base2n.php"
)

# Allowed entries directly under tests/.
TEST_DIRS="Unit Integration Support fixtures"

# Symfony floor of every symfony/* constraint (require and require-dev).
REQUIRED_SYMFONY="^7.4 || ^8.0"

# Files every active bundle must ship.
REQUIRED_FILES=(
  .editorconfig
  .gitattributes
  .gitignore
  .github/workflows/ci.yml
  .php-cs-fixer.dist.php
  phpstan.dist.neon
  phpunit.dist.xml
  rector.php
  renovate.json
  composer.json
  README.md
  CHANGELOG.md
  SECURITY.md
  CONTRIBUTING.md
  CLAUDE.md
  .claude/settings.json
  .githooks/pre-commit
  docs/index.md
  docs/test.md
)

# Files that must NOT exist: process docs (deleted in Phase 3 / decision D), the
# unversioned UPGRADE.md, and YAML/XML or src/Resources service files.
FORBIDDEN_FILES=(
  MODERNIZATION.md
  EXECUTION_PLAN.md
  docs/MODERNIZATION.md
  docs/EXECUTION_PLAN.md
  docs/changes.md
  UPGRADE.md
  config/services.yaml
  config/services.yml
  config/services.xml
  src/Resources/config/services.yaml
  src/Resources/config/services.yml
  src/Resources/config/services.xml
  src/Resources/config/services.php
)

# composer scripts every bundle must define.
REQUIRED_SCRIPTS=(cs cs-check rector rector-check phpstan test fix check hooks)

# Local-workflow scripts that also need a scripts-descriptions entry.
DESCRIBED_SCRIPTS=(fix check hooks)

# Pinned dev-tool constraints (composer normalizes "|" to " || ").
# "package=constraint" entries (indexed array → portable to bash 3.2 on macOS).
REQUIRED_DEV=(
  "friendsofphp/php-cs-fixer=^3.95"
  "phpstan/phpstan=^2.0"
  "rector/rector=^2.0"
  "phpunit/phpunit=^12.0 || ^13.0"
)

# Documented per-package deviations from REQUIRED_DEV: "bundle|package=constraint".
# None since 2026-12-13 (tcpdf2-bundle moved to PHP 8.3 and PHPUnit 12).
DEV_OVERRIDES=()

# PHP floor (require.php). Rector's set and PHPStan's phpVersion must match it.
REQUIRED_PHP=">=8.3"

# Newest PHP in the CI matrix: the upper end of PHPStan's phpVersion range.
PHPSTAN_MAX=80500

# Documented per-package deviations from REQUIRED_PHP: "bundle|constraint".
# None since 2026-12-13 (the maintainer moved tcpdf2-bundle to PHP 8.3).
PHP_OVERRIDES=()

# Resolve the container root = parent of this script's bundle.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

TEMPLATE="$ROOT/registry2-bundle"

fail=0
note() { printf '  \033[31m✗ %s\033[0m\n' "$1"; fail=1; }

is_library() {
  local l
  for l in "${LIBRARIES[@]}"; do [ "$l" = "$1" ] && return 0; done
  return 1
}

# Print "file:line" of every Setext heading (a text line underlined with === or
# ---) outside fenced code blocks; a --- after a blank line is a rule, not one.
setext_headings() {
  awk '
    /^```/ { fence = !fence; prev = ""; next }
    fence { next }
    /^(=+|-+)[[:space:]]*$/ && prev ~ /[^[:space:]]/ && prev !~ /^([|#>*-]|[[:space:]])/ { print FILENAME ":" FNR }
    { prev = $0 }
  ' "$@"
}

# Read a value from a bundle's composer.json via PHP (always available here).
composer_get() {
  php -r '
    $j = json_decode(file_get_contents($argv[1]), true);
    $path = explode(".", $argv[2]);
    $v = $j;
    foreach ($path as $p) { if (!is_array($v) || !array_key_exists($p, $v)) { exit(1); } $v = $v[$p]; }
    echo is_scalar($v) ? $v : json_encode($v);
  ' "$1" "$2" 2>/dev/null
}

for b in "${BUNDLES[@]}"; do
  dir="$ROOT/$b"
  printf '\n\033[1m== %s ==\033[0m\n' "$b"
  if [ ! -d "$dir" ]; then note "directory not found: $dir"; continue; fi

  for f in "${REQUIRED_FILES[@]}"; do
    [ -f "$dir/$f" ] || note "missing required file: $f"
  done

  for f in "${FORBIDDEN_FILES[@]}"; do
    [ -e "$dir/$f" ] && note "forbidden file present: $f"
  done

  # tests/ directory must be tracked lowercase (case matters on Linux CI).
  if [ -d "$dir/.git" ]; then
    cased="$(git -C "$dir" ls-files | grep -iE '^tests?/' | sed -E 's#/.*##' | sort -u)"
    [ "$cased" = "tests" ] || [ -z "$cased" ] || note "tests directory not lowercase in git: '$cased'"
  fi

  # A test kernel must keep its project dir out of the bundle root (otherwise
  # FrameworkBundle's debug dump writes config/reference.php into the repo).
  if [ -d "$dir/tests" ]; then
    while IFS= read -r k; do
      [ -n "$k" ] || continue
      grep -q 'function getProjectDir' "$k" || note "test kernel without getProjectDir() override: ${k#"$dir"/}"
    done < <(grep -rlE 'extends[[:space:]]+(\\?Symfony\\Component\\HttpKernel\\)?Kernel\b' "$dir/tests" --include='*.php' 2>/dev/null)
  fi
  [ -f "$dir/config/reference.php" ] && note "config/reference.php present (test-kernel dump artifact)"

  # A test kernel keeps its cache in a temp dir unique per checkout, PHP version
  # and dependency set (xxh128 key), so no checkout loads a container compiled by
  # another one.
  if [ -d "$dir/tests" ]; then
    while IFS= read -r k; do
      [ -n "$k" ] || continue
      grep -q 'xxh128' "$k" || note "test kernel temp dir not unique per checkout/PHP/deps (no xxh128 key): ${k#"$dir"/}"
    done < <(grep -rlE 'use[[:space:]]+MicroKernelTrait|extends[[:space:]]+(\\?Symfony\\Component\\HttpKernel\\)?Kernel([^A-Za-z_]|$)' "$dir/tests" --include='*.php' 2>/dev/null)

    # The finality convention is guarded by a test that sweeps src/.
    [ -n "$(find "$dir/tests" -name '*Finality*Test.php' -print -quit 2>/dev/null)" ] \
      || note "missing finality sweep test (tests/**/*Finality*Test.php)"
  fi

  # Strict PHPUnit config: fail on warnings, deprecations and risky tests, and
  # never hide deprecations of the bundle's own API via ignoreIndirectDeprecations.
  pu="$dir/phpunit.dist.xml"
  if [ -f "$pu" ]; then
    for attr in failOnWarning failOnDeprecation failOnRisky; do
      grep -q "$attr=\"true\"" "$pu" || note "phpunit.dist.xml: $attr=\"true\" missing"
    done
    grep -q 'ignoreIndirectDeprecations' "$pu" && note "phpunit.dist.xml: ignoreIndirectDeprecations must not be used"
    grep -qE '<ini[[:space:]]+name="error_reporting"[[:space:]]+value="-1"' "$pu" \
      || note 'phpunit.dist.xml: <ini name="error_reporting" value="-1"/> missing'
  fi

  # PHPStan on the strictest level over src and tests, without a baseline.
  ps="$dir/phpstan.dist.neon"
  if [ -f "$ps" ]; then
    grep -qE '^[[:space:]]+level:[[:space:]]*max[[:space:]]*$' "$ps" || note "phpstan.dist.neon: level must be max"
    for p in src tests; do
      grep -qE "^[[:space:]]+-[[:space:]]+$p[[:space:]]*$" "$ps" || note "phpstan.dist.neon: '$p' missing in paths"
    done
    grep -qi 'baseline' "$ps" && note "phpstan.dist.neon: no baseline allowed"
    [ -n "$(find "$dir" -maxdepth 1 -name 'phpstan-baseline.*' -print -quit)" ] && note "PHPStan baseline file present"
    # A bundle with its own exceptions checks its error surface: every method
    # documents the exceptions it throws or passes through with @throws.
    if [ -d "$dir/src/Exception" ]; then
      for flag in missingCheckedExceptionInThrows tooWideThrowType; do
        grep -qE "^[[:space:]]+$flag:[[:space:]]*true[[:space:]]*$" "$ps" \
          || note "phpstan.dist.neon: exceptions.check.$flag: true missing (bundle has src/Exception/)"
      done
    fi
  fi

  # CI: every action pinned to a commit SHA with the version as comment, and the
  # CI tools pinned to exact versions.
  ci="$dir/.github/workflows/ci.yml"
  if [ -f "$ci" ]; then
    while IFS= read -r line; do
      [ -n "$line" ] || continue
      note "ci.yml: action not pinned to a commit SHA (# vX.Y.Z): $(echo "$line" | sed -E 's/^[[:space:]]*-?[[:space:]]*//')"
    done < <(grep -E '^[[:space:]]*-?[[:space:]]*uses:' "$ci" | grep -vE 'uses:[[:space:]]*[^@[:space:]]+@[0-9a-f]{40}[[:space:]]+#[[:space:]]*v?[0-9]')
    for tool in composer-require-checker composer-unused; do
      grep -qE "tools:.*$tool" "$ci" && ! grep -qE "tools:.*$tool:[0-9]+\.[0-9]+\.[0-9]+([,[:space:]]|$)" "$ci" && note "ci.yml: $tool not pinned to an exact version"
    done
    # setup-php installs Composer in every job, also when "tools:" omits it, so
    # each setup-php step names it with an exact version (not composer:v2).
    n_setup="$(grep -cE '^[[:space:]]*-?[[:space:]]*uses:[[:space:]]*shivammathur/setup-php@' "$ci")"
    n_pinned="$(grep -cE "^[[:space:]]+tools:[[:space:]]*(.*[,[:space:]])?composer:[0-9]+\.[0-9]+\.[0-9]+([,[:space:]]|$)" "$ci")"
    [ "$n_setup" = "$n_pinned" ] \
      || note "ci.yml: $n_pinned of $n_setup setup-php steps pin Composer to an exact version (tools: composer:X.Y.Z)"
    # composer update runs third-party plugin code after the checkout: the
    # checkout must not leave the GITHUB_TOKEN in .git/config.
    while IFS= read -r ln; do
      [ -n "$ln" ] && note "ci.yml:$ln: actions/checkout without 'persist-credentials: false'"
    done < <(awk '
      /^[[:space:]]*-[[:space:]]/ && open { if (!ok) print at; open = 0 }
      /uses:[[:space:]]*actions\/checkout@/ { open = 1; ok = 0; at = NR }
      open && /^[[:space:]]+persist-credentials:[[:space:]]*false[[:space:]]*$/ { ok = 1 }
      END { if (open && !ok) print at }
    ' "$ci")
  fi

  # Renovate keeps the pins current and waits before auto-merging.
  rj="$dir/renovate.json"
  if [ -f "$rj" ]; then
    while IFS= read -r msg; do
      [ -n "$msg" ] && note "$msg"
    done < <(php -r '
      $j = json_decode(file_get_contents($argv[1]), true);
      if (!is_array($j)) { echo "renovate.json: invalid JSON\n"; exit; }
      if (!in_array("helpers:pinGitHubActionDigests", $j["extends"] ?? [], true)) { echo "renovate.json: extends lacks helpers:pinGitHubActionDigests\n"; }
      foreach ($j["packageRules"] ?? [] as $i => $r) {
        if (($r["automerge"] ?? false) && !isset($r["minimumReleaseAge"])) { echo "renovate.json: automerge rule #$i without minimumReleaseAge\n"; }
      }
      // The exact CI-tool versions in setup-php (tools: name:X.Y.Z) are kept
      // current by one regex custom manager each.
      $managed = [];
      foreach ($j["customManagers"] ?? [] as $m) {
        if (($m["customType"] ?? "") === "regex" && isset($m["depNameTemplate"])) { $managed[] = $m["depNameTemplate"]; }
      }
      foreach (["composer", "composer-require-checker", "composer-unused", "backward-compatibility-check"] as $t) {
        if (!in_array($t, $managed, true)) { echo "renovate.json: no regex customManager (depNameTemplate \"$t\") for the setup-php tool pin\n"; }
      }
    ' "$rj")
  fi

  # SECURITY.md is user documentation: shipped in the dist, with the supported
  # versions and the reporting route.
  sec="$dir/SECURITY.md"
  if [ -f "$sec" ]; then
    for h in '## Supported versions' '## Reporting a vulnerability'; do
      grep -qx "$h" "$sec" || note "SECURITY.md: section '$h' missing"
    done
    if [ -d "$dir/.git" ]; then
      git -C "$dir" check-attr export-ignore -- SECURITY.md | grep -qE ': (set|true)$' \
        && note "SECURITY.md must not be export-ignored (user documentation)"
    fi
  fi

  # Local cleanup workflow: versioned, executable pre-commit hook, export-ignored.
  if [ -d "$dir/.git" ]; then
    mode="$(git -C "$dir" ls-files -s -- .githooks/pre-commit | awk '{print $1}')"
    if [ -z "$mode" ]; then
      note "missing versioned .githooks/pre-commit"
    elif [ "$mode" != "100755" ]; then
      note ".githooks/pre-commit is not executable in git (mode $mode)"
    fi
  fi
  grep -qE '^/\.githooks[[:space:]]+export-ignore' "$dir/.gitattributes" 2>/dev/null || note ".gitattributes: /.githooks not export-ignored"

  # Shared files are byte-identical to the template's copy.
  if [ "$b" != "registry2-bundle" ]; then
    for f in "${IDENTICAL_FILES[@]}"; do
      [ -f "$dir/$f" ] && [ -f "$TEMPLATE/$f" ] && ! cmp -s "$dir/$f" "$TEMPLATE/$f" \
        && note "$f differs from registry2-bundle/$f (must be byte-identical)"
    done
  fi

  # tests/ layout: Unit, Integration, Support, fixtures - no test files at the
  # top level, and the PHPUnit suites select directories, never file lists.
  if [ -d "$dir/tests" ]; then
    for e in "$dir"/tests/*; do
      [ -e "$e" ] || continue
      n="${e##*/}"
      case " $TEST_DIRS " in
        *" $n "*) [ -d "$e" ] || note "tests/$n must be a directory" ;;
        *) note "tests/$n: only $TEST_DIRS belong directly under tests/" ;;
      esac
    done
    [ -d "$dir/tests/Unit" ] || note "tests/Unit missing"
  fi
  if [ -f "$pu" ]; then
    grep -qE '<testsuite[^>]*>' "$pu" && awk '/<testsuites>/,/<\/testsuites>/' "$pu" | grep -q '<file>' \
      && note "phpunit.dist.xml: test suites list files (<file>); select tests/Unit, tests/Integration with <directory>"
    grep -qE '<directory>tests/Unit</directory>' "$pu" || note "phpunit.dist.xml: suite unit must select <directory>tests/Unit</directory>"
    [ -d "$dir/tests/Integration" ] && ! grep -qE '<directory>tests/Integration</directory>' "$pu" \
      && note "phpunit.dist.xml: suite integration must select <directory>tests/Integration</directory>"
  fi

  # Shared file header in every PHP file, kept by PHP-CS-Fixer's header_comment.
  grep -q "'header_comment'" "$dir/.php-cs-fixer.dist.php" 2>/dev/null || note ".php-cs-fixer.dist.php: header_comment rule missing"
  header="This file is part of the jonasarts/$b package."
  while IFS= read -r f; do
    [ -n "$f" ] && note "file header missing ('$header'): ${f#"$dir"/}"
  done < <(find "$dir/src" "$dir/tests" -name '*.php' -type f 2>/dev/null | while IFS= read -r f; do
    for x in "${HEADER_EXEMPT[@]}"; do [ "$x" = "$b|${f#"$dir"/}" ] && continue 2; done
    grep -qF "$header" "$f" || echo "$f"
  done)
  # An exempt file must exist and still carry its own copyright notice.
  for x in "${HEADER_EXEMPT[@]}"; do
    [ "${x%%|*}" = "$b" ] || continue
    f="$dir/${x#*|}"
    if [ ! -f "$f" ]; then note "HEADER_EXEMPT lists a missing file: ${x#*|}"
    elif ! grep -qiE '@copyright|\(c\)' "$f"; then note "${x#*|}: exempt from the shared header but carries no copyright notice"
    fi
  done

  # The tool configs run on the PHP floor too: no PHP 8.4 "new X()->" there.
  for f in .php-cs-fixer.dist.php rector.php; do
    [ -f "$dir/$f" ] && grep -vE '^[[:space:]]*(//|\*|/\*|#)' "$dir/$f" | grep -qE '(^|[^(])new [A-Za-z\\]+\([^)]*\)->' \
      && note "$f: 'new X()->' without parentheses is a parse error on PHP 8.3"
  done
  grep -q 'RenameMethodRector::class' "$dir/rector.php" 2>/dev/null \
    || note "rector.php: RenameMethodRector must be skipped for tests/ (PHPUnit-13-only rewrites)"

  # Markdown headings are ATX (#), never Setext underlines.
  if [ -d "$dir/.git" ]; then
    while IFS= read -r h; do
      [ -n "$h" ] && note "Setext heading (use ATX '#'): ${h#"$dir"/}"
    done < <(git -C "$dir" ls-files -- '*.md' | while IFS= read -r m; do [ -f "$dir/$m" ] && setext_headings "$dir/$m"; done)
  fi

  # Upgrade guides: UPGRADE-X.0.md at the root, shipped, linked from the README
  # and docs/index.md; none under docs/.
  for g in "$dir"/docs/UPGRADE*.md; do
    [ -e "$g" ] && note "upgrade guide under docs/: ${g#"$dir"/} (belongs at the root as UPGRADE-X.0.md)"
  done
  for g in "$dir"/UPGRADE-*.md; do
    [ -e "$g" ] || continue
    n="${g##*/}"
    case "$n" in
      UPGRADE-[0-9]*.0.md) ;;
      *) note "$n: upgrade guides are named UPGRADE-X.0.md" ;;
    esac
    grep -qF "]($n" "$dir/README.md" 2>/dev/null || note "README.md does not link $n"
    grep -qF "](../$n" "$dir/docs/index.md" 2>/dev/null || note "docs/index.md does not link ../$n"
    if [ -d "$dir/.git" ]; then
      git -C "$dir" check-attr export-ignore -- "$n" | grep -qE ': (set|true)$' \
        && note "$n must not be export-ignored (user documentation)"
    fi
  done
  # A planned major ("Next release: X.0.0" under [Unreleased]) has its guide.
  next="$(sed -n '/^## \[Unreleased\]/,/^## \[[0-9]/s/^Next release: \([0-9][0-9]*\)\.0\.0.*/\1/p' "$dir/CHANGELOG.md" 2>/dev/null | head -n 1)"
  [ -n "$next" ] && [ ! -f "$dir/UPGRADE-$next.0.md" ] && note "CHANGELOG.md announces $next.0.0 but UPGRADE-$next.0.md is missing"

  # CI: the backward-compatibility job, pinned like the other tools.
  if [ -f "$ci" ]; then
    grep -qE "tools:.*backward-compatibility-check:[0-9]+\.[0-9]+\.[0-9]+([,[:space:]]|$)" "$ci" \
      || note "ci.yml: no backward-compatibility job (tools: backward-compatibility-check:X.Y.Z)"
    grep -q 'roave-backward-compatibility-check --from=' "$ci" || note "ci.yml: roave-backward-compatibility-check is not run"
  fi

  cj="$dir/composer.json"
  if [ -f "$cj" ]; then
    # Symfony floor: every symfony/* constraint, also in require-dev.
    while IFS= read -r msg; do
      [ -n "$msg" ] && note "$msg"
    done < <(php -r '
      $j = json_decode(file_get_contents($argv[1]), true);
      foreach (["require", "require-dev"] as $sec) {
        foreach ($j[$sec] ?? [] as $pkg => $c) {
          // packs and contracts are versioned on their own
          if (str_starts_with($pkg, "symfony/") && !preg_match("/polyfill|-pack$|-contracts$/", $pkg) && $c !== $argv[2]) {
            echo "$sec $pkg = \"$c\" (expected \"$argv[2]\")\n";
          }
        }
      }
    ' "$cj" "$REQUIRED_SYMFONY")
    if is_library "$b"; then
      php -r '$j = json_decode(file_get_contents($argv[1]), true); foreach ($j["require"] ?? [] as $p => $c) { if (str_starts_with($p, "symfony/")) { exit(1); } }' "$cj" \
        || note "library requires a symfony/* package at runtime"
    fi
    # No "version" field (Packagist derives it from the VCS tag).
    composer_get "$cj" "version" >/dev/null && note 'composer.json must not define a "version" field'
    # minimum-stability / prefer-stable / sort-packages.
    [ "$(composer_get "$cj" "minimum-stability")" = "stable" ] || note 'minimum-stability is not "stable"'
    [ "$(composer_get "$cj" "prefer-stable")" = "1" ] || note "prefer-stable is not true"
    [ "$(composer_get "$cj" "config.sort-packages")" = "1" ] || note "config.sort-packages is not true"
    # Required composer scripts.
    for s in "${REQUIRED_SCRIPTS[@]}"; do
      composer_get "$cj" "scripts.$s" >/dev/null || note "missing composer script: $s"
    done
    for s in "${DESCRIBED_SCRIPTS[@]}"; do
      composer_get "$cj" "scripts-descriptions.$s" >/dev/null || note "missing scripts-descriptions entry: $s"
    done
    [ "$(composer_get "$cj" "scripts.hooks")" = "git config core.hooksPath .githooks" ] \
      || note 'composer script "hooks" must be "git config core.hooksPath .githooks"'

    # PHP floor, and the language level of Rector / PHPStan that goes with it.
    want_php="$REQUIRED_PHP"
    for o in ${PHP_OVERRIDES[@]+"${PHP_OVERRIDES[@]}"}; do
      [ "${o%%|*}" = "$b" ] && want_php="${o#*|}"
    done
    have_php="$(composer_get "$cj" "require.php")"
    [ "$have_php" = "$want_php" ] || note "require php = '$have_php' (expected '$want_php')"
    ver="${want_php#>=}"                 # 8.3
    set_name="php${ver/./}"              # php83
    phpstan_min="${ver/./0}00"           # 80300
    grep -qE "withPhpSets\($set_name:[[:space:]]*true\)" "$dir/rector.php" 2>/dev/null \
      || note "rector.php: withPhpSets($set_name: true) expected for PHP $want_php"
    # PHPStan analyses the whole supported range (floor .. newest CI PHP), so
    # syntax newer than the floor is reported: phpVersion: {min: .., max: ..}.
    grep -qE "^[[:space:]]+min:[[:space:]]*$phpstan_min[[:space:]]*$" "$dir/phpstan.dist.neon" 2>/dev/null \
      && grep -qE "^[[:space:]]+max:[[:space:]]*$PHPSTAN_MAX[[:space:]]*$" "$dir/phpstan.dist.neon" 2>/dev/null \
      || note "phpstan.dist.neon: phpVersion range {min: $phpstan_min, max: $PHPSTAN_MAX} expected for PHP $want_php"
    # Changelog: after a release the top section is an (empty) Unreleased again.
    first_section="$(grep -m1 '^## \[' "$dir/CHANGELOG.md" 2>/dev/null)"
    [ "$first_section" = "## [Unreleased]" ] \
      || note "CHANGELOG.md: top section must be '## [Unreleased]' (found '$first_section')"
    # Pinned dev-tool versions.
    for entry in "${REQUIRED_DEV[@]}"; do
      pkg="${entry%%=*}"
      want="${entry#*=}"
      for o in ${DEV_OVERRIDES[@]+"${DEV_OVERRIDES[@]}"}; do
        [ "${o%%|*}" = "$b" ] && [ "$(o2="${o#*|}"; echo "${o2%%=*}")" = "$pkg" ] && want="${o#*=}"
      done
      have="$(composer_get "$cj" "require-dev.$pkg")"
      [ "$have" = "$want" ] || note "require-dev $pkg = '$have' (expected '$want')"
    done
  fi
done

echo
if [ "$fail" -ne 0 ]; then
  printf '\033[31mdrift-lint: drift detected.\033[0m\n'
  exit 1
fi
printf '\033[32mdrift-lint: all packages aligned with the gold standard.\033[0m\n'
