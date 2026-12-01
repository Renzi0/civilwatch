# Assign Office tip no longer mentions "Others"

- **Date:** 2026-12-01
- **Commit:** `24359d3`
- **Type:** fix
- **Areas:** web panel

## Problem

The tip on Assign Office still said "Infrastructure/Others -> CEO". The "Others" category was removed in 096; this text was missed.

## Changes

| File | Change |
|---|---|
| `laravel/public/assign-office.html` | Tip says Infrastructure -> CEO. Wording only. |

## Verification

The served page was read: new text present, old text gone.
