import logging
import uuid
from contextlib import asynccontextmanager
from typing import Any

from fastapi import Body, FastAPI, Request
from fastapi.responses import JSONResponse

from app.callback import CallbackClient
from app.handlers import list_handlers, load_robot_modules
from app.runner import JobRunner
from app.security import verify_key
from app.settings import Settings, get_settings
from app.store import RunStore

APP_VERSION = "0.1.0"


def create_app(settings: Settings | None = None) -> FastAPI:
    settings = settings or get_settings()
    logging.basicConfig(level=getattr(logging, settings.log_level.upper(), logging.INFO))

    load_robot_modules()

    store = RunStore(settings.run_store_path)
    callbacks = CallbackClient(settings)
    runner = JobRunner(settings, store, callbacks)

    @asynccontextmanager
    async def lifespan(_: FastAPI):
        yield
        runner.shutdown()

    app = FastAPI(title="RPA Bridge", version=APP_VERSION, lifespan=lifespan)
    app.state.settings = settings
    app.state.store = store
    app.state.runner = runner

    @app.get("/health")
    def health() -> dict[str, Any]:
        return {
            "status": "ok",
            "version": APP_VERSION,
            "bridge_port": settings.bridge_port,
            "handlers": list_handlers(),
            "default_handler": settings.default_handler,
            "active_jobs": runner.active_count(),
        }

    @app.post("/run-robot")
    def run_robot(
        request: Request,
        payload: dict[str, Any] = Body(...),
    ) -> JSONResponse:
        provided_key = request.headers.get("X-RPA-Key", "")
        if settings.bridge_key and not verify_key(provided_key, settings.bridge_key):
            return JSONResponse(
                {"accepted": False, "error": "Unauthorized RPA request."},
                status_code=401,
            )

        params = payload.get("params") if isinstance(payload.get("params"), dict) else {}
        job_id = (
            request.headers.get("X-RPA-Job-Id")
            or payload.get("job_id")
            or params.get("id")
            or payload.get("id")
        )

        if job_id is None or str(job_id).strip() == "":
            return JSONResponse(
                {"accepted": False, "error": "job id is required."},
                status_code=422,
            )

        try:
            attempt = int(request.headers.get("X-RPA-Attempt", payload.get("attempt", 1)))
        except (TypeError, ValueError):
            attempt = 1

        run_id = uuid.uuid4().hex
        robot_header = request.headers.get("X-RPA-Robot", "")

        store.create(
            run_id=run_id,
            job_id=str(job_id),
            robot=robot_header or str(payload.get("handler") or payload.get("robot") or ""),
            attempt=max(1, attempt),
            payload=payload,
        )

        runner.submit(
            run_id=run_id,
            job_id=str(job_id),
            payload=payload,
            attempt=max(1, attempt),
            robot_header=robot_header,
        )

        return JSONResponse(
            {
                "accepted": True,
                "run_id": run_id,
                "job_id": job_id,
                "status": "accepted",
            },
            status_code=202,
        )

    @app.get("/runs/{run_id}")
    def get_run(request: Request, run_id: str) -> JSONResponse:
        data = request.app.state.store.get(run_id)
        if data is None:
            return JSONResponse({"error": "run not found"}, status_code=404)
        return JSONResponse(data)

    return app


app = create_app()
