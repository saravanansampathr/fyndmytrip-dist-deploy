#!/bin/bash
# Build the upload files for one release from the repo's frontend/ and backend/.
#   bash make_release.sh <label> <previous-site-dir-demo> [<previous-site-dir-live>]
# Makes, in /home/user/rel:
#   site-demo-<label>.zip  changed files for ~/demo.fyndmytrip.com + site-demo.sha256 (every file)
#   site-live-<label>.zip  same for ~/fyndmytrip.com (only when a previous live dir is given)
#   api-<label>.zip        backend app config database resources routes (no .env, no vendor)
#   site-demo-<label>/ site-live-<label>/  the full sites, for the next delta
set -euo pipefail
L=$1; PREV_DEMO=$2; PREV_LIVE=${3:-}
REPO=/home/user/fyndmytrip-dist-deploy; R=/home/user/rel
build_site() { # profile prevdir
  local P=$1 PREV=$2 D=$R/site-$1-$L
  rm -rf "$D"; cp -a "$REPO/frontend" "$D"
  python3 "$REPO/tools/domains/retarget.py" "$D" --profile "$P" >/dev/null
  (cd "$D" && find . -type f ! -name "site-$P.sha256" | sed 's|^\./||' | sort | xargs sha256sum > "site-$P.sha256")
  (cd "$D" && find . -type f ! -name "site-$P.sha256" | sed 's|^\./||' | sort | while read -r f; do
     if [ ! -f "$PREV/$f" ] || ! cmp -s "$f" "$PREV/$f"; then echo "$f"; fi; done) > "$R/site-$P-$L.delta"
  rm -f "$R/site-$P-$L.zip"
  (cd "$D" && zip -q "$R/site-$P-$L.zip" $(cat "$R/site-$P-$L.delta") "site-$P.sha256")
  echo "site-$P-$L.zip: $(wc -l < "$R/site-$P-$L.delta") changed files, $(du -h "$R/site-$P-$L.zip" | cut -f1)"
}
build_site demo "$PREV_DEMO"
[ -n "$PREV_LIVE" ] && build_site live "$PREV_LIVE"
rm -f "$R/api-$L.zip"
(cd "$REPO/backend" && zip -q -r "$R/api-$L.zip" app config database resources routes -x '*.env' -x '*/.DS_Store')
echo "api-$L.zip: $(du -h "$R/api-$L.zip" | cut -f1)"
