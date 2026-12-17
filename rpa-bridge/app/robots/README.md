# Robot handlers

Add one Python module per robot/command in this folder (do NOT start the filename
with `_`, so the bridge auto-loads it on startup).

Example `app/robots/yeid_po_sync.py`:

```python
from app.handlers import robot

@robot("yeid_po_sync")
def run(payload: dict) -> dict:
    params = payload.get("params", {})
    # do the RPA work here (Playwright/Selenium/pyautogui/openpyxl/etc.)
    return {"message": "done", "received": params}
```

The handler name is resolved from, in order:

1. `X-RPA-Robot` header (Laravel sends the history/master robot name)
2. `payload.handler`, `payload.robot`, `payload.command`
3. `payload.params.handler`, `payload.params.robot`
4. `DEFAULT_HANDLER` setting
5. If exactly one handler is registered, that handler

`_template.py` is a copyable example and is ignored by the loader.
