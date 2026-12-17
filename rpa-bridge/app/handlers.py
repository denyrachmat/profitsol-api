from collections.abc import Callable
from typing import Any

Handler = Callable[[dict[str, Any]], Any]

_HANDLERS: dict[str, Handler] = {}


def robot(name: str):
    """Decorator to register a handler under a robot/handler name."""

    def decorator(func: Handler) -> Handler:
        _HANDLERS[name] = func
        return func

    return decorator


def register_handler(name: str, func: Handler) -> None:
    _HANDLERS[name] = func


def unregister_handler(name: str) -> None:
    _HANDLERS.pop(name, None)


def get_handler(name: str) -> Handler | None:
    return _HANDLERS.get(name)


def list_handlers() -> list[str]:
    return sorted(_HANDLERS.keys())


def load_robot_modules() -> None:
    """Import every non-private module inside app/robots so decorators run."""
    import importlib
    import pkgutil

    import app.robots as robots_pkg

    for module in pkgutil.iter_modules(robots_pkg.__path__):
        if module.name.startswith("_"):
            continue
        importlib.import_module(f"app.robots.{module.name}")


def resolve_handler_name(
    payload: dict[str, Any],
    robot_header: str,
    default_handler: str,
) -> str | None:
    params = payload.get("params") if isinstance(payload.get("params"), dict) else {}

    candidates = [
        robot_header,
        payload.get("handler"),
        payload.get("robot"),
        payload.get("command"),
        params.get("handler"),
        params.get("robot"),
        default_handler,
    ]

    for candidate in candidates:
        if isinstance(candidate, str) and candidate.strip():
            return candidate.strip()

    handlers = list_handlers()
    if len(handlers) == 1:
        return handlers[0]

    return None
