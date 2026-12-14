# YEID PO Advance API

Backend replacement for `(M090-E2)_PO_Advance_Macro.xlsm`.

## Endpoints

| Method | URL | Purpose |
|---|---|---|
| `POST` | `/api/div/ems2/poAdvance/generate` | JSON preview for the CMS form |
| `POST` | `/api/div/ems2/poAdvance/export` | XLSX download (same layout as `Result1`) |

Both endpoints accept JSON or `application/x-www-form-urlencoded` (the CMS dispatcher uses form params for non-download actions).

## Request

```json
{
  "fc_month": 8,
  "grp_files": [
    "24. GRP ALL YE/01. GRP/2026-2028/YEID/18. 2026 (RCVD 29 SEP 2026)/GRP 2027-2029 PT. SUMITRONICS INDONESIA.xlsx"
  ],
  "as_of_date": "2026-09-23",
  "mrp_received": "2026-08-24",
  "duplicate_strategy": "latest"
}
```

| Field | Required | Description |
|---|---|---|
| `fc_month` | yes | Number of FC month columns to display, `1..36` |
| `grp_files` | yes | Selected GRP file(s). Max 10 entries. |
| `as_of_date` | no | Date used in the `STX-I STOCK` / `OST PO` headers and for `ISSUE PO = as_of + SUP LT`. Defaults to today. |
| `mrp_received` | no | Date used in the `FC ORDER TO STX (MRP RECEIVED ...)` header. Defaults to `as_of_date`. |
| `duplicate_strategy` | no | `latest` (default) or `sum` when the same item/month exists in multiple files. |

`grp_files` accepts any of these shapes:

```json
["relative/path/file.xlsx"]
```

```json
[{"value": "relative/path/file.xlsx", "label": "GRP file", "type": "file"}]
```

```json
[{"id": 12345}]
```

A folder path or folder ID is expanded to its `.xls` / `.xlsx` / `.xlsm` files.
Paths are resolved under the DMS root `ems2_yeid_root` (`P:\(BIZ) YEID` on the file server).

## Column map

| Col | Key | Source |
|---|---|---|
| A | `no` | Sequential after sorting by item code |
| B | `item_code` | `MITM_ITMCD` |
| C | `maker_pn` | `MITM_SPTNO` |
| D | `description` | `MITM_ITMD1` |
| E | `maker_name` | `MITM_MAKERNM` |
| F | `supplier_name` | `MSUP_SUPNM` |
| G | `yield_model_no` | blank (editable) |
| H | `yield_model_status` | blank (editable) |
| I | `moq` | `MITM_MOQ` |
| J | `spq` | `MITM_SPQ` |
| K | `sup_lt` | Latest form 10343 value, fallback `MITM_PLTDAY` |
| L | `issue_po_date` | `as_of_date + sup_lt` days |
| M | `stx_stock` | `ITRN.BAL` (`PSGL`, `DMISL`) |
| N | `ost_po` | `PPO2.OSPO` |
| O | `total_stock` | `M + N` |
| P | `ost_cpo` | `SSO2.OSCPO` |
| Q.. | `fc_<YYYY_MM>` | GRP forecast for the displayed month |
| Y | `total_cpo_fc` | `P + SUM(FC months)` |
| Z | `bal_stock` | `O - total_cpo_fc` |
| AA.. | `po_<YYYY_MM>` | blank (PO QTY ETA HHE); editable |
| AI | `total_po` | `SUM(PO months)` |
| AJ | `remark` | `bal_stock > 0 && sup_lt > 132` → `Need to prepare` |

All source queries use `PPO2_BSGRP` / `ITRN_BSGRP` / `SSO2_BSGRP = SME3IIZMRI` on `sqlsrv_mega_exim` (`VMI_EXIM`).

## GRP parser behaviour

- Preferred sheet: `STXI (ORIG) (2)` → `STXI (ORIG)` → `STXI (Edit)` → `ALL YE FC` → `Combine` → `STXI (2)`.
- `STXI (ORIG)` and `STXI (ORIG) (2)` are identical in the current YEID workbook; both were verified to match `STXI (Edit)` quantities exactly (524 items × 3 years × 12 months).
- Item codes are normalized (uppercase, non-alphanumeric removed) so `90981911460080` matches `90981-91146-00-80`.
- Month headers support: Excel serial dates, `YYYYMM`, `Jan-27`, `Jan 2027`, and month names with a year row above.
- `PART No.` + `-00-80` suffix layouts are combined automatically.
- Alternating `PO NUMBER` / `QUANTITY` rows (YEBR) are filtered to `QUANTITY`.
- Parsed files are cached for 30 minutes by path + size + modification time.

## Response

```json
{
  "status": true,
  "message": "Data Found !!",
  "data": {
    "meta": {
      "generated_at": "2026-12-14T15:00:00+07:00",
      "as_of_date": "2026-09-23",
      "mrp_received": "2026-08-24",
      "fc_month": 8,
      "duplicate_strategy": "latest",
      "months": [{"key": "2027-01", "label": "Jan-27"}],
      "po_months": [{"key": "2027-01", "label": "Jan-27"}],
      "files": [{"name": "...xlsx", "sheet": "STXI (ORIG) (2)", "layout": "orig", "items": 524}],
      "warnings": [],
      "row_count": 567
    },
    "columns": [
      {"key": "no", "letter": "A", "label": "NO", "type": "index"},
      {"key": "item_code", "letter": "B", "label": "YEID PN (ITEM CODE)", "type": "text"}
    ],
    "rows": [
      {
        "no": 1,
        "item_code": "00000-00006-00-80",
        "sup_lt": 322,
        "issue_po_date": "2027-08-11",
        "stx_stock": 0,
        "ost_po": 0,
        "total_stock": 0,
        "ost_cpo": 159000,
        "fc_2027_01": 0,
        "total_cpo_fc": 159000,
        "bal_stock": -159000,
        "po_2027_01": null,
        "total_po": 0,
        "remark": ""
      }
    ],
    "totals": {
      "stx_stock": 0,
      "ost_po": 0,
      "total_stock": 0,
      "ost_cpo": 0,
      "fc_2027_01": 0,
      "total_cpo_fc": 0,
      "bal_stock": 0,
      "total_po": 0,
      "remark_count": 0
    }
  }
}
```

`columns[]` is ordered; `rows[]` is keyed by the same `key` values. `letter` is the Excel column for the current `fc_month` (dynamic).

## CMS action configuration

Preview action:

- URL: `https://api.sumitronics-indonesia.com/api/div/ems2/poAdvance/generate`
- Method: `POST`
- Params:
  - `fc_month` ← form 10342 field `14638`
  - `grp_files` ← form 10342 field `14639`
- `isDownload`: `false`

Download action:

- URL: `https://api.sumitronics-indonesia.com/api/div/ems2/poAdvance/export`
- Same params
- `isDownload`: `true`

## Notes

- The PO QTY ETA HHE block is intentionally blank. The original macro computed it in VBA (`m1_Make_Result1` / `m2_Core_Work`), not in SQL.
- `TOTAL PO` is `0` until the CMS/user fills the PO columns.
- No separate MRP/As-of form fields are required; both dates default to the run date.
