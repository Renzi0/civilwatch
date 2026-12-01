# Settings page, system logs and own account - built for real

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature + fix
- **Areas:** Laravel, web panel, Flutter

## Problem

Settings was a preview: nothing was saved, and System Logs listed invented people and IP addresses as if they were real. CEO/CENRO Settings said "coming soon".

## Changes

| File | Change |
|---|---|
| `database/migrations/2026_12_01_000001_*` | `settings`, `audit_logs`, `concern_types` (seeded with the app's list), `citizen_reports.after_photo_url`. |
| `Setting`, `AuditLog`, `ConcernType`, `AdminSettingsController`, `ProfileController` | Settings, categories, logs, own profile and password. |
| `AdminOfficeController` | Offices other than CEO/CENRO can be added as contacts; an office with unresolved reports cannot be deactivated; a staffed office's code cannot change. |
| `AdminCitizenReportController::assign`, `AdminWebController` | Reports can only go to an active office with a staff login (the Blade page offered offices that could never work on them). |
| `UserController` | Password policy; an admin cannot remove their own or the last administrator's access; a role change signs the user out. |
| `public/js/settings.js`, `office-settings.js`, `utils.js` (`CwForm`, `download`), `app.js` | Pages, form dialog, system name, date/time formats, inactivity logout. |
| `civ-main/lib/services/concern_service.dart`, `report_concern.dart` | The app's category list comes from the server; built-in list when offline. |

Defaults keep the previous behaviour (8-character passwords, no automatic logout, every notification on).

**Removed from the preview because they could not work:** 2FA (no mail or staff phones), Filipino (no translations), Satellite/Hybrid map (no provider), City (barangays are built in), Remember Me, announcement notifications, and the "restrict to assigned office" switch (the server always enforces it).

The inactivity logout runs in the browser. The server-side limit is still the token lifetime (7 days).

## Verification

`php artisan test`: 56/56 on SQLite and on MariaDB 10.11. Migrations run on the demo database and on an imported `civilwatch_FINAL.sql`, and roll back. Every admin, CEO and CENRO page (27) loads without errors. graphify is not installed here, so `graphify update .` was not run. Flutter: 11/11 tests, 0 warnings, web build. Each control was clicked in a browser, including refused input.

## Impact

Run `php artisan migrate`.
