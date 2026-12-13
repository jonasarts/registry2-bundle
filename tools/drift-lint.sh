#!/usr/bin/env bash
#
# drift-lint — keep the jonasarts Symfony bundles aligned with the registry2
# gold standard. Run it from the container directory that holds all the bundle
# repositories side by side (registry2-bundle is the canonical template):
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
# and exits non-zero on any drift. It is a maintainer tool (cross-repository);
# it is export-ignored and never shipped in the dist.

set -uo pipefail

# Active bundles to check (deprecated ones are intentionally excluded).
BUNDLES=(
  registry2-bundle
  google-authenticator-bundle
  phpqrcode-bundle
  tcpdf2-bundle
)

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
  docs/index.md
  docs/test.md
)

# Process docs that must NOT exist (deleted in Phase 3 / decision D).
FORBIDDEN_FILES=(
  MODERNIZATION.md
  EXECUTION_PLAN.md
  docs/MODERNIZATION.md
  docs/EXECUTION_PLAN.md
  docs/changes.md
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

# Documented per-bundle deviations from REQUIRED_DEV: "bundle|package=constraint".
# tcpdf2-bundle stays on PHP 8.2 (see PHP_OVERRIDES), and PHPUnit 12+ needs
# PHP 8.3, so it also allows PHPUnit 11 (see its rector.php / CI matrix).
DEV_OVERRIDES=(
  "tcpdf2-bundle|phpunit/phpunit=^11.0 || ^12.0 || ^13.0"
)

# PHP floor (require.php). Rector's set and PHPStan's phpVersion must match it.
REQUIRED_PHP=">=8.3"

# Documented per-bundle deviations from REQUIRED_PHP: "bundle|constraint".
# tcpdf2-bundle: deliberate, documented in its CLAUDE.md (tc-lib-pdf supports
# PHP 8.2); decided by the maintainer on 2026-11-29.
# Newest PHP in the CI matrix: the upper end of PHPStan's phpVersion range.
PHPSTAN_MAX=80500

PHP_OVERRIDES=(
  "tcpdf2-bundle|>=8.2"
)

# Resolve the container root = parent of this script's bundle.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

fail=0
note() { printf '  \033[31m✗ %s\033[0m\n' "$1"; fail=1; }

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
    [ -e "$dir/$f" ] && note "forbidden process doc present: $f"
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
      foreach (["composer", "composer-require-checker", "composer-unused"] as $t) {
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

  cj="$dir/composer.json"
  if [ -f "$cj" ]; then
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
    for o in "${PHP_OVERRIDES[@]}"; do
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
      for o in "${DEV_OVERRIDES[@]}"; do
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
printf '\033[32mdrift-lint: all bundles aligned with the gold standard.\033[0m\n'
