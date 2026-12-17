#!/usr/bin/env bash
set -euo pipefail

# Interactive or flag-driven setup for the STX RPA Bridge on Ubuntu/Linux.
# Usage:
#   ./setup.sh
#   ./setup.sh --port 5000 --laravel-url "http://stx-api.test" --bridge-key "secret" --callback-key "secret"
#   ./setup.sh --skip-install

PORT=""
LARAVEL_BASE_URL=""
BRIDGE_KEY=""
CALLBACK_KEY=""
SKIP_INSTALL=0

usage() {
    sed -n '3,7p' "$0" | sed 's/^# \{0,1\}//'
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --port)
            PORT="${2:-}"
            shift 2
            ;;
        --laravel-url)
            LARAVEL_BASE_URL="${2:-}"
            shift 2
            ;;
        --bridge-key)
            BRIDGE_KEY="${2:-}"
            shift 2
            ;;
        --callback-key)
            CALLBACK_KEY="${2:-}"
            shift 2
            ;;
        --skip-install)
            SKIP_INSTALL=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "Unknown option: $1" >&2
            usage >&2
            exit 1
            ;;
    esac
done

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT"

if [[ -z "$PORT" ]]; then
    read -r -p "Bridge port (default 5000): " answer || true
    PORT="${answer:-5000}"
fi

if ! [[ "$PORT" =~ ^[0-9]+$ ]] || (( PORT < 1 || PORT > 65535 )); then
    echo "Invalid port: $PORT" >&2
    exit 1
fi

if [[ -z "$LARAVEL_BASE_URL" ]]; then
    read -r -p "Laravel base URL (e.g. http://stx-api.test, leave empty to skip callbacks): " LARAVEL_BASE_URL || true
fi

if [[ -z "$BRIDGE_KEY" ]]; then
    read -r -p "BRIDGE_KEY (incoming X-RPA-Key, empty to disable): " BRIDGE_KEY || true
fi

if [[ -z "$CALLBACK_KEY" ]]; then
    read -r -p "CALLBACK_KEY (matches Laravel RPA_CALLBACK_KEY, empty if unused): " CALLBACK_KEY || true
fi

cat > "$ROOT/.env" <<EOF
BRIDGE_HOST=0.0.0.0
BRIDGE_PORT=${PORT}
BRIDGE_KEY=${BRIDGE_KEY}
DEFAULT_HANDLER=
HANDLER_TIMEOUT_SECONDS=300
MAX_WORKERS=2
RUN_STORE_PATH=runs.sqlite3
LARAVEL_BASE_URL=${LARAVEL_BASE_URL}
CALLBACK_PATH=/api/rpa/rpaHist/{job_id}/callback
CALLBACK_KEY=${CALLBACK_KEY}
CALLBACK_TIMEOUT_SECONDS=10
CALLBACK_MAX_ATTEMPTS=3
CALLBACK_BACKOFF_SECONDS=2
LOG_LEVEL=INFO
EOF

chmod 600 "$ROOT/.env"
echo "Wrote $ROOT/.env (port $PORT)"

if [[ "$SKIP_INSTALL" -eq 0 ]]; then
    PYTHON_BIN="${PYTHON_BIN:-python3}"
    if ! command -v "$PYTHON_BIN" >/dev/null 2>&1; then
        PYTHON_BIN="python"
    fi
    if ! command -v "$PYTHON_BIN" >/dev/null 2>&1; then
        echo "Python 3 not found. Install it with: sudo apt install python3 python3-venv python3-pip" >&2
        exit 1
    fi

    if [[ ! -d "$ROOT/.venv" ]]; then
        if ! "$PYTHON_BIN" -m venv "$ROOT/.venv"; then
            echo "Failed to create venv. On Ubuntu run: sudo apt install python3-venv python3-pip" >&2
            exit 1
        fi
    fi

    "$ROOT/.venv/bin/python" -m pip install --upgrade pip
    "$ROOT/.venv/bin/python" -m pip install -r "$ROOT/requirements.txt"
    echo "Installed dependencies into $ROOT/.venv"
fi

cat <<EOF

Start the bridge with:
  ./.venv/bin/python run_bridge.py

Or install as a systemd service (copy unit and adjust paths/user):
  sudo cp deploy/rpa-bridge.service /etc/systemd/system/rpa-bridge.service
  sudo systemctl daemon-reload
  sudo systemctl enable --now rpa-bridge
  sudo journalctl -u rpa-bridge -f
EOF
