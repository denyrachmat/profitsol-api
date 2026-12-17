import json
import sqlite3
import threading
from datetime import datetime, timezone
from typing import Any


def utc_now() -> str:
    return datetime.now(timezone.utc).isoformat()


class RunStore:
    """Small SQLite audit store for bridge runs."""

    def __init__(self, path: str):
        self.path = path
        self._lock = threading.Lock()
        self._init_db()

    def _connect(self) -> sqlite3.Connection:
        conn = sqlite3.connect(self.path, timeout=30)
        conn.row_factory = sqlite3.Row
        return conn

    def _init_db(self) -> None:
        with self._lock, self._connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS runs (
                    run_id TEXT PRIMARY KEY,
                    job_id TEXT NOT NULL,
                    robot TEXT,
                    status TEXT NOT NULL,
                    attempt INTEGER NOT NULL DEFAULT 1,
                    payload TEXT,
                    result TEXT,
                    error TEXT,
                    created_at TEXT NOT NULL,
                    started_at TEXT,
                    finished_at TEXT
                )
                """
            )

    def create(
        self,
        run_id: str,
        job_id: str,
        robot: str,
        attempt: int,
        payload: dict[str, Any],
    ) -> None:
        with self._lock, self._connect() as conn:
            conn.execute(
                """
                INSERT INTO runs (run_id, job_id, robot, status, attempt, payload, created_at)
                VALUES (?, ?, ?, 'queued', ?, ?, ?)
                """,
                (
                    run_id,
                    str(job_id),
                    robot,
                    attempt,
                    json.dumps(payload, default=str),
                    utc_now(),
                ),
            )

    def mark_running(self, run_id: str) -> None:
        with self._lock, self._connect() as conn:
            conn.execute(
                "UPDATE runs SET status = 'running', started_at = ? WHERE run_id = ?",
                (utc_now(), run_id),
            )

    def mark_success(self, run_id: str, result: Any) -> None:
        with self._lock, self._connect() as conn:
            conn.execute(
                """
                UPDATE runs
                SET status = 'success', result = ?, error = NULL, finished_at = ?
                WHERE run_id = ?
                """,
                (json.dumps(result, default=str), utc_now(), run_id),
            )

    def mark_failed(self, run_id: str, error: str) -> None:
        with self._lock, self._connect() as conn:
            conn.execute(
                """
                UPDATE runs
                SET status = 'failed', error = ?, finished_at = ?
                WHERE run_id = ?
                """,
                (error, utc_now(), run_id),
            )

    def get(self, run_id: str) -> dict[str, Any] | None:
        with self._connect() as conn:
            row = conn.execute(
                "SELECT * FROM runs WHERE run_id = ?", (run_id,)
            ).fetchone()

        if row is None:
            return None

        data = dict(row)
        for key in ("payload", "result"):
            if data.get(key):
                try:
                    data[key] = json.loads(data[key])
                except (TypeError, ValueError):
                    pass
        return data
