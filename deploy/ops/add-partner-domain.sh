#!/bin/bash
# Finish a white-label partner's domain after it is added in cPanel (docs/deploy/PARTNER_DOMAINS.md).
# Checks the A record, checks cPanel serves the domain from the right website folder, requests the
# certificate and waits for it. Read-only apart from asking AutoSSL to run.
#
#   bash ~/deploy-uploads/ops/add-partner-domain.sh book.acmetravel.com demo|live
#
# (This cPanel's terminal can't create domains: its command-line API2 is missing, so adding the
#  domain stays one form in cPanel > Domains > Create A New Domain.)
set -uo pipefail
IP=103.86.176.168
D=$(echo "${1:-}" | tr 'A-Z' 'a-z' | sed -e 's#^https\?://##' -e 's#/.*##' -e 's/^www\.//')
case "${2:-}" in demo) ROOT=demo.fyndmytrip.com;; live) ROOT=fyndmytrip.com;; *) echo "usage: $0 <domain> demo|live"; exit 1;; esac
[[ "$D" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]] || { echo "Give a domain like book.acmetravel.com"; exit 1; }
case "$D" in *fyndmytrip.com|*fyndmytrip.in) echo "$D is our own domain: choose Subdomain of .fyndmytrip.com in the portal instead"; exit 1;; esac

certok() {
  local pem; pem=$(echo | timeout 10 openssl s_client -connect "$D:443" -servername "$D" 2>/dev/null | openssl x509 2>/dev/null) || return 1
  echo "$pem" | openssl x509 -noout -checkend 0 >/dev/null 2>&1 && echo "$pem" | openssl x509 -noout -checkhost "$D" 2>/dev/null | grep -q "does match"
}

# 1. DNS
A=$(dig +short A "$D" @1.1.1.1 | tail -1)
if [ "$A" != "$IP" ]; then
  echo "1 DNS   STOP: $D points to '${A:-nothing}'. Add an A record to $IP (grey cloud on Cloudflare), wait a few minutes, run again."
  exit 1
fi
echo "1 DNS   OK: $D points here"

# 2. cPanel serves it from the website folder
DOCROOT=$(uapi --output=json DomainInfo single_domain_data domain="$D" 2>/dev/null | python3 -c "import sys,json
try: print((json.load(sys.stdin).get('result',{}).get('data') or {}).get('documentroot',''))
except Exception: print('')")
if [ -z "$DOCROOT" ]; then
  echo "2 cPanel STOP: $D is not added yet. cPanel > Domains > Create A New Domain:"
  echo "         Domain $D, untick Share document root, Document Root $ROOT, Submit. Then run this again."
  exit 1
fi
if [ "$DOCROOT" != "$HOME/$ROOT" ]; then
  echo "2 cPanel STOP: $D is served from $DOCROOT, not ~/$ROOT. cPanel > Domains > $D > Manage: set Document Root to $ROOT."
  exit 1
fi
echo "2 cPanel OK: $D serves ~/$ROOT"

# 3. Certificate
if certok; then echo "3 SSL   OK: certificate valid"; else
  uapi --output=json SSL start_autossl_check >/dev/null 2>&1 && echo "3 SSL   requested; checking every 30 seconds for up to 20 minutes..."
  for i in $(seq 1 40); do certok && break; sleep 30; done
  if certok; then echo "3 SSL   OK: certificate valid"; else
    echo "3 SSL   not issued yet. cPanel > SSL/TLS Status shows why; AutoSSL retries on its own. Run this again later."
    uapi --output=json SSL get_autossl_problems 2>/dev/null | grep -o "\"problem\":\"[^\"]*$D[^\"]*\"" | head -3
    exit 1
  fi
fi
echo "DONE. Last step in the portal: Tenants > the partner > Site > My own custom domain = $D > Save white-label settings > Verify DNS."
