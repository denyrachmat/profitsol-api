import json
import logging
import time
from typing import Any

import httpx

from app.security import build_callback_headers
from app.settings import Settings

logger = logging.getLogger("rpa_bridge.callback")


class CallbackClient:
    def __init__(self, settings: Settings):
        self.settings = settings

    def send(self, job_id: str, payload: dict[str, Any]) -> bool:
        base_url = self.settings.laravel_base_url.strip().rstrip("/")
        if not base_url:
            logger.warning(
                "LARAVEL_BASE_URL is not configured; skipping callback for job %s",
                job_id,
            )
            return False

        url = base_url + self.settings.callback_path.format(job_id=job_id)
        body = json.dumps(payload, default=str).encode("utf-8")
        headers = build_callback_headers(self.settings.callback_key, body)

        max_attempts = max(1, self.settings.callback_max_attempts)
        last_error = ""

        for attempt in range(1, max_attempts + 1):
            try:
                response = httpx.post(
                    url,
                    content=body,
                    headers=headers,
                    timeout=max(1.0, self.settings.callback_timeout_seconds),
                )
                if 200 <= response.status_code < 300:
                    return True
                last_error = f"HTTP {response.status_code}: {response.text[:300]}"
            except httpx.HTTPError as exc:
                last_error = str(exc)

            logger.warning(
                "Callback attempt %s/%s failed for job %s: %s",
                attempt,
                max_attempts,
                job_id,
                last_error,
            )

            if attempt < max_attempts:
                time.sleep(max(0.0, self.settings.callback_backoff_seconds) * attempt)

        logger.error("Callback failed permanently for job %s: %s", job_id, last_error)
        return False
