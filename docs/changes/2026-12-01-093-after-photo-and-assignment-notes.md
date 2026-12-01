# After photo upload, and assignment notes that were silently lost

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature + fix
- **Areas:** Laravel, web panel

## Problem

"Upload After Photo" did nothing, although the app already shows an after photo. The notes typed on Assign Office were sent but the server ignored them.

## Changes

| File | Change |
|---|---|
| `AdminCitizenReportController::afterPhoto` | Assigned office or super admin; JPG/PNG/WebP up to 5 MB; replacing deletes the old file; adds a timeline entry. |
| `App\Support\ReportPhoto` | Photo storage and JPEG metadata removal, shared with the mobile upload. |
| `2026_12_01_000002_*`, `assign`, `show` | `assignment_note`, returned to staff only (never in `toApiArray()`, which citizens receive). |
| `offices/*/report-details.html` | Upload/replace button, instructions block; sample text and the CEO wording on the CENRO page removed. |

PHP's `upload_max_filesize` must be at least 5M (XAMPP's default is 40M; plain PHP's is 2M).

## Verification

`php artisan test`: 56/56 on SQLite and on MariaDB 10.11. Migrations run on the demo database and on an imported `civilwatch_FINAL.sql`, and roll back. Every admin, CEO and CENRO page (27) loads without errors. graphify is not installed here, so `graphify update .` was not run. Browser: approve, assign with a note, upload, replace, resolve; wrong type, fake image and oversized file refused.
