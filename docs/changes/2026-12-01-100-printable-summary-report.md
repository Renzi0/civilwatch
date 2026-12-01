# Printable summary report (print / save as PDF)

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** feature
- **Areas:** Laravel, web panel

## Problem

The offices had no document to hand in or file.

## Changes

| File | Change |
|---|---|
| `MonitoringController::printable` | Reports submitted in a period (at most 366 days, first 1000 rows listed), scoped to the signed-in office. Never contains the reporter's details. |
| `public/print-report.html`, link on the analytics pages | Filters, totals, office performance, barangays, list, signature lines. The sheet is always black on white, also in dark mode. |

Fixed after looking at the PDF: references, dates and "n days overdue" wrapped onto two lines, and the signature lines could end up alone on the last page. They now bring the last row with them.

## Verification

- Tests 75/75. Chrome's own PDF output read page by page: admin in dark theme (before the fix; 7 pages, now 6) and CEO (3 pages, its own reports only). Table headers repeat on every page. Signature lines checked at the exact page edge.
- Browser: filters, wrong dates, list on/off, print button, office scoping.
- **Not verified:** printing on paper, and browsers other than Chrome.

## Impact / how to test by hand

Analytics, Print report. Choose dates, then Print / Save as PDF.
