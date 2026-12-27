#!/usr/bin/env bash
set -euo pipefail

if [[ "${EUID}" -eq 0 ]]; then
  echo "Run this script as the application owner, not as root." >&2
  exit 1
fi

APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PRIVATE_PARENT="$(dirname "$(dirname "$APP_ROOT")")"
SERVICE_DIR="$PRIVATE_PARENT/wa-service"
TEMPLATE_DIR="$APP_ROOT/wa-bridge"
SERVICE_USER="$(id -un)"
PHP_USER="${PHP_BRIDGE_USER:-www-data}"

if [[ "$APP_ROOT" == *" "* || "$SERVICE_DIR" == *" "* ]]; then
  echo "Install paths containing spaces are not supported by this systemd setup." >&2
  exit 1
fi
if ! command -v node >/dev/null 2>&1 || ! command -v npm >/dev/null 2>&1; then
  echo "Node.js 22.18+ and npm are required. Shared hosting without persistent Node processes is not supported." >&2
  exit 1
fi
if ! node -e "const [a,b]=process.versions.node.split('.').map(Number);process.exit(a>22||(a===22&&b>=18)?0:1)"; then
  echo "Node.js 22.18 or later is required by the WhatsApp bridge dependencies and SQLite session store." >&2
  exit 1
fi
if ! command -v systemctl >/dev/null 2>&1; then
  echo "A systemd-enabled VPS or dedicated server is required for automatic startup." >&2
  exit 1
fi
if ! id "$PHP_USER" >/dev/null 2>&1; then
  echo "PHP_BRIDGE_USER '$PHP_USER' does not exist. Set it to the actual PHP-FPM/Apache user." >&2
  exit 1
fi
if ! command -v openssl >/dev/null 2>&1; then
  echo "OpenSSL is required to provision the private bridge token." >&2
  exit 1
fi

PHP_GROUP="$(id -gn "$PHP_USER")"
mkdir -p "$SERVICE_DIR/accounts"
install -m 600 "$TEMPLATE_DIR/server.mjs" "$SERVICE_DIR/server.mjs"
install -m 600 "$TEMPLATE_DIR/package.json" "$SERVICE_DIR/package.json"
install -m 600 "$TEMPLATE_DIR/package-lock.json" "$SERVICE_DIR/package-lock.json"
if [[ -f "$SERVICE_DIR/.token" ]]; then
  if ! grep -Eq '^[a-fA-F0-9]{64}$' "$SERVICE_DIR/.token"; then
    echo "The existing private bridge token is invalid; it was not overwritten." >&2
    exit 1
  fi
else
  umask 077
  openssl rand -hex 32 > "$SERVICE_DIR/.token"
fi

cd "$SERVICE_DIR"
npm install --omit=dev --no-audit --no-fund

chown -R "$SERVICE_USER:$PHP_GROUP" "$SERVICE_DIR"
chmod 750 "$SERVICE_DIR"
chmod 640 "$SERVICE_DIR/.token"
chmod 700 "$SERVICE_DIR/accounts"
find "$SERVICE_DIR/accounts" -mindepth 1 -maxdepth 1 -type d -exec chmod 700 {} \;
find "$SERVICE_DIR/accounts" -type f -exec chmod 600 {} \;

NODE_PATH="$(command -v node)"
UNIT_FILE="/etc/systemd/system/isp-billing-wa-bridge.service"
UNIT_TMP="$(mktemp)"
cat > "$UNIT_TMP" <<EOF
[Unit]
Description=ISP Billing WhatsApp Bridge
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=$SERVICE_USER
Group=$PHP_GROUP
WorkingDirectory=$SERVICE_DIR
Environment=NODE_ENV=production
Environment=WA_BRIDGE_DIR=$SERVICE_DIR
ExecStart=$NODE_PATH $SERVICE_DIR/server.mjs
Restart=always
RestartSec=5
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
PrivateTmp=true
ReadWritePaths=$SERVICE_DIR/accounts

[Install]
WantedBy=multi-user.target
EOF
sudo install -o root -g root -m 644 "$UNIT_TMP" "$UNIT_FILE"
rm -f "$UNIT_TMP"
sudo systemctl daemon-reload
sudo systemctl enable --now isp-billing-wa-bridge.service
sudo systemctl --no-pager --full status isp-billing-wa-bridge.service

echo "Bridge is running persistently. Its token and SQLite sessions are stored outside the webroot."
echo "Open Settings > Connect WhatsApp to scan the QR code."
