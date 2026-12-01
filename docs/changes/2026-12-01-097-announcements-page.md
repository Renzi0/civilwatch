# Announcements page in the admin panel

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature
- **Areas:** Laravel, web panel

## Problem

The app shows announcements, but the static admin panel had no page to write them.

## Changes

| File | Change |
|---|---|
| `public/announcements.html`, sidebar (`js/app.js`, `css/sidebar.css`) | New super-admin page: add, edit, hide / publish, delete. CEO and CENRO are sent away. |
| `AdminAnnouncementController` | List includes hidden ones; publishing a hidden one dates it today; text limit 5000. |
| `AuditLog` | New action `announcement`, so every change shows in System Logs. |

## Verification

- Tests: `MonitoringToolsTest` (75/75 total on SQLite and MariaDB).
- Browser (test copy): add, empty text refused, hide, publish, edit, delete, HTML shown as text. Dark and 390 px looked at.
- **Not verified:** the app on a real phone.

## Impact / how to test by hand

Admin panel, Announcements, Add Announcement. Open the app: it is listed. "Hide from app" removes it.

**Known:** the old Blade admin (`/admin`) can also change announcements and does not write to System Logs.
