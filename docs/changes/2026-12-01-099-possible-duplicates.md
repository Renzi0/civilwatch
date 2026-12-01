# Possible duplicates - same concern within 100 m

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature
- **Areas:** Laravel, web panel

## Problem

Several citizens report the same pothole and staff had no way to notice.

## Changes

| File | Change |
|---|---|
| `CitizenReport::possibleDuplicates`, `isSimilarTo` | Same category and concern, unfinished, within 100 m. Reports with no location (or 0,0) are never compared. |
| `MonitoringController::similar`, `duplicates` | Per report, and counts for the reports waiting for validation. Offices never learn about other offices' reports. |
| `pending-reports.html` | "n similar nearby" badge. |
| `report-details.html` | Possible Duplicates card with links, distance, and "Reject as duplicate", which fills in the reason. |

Staff only: the citizen app does not warn while submitting.

## Verification

- Tests 75/75. Browser (test copy): a pair 40 m apart shows "1 similar nearby" and the card; another concern at the same spot shows nothing; no location says so; "Reject as duplicate" fills "Please follow report ..." and the rejection saves.

## Impact / how to test by hand

Submit two reports of the same concern at the same spot, then open Pending Reports.
