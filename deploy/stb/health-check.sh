#!/usr/bin/env bash
set -u

APP_DIR="${APP_DIR:-/opt/agnishopbjm}"
BACKEND_DIR="${BACKEND_DIR:-$APP_DIR/backend}"
SUPERVISOR_PROGRAM="${STB_SUPERVISOR_PROGRAM:-agnishop-worker}"
SUPERVISOR_PROGRAMS="${STB_SUPERVISOR_PROGRAMS:-$SUPERVISOR_PROGRAM agnishop-api}"
STB_API_HEALTH_URL="${STB_API_HEALTH_URL:-http://127.0.0.1:8088/api/health}"
EXIT_CODE=0

ok() { printf "[OK] %s\n" "$1"; }
warn() { printf "[WARN] %s\n" "$1"; EXIT_CODE=1; }

if command -v php >/dev/null 2>&1; then
  ok "PHP available: $(php -v | head -n 1)"
else
  warn "PHP is not available"
fi

if [ -d "$BACKEND_DIR" ]; then
  ok "Backend directory exists: $BACKEND_DIR"
else
  warn "Backend directory missing: $BACKEND_DIR"
fi

if [ -f "$BACKEND_DIR/.env" ]; then
  ok ".env exists"
else
  warn ".env missing"
fi

if [ -d "$BACKEND_DIR" ] && [ -f "$BACKEND_DIR/artisan" ]; then
  cd "$BACKEND_DIR" || exit 1
  mkdir -p storage/framework/cache/data storage/logs bootstrap/cache 2>/dev/null || true
  if [ -w storage/framework/cache/data ] && [ -w storage/logs ] && [ -w bootstrap/cache ]; then
    ok "Laravel writable directories are writable"
  else
    warn "Laravel writable directories are not writable by $(id -un). Run deploy/stb/fix-permissions.sh"
  fi

  if php artisan agnishop:runtime-status --json >/tmp/agnishop-stb-status.json 2>/tmp/agnishop-stb-status.err; then
    ok "Database connection and runtime status OK"
    LAST_ORDER_SYNC="$(php -r '$j=json_decode(file_get_contents("/tmp/agnishop-stb-status.json"), true); echo $j["last_order_sync_at"] ?? "-";')"
    ok "Last sync order: $LAST_ORDER_SYNC"
  else
    warn "Database/runtime status failed: $(cat /tmp/agnishop-stb-status.err)"
  fi
fi

if command -v supervisorctl >/dev/null 2>&1; then
  if [ -d /var/log/supervisor ]; then
    ok "Supervisor log directory exists"
  else
    warn "Supervisor log directory missing: /var/log/supervisor"
  fi

  for PROGRAM in $SUPERVISOR_PROGRAMS; do
    SUPERVISOR_STATUS="$(supervisorctl status "$PROGRAM" 2>&1 || true)"
    if printf "%s" "$SUPERVISOR_STATUS" | grep -q "RUNNING"; then
      ok "Supervisor program running: $SUPERVISOR_STATUS"
    else
      warn "Supervisor program not running: $SUPERVISOR_STATUS"
    fi
  done
else
  warn "supervisorctl not available"
fi

if command -v systemctl >/dev/null 2>&1; then
  if systemctl is-active --quiet cron; then
    ok "cron service active"
  else
    warn "cron service not active"
  fi

  if systemctl is-active --quiet supervisor; then
    ok "supervisor service active"
  else
    warn "supervisor service not active"
  fi
fi

if [ -f /etc/cron.d/agnishop-scheduler ] && grep -q "schedule:run" /etc/cron.d/agnishop-scheduler; then
  ok "Cron scheduler installed"
else
  warn "Cron scheduler not installed"
fi

if command -v supervisorctl >/dev/null 2>&1 && supervisorctl status agnishop-scheduler 2>&1 | grep -q "RUNNING"; then
  warn "Duplicate Supervisor scheduler is running; remove agnishop-scheduler.conf"
else
  ok "No duplicate Supervisor scheduler"
fi

if command -v curl >/dev/null 2>&1; then
  if curl -fsS "$STB_API_HEALTH_URL" >/tmp/agnishop-api-health.json 2>/tmp/agnishop-api-health.err; then
    ok "STB API health OK: $STB_API_HEALTH_URL"
  else
    warn "STB API health failed: $(cat /tmp/agnishop-api-health.err)"
  fi
else
  warn "curl not available"
fi

if [ -d "$BACKEND_DIR/storage/logs" ]; then
  LOG_MB="$(du -sm "$BACKEND_DIR/storage/logs" 2>/dev/null | awk '{print $1}')"
  if [ "${LOG_MB:-0}" -gt 200 ]; then
    warn "storage/logs is large: ${LOG_MB}MB"
  else
    ok "storage/logs size: ${LOG_MB:-0}MB"
  fi
fi

DISK_USED="$(df -P "$APP_DIR" 2>/dev/null | awk 'NR==2 {gsub("%","",$5); print $5}')"
if [ -n "${DISK_USED:-}" ]; then
  if [ "$DISK_USED" -ge 80 ]; then
    warn "Disk usage high: ${DISK_USED}%"
  else
    ok "Disk usage: ${DISK_USED}%"
  fi
fi

exit "$EXIT_CODE"
