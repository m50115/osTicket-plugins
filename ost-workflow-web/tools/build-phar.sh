#!/bin/bash
# Builds dist/ost-workflow-web-v<version>-<sha12>.phar (+ .sha256 + build.json) from `git archive HEAD` (what is committed,
# nothing else). The commit is stamped into Build::SHA in the scratch copy. The tree must be clean (git status --porcelain
# --ignored, dist/ excepted) or the build refuses; ALLOW_DIRTY=1 builds from the working tree and stamps "<sha>-dirty".
# Runs ci-check first (CI_HEAD=1 when clean). Never touches ost-workflow.phar. dist/ is for the build, never in a commit.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; PLUGIN="$(cd "$HERE/.." && pwd)"; REPO="$(git -C "$HERE" rev-parse --show-toplevel)"
REL="$(python3 -c 'import os,sys;print(os.path.relpath(sys.argv[1],sys.argv[2]))' "$PLUGIN" "$REPO")"
PHP80="${PHP80:-$HOME/development/ost-prod/php80/bin/php}"; [ -x "$PHP80" ] || PHP80=php
SHA="$(git -C "$REPO" rev-parse --short=12 HEAD)"
ST="$(git -C "$REPO" status --porcelain --ignored -- "$REL" | grep -v " $REL/dist/\$" || true)"; DIRTY=""
if [ -n "$ST" ]; then
  [ "${ALLOW_DIRTY:-}" = "1" ] || { echo "refusing to build: the tree is not clean (commit first, or ALLOW_DIRTY=1 for a -dirty build):"; echo "$ST"; exit 1; }
  DIRTY="-dirty"
fi
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/src" "$TMP/b"
if [ -z "$DIRTY" ]; then git -C "$REPO" archive HEAD -- "$REL" | tar -x -C "$TMP/src"; SRC="$TMP/src/$REL"
else SRC="$TMP/src/w"; mkdir -p "$SRC"; ( cd "$PLUGIN" && git ls-files -co --exclude-standard | grep -v '^dist/' | rsync -a --files-from=- ./ "$SRC/" ); fi
CI_HEAD="$([ -z "$DIRTY" ] && echo 1 || echo 0)" "$HERE/ci-check.sh" >/dev/null || { CI_HEAD="$([ -z "$DIRTY" ] && echo 1 || echo 0)" "$HERE/ci-check.sh"; echo "refusing to build: ci-check failed"; exit 1; }
VER="$(grep -o "'version' *=> *'[^']*'" "$SRC/plugin.php" | sed "s/.*'\(.*\)'/\1/")"
mkdir -p "$TMP/b/ost-workflow-web"
rsync -a --exclude tools --exclude dist --exclude '*.phar' "$SRC/" "$TMP/b/ost-workflow-web/"
cp "$REPO/make.php" "$TMP/b/make.php"; [ -d "$REPO/lib" ] && cp -R "$REPO/lib" "$TMP/b/lib" || true
sed -i '' "s/const SHA = 'dev';/const SHA = '$SHA$DIRTY';/" "$TMP/b/ost-workflow-web/lib/OstWorkflowWeb/Build.php"
grep -q "const SHA = '$SHA$DIRTY'" "$TMP/b/ost-workflow-web/lib/OstWorkflowWeb/Build.php" || { echo "could not stamp build_sha"; exit 1; }
grep -q "const VERSION = '$VER'" "$TMP/b/ost-workflow-web/lib/OstWorkflowWeb/Build.php" || { echo "Build::VERSION != manifest version $VER"; exit 1; }
( cd "$TMP/b" && "$PHP80" -dphar.readonly=0 make.php build ost-workflow-web >/dev/null 2>&1 || true )
[ -f "$TMP/b/ost-workflow-web.phar" ] || { echo "build failed"; exit 1; }
NAME="ost-workflow-web-v$VER-$SHA$DIRTY.phar"
mkdir -p "$PLUGIN/dist"; rm -f "$PLUGIN"/dist/*; cp "$TMP/b/ost-workflow-web.phar" "$PLUGIN/dist/$NAME"
( cd "$PLUGIN/dist" && shasum -a 256 "$NAME" > "$NAME.sha256" )
printf '{"plugin_version":"%s","build_sha":"%s%s","file":"%s","built":"%s","php":"%s"}\n' "$VER" "$SHA" "$DIRTY" "$NAME" "$(date -u +%FT%TZ)" "$("$PHP80" -r 'echo PHP_VERSION;')" > "$PLUGIN/dist/build.json"
"$HERE/ci-check.sh" "$PLUGIN/dist/$NAME" | sed -n '/^phar/,$p'
echo "built: $PLUGIN/dist/$NAME  ($(cat "$PLUGIN/dist/build.json"))"
