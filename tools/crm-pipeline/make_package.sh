#!/bin/bash
# Builds the server package for the CRM lead-to-cash release (crm-1).
#   bash tools/crm-pipeline/make_package.sh <base-commit> <out-dir>
# <base-commit>: what the servers run once the TripJack gaps release is on (d707115e, branch
# claude/project-thread-jryv27). Everything changed since then under backend/ goes in: new files
# whole (api/, new-api-files.txt), changed files as anchored edits (edits-crm.json, applied by
# apply_edits.php, so other releases' changes to the same files stay, e.g. the amendment desk).
# The site part is the patch script, which the server runs on its own built site (site/).
# Tests are not shipped.
set -euo pipefail
BASE=$1; OUT=$2
REPO=$(cd "$(dirname "$0")/../.." && pwd); cd "$REPO"
rm -rf "$OUT"; mkdir -p "$OUT/api" "$OUT/site"
git diff --name-status --no-renames "$BASE" HEAD -- backend | grep -v $'\tbackend/tests/' > /tmp/crm-changes.txt
: > "$OUT/new-api-files.txt"; MOD=()
while IFS=$'\t' read -r st f; do
  rel=${f#backend/}
  case "$st" in
    A) mkdir -p "$OUT/api/$(dirname "$rel")"; git show "HEAD:$f" > "$OUT/api/$rel"; echo "$rel" >> "$OUT/new-api-files.txt";;
    M) MOD+=("$f");;
    *) echo "unexpected change $st $f: stop"; exit 1;;
  esac
done < /tmp/crm-changes.txt
python3 tools/deploy/make_anchored_edits.py "$BASE" HEAD "$OUT/edits-crm.json" "${MOD[@]}"
python3 tools/crm-pipeline/split_lead_edit.py "$OUT/edits-crm.json"
cp deploy/credit-interest-1/apply_edits.php "$OUT/"
cp tools/crm-pipeline/fmt-crm.src.js tools/crm-pipeline/patch_crm.py tools/release/name_bundle.py "$OUT/site/"
cp tools/crm-pipeline/deploy-crm.sh tools/crm-pipeline/HANDOFF.md "$OUT/"
(cd "$OUT" && find . -type f ! -name SHA256SUMS-crm | sed 's|^\./||' | sort | xargs sha256sum > SHA256SUMS-crm)
echo "package: $(wc -l < "$OUT/new-api-files.txt") new API files, ${#MOD[@]} changed files ($(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$OUT/edits-crm.json") edits) -> $OUT"
