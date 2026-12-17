# RPA Bridge Contract (Laravel <-> Python)

This contract is consumed by the Laravel RPA module and must be implemented by
the Python bridge app. It is versioned with the Phase 0 Laravel fixes.

## Status lifecycle (`portal_rpa_hist.prh_flag`)

| Value | Name | Meaning |
|---|---|---|
| 0 | `pending` | Created / queued / retry requested |
| 1 | `running` | Claimed by a worker and sent to the bridge (or bridge accepted it) |
| 2 | `success` | Completed successfully |
| 3 | `failed` | Failed (eligible for manual/automatic retry) |
| 4 | `cancelled` | Cancelled |

The callback endpoint also accepts a `status` string:
`pending|queued`, `running|processing|started`, `success|succeeded|completed|done|ok`,
`failed|failure|error`, `cancelled|canceled`.

## Laravel -> Python bridge

- Method/URL: `POST {endpoint}` (default `RPA_URL`, e.g. `http://host:5000/run-robot`)
- Endpoint resolution:
  1. If the master row (`portal_rpa_mstr`) has a non-placeholder `prm_host`
     (not empty / `localhost` / `127.0.0.1` / `::1`), use
     `{scheme?}://{prm_host}:{prm_port or RPA_BRIDGE_PORT}/run-robot`.
  2. Otherwise use `RPA_URL` from `.env`.
- Headers:
  - `Accept: application/json`
  - `X-RPA-Job-Id: <portal_rpa_hist.id>`
  - `X-RPA-Attempt: <attempt number, starting at 1>`
  - `X-RPA-Robot: <prh_robotnm or master prm_name>`
  - `X-RPA-Key: <RPA_BRIDGE_KEY>` (only when configured)
- Body: the JSON stored in `portal_rpa_hist.prh_command`, with
  `params.id = <portal_rpa_hist.id>` injected when `params` is an object.
- Expected response: HTTP 2xx within `RPA_TIMEOUT` seconds.
  - `202` / `200` with `{"accepted": true, "run_id": "..."}` means async:
    history stays `running` until a callback arrives.
  - A body with `status: success|completed|done` (or `prh_flag: 2`) marks the
    job successful immediately.
  - A body with `status: failed|error` (or `prh_flag: 3`) marks it failed.
- Timeouts/retries: `RPA_CONNECT_TIMEOUT`, `RPA_TIMEOUT`, `RPA_MAX_ATTEMPTS`,
  `RPA_BACKOFF` (comma-separated seconds). Non-2xx or transport errors are
  retried by the Laravel queue; the job is marked failed after the last attempt.

## Python bridge -> Laravel callback

Preferred endpoint (authenticated by `rpa.callback` middleware):

```
POST /api/rpa/rpaHist/{id}/callback
POST /api/rpa/callback          (job id in body as job_id / prh_id / id)
```

Legacy endpoint (still supported, same auth middleware):

```
PUT /api/rpa/rpaHist/{id}
```

JSON body:

```json
{
  "status": "success",
  "result": "optional result / message",
  "error": "optional error",
  "run_id": "optional bridge run id",
  "attempt": 1,
  "response": "optional raw payload"
}
```

`prh_flag` (0..4) may be sent instead of `status`. `prh_result`, `prh_error`,
`prh_response`, `prh_run_id`, `prh_attempts` are also accepted.

### Authentication (`RPA_CALLBACK_KEY`)

When `RPA_CALLBACK_KEY` is non-empty, every mutating/callback request must send
one of:

- Header `X-RPA-Key: <RPA_CALLBACK_KEY>`
- Headers `X-RPA-Timestamp: <unix seconds>` and
  `X-RPA-Signature: <hex hmac_sha256(timestamp + "." + raw_body, key)>`
  (optional `sha256=` prefix allowed). Timestamps older than `RPA_CALLBACK_TTL`
  are rejected.

When `RPA_CALLBACK_KEY` is empty the middleware allows the request (legacy
behavior for the current Flask app).

## Retry / requeue

- `PUT /api/rpa/rpaHist/{id}` with `prh_flag: 0` (or no flag/result fields)
  requeues a `pending`/`failed` job.
- `POST /api/rpa/rpaHist` creates a new job and dispatches it on `RPA_QUEUE`
  (default `rpa_jobs`) after the current DB transaction commits.

## Python bridge configuration notes

- Bind/run the bridge on the port configured by `RPA_BRIDGE_PORT` (or per-master
  `prm_port` on a different host).
- The bridge should verify incoming `X-RPA-Key` against its copy of
  `RPA_BRIDGE_KEY` and call Laravel with `X-RPA-Key: <RPA_CALLBACK_KEY>` (or an
  HMAC signature). Use the same value for both keys if only one secret is desired.
- The bridge should return `202` quickly and execute asynchronously, then send a
  callback for terminal status. It must be idempotent on `(job_id, attempt)`.
