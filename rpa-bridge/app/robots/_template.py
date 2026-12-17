"""Copy this file to app/robots/<your_robot>.py and edit it.

Files starting with an underscore are ignored by the auto-loader.
"""

from typing import Any

from app.handlers import robot


@robot("example_robot")
def run(payload: dict[str, Any]) -> dict[str, Any]:
    params = payload.get("params", {})
    return {
        "message": "Replace this template with real robot logic.",
        "job_id": params.get("id"),
        "received": params,
    }
