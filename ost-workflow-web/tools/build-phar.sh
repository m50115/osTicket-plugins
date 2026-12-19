#!/bin/bash
# Builds dist/ost-workflow-web.phar (+ .sha256 + build.json). The git commit is stamped into Build::SHA in a scratch copy
# (the working tree is never modified). Runs ci-check first and refuses to build on failure. Never touches ost-workflow.phar.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; PLUGIN="$(cd "$HERE/.." && pwd)"; REPO="$(git -C "$HERE" rev-parse --show-toplevel)"
PHP80="${PHP80:-$HOME/development/ost-prod/php80/bin/php}"; [ -x "$PHP80" ] || PHP80=php
"$HERE/ci-check.sh" >/dev/null || { "$HERE/ci-check.sh"; echo "refusing to build: ci-check failed"; exit 1; }
SHA="$(git -C "$REPO" rev-parse --short=12 HEAD)"; DIRTY=""
[ -n "$(git -C "$REPO" status --porcelain -- ost-workflow-web)" ] && DIRTY="-dirty"
VER="$(grep -o "'version' *=> *'[^']*'" "$PLUGIN/plugin.php" | sed "s/.*'\(.*\)'/\1/")"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/ost-workflow-web"
rsync -a --exclude tools --exclude dist --exclude '*.phar' "$PLUGIN/" "$TMP/ost-workflow-web/"
cp "$REPO/make.php" "$TMP/make.php"; [ -d "$REPO/lib" ] && cp -R "$REPO/lib" "$TMP/lib"
sed -i '' "s/const SHA = 'dev';/const SHA = '$SHA$DIRTY';/" "$TMP/ost-workflow-web/lib/OstWorkflowWeb/Build.php"
grep -q "const SHA = '$SHA$DIRTY'" "$TMP/ost-workflow-web/lib/OstWorkflowWeb/Build.php" || { echo "could not stamp build_sha"; exit 1; }
( cd "$TMP" && "$PHP80" -dphar.readonly=0 make.php build ost-workflow-web >/dev/null 2>&1 || true )
[ -f "$TMP/ost-workflow-web.phar" ] || { echo "build failed"; exit 1; }
mkdir -p "$PLUGIN/dist"; cp "$TMP/ost-workflow-web.phar" "$PLUGIN/dist/ost-workflow-web.phar"
( cd "$PLUGIN/dist" && shasum -a 256 ost-workflow-web.phar > ost-workflow-web.phar.sha256 )
printf '{"plugin_version":"%s","build_sha":"%s%s","built":"%s","php":"%s"}\n' "$VER" "$SHA" "$DIRTY" "$(date -u +%FT%TZ)" "$("$PHP80" -r 'echo PHP_VERSION;')" > "$PLUGIN/dist/build.json"
"$HERE/ci-check.sh" "$PLUGIN/dist/ost-workflow-web.phar" | sed -n '/^phar/,$p'
echo "built: $PLUGIN/dist/ost-workflow-web.phar  ($(cat "$PLUGIN/dist/build.json"))"
