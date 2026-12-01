# Assign form opens by itself after approving

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** fix
- **Areas:** web panel

## Problem

After approving a report, the panel goes to Assign Office but showed only the list. The staff member had to look for the report again.

## Cause

`assign-office.html` looked for the report a fixed 500 ms after the page opened. On a slower server the list had not loaded yet, so nothing was found.

## Changes

| File | Change |
|---|---|
| `laravel/public/assign-office.html` | `loadReports()` returns its promise; the form opens when the list has really loaded. |

## Verification

Test copy, headless Chrome, real clicks: approve -> OK -> form open for the right report and office -> assigned (`assigned_at` and due date saved). Also with 3 s delay per request (opens), report already assigned / unknown id / not approved / no id (list only), Cancel, opening from the list by hand, and a failed load (message, no script error).

**Not verified:** no automated test covers this page; other browsers.

## Impact / how to test by hand

Pending Reports, View, Approve Report, OK on the pop-up: the assign form for that report is shown.
