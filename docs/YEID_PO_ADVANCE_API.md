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
  "forecast_files": [
    "01. PURCHASING/04. PO/FROM CUSTOMER/03. YEID PO/2026/23. 07 DEC/YEID DATA/STX Forecast data_20261208.xlsx"
  ],
  "grp_files": [
    "24. GRP ALL YE/01. GRP/2026-2028/YEID/18. 2026 (RCVD 29 SEP 2026)/GRP 2027-2029 PT. SUMITRONICS INDONESIA.xlsx"
  ],
  "po_eta_offset_days": 75,
  "as_of_date": "2026-12-15",
  "mrp_received": "2026-12-08",
  "duplicate_strategy": "latest"
}
```

| Field | Required | Description |
|---|---|---|
| `fc_month` | yes | Number of FC month columns to display, `1..36` |
| `forecast_files` | conditionally | `STX Forecast data_YYYYMMDD.xlsx` file(s). Provides the FC columns. |
| `grp_files` | conditionally | GRP file(s). Required only when `fc_month` exceeds the forecast file's month columns. |
| `po_eta_offset_days` | no | Days subtracted from the first FC month to start the PO ETA section. Default `75`. |
| `as_of_date` | no | Date used in the `STX-I STOCK` / `OST PO` headers and for `ISSUE PO = as_of + SUP LT`. Defaults to today. |
| `mrp_received` | no | Date used in the `FC ORDER TO STX (MRP RECEIVED ...)` header. Defaults to `as_of_date`. |
| `duplicate_strategy` | no | `latest` (default) or `sum` when the same item/month exists in multiple GRP files. |

At least one of `forecast_files` or `grp_files` is required.

- If `forecast_files` is present, its **first sheet** is used. The parser reads only the block headed **Latest** / **Forecast Order to STX** (usually 6 months) and ignores the Reference/Last/Compare blocks.
- If `fc_month` is greater than the number of forecast months, the remaining months are read from `grp_files`.
- If extra months are requested without `grp_files`, the API returns a validation error.
- If `forecast_files` is omitted, the API keeps the legacy GRP-only behavior.
- In the Excel export, FC columns sourced from the forecast file use a **cream** background; FC columns sourced from GRP use a **light blue** background. The same information is exposed as `source` on each FC column and each `meta.months` entry.

File fields accept any of these shapes:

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
When multiple forecast files are selected, the `_YYYYMMDD` filename date decides the newest one.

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
| Q.. | `fc_<YYYY_MM>` | FC forecast: `STX Forecast data` Latest block, then GRP for extra months |
| Y | `total_cpo_fc` | `P + SUM(FC months)` |
| Z | `bal_stock` | `O - total_cpo_fc` |
| AA.. | `po_<YYYY_MM>` | PO QTY ETA HHE, computed (see below) |
| AI | `total_po` | `SUM(PO months)` |
| AJ | `remark` | `sup_lt > 136` → `Need to prepare` (balance no longer checked) |

### PO QTY ETA HHE

- The PO ETA month section starts at `first FC month - po_eta_offset_days` (default 75), then runs monthly for the same number of columns as FC.
- Example: FC starts Jan-27; `Jan-01 - 75 days = Oct-18`; PO ETA columns start `Oct-26`.
- With 8 FC months (`Jan-27`..`Aug-27`) and a 75-day offset, PO ETA columns are `Oct-26`..`May-27`.
- Find the first shortage month by running `TOTAL STOCK - OST CPO` down through the FC columns month by month. The first month where the running stock goes below zero is the start index.
- From that index onward, each PO ETA column corresponds to the FC month at the same index (FC month = PO ETA month + offset days):
  - If equivalent FC qty `<= MOQ` → PO qty = `MOQ`.
  - If equivalent FC qty `> MOQ` → PO qty = `MOQ + ceil((FC - MOQ) / SPQ) × SPQ`.
  - FC qty `0` leaves that PO month blank.
- Stop allocating once the cumulative PO quantity covers the negative `BAL STOCK` (`abs(bal_stock)`).
- If the item has **no FC in any month** (forecast or GRP) but `TOTAL STOCK - OST CPO < 0`, the shortage is placed in the **first** PO ETA month using the same MOQ/SPQ rule (if shortage `<= MOQ` → `MOQ`; else `MOQ + ceil((shortage - MOQ) / SPQ) × SPQ`).
- If SPQ is empty/zero, SPQ falls back to MOQ.
- `TOTAL PO` is the sum of the allocated PO columns.

All source queries use `PPO2_BSGRP` / `ITRN_BSGRP` / `SSO2_BSGRP = SME3IIZMRI` on `sqlsrv_mega_exim` (`VMI_EXIM`).

## GRP parser behaviour

- Preferred sheet: `STXI (ORIG) (2)` → `STXI (ORIG)` → `STXI (Edit)` → `ALL YE FC` → `Combine` → `STXI (2)`.
- `STXI (ORIG)` and `STXI (ORIG) (2)` are identical in the current YEID workbook; both were verified to match `STXI (Edit)` quantities exactly (524 items × 3 years × 12 months).
- Item codes are normalized (uppercase, non-alphanumeric removed) so `90981911460080` matches `90981-91146-00-80`.
- Month headers support: Excel serial dates, `YYYYMM`, `Jan-27`, `Jan 2027`, and month names with a year row above.
- `PART No.` + `-00-80` suffix layouts are combined automatically.
- Alternating `PO NUMBER` / `QUANTITY` rows (YEBR) are filtered to `QUANTITY`.
- Parsed files are cached for 30 minutes by path + size + modification time.

## STX Forecast parser behaviour

- Reads only the **first sheet** of `STX Forecast data_YYYYMMDD.xlsx`.
- Finds the `Latest` cell and the `Forecast Order to STX` header below it.
- Reads the month columns immediately to the right of that header; it stops at the next block (`Reference`, `Last`, `Compare`) or when the month sequence resets.
- Item codes are read from the `Itemno` column and normalized the same way as GRP codes.
- Duplicate item rows inside the block are summed.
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
      "fc_source": "stx_forecast+grp",
      "forecast_months": 6,
      "po_eta_offset_days": 75,
      "months": [{"key": "2027-01", "label": "Jan-27"}],
      "po_months": [{"key": "2026-10", "label": "Oct-26"}],
      "files": [{"name": "...xlsx", "sheet": "Sheet1", "layout": "stx_latest", "items": 394, "source": "stx_forecast"}],
      "warnings": [],
      "row_count": 465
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
        "po_2026_10": 201000,
        "total_po": 201000,
        "remark": "Need to prepare"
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
      "remark_count": 1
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
  - `forecast_files` ← the new **Choose Forecast Data** DMS field
  - `grp_files` ← form 10342 field `14644`
  - `po_eta_offset_days` ← the new **PO ETA Offset (Days)** field, or a fixed value `75`
- `isDownload`: `false`

Download action:

- URL: `https://api.sumitronics-indonesia.com/api/div/ems2/poAdvance/export`
- Same params
- `isDownload`: `true`

## Notes

- FC columns come from the forecast file’s Latest block. GRP is only used for months beyond that block.
- If `fc_month` exceeds the forecast months and no GRP file is supplied, the API returns a validation error.
- PO QTY ETA HHE sizes each month from the first shortage month onward using the equivalent FC qty and MOQ/SPQ. If an item has no FC but a CPO shortage, the adjusted shortage goes in the first PO ETA month.
- No separate MRP/As-of form fields are required; both dates default to the run date.
