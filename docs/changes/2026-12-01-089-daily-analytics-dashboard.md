# Daily analytics dashboard - total reports, total users, reports per day, most frequent report each day

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature + fix
- **Areas:** Laravel API, web panel

## Problem

The Analytics page had no user totals and nothing per day. Weekly and monthly charts also put reports in the wrong period.

## Cause

- No per-day endpoint existed.
- Timestamps are stored in UTC and the week/month buckets were UTC too, so anything submitted before 8:00 AM Philippine time counted on the previous day (117 of 301 rows in the demo data).
- The status chart left out Rejected, so it did not add up to its own total. The note claimed only validated reports in a date range were counted; neither was true.

## Changes

| File | Change |
|---|---|
| `laravel/config/app.php` | `report_timezone` (env `REPORT_TIMEZONE`, default `Asia/Manila`). Storage stays UTC. |
| `laravel/app/Http/Controllers/AnalyticsController.php` | `daily()`: totals, per-day rows, most frequent report per day (ties listed), top concerns. Weekly/monthly buckets use the report timezone. |
| `laravel/routes/api.php` | `GET /api/analytics/daily` (`days` or `from`/`to`, max 366 days), super admin only. |
| `laravel/public/analytics.html`, `css/charts.css` | Dashboard: six tiles, two charts, daily table, 7/30/90-day and custom range. Status chart includes Rejected; note corrected; dead info buttons removed. |
| `laravel/tests/Feature/DailyAnalyticsTest.php` | 8 tests: day boundaries, ties, empty days, totals, bad ranges, access. |

No migration is needed.

## Verification

- `php artisan test`: 35/35 on SQLite and on MariaDB.
- Every day's total, most frequent report and new users compared with an independent SQL query over 5 ranges: 0 mismatches.
- Browser: light, dark, 390 px, custom/invalid range, quick clicks, HTML in a concern name (escaped).
- PHP 8.3.37, MariaDB 10.11.20, Flutter 3.50.1 (portable, `C:\Users\User\civ-tools`). graphify is not installed there, so `graphify update .` was not run.

## Impact / how to test by hand

Sign in as super admin, open Analytics, switch 7/30/90 days, pick a From/To range.
