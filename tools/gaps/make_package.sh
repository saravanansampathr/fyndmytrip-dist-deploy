#!/bin/bash
# Builds the server package for the TripJack-gaps release (gaps-1 .. gaps-5, staff mailbox).
#   bash tools/gaps/make_package.sh <base-commit> <out-dir>
# <base-commit>: the commit the servers run now (the live line). Everything changed since
# then under backend/ goes in: new files whole (api/, new-api-files.txt), changed files as
# anchored edits (edits-gaps.json, applied by apply_edits.php, so other releases' changes
# to the same files stay). The site part is the patch script, which the server runs on
# its own built site (site/). Tests are not shipped.
set -euo pipefail
BASE=$1; OUT=$2
REPO=$(cd "$(dirname "$0")/../.." && pwd); cd "$REPO"
rm -rf "$OUT"; mkdir -p "$OUT/api" "$OUT/site"
git diff --name-status --no-renames "$BASE" HEAD -- backend | grep -v $'\tbackend/tests/' > /tmp/gaps-changes.txt
: > "$OUT/new-api-files.txt"; MOD=()
while IFS=$'\t' read -r st f; do
  rel=${f#backend/}
  case "$st" in
    A) mkdir -p "$OUT/api/$(dirname "$rel")"; git show "HEAD:$f" > "$OUT/api/$rel"; echo "$rel" >> "$OUT/new-api-files.txt";;
    M) MOD+=("$f");;
    *) echo "unexpected change $st $f: stop"; exit 1;;
  esac
done < /tmp/gaps-changes.txt
python3 tools/deploy/make_anchored_edits.py "$BASE" HEAD "$OUT/edits-gaps.json" "${MOD[@]}"
cp deploy/credit-interest-1/apply_edits.php "$OUT/"
cp tools/gaps/fmt-gaps.src.js tools/gaps/patch_gaps.py tools/release/name_bundle.py "$OUT/site/"
cp tools/gaps/deploy-gaps.sh tools/gaps/HANDOFF.md "$OUT/"
(cd "$OUT" && find . -type f ! -name SHA256SUMS-gaps | sed 's|^\./||' | sort | xargs sha256sum > SHA256SUMS-gaps)
echo "package: $(wc -l < "$OUT/new-api-files.txt") new API files, ${#MOD[@]} changed files ($(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$OUT/edits-gaps.json") edits) -> $OUT"
