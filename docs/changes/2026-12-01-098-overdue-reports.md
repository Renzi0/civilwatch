# Overdue reports - target days, badges, office performance

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature
- **Areas:** Laravel, web panel

## Problem

Nobody could see which assigned reports were late, or how long an office takes.

## Changes

| File | Change |
|---|---|
| `2026_12_01_000004_*` | New column `assigned_at`. Existing assigned reports get the time of their "Assigned to Office" activity, else the submission time. **Every install must run `php artisan migrate`.** |
| `CitizenReport` | `assigned_at` is set when a report becomes Assigned; `dueAt`, `overdueDays`, `toStaffArray`. Calendar days in Philippine time: the due day lasts until midnight. |
| `Setting::targetDays()`, `settings.html` | Target days per priority, 3 / 7 / 14 by default, 0 refused. |
| `MonitoringController::performance` | Open, overdue, resolved, average days and on-time percent per office. |
| Panel | Monitoring: Overdue tab, badges and a "Last update" that had always been a dash. Due lines on the detail pages, office lists and performance tables. The sidebar number on Monitoring (admin) and Active Reports (offices) is the overdue count. |

Found and fixed while checking (some older than this change):

- `monitoring.html`: a stray line in place of the "Date Submitted" field drew a strip down the right side and narrowed the page (already in the original zip).
- At 390 px these were cut off, because `.page-content` clips instead of scrolling: Monitoring cards and tabs, Pending Reports footer, the Settings form, Active Reports and report details (CEO, CENRO). Phone-width rules added; the Monitoring and Active Reports cards now also fit themselves to the width.

## Verification

- `php artisan test` 75/75 on SQLite and MariaDB. Migration rolls back.
- Browser (test copy): reports due Nov 30 say "1 day overdue" on Dec 1, reports due Dec 1 are not overdue; tab, list, API and both offices agree (84 = CEO 49 + CENRO 35).
- Approve, then assign, by real clicks: `assigned_at` set, due date 7 days later (Medium), both kept when the office starts work.
- The automatic sweep opened 61 page/role/size combinations. Its first overflow check could not see clipped content (a planted fault was missed), so it was replaced and proven on planted faults before the final run.
- **Not verified:** no automated test covers approve -> assign (the SQLite test schema has no 'Approved'). Pages outside 097-100 were not looked at at 390 px.

In the demo data the averages (0.2 days, 100% on time) and the high overdue count come from how the demo reports were made, not from real work.

## Impact / how to test by hand

Monitoring, Overdue tab. Settings, General: change the days and reload Monitoring.
