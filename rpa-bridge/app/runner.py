import inspect
import logging
import threading
from concurrent.futures import ThreadPoolExecutor, TimeoutError as FutureTimeoutError
from typing import Any

from app.callback import CallbackClient
from app.handlers import get_handler, resolve_handler_name
from app.settings import Settings
from app.store import RunStore

logger = logging.getLogger("rpa_bridge.runner")


class JobRunner:
    def __init__(
        self,
        settings: Settings,
        store: RunStore,
        callbacks: CallbackClient,
    ):
        self.settings = settings
        self.store = store
        self.callbacks = callbacks
        self.executor = ThreadPoolExecutor(
            max_workers=max(1, settings.max_workers),
            thread_name_prefix="rpa-job",
        )
        self._active_lock = threading.Lock()
        self._active = 0

    def active_count(self) -> int:
        with self._active_lock:
            return self._active

    def submit(
        self,
        run_id: str,
        job_id: str,
        payload: dict[str, Any],
        attempt: int,
        robot_header: str = "",
    ) -> None:
        self.executor.submit(
            self._execute,
            run_id,
            str(job_id),
            payload,
            attempt,
            robot_header,
        )

    def _execute(
        self,
        run_id: str,
        job_id: str,
        payload: dict[str, Any],
        attempt: int,
        robot_header: str,
    ) -> None:
        with self._active_lock:
            self._active += 1

        self.store.mark_running(run_id)

        try:
            handler_name = resolve_handler_name(
                payload,
                robot_header,
                self.settings.default_handler,
            )

            if not handler_name:
                raise RuntimeError(
                    "No handler specified and multiple/no handlers are registered."
                )

            handler = get_handler(handler_name)
            if handler is None:
                raise LookupError(f"Unknown RPA handler: {handler_name}")

            result = self._call_with_timeout(handler, payload)

            self.store.mark_success(run_id, result)
            self.callbacks.send(
                job_id,
                {
                    "job_id": job_id,
                    "status": "success",
                    "result": result,
                    "run_id": run_id,
                    "attempt": attempt,
                },
            )
        except Exception as exc:  # noqa: BLE001 - report any handler failure
            logger.exception("RPA job %s failed (run %s)", job_id, run_id)
            error = f"{type(exc).__name__}: {exc}"
            self.store.mark_failed(run_id, error)
            self.callbacks.send(
                job_id,
                {
                    "job_id": job_id,
                    "status": "failed",
                    "error": error,
                    "run_id": run_id,
                    "attempt": attempt,
                },
            )
        finally:
            with self._active_lock:
                self._active -= 1

    def _call_with_timeout(self, handler, payload: dict[str, Any]) -> Any:
        timeout = max(0.1, self.settings.handler_timeout_seconds)

        def invoke():
            result = handler(payload)
            if inspect.isawaitable(result):
                import asyncio

                return asyncio.run(result)
            return result

        inner = ThreadPoolExecutor(max_workers=1, thread_name_prefix="rpa-handler")
        future = inner.submit(invoke)
        try:
            return future.result(timeout=timeout)
        except FutureTimeoutError as exc:
            future.cancel()
            raise TimeoutError(
                f"Handler timed out after {timeout} seconds"
            ) from exc
        finally:
            inner.shutdown(wait=False, cancel_futures=True)

    def shutdown(self) -> None:
        self.executor.shutdown(wait=False, cancel_futures=False)
