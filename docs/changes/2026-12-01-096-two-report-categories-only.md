# Only two report categories - the unused "Others" category removed

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** refactor
- **Areas:** Laravel, web panel, Flutter

## Problem

The project's scope is two kinds of report, Infrastructure (CEO) and Environment (CENRO), but the API, database, filters, charts and map also had a third category, "Others". The app never offered it and no office handles it.

## Changes

| File | Change |
|---|---|
| `CitizenReport::CATEGORIES` | Single list of the two categories, used by validation, analytics and the category settings. |
| `2026_12_01_000003_*` | Removes 'Others' from the column (MySQL/MariaDB). A database that still has such reports keeps them and the old column: nothing is deleted or relabelled. |
| Panel and Blade pages | Filter options, badge, map colour and chart slice removed. |
| Flutter | Map filter chip, home legend, colours, icon and the unused "Stray Animals" sample entries removed. |

**Kept:** the concern "Others" inside Infrastructure (Settings, Report Categories). It is one of the project's own choices and goes to the CEO.

Demo data (`civ_demo`, not part of the project): the 41 invented "Stray animals" reports were deleted and the other invented types renamed to the app's own concerns.

## Verification

- `php artisan test`: 57/57 on SQLite and MariaDB. `flutter test`: 19/19, 0 errors/warnings, web build.
- Migration: run on both local databases; rolled back; and run on a database with an 'Others' report, which was kept.
- Dashboard figures compared with SQL again: 0 mismatches. Panel pages and the app map checked in a browser.
