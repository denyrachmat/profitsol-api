# PROMASYS MVP — Backend API Contract

**Status:** Frozen MVP-1 contract  
**Source of truth:** Implemented Cards 7–11 behavior in this repository  
**Contract owner:** Backend (`stx-api`)  
**Frontend target:** `D:\Project\Frontend\STX\stx-new-portal-apps`

This document describes the **actual implemented backend behavior**. It does not describe future Card 12+ features as if they already exist.

---

## 1. Base URL and authentication

Promasys routes live under:

```text
/api/kb
```

Every Promasys route requires:

1. **Sanctum Bearer authentication**
2. **Portal application access for the configured Promasys Portal app code**
3. **Project membership** for project-scoped endpoints

The Portal app identifier is deployment configuration:

```text
PROMASYS_PORTAL_APP_CODE=<portal app code>
```

It is not the Promasys product/module name and must not be hardcoded in Promasys source code. Missing or blank configuration fails explicitly; there is no fallback app code.

Send:

```http
Authorization: Bearer <sanctum-token>
Accept: application/json
```

The authoritative actor is the authenticated Sanctum user. Client-supplied `username`, `reporter`, `created_by`, `updated_by`, `owner`, or similar identity fields are **not authoritative** and cannot change persisted audit identity.

### HTTP status conventions

| Status | Meaning |
|---|---|
| 201 | Not used by Promasys MVP; project/card creation returns `200` |
| 200 | Successful read/mutation using `BaseController` envelope |
| 401 | Unauthenticated |
| 403 | Authenticated but forbidden (Portal app access, project membership, or permission) |
| 404 | Resource not found (controller-level) or Laravel route-model-binding 404 |
| 409 | Business conflict (`errors.code` supplied) |
| 422 | Validation or invalid business input |

**Known current behavior:** `401` uses Laravel’s default unauthenticated JSON envelope and may differ from the `BaseController` envelope used for `403/404/409/422`. This is intentional for MVP and is not refactored by this contract.

---

## 2. Common response envelope

### Success

```json
{
  "status": true,
  "data": {},
  "message": "Data Found !"
}
```

### Validation failure

```json
{
  "status": false,
  "message": "Validation failed.",
  "errors": {
    "field_name": ["Validation message."]
  }
}
```

HTTP `422`.

### Forbidden

```json
{
  "status": false,
  "message": "Forbidden."
}
```

HTTP `403`.

### Business conflict

```json
{
  "status": false,
  "message": "Human-readable message.",
  "errors": {
    "code": "MACHINE_READABLE_CODE"
  }
}
```

HTTP `409` unless explicitly documented otherwise.

> Frontend must key business logic from machine-readable fields such as `errors.code`, never from human-readable message text.

---

## 3. Permission contract

### Project roles

| Role | Meaning |
|---|---|
| `owner` | Project-level administrative control |
| `admin` | Manages stages, labels, members; full card work |
| `member` | Creates/edits/moves/comments on cards |
| `viewer` | Read-only |

### Permission flags

The board response returns flags calculated by `KbPermissionService`:

```text
can_view
can_manage_project
can_manage_stages
can_manage_labels
can_manage_members
can_create_card
can_edit_card
can_move_card
can_comment
```

### Existing role matrix

| Ability | owner | admin | member | viewer |
|---|---|---|---|---|
| `can_view` | yes | yes | yes | yes |
| `can_manage_project` | yes | no | no | no |
| `can_manage_stages` | yes | yes | no | no |
| `can_manage_labels` | yes | yes | no | no |
| `can_manage_members` | yes | yes | no | no |
| `can_create_card` | yes | yes | yes | no |
| `can_edit_card` | yes | yes | yes | no |
| `can_move_card` | yes | yes | yes | no |
| `can_comment` | yes | yes | yes | no |

Frontend must use returned permission flags. Do not duplicate this role matrix in the frontend; the backend remains authoritative even when FE controls are hidden or disabled.

**Note:** Project and card responses expose `permissions` from `KbPermissionService`; those permission objects include a `role` key in project/card payloads. The board response removes `role` from `permissions` and exposes it as `project.role` instead.

---

## 4. Projects

### `GET /api/kb/projects`

Returns active projects where the authenticated actor is a member.

Success `200`:

```json
{
  "status": true,
  "message": "Data Found !",
  "data": [
    {
      "id": 1,
      "code": "PROMA",
      "name": "Promasys",
      "description": "Optional description",
      "mode": "kanban",
      "visibility": "private",
      "owner": "owner_user",
      "is_active": true,
      "settings": {},
      "role": "owner",
      "permissions": {
        "role": "owner",
        "can_view": true,
        "can_create_card": true,
        "can_edit_card": true,
        "can_move_card": true,
        "can_comment": true,
        "can_manage_stages": true,
        "can_manage_labels": true,
        "can_manage_members": true,
        "can_manage_project": true
      },
      "created_at": "2026-11-11T08:00:00.000000Z",
      "updated_at": "2026-11-11T08:00:00.000000Z"
    }
  ]
}
```

### `POST /api/kb/projects`

Request:

```json
{
  "code": "PROMA",
  "name": "Promasys",
  "description": "Optional",
  "visibility": "private",
  "mode": "kanban",
  "settings": {}
}
```

Rules:

- `code` required; uppercase `A–Z/0–9`; length 2–20; unique; normalized uppercase before persistence.
- `code` immutable after creation.
- `name` required, max 150.
- `description` optional.
- `visibility` optional: `private` or `internal`; default `private`.
- `mode` optional: only `kanban` in MVP; default `kanban`.
- `settings` optional array/object.
- Authenticated actor becomes `owner`; the client cannot set `owner`, `created_by`, or `updated_by`.
- Project + owner membership + card sequence are created atomically.

Success `200` returns the project payload with `role: "owner"`.

### `GET /api/kb/projects/{project}`

Any project member may read. Returns the same project payload shape as above.

### `PUT /api/kb/projects/{project}`

Owner only (`can_manage_project`).

Editable:

```json
{
  "name": "Updated name",
  "description": "Updated",
  "visibility": "internal",
  "mode": "kanban",
  "settings": {}
}
```

- `code` is immutable. Sending a different `code` returns `422` with message `Project code is immutable.` Sending the same code is a no-op.
- `is_active`, `owner`, `created_by`, and `updated_by` are server-managed.
- Success `200`; project creation/update return `200`, not `201`.

---

## 5. Members

### `GET /api/kb/projects/{project}/members`

Any project member may read.

```json
{
  "status": true,
  "message": "Data Found !",
  "data": [
    {
      "username": "deny",
      "role": "owner",
      "display_name": "Deny Rachmat",
      "is_owner": true,
      "created_at": "2026-11-11T08:00:00.000000Z"
    }
  ]
}
```

Display names are batch-resolved through `KbUserDirectory`; if a display name cannot be resolved, the username is returned as the fallback.

### `POST /api/kb/projects/{project}/members`

Admin/owner only (`can_manage_members`).

```json
{
  "username": "new_member",
  "role": "member"
}
```

Rules:

- Allowed roles: `admin`, `member`, `viewer`.
- `owner` cannot be assigned through this endpoint; the owner is established at project creation.
- Username must be an active authoritative Portal user.
- Username must not already be a member of the project.
- Cross-project membership is impossible through this endpoint.
- Success `200`; returns the member payload.

### `DELETE /api/kb/projects/{project}/members/{username}`

Admin/owner only.

- The project owner cannot be removed: `422` message `Project owner cannot be removed.`
- Unknown member: `404` message `Member not found.`
- A member still assigned to any active, non-deleted card in the same project cannot be removed: `409 MEMBER_HAS_ACTIVE_CARDS`.
  - Archived, cancelled, and soft-deleted cards do not block removal.
  - An active card in a `done`-type stage still blocks removal.
  - Blocked removal has no side effects: member, card assignee, card version, and activity history remain unchanged.
- Conflict payload includes the authoritative count and a preview of at most 5 affected cards:

```json
{
  "status": false,
  "message": "This member is still assigned to active cards.",
  "errors": {
    "code": "MEMBER_HAS_ACTIVE_CARDS",
    "count": 3,
    "cards": [
      {
        "id": 12,
        "code": "PROMA-000012",
        "title": "Fix invoice",
        "stage": {
          "id": 3,
          "name": "Doing"
        }
      }
    ]
  }
}
```

- Success `200` with empty `data` and message `Member removed.`

---

## 6. Stages

### `GET /api/kb/projects/{project}/stages`

Any project member may read. Active, non-deleted stages only.

Success `200`:

```json
{
  "status": true,
  "message": "Data Found !",
  "data": [
    {
      "id": 1,
      "project_id": 1,
      "code": "TODO",
      "name": "Todo",
      "color": "#1976D2",
      "order": 1,
      "type": "todo",
      "wip_limit": 5,
      "is_active": true,
      "created_by": "owner_user",
      "updated_by": "owner_user",
      "created_at": "2026-11-11T08:00:00.000000Z",
      "updated_at": "2026-11-11T08:00:00.000000Z"
    }
  ]
}
```

Ordering: `kbs_order ASC, id ASC`.

### `POST /api/kb/projects/{project}/stages`

Admin/owner only (`can_manage_stages`).

```json
{
  "code": "TODO",
  "name": "Todo",
  "type": "todo",
  "color": "#1976D2",
  "wip_limit": 5
}
```

Rules:

- `code` required; normalized uppercase; pattern `^[A-Z0-9_]+$`; max 30; unique within project; immutable after creation.
- `name` required; max 100.
- `type` required; one of `backlog`, `todo`, `doing`, `done`.
- `color` optional; max 20.
- `wip_limit` optional/nullable; when present must be integer `>= 1`; `null` means unlimited.
- `order`, `is_active`, `created_by`, `updated_by` are server-managed.
- New stage appends after the highest active stage in the project.
- Success `200`; returns stage payload.

### `PUT /api/kb/stages/{stage}`

Admin/owner only.

Editable:

```json
{
  "name": "To Do",
  "type": "todo",
  "color": "#123456",
  "wip_limit": 5
}
```

- `code` is immutable. Different code returns `422` message `Stage code is immutable.`; same code is a no-op.
- `order`, `is_active`, `created_by`, `updated_by` are server-managed.
- Success `200`; returns stage payload.

### `DELETE /api/kb/stages/{stage}`

Admin/owner only.

- If **any non-deleted card** references the stage, including archived/cancelled cards, removal is rejected:

```json
{
  "status": false,
  "message": "Stage has cards.",
  "errors": {
    "code": "STAGE_HAS_CARDS"
  }
}
```

HTTP `409`.

- Otherwise the stage is **deactivated** (`is_active = false`), not physically deleted. The row and historical references remain.
- Success `200`; returns the deactivated stage payload with `is_active: false`.
- No card is reassigned.

### `POST /api/kb/projects/{project}/stages/reorder`

Admin/owner only.

```json
{
  "stage_ids": [3, 1, 2]
}
```

Rules:

- Must contain the complete active-stage set for the route project.
- Duplicate IDs, foreign-project IDs, inactive/deleted stage IDs, and partial sets return `422` with `errors.stage_ids`.
- Applied transactionally.
- Result is deterministic contiguous order `1..N`.
- Success `200`; returns ordered stage payloads.

---

## 7. Board

### `GET /api/kb/projects/{project}/board`

Readable by viewer/member/admin/owner with Portal app access and project membership.

Query parameters:

| Parameter | Behavior |
|---|---|
| `assignee` | Exact username match |
| `label_id` | Must be a label in the route project; foreign label → `422 errors.label_id` |
| `priority` | One of `low`, `medium`, `high`, `critical`; invalid → `422` |
| `type` | One of `task`, `bug`, `improvement`; invalid → `422` |
| `include_archived` | Boolean-compatible; default `0` |

Filters combine with **AND** and apply only to returned cards.

Success `200`:

```json
{
  "status": true,
  "message": "Data Found !",
  "data": {
    "project": {
      "id": 1,
      "code": "PROMA",
      "name": "Promasys",
      "description": "Optional",
      "mode": "kanban",
      "visibility": "private",
      "role": "admin"
    },
    "permissions": {
      "can_view": true,
      "can_manage_project": false,
      "can_manage_stages": true,
      "can_manage_labels": true,
      "can_manage_members": true,
      "can_create_card": true,
      "can_edit_card": true,
      "can_move_card": true,
      "can_comment": true
    },
    "stages": [
      {
        "id": 1,
        "code": "TODO",
        "name": "Todo",
        "color": "#1976D2",
        "order": 1,
        "type": "todo",
        "wip_limit": 5,
        "wip_count": 3
      }
    ],
    "cards": [
      {
        "id": 10,
        "code": "PROMA-000010",
        "parent_id": null,
        "stage_id": 1,
        "title": "Card title",
        "description": "Optional",
        "type": "task",
        "priority": "high",
        "assignee": "deny",
        "reporter": "deny",
        "start_date": "2026-11-10 00:00:00",
        "due_date": "2026-11-15 00:00:00",
        "completed_at": null,
        "status": "active",
        "rank": "000000001000",
        "kbc_version": 2,
        "progress": 60,
        "manual_progress": null,
        "child_count": 2,
        "completed_child_count": 1,
        "labels": [
          {
            "id": 1,
            "name": "backend",
            "color": "#4CAF50"
          }
        ],
        "comment_count": 2,
        "link_count": 0
      }
    ],
    "members": [
      {
        "username": "deny",
        "role": "owner",
        "display_name": "Deny Rachmat"
      }
    ],
    "labels": [
      {
        "id": 1,
        "name": "backend",
        "color": "#4CAF50"
      }
    ]
  }
}
```

Board guarantees:

- `stages` are active only, ordered by `kbs_order ASC, id ASC`.
- `cards` is a **flat array**. The frontend groups cards by `stage_id`.
- Card order: stage order, then `kbc_rank ASC`, then `id ASC`.
- `wip_count` is true active-stage occupancy, **not** the filtered visible-card count.
  - Counted as `kbc_status = active` and non-deleted.
  - Archived/cancelled cards do not contribute.
- Default card visibility: active only.
- `include_archived=1`: active + archived; cancelled remains excluded.
- Deleted cards are excluded.
- Filters do not narrow `stages`, `members`, `labels`, `project`, or `permissions`.
- Board cards are top-level cards only; child cards are hidden from the board.
- Child cards do not consume WIP slots.
- `progress` is the computed effective percentage; `manual_progress` is the stored leaf value.
- When a card has active children, `progress` is the average of their effective progress and `completed_child_count` counts children at 100%.
- When a card has no active children, `progress` is 100 when completed, otherwise `manual_progress` (0 when unset).
- Board query count remains bounded and does not scale per card. Verified with 100 cards at **9 Promasys DB queries** in the test harness.

### `GET /api/kb/timeline`

Read-only portfolio timeline across every active project the authenticated user belongs to. Requires Portal app access.

Success `200`:

```json
{
  "status": true,
  "message": "Data Found !",
  "data": {
    "projects": [
      {
        "id": 1,
        "code": "PROMA",
        "name": "Promasys",
        "role": "owner"
      }
    ],
    "stages": [
      {
        "id": 1,
        "project_id": 1,
        "code": "TODO",
        "name": "Todo",
        "color": "#1976D2",
        "order": 1,
        "type": "todo",
        "wip_limit": 5
      }
    ],
    "cards": [
      {
        "id": 10,
        "code": "PROMA-000010",
        "project_id": 1,
        "parent_id": null,
        "project_code": "PROMA",
        "project_name": "Promasys",
        "stage_id": 1,
        "title": "Card title",
        "description": "Optional",
        "type": "task",
        "priority": "high",
        "assignee": "deny",
        "reporter": "deny",
        "start_date": "2026-11-10 00:00:00",
        "due_date": "2026-11-15 00:00:00",
        "completed_at": null,
        "status": "active",
        "rank": "000000001000",
        "kbc_version": 2,
        "progress": 60,
        "manual_progress": null,
        "child_count": 2,
        "completed_child_count": 1,
        "labels": [
          {
            "id": 1,
            "name": "backend",
            "color": "#4CAF50"
          }
        ],
        "comment_count": 2
      }
    ],
    "members": [
      {
        "username": "deny",
        "display_name": "Deny Rachmat"
      }
    ],
    "labels": [
      {
        "id": 1,
        "project_id": 1,
        "name": "backend",
        "color": "#4CAF50"
      }
    ]
  }
}
```

Timeline guarantees:

- Only projects where the actor is a member and `kbp_is_active = true`.
- Only active stages (`kbs_is_active = true`) and active, non-deleted cards.
- Archived and cancelled cards are excluded.
- `stages`, `members`, and `labels` are flattened across accessible projects; ids remain unique.
- `cards` are top-level cards only; child cards are hidden.
- `cards` include `project_id`, `project_code`, and `project_name` for grouping and filtering.
- `cards` include the same computed `progress`/child-count fields as the board.
- No per-project N+1 board calls are required.
- No pagination or date-window filtering in this MVP; the frontend filters the loaded portfolio locally.

---

## 8. Cards

### Card payload

`GET /api/kb/cards/{card}`, create, update, assign, move, archive, and cancel return:

```json
{
  "id": 10,
  "code": "PROMA-000010",
  "project_id": 1,
  "parent_id": null,
  "parent": null,
  "stage": {
    "id": 1,
    "code": "TODO",
    "name": "Todo",
    "type": "todo",
    "color": "#1976D2"
  },
  "title": "Card title",
  "description": "Optional",
  "type": "task",
  "priority": "high",
  "assignee": "deny",
  "reporter": "deny",
  "start_date": "2026-11-10 00:00:00",
  "due_date": "2026-11-15 00:00:00",
  "completed_at": null,
  "status": "active",
  "rank": "000000001000",
  "kbc_version": 2,
  "progress": 60,
  "manual_progress": null,
  "child_count": 2,
  "completed_child_count": 1,
  "labels": [
    {
      "id": 1,
      "name": "backend",
      "color": "#4CAF50"
    }
  ],
  "children": [
    {
      "id": 11,
      "code": "PROMA-000011",
      "stage_id": 1,
      "title": "Child card",
      "type": "task",
      "priority": "medium",
      "assignee": "deny",
      "status": "active",
      "completed_at": null,
      "kbc_version": 1,
      "progress": 20,
      "manual_progress": 20,
      "child_count": 0,
      "completed_child_count": 0
    }
  ],
  "comment_count": 2,
  "permissions": {
    "role": "member",
    "can_view": true,
    "can_create_card": true,
    "can_edit_card": true,
    "can_move_card": true,
    "can_comment": true,
    "can_manage_stages": false,
    "can_manage_labels": false,
    "can_manage_members": false,
    "can_manage_project": false
  }
}
```

**Note:** The card payload does **not** include `link_count`; `link_count` is currently board-only. The board also includes `comment_count`.

### `POST /api/kb/projects/{project}/cards`

Member/admin/owner only (`can_create_card`).

Required:

```json
{
  "stage_id": 1,
  "title": "Card title"
}
```

Optional:

```json
{
  "description": "Optional",
  "type": "task",
  "priority": "medium",
  "assignee": "member_user",
  "start_date": "2026-11-10",
  "due_date": "2026-11-15",
  "parent_id": 10,
  "progress": 25,
  "label_ids": [1, 2]
}
```

Rules:

- `stage_id` must belong to the route project and be active.
- `parent_id` optional; parent must be active, in the same project, and must not itself be a child card (one level only).
- Child cards are hidden from the board/timeline but remain readable through the parent card payload.
- `progress` optional integer `0..100`; stores the manual leaf percentage.
- `title` required, max 255.
- Type values: `task`, `bug`, `improvement`; default `task`.
- Priority values: `low`, `medium`, `high`, `critical`; default `medium`.
- `assignee` nullable; if supplied, must be an active Portal user and a member of the project.
- Dates nullable; if both supplied, `start_date <= due_date`.
- Labels must belong to the project and not be deleted; `label_ids` is an array of integers.
- Reporter, `created_by`, and `updated_by` always come from the authenticated actor.
- Server-managed: project, card code, reporter, rank, status, version, `completed_at`, created/updated identity.
- Card code format: `{PROJECT_KEY}-{000001}` using the atomic per-project sequence; never `MAX(id)+1`.
- Initial rank is appended at the end of the selected stage.
- Creation is atomic: sequence/code, card, label mappings, and activity.
- Direct creation in a `done` stage sets `completed_at` immediately and records `card_created` + `completed`.
- Success `200`; returns card payload.

### `GET /api/kb/cards/{card}`

Any project member (`can_view`). Returns the card payload. Archived/cancelled cards are still readable by id.

### `PUT /api/kb/cards/{card}`

Member/admin/owner (`can_edit_card`).

Editable:

```json
{
  "title": "Updated title",
  "description": "Updated description",
  "type": "bug",
  "priority": "high",
  "start_date": "2026-11-10",
  "due_date": "2026-11-15",
  "progress": 75,
  "label_ids": [1, 3],
  "kbc_version": 2
}
```

Rules:

- `kbc_version` required.
- `progress` optional nullable integer `0..100`; on a parent with active children the computed rollup still wins, but the manual value is retained.
- `stage_id`, `project_id`, `code`, `reporter`, `rank`, `status`, `completed_at`, `created_by`, `updated_by` are not mutable through this endpoint; supplied values are ignored and never persisted.
- Assignee is changed through the dedicated assign endpoint, not normal update.
- `label_ids` omitted = labels unchanged; `[]` or `null` = clear labels.
- Dates: if both non-null, `start_date <= due_date`.
- No effective change returns current card without version increment or activity.
- Effective mutation increments `kbc_version` exactly once.
- Activity: `card_updated` for title/description/type/priority/progress; `start_date_changed`; `due_date_changed`; `label_added`/`label_removed`. No redundant `card_updated` for date/label-only changes.
- Success `200`; returns card payload.

### `PATCH /api/kb/cards/{card}/assign`

Member/admin/owner (`can_edit_card`).

```json
{
  "assignee": "member_user",
  "kbc_version": 2
}
```

Rules:

- `assignee` nullable; `null` unassigns.
- Non-null assignee must be an active authoritative Portal user and a project member.
- Actor is the authenticated user; client identity fields are ignored.
- Same assignee → no-op, no version increment, no activity.
- Activity: `assigned` for null → user; `reassigned` for user → user or user → null; before/after assignee included.
- Successful effective assignment increments `kbc_version` exactly once.
- Stale version → `409 STALE_CARD`.
- Success `200`; returns card payload.

### `PATCH /api/kb/cards/{card}/move`

Member/admin/owner (`can_move_card`). This is the drag/drop endpoint.

```json
{
  "target_stage_id": 3,
  "before_card_id": 11,
  "after_card_id": 12,
  "kbc_version": 3
}
```

Positioning semantics:

| Placement | before_card_id | after_card_id |
|---|---|---|
| First | `null` | current first card |
| Between | previous card | next card |
| Last | current last card | `null` |
| Empty stage | `null` | `null` |

Rules:

- `before_card_id` / `after_card_id` are positioning hints, not rank authority.
- Both must be active cards in the target stage and belong to the same project.
- They must not equal the moving card, must not duplicate each other, and must represent adjacent placement boundaries after excluding the moving card.
- Backend computes final `kbc_rank`; frontend must never manufacture a rank.
- Same-stage reorder and cross-stage move are supported.
- Archived/cancelled cards cannot move: `409 CARD_NOT_ACTIVE`.
- Cross-stage entry is subject to target WIP limit.
- Same-stage reorder does not perform WIP admission.
- No effective same-stage reorder → `200` with no version increment and no noisy activity.
- Effective move/reorder increments `kbc_version` exactly once.
- Invalid stage/neighbor/position → `422 INVALID_CARD_MOVE`.
- Stale version → `409 STALE_CARD`.
- Activity:
  - Cross-stage: `card_moved` with from/to stage snapshots and ranks.
  - Same-stage: `card_reordered`.
  - Non-done → done: `card_moved` then `completed`.
  - Done → non-done: `card_moved` then `reopened`.
  - Done → done: `card_moved` only.
- Success `200`; returns card payload.

### `POST /api/kb/cards/{card}/archive`

Member/admin/owner (`can_edit_card`).

```json
{
  "kbc_version": 3
}
```

- Active → archived.
- Does not set `completed_at`.
- Activity: `archived`.
- Version increments exactly once.
- Invalid transition (already archived/cancelled, or cancelled → archived) → `409 INVALID_CARD_STATUS_TRANSITION`.
- Stale version → `409 STALE_CARD`.
- Success `200`; returns card payload.

### `POST /api/kb/cards/{card}/cancel`

Member/admin/owner (`can_edit_card`).

```json
{
  "kbc_version": 3
}
```

- Active → cancelled.
- Does not set `completed_at`.
- Cancelled is not completed.
- Activity: `cancelled`.
- Version increments exactly once.
- Invalid transition (already cancelled/archived, or archived → cancelled) → `409 INVALID_CARD_STATUS_TRANSITION`.
- Stale version → `409 STALE_CARD`.
- Success `200`; returns card payload.

---

## 9. Concurrency contract

`kbc_version` is the optimistic-concurrency token.

Required for:

- `PUT /api/kb/cards/{card}`
- `PATCH /api/kb/cards/{card}/assign`
- `PATCH /api/kb/cards/{card}/move`
- `POST /api/kb/cards/{card}/archive`
- `POST /api/kb/cards/{card}/cancel`

Rules:

- Successful effective card mutation increments version exactly once.
- Stale version:

```json
{
  "status": false,
  "message": "Card has been updated. Please reload.",
  "errors": {
    "code": "STALE_CARD",
    "card": {
      "...": "current safe card payload"
    }
  }
}
```

HTTP `409`.

- Do not retry blindly. Refresh/reload the authoritative card or board and notify the user.
- No-op update/assign/same-stage reorder may leave version unchanged.
- Comments and reads do not increment version.

---

## 10. WIP contract

WIP applies only when a card enters a **different** target stage.

- `kbs_wip_limit = null` → unlimited.
- Otherwise count target-stage active, non-deleted cards.
- Archived/cancelled cards do not consume WIP.
- Child cards do not consume WIP.
- Same-stage reorder does not perform WIP admission.
- WIP count is true occupancy, not filtered visible count.

Limit reached:

```json
{
  "status": false,
  "message": "WIP limit reached.",
  "errors": {
    "code": "WIP_LIMIT_REACHED",
    "stage": {
      "id": 3,
      "name": "Doing"
    },
    "current": 5,
    "limit": 5
  }
}
```

HTTP `409`.

Frontend should revert optimistic drag state, show a WIP notification, and reload authoritative server ordering as needed.

---

## 11. Completion contract

Semantic stage type is `kbs_type`; display names do not matter.

| Transition | `completed_at` | Activity |
|---|---|---|
| non-done → done | set to server time | `card_moved`, then `completed` |
| done → non-done | cleared | `card_moved`, then `reopened` |
| done → done | preserved | `card_moved` only |
| non-done → non-done | unchanged | `card_moved` only |
| same-stage reorder | unchanged | `card_reordered` |
| create directly in done | set to server time | `card_created`, then `completed` |
| create in non-done | `null` | `card_created` |

`completed_at` is backend-controlled. Cancelled is not completed.

---

## 12. Labels

### `GET /api/kb/projects/{project}/labels`

Any project member. Active, non-deleted labels only.

```json
{
  "status": true,
  "message": "Data Found !",
  "data": [
    {
      "id": 1,
      "project_id": 1,
      "name": "backend",
      "color": "#4CAF50",
      "created_by": "owner_user",
      "created_at": "2026-11-11T08:00:00.000000Z",
      "updated_at": "2026-11-11T08:00:00.000000Z"
    }
  ]
}
```

### `POST /api/kb/projects/{project}/labels`

Admin/owner (`can_manage_labels`).

```json
{
  "name": "backend",
  "color": "#4CAF50"
}
```

- Name required, trimmed, non-empty.
- Active name unique within project using SQL Server collation.
- Same name may exist in different projects.
- Duplicate name → `422 errors.name`.
- Cross-project mutation → `403`.

### `POST /api/kb/projects/{project}/labels/import`

Admin/owner of the target project (`can_manage_labels`). Copies project-owned labels from other accessible projects into the target project. Source labels are not shared or linked.

```json
{
  "label_ids": [10, 11]
}
```

Response:

```json
{
  "status": true,
  "message": "Labels reused.",
  "data": {
    "created": [
      {
        "id": 20,
        "project_id": 2,
        "name": "backend",
        "color": "#4CAF50"
      }
    ],
    "skipped": [
      {
        "id": 11,
        "name": "frontend",
        "reason": "duplicate"
      }
    ]
  }
}
```

- Source label ids must be active, non-deleted labels.
- Source project must be readable by the actor; inaccessible sources are skipped with reason `inaccessible`.
- Unknown ids are skipped with reason `not_found`.
- Duplicate names in the target project are skipped with reason `duplicate`, keeping the existing target label unchanged.
- Created labels get new ids in the target project; editing them does not affect the source project.
- Import is atomic.

### `PUT /api/kb/labels/{label}`

Admin/owner.

```json
{
  "name": "frontend",
  "color": "#123456"
}
```

- Rename enforces uniqueness.
- Existing card-label mappings are unchanged.
- Cross-project mutation → `403`.

### `DELETE /api/kb/labels/{label}`

Admin/owner.

- If attached to any card:

```json
{
  "status": false,
  "message": "Label is in use.",
  "errors": {
    "code": "LABEL_IN_USE"
  }
}
```

HTTP `409`. No silent detach; mappings remain intact.

- If unattached: soft-delete. Deleted labels are excluded from future label lists and cannot be attached.

### Card label attachment

Card create/update accept `label_ids`.

- Every label must belong to the card project.
- Deleted labels cannot be attached.
- Foreign-project labels → `422`.
- Set difference determines actual changes:
  - newly attached → `label_added`
  - removed → `label_removed`
- Unchanged label sets generate no activity.
- Activity snapshot includes label `id` and `name`.

---

## 13. Project approval settings

Project owners can select an AMS approval code from `Promasys → Settings`.

Stored in the existing project `settings` JSON:

```json
{
  "approval_code": "APV2601010001"
}
```

- `GET /api/kb/approval-options` returns available AMS masters as `id`, `code`, and `title`.
- `PUT /api/kb/projects/{project}` persists `settings.approval_code`.
- This stores the project approval policy only; workflow-transition enforcement is implemented separately.

---

## 14. Comments

### `GET /api/kb/cards/{card}/comments`

Any project member, including viewer.

```json
{
  "status": true,
  "message": "Data Found !",
  "data": [
    {
      "id": 2,
      "card_id": 10,
      "author": "member_user",
      "body": "Second comment",
      "created_at": "2026-11-11T09:00:00.000000Z",
      "updated_at": "2026-11-11T09:00:00.000000Z"
    }
  ]
}
```

Ordering is deterministic newest-first: `created_at DESC, id DESC`. No pagination is implemented in MVP.

### `POST /api/kb/cards/{card}/comments`

Member/admin/owner (`can_comment`). Viewer cannot comment.

```json
{
  "body": "Comment text"
}
```

- Body required; trimmed; blank/whitespace-only rejected (`422 errors.body`).
- Author always authenticated actor; client author/username ignored.
- Comment + `commented` activity are transactional.
- Comments do not increment `kbc_version`.
- No edit/delete/reactions/attachments/mentions endpoints in MVP.

---

## 15. Promasys notifications

Promasys writes in-app notifications to `portal_notif_mstr` and sends email/webpush to the recipient when a Portal user with an email exists.

Events:

- Card assignment.
- New card comment (assignee + reporter, excluding the actor).

### `GET /api/kb/notifications`

Requires Promasys Portal app access. Returns up to 100 Promasys notifications for the authenticated actor.

```json
{
  "status": true,
  "message": "Data Found !",
  "data": {
    "notifications": [
      {
        "id": 12,
        "title": "Promasys: Card assigned",
        "content": "PROMA-000010 — Card title\nAssigned by: owner_user",
        "action_url": "Promasys/indexPromasys?project=1&card=10",
        "is_read": false,
        "created_at": "2026-11-18T08:00:00.000000Z"
      }
    ],
    "unread_count": 1
  }
}
```

### `POST /api/kb/notifications/{notification}/read`

Marks one actor-owned notification as read.

### `POST /api/kb/notifications/read-all`

Marks all actor-owned Promasys notifications as read.

Global Portal notification tray exposes these under the **Promasys** tab. Clicking an item opens the Promasys app and deep-links to the project/card when the action URL contains `project` and `card` query parameters.

---

## 16. Business error catalog

| Code | HTTP | Endpoints | Meaning | FE reaction |
|---|---:|---|---|---|
| `STALE_CARD` | 409 | PUT card, assign, move, archive, cancel | `kbc_version` no longer matches | Reload/reconcile card or board; do not blind retry |
| `WIP_LIMIT_REACHED` | 409 | move | Target stage WIP limit reached | Revert optimistic drag; show WIP notice; reload ordering |
| `CARD_NOT_ACTIVE` | 409 | move | Archived/cancelled card cannot move | Reload card state; remove move affordance |
| `INVALID_CARD_MOVE` | 422 | move | Invalid stage/neighbor/position hints | Recompute legal drop target; do not invent rank |
| `INVALID_CARD_STATUS_TRANSITION` | 409 | archive, cancel | Lifecycle transition is not allowed | Reload card; show current status |
| `STAGE_HAS_CARDS` | 409 | DELETE stage | Stage still referenced by non-deleted cards | Keep stage; resolve cards first |
| `LABEL_IN_USE` | 409 | DELETE label | Label still attached to cards | Keep label; do not force-detach |
| `MEMBER_HAS_ACTIVE_CARDS` | 409 | DELETE member | Member is still assigned to active, non-deleted cards | Keep member; show count/preview; reassign or unassign cards first |

Actual message-only business errors (no machine-readable `errors.code`) include:

- `Project code is immutable.` (`422`)
- `Stage code is immutable.` (`422`)
- `Project owner cannot be removed.` (`422`)
- `Member not found.` (`404`)
- Label duplicate name (`422 errors.name`)
- Unknown/inactive member username (`422 errors.username`)
- Blank comment body (`422 errors.body`)
- Invalid label filter (`422 errors.label_id`)

Do not invent additional error codes in the frontend.

---

## 17. Activity

### `GET /api/kb/cards/{card}/activity`

Readable by viewer/member/admin/owner with Portal app access and project membership.

Query parameters:

- `page` — optional integer `>= 1`; default `1`
- `per_page` — optional integer `1..100`; default `20`

Ordering is deterministic newest-first:

```text
created_at DESC, id DESC
```

Response:

```json
{
  "status": true,
  "message": "Data Found !",
  "data": {
    "data": [
      {
        "id": 10,
        "action": "card_moved",
        "actor": {
          "username": "deny",
          "type": "user"
        },
        "field": null,
        "before": {},
        "after": {},
        "meta": {},
        "created_at": "2026-11-11T09:00:00.000000Z"
      }
    ],
    "pagination": {
      "current_page": 1,
      "last_page": 1,
      "per_page": 20,
      "total": 1,
      "from": 1,
      "to": 1
    }
  }
}
```

- `action` is a machine-readable semantic type; the frontend owns presentation labels.
- `before`, `after`, and `meta` are returned as stored structured snapshots.
- Historical activity is not rewritten from current stage/label configuration.
- `actor.type` preserves `user`, `system`, `ams`, `mrs_job`, and `rpa_worker`.
- Comments remain a separate stream at `GET /api/kb/cards/{card}/comments`; activity does not embed comment objects.
- No display-name resolution is performed for activity actors.

Implemented activity actions include:

`card_created`, `card_updated`, `start_date_changed`, `due_date_changed`, `assigned`, `reassigned`, `label_added`, `label_removed`, `commented`, `archived`, `cancelled`, `card_moved`, `card_reordered`, `completed`, `reopened`.

Snapshots may include stage id/code/name/type, card code, label id/name, assignee before/after, status before/after, and ranks.

---

## 18. Frontend implementation notes (Quasar/Vue)

Frontend repository:

```text
D:\Project\Frontend\STX\stx-new-portal-apps
```

Required integration notes:

1. Use the existing `src/components/apiRequest.js`; pass `auth=true` so the Sanctum Bearer token is sent.
2. The backend actor is the authenticated Sanctum user. The existing `username` header is not authoritative for Promasys.
3. Use returned `permissions` flags for UI behavior; do not duplicate the role matrix or business rules in Pinia/components.
4. Use `kbc_version` for update, assign, move, archive, and cancel.
5. Use the already-installed `vuedraggable` for board drag/drop. Do not add a new drag/drop framework.
6. Backend rank is authoritative. Never manufacture or send final `kbc_rank`.
7. On `409`, branch on `errors.code`:
   - `STALE_CARD`: reload/reconcile; do not retry blindly.
   - `WIP_LIMIT_REACHED`: revert optimistic drag; show WIP notice; reload ordering.
   - `CARD_NOT_ACTIVE`: reload card and remove move affordance.
   - `INVALID_CARD_STATUS_TRANSITION`: reload card.
   - `STAGE_HAS_CARDS` / `LABEL_IN_USE`: keep resource; explain conflict.
8. `apiRequest` currently has no dedicated 409 branch. For Promasys mutation calls, pass `isReturnErrorData=true` (or add Promasys-specific handling in the API wrapper) and inspect the returned payload’s `errors.code`.
9. The board returns `cards` as a flat array. Group by `stage_id` using the ordered `stages` array.
10. `wip_count` is true stage occupancy, not the filtered visible count. Do not derive WIP from displayed cards.
11. Default board visibility is active only. Use `include_archived=1` for active + archived; cancelled remains excluded.
12. Board filters are AND-combined and only affect cards; stages, members, labels, and permissions remain complete.
13. Card creation/update returns HTTP `200`, not `201`.
14. Unauthenticated `401` may use Laravel’s default envelope; `403/409/422` use the documented envelopes.

This contract does not modify the frontend.

---

## 19. Verification

Contract is frozen against the implemented Cards 7–11 behavior and verified by the existing Promasys suite:

- **196 tests**
- **869 assertions**
- One pre-existing PHPUnit XML schema deprecation

Representative board performance:

- Small board: **8 Promasys DB queries**
- 100-card board: **8 Promasys DB queries**

No frontend changes, no schema changes, no migrations, no production database access.

---

## 20. Deployment note — Portal app registration (Card 13A)

- The Portal app identifier is deployment configuration: `PROMASYS_PORTAL_APP_CODE=<portal app code>`.
- The current target environment intends `E001`.
- `Promasys` is the product/module name only; it is not the Portal app code.
- Missing or blank `PROMASYS_PORTAL_APP_CODE` fails explicitly; no fallback app code is used.
- `am_app_url = Promasys/indexPromasys`.
- Portal role mapping uses the same configured app code and remains deployment-time configuration; no roles are granted automatically.

---

## 21. Assignment notification (Card 14)

- In-app Portal notification plus email/webpush when the assignee has an email/push subscription.
- Sent to the new assignee after a committed assignment/reassignment.
- Self-assignment, no-op assignment, and unassignment do not notify.
- Notification delivery failure does not roll back card assignment.
- Deep link: `Promasys/indexPromasys?project={id}&card={id}`.
