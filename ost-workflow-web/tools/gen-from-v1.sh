#!/bin/bash
# Regenerates the plugin tree from the pinned V1 commit.  gen-from-v1.sh            -> writes ost-workflow-web/{lib,config...}
#                                                         gen-from-v1.sh --check    -> regenerates in a scratch dir and fails on any drift
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; PLUGIN="$(cd "$HERE/.." && pwd)"; REPO="$(git -C "$HERE" rev-parse --show-toplevel)"
export V1="${V1:-60ad13e}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
python3 "$HERE/gen.py" "$REPO" "$TMP/gen"
if [ "${1:-}" = "--check" ]; then
  # the committed tree = generated files + hand-written ones (tools/, README, docs): compare only what the generator owns
  ( cd "$TMP/gen" && find . -type f | sort ) > "$TMP/list"
  fail=0
  while read -r f; do
    cmp -s "$TMP/gen/$f" "$PLUGIN/$f" || { echo "DRIFT: $f"; fail=1; }
  done < "$TMP/list"
  # no stray generated-looking file in lib/ that the generator no longer produces
  ( cd "$PLUGIN" && find lib -type f | sort | sed 's#^#./#' ) | while read -r f; do grep -qxF "$f" "$TMP/list" || { echo "STRAY: $f"; exit 1; }; done || fail=1
  [ $fail -eq 0 ] && echo "gen-check: OK (regenerate == committed, V1 $V1)" || { echo "gen-check: FAILED"; exit 1; }
else
  rm -rf "$PLUGIN/lib"
  cp -R "$TMP/gen/." "$PLUGIN/"
  echo "generated into $PLUGIN (V1 $V1): $(find "$PLUGIN/lib" -name '*.php' | wc -l | tr -d ' ') php files, $(cat $(find "$PLUGIN/lib" -name '*.php') | wc -l | tr -d ' ') lines"
fi
