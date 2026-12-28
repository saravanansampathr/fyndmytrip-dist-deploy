#!/bin/bash
# Adds the WhatsApp settings to live .env (only the ones it lacks). Secrets are copied from demo
# or made here, never printed. .env was backed up by apply-live.sh.
# bash ~/walive/env-live.sh ~/fyndmytrip.com/api ~/demo.fyndmytrip.com/api
set -u
LIVE="$1/.env"; DEMO="$2/.env"
add() { grep -q "^$1=" "$LIVE" || { printf '%s=%s\n' "$1" "$2" >> "$LIVE"; echo "ADDED $1"; }; }
copy() { grep -q "^$1=" "$LIVE" && return; v=$(grep "^$1=" "$DEMO" | head -1 | cut -d= -f2-); [ -n "$v" ] && { printf '%s=%s\n' "$1" "$v" >> "$LIVE"; echo "COPIED $1"; } || echo "DEMO-LACKS $1"; }
APP_URL=$(grep '^APP_URL=' "$LIVE" | cut -d= -f2- | tr -d '"' | sed 's#/*$##')
printf '\n# --- WhatsApp CRM (Meta WhatsApp Cloud API), added %s ---\n' "$(date +%F)" >> "$LIVE"
copy WHATSAPP_APP_SECRET; copy META_APP_ID; copy META_ES_CONFIG_ID
add WHATSAPP_VERIFY_TOKEN "$(php -r 'echo bin2hex(random_bytes(20));')"
add WHATSAPP_WEBHOOK_URL "$APP_URL/api/whatsapp/webhook"
add WHATSAPP_TEMPLATE_SITE "https://fyndmytrip.com"
add WHATSAPP_GRAPH_VERSION "v25.0"
add WHATSAPP_INBOX_HOST "wa.fyndmytrip.com"
cd "$1" && php artisan config:clear >/dev/null && php artisan tinker --execute='echo "webhook=".config("whatsapp.webhook_url")." vt_len=".strlen((string)config("whatsapp.verify_token"))." secret=".(config("whatsapp.app_secret")?"set":"MISSING")." app_id=".(config("whatsapp.embedded_signup.app_id")?"set":"missing")."\n";'
echo ENV-LIVE-DONE
