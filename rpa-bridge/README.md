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

## Adding a robot

Copy `app/robots/_template.py` to `app/robots/<name>.py` and register the
handler with `@robot("<name>")`. See `app/robots/README.md`.

## Tests

```powershell
.\.venv\Scripts\python.exe -m pip install -r requirements-dev.txt
.\.venv\Scripts\python.exe -m pytest
```
