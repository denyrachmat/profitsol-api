# RPA Bridge (Python)

FastAPI bridge implementing `docs/RPA_BRIDGE_CONTRACT.md` for the Laravel
`stx-api` RPA module.

## Features

- `POST /run-robot` (push mode, compatible with the existing Flask endpoint)
- Returns `202` immediately with `run_id`; executes robot handlers in the
  background with a configurable timeout and worker pool
- Optional inbound auth via `X-RPA-Key` (`BRIDGE_KEY`)
- Signed callbacks to Laravel (`/api/rpa/rpaHist/{job_id}/callback`) with
  retries/backoff
- SQLite audit store (`runs.sqlite3`) + `GET /runs/{run_id}` + `GET /health`
- Configurable port via `.env` / `setup.ps1` (or `BRIDGE_PORT` env var)

## Setup (Windows PowerShell)

```powershell
cd D:\website\rpa-bridge
.\setup.ps1
```

Or manually:

```powershell
python -m venv .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
Copy-Item .env.example .env
# edit .env: BRIDGE_PORT, LARAVEL_BASE_URL, BRIDGE_KEY, CALLBACK_KEY
.\.venv\Scripts\python.exe run_bridge.py
```

Laravel `.env` settings to match:

```env
RPA_URL=http://192.168.100.32:5000/run-robot
RPA_BRIDGE_KEY=<same as bridge BRIDGE_KEY>
RPA_CALLBACK_KEY=<same as bridge CALLBACK_KEY>
```

## Setup on Ubuntu / Linux

`*.ps1` is Windows-only by default; use the bash script on Ubuntu/Linux:

```bash
cd /opt/rpa-bridge
chmod +x setup.sh
./setup.sh
# or non-interactive:
./setup.sh --port 5000 --laravel-url "http://stx-api.test" --bridge-key "secret" --callback-key "secret"
./.venv/bin/python run_bridge.py
```

If venv creation fails, install prerequisites:

```bash
sudo apt update
sudo apt install -y python3 python3-venv python3-pip
```

### systemd service

Copy `deploy/rpa-bridge.service` to `/etc/systemd/system/`, adjust `User`,
`Group`, and paths (the template assumes `/opt/rpa-bridge`), then:

```bash
sudo cp deploy/rpa-bridge.service /etc/systemd/system/rpa-bridge.service
sudo systemctl daemon-reload
sudo systemctl enable --now rpa-bridge
sudo systemctl status rpa-bridge
sudo journalctl -u rpa-bridge -f
```

## Adding a robot

Copy `app/robots/_template.py` to `app/robots/<name>.py` and register the
handler with `@robot("<name>")`. See `app/robots/README.md`.

## Tests

```powershell
.\.venv\Scripts\python.exe -m pip install -r requirements-dev.txt
.\.venv\Scripts\python.exe -m pytest
```
