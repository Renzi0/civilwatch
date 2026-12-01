# Panel fixes - fake photos and pins, dead search box, hidden rows, sideways scrolling

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** fix
- **Areas:** web panel

## Problem and cause

1. **Stock photo shown as the citizen's photo.** CEO/CENRO pages fell back to an Unsplash picture when a report had none.
2. **Invented location.** Detail pages pinned reports without coordinates at the city centre (office pages also printed those coordinates).
3. **The top-bar search did nothing.** It had no handler.
4. **Rows silently missing.** Pending and Assign stopped at 200 reports, Monitoring and Resolved at 500.
5. **Sideways page scrolling.** `.main-area` is a flex item without `min-width: 0`; pagination drew one button per page.
6. **Smaller:** `<img src="">` requested the page as an image (8 places); `id="locationLabel"` used twice, so the map label never updated; Resolved date range in UTC; Users page had fake "1 2" page buttons; two broken emoji in Settings.

## Changes

| File | Change |
|---|---|
| `js/utils.js` | `NO_PHOTO` / `photoSrc`, `fetchAllReports`, `pageNumbers`; stock-photo tables removed. |
| `js/app.js` | `initGlobalSearch`: Enter opens the role's report list filtered. |
| `css/layout.css`, `css/tables.css` | `min-width: 0`, wrapping pagination. |
| admin and office pages | Use the helpers above; no pin and "not provided" without coordinates. |

## Verification

Every admin and CEO/CENRO page was loaded with no script errors and no page overflow at 1280 px; Monitoring listed all 921 test rows; nothing is cut off at 1100/1280/1440 px. Report status changes and user creation were not clicked through by hand (covered by the API tests only).
