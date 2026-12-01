# Edit user and three-dot menu, report export, one date format everywhere

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature + fix
- **Areas:** web panel, Laravel

## Changes

| File | Change |
|---|---|
| `users.html` | Edit user, three-dot menu, permissions list; password reset uses a hidden field instead of a plain-text prompt. |
| `dashboard.html`, `AdminCitizenReportController::export`, `App\Support\Csv` | Export Reports (CSV, super admin). Leaves out the reporter's name and phone, and neutralises cells that Excel would run as formulas. |
| all pages | 22 local date/time formatters replaced by `Utils.shortDate` / `shortTime`. |
| office dashboards/analytics, `monitoring.html` | Fixed sample dates and counts removed. |

## Verification

`php artisan test`: 56/56 on SQLite and on MariaDB 10.11. Migrations run on the demo database and on an imported `civilwatch_FINAL.sql`, and roll back. Every admin, CEO and CENRO page (27) loads without errors. graphify is not installed here, so `graphify update .` was not run.
