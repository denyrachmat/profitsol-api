import time

from fastapi.testclient import TestClient

from app.handlers import register_handler, unregister_handler
from app.settings import Settings


def make_settings(tmp_path, **overrides) -> Settings:
    data = {
        "run_store_path": str(tmp_path / "runs.sqlite3"),
        "bridge_key": "secret-key",
        "max_workers": 1,
        "laravel_base_url": "",
    }
    data.update(overrides)
    return Settings(_env_file=None, **data)


def wait_for_run(client: TestClient, run_id: str, timeout: float = 5.0) -> dict:
    deadline = time.time() + timeout
    last = None
    while time.time() < deadline:
        response = client.get(f"/runs/{run_id}")
        if response.status_code == 200:
            last = response.json()
            if last.get("status") in ("success", "failed"):
                return last
        time.sleep(0.05)
    raise AssertionError(f"Run {run_id} did not finish in {timeout}s: {last}")
