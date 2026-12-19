#!/bin/bash
# Regenerates the plugin tree from the pinned V1 commit.
#   gen-from-v1.sh               writes ost-workflow-web/{lib,GENERATED-FROM,config...}
#   gen-from-v1.sh --check       regenerates in a scratch dir; fails on drift against the WORKING TREE, on a generated file
#                                that git ignores / does not track (index), and on a stray file under lib/
#   gen-from-v1.sh --check-head  same, but compares against the COMMITTED tree (git HEAD) and requires a clean tree
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; PLUGIN="$(cd "$HERE/.." && pwd)"; REPO="$(git -C "$HERE" rev-parse --show-toplevel)"
REL="$(python3 -c 'import os,sys;print(os.path.relpath(sys.argv[1],sys.argv[2]))' "$PLUGIN" "$REPO")"
export V1="${V1:-60ad13e}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
python3 "$HERE/gen.py" "$REPO" "$TMP/gen"
mode="${1:-}"
if [ "$mode" = "--check" ] || [ "$mode" = "--check-head" ]; then
  ( cd "$TMP/gen" && find . -type f | sort | sed 's#^\./##' ) > "$TMP/list"
  fail=0
  if [ "$mode" = "--check-head" ]; then
    mkdir -p "$TMP/head"; git -C "$REPO" archive HEAD -- "$REL" | tar -x -C "$TMP/head"; SRC="$TMP/head/$REL"
    st="$(git -C "$REPO" status --porcelain --ignored -- "$REL" | grep -v ' '"$REL"'/dist/$' || true)"
    [ -z "$st" ] || { echo "NOT CLEAN (commit or remove first):"; echo "$st"; fail=1; }
  else SRC="$PLUGIN"; fi
  while read -r f; do
    git -C "$REPO" ls-files --error-unmatch -- "$REL/$f" >/dev/null 2>&1 || { echo "UNTRACKED/IGNORED (would be missing from a commit): $f"; fail=1; }
    cmp -s "$TMP/gen/$f" "$SRC/$f" || { echo "DRIFT: $f"; fail=1; }
  done < "$TMP/list"
  # no stray file under lib/ that the generator does not produce (committed or on disk)
  { if [ "$mode" = "--check-head" ]; then git -C "$REPO" ls-tree -r --name-only HEAD -- "$REL/lib" | sed "s#^$REL/##"; else ( cd "$PLUGIN" && find lib -type f ); fi; } \
    | while read -r f; do grep -qxF "$f" "$TMP/list" || echo "STRAY: $f"; done > "$TMP/stray"
  [ -s "$TMP/stray" ] && { cat "$TMP/stray"; fail=1; }
  [ $fail -eq 0 ] && echo "gen-check ($mode): OK (regenerate == $([ "$mode" = "--check-head" ] && echo committed HEAD || echo working) tree, all generated files tracked, V1 $V1)" || { echo "gen-check: FAILED"; exit 1; }
else
  rm -rf "$PLUGIN/lib"
  cp -R "$TMP/gen/." "$PLUGIN/"
  echo "generated into $PLUGIN (V1 $V1): $(find "$PLUGIN/lib" -name '*.php' | wc -l | tr -d ' ') php files, $(cat $(find "$PLUGIN/lib" -name '*.php') | wc -l | tr -d ' ') lines"
fi
