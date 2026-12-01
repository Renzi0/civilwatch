# App - no invented pins or coordinates, pin and barangay text fixed

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** fix
- **Areas:** Flutter

## Problem

1. A report without coordinates was pinned at the city centre (6.7498, 125.3572) on every map, including the public one, and those coordinates were printed as its location.
2. On the full map the label overflowed its 60x70 box, and the middle of the pin (not its tip) marked the spot.
3. Public reports read "Barangay Barangay Igpit, Digos City, Digos City".

## Cause

1. The parser replaced missing coordinates with a default, and the model could not express "no location". The web panel had the same bug (090).
3. `/api/mobile/reports/community` sends "Barangay X, Digos City" while the citizen's own reports send "X"; the screens added the words again.

## Changes

| File | Change |
|---|---|
| `lib/models/report.dart` | Coordinates are nullable; `location` is null unless both are real (also out of range or 0,0). `place` and `plainBarangay`. |
| `lib/services/report_service.dart`, `lib/core/state/app_state.dart` | No default coordinates. |
| `community_map_screen.dart` | Pins only reports with a location; the tiles still count every report. |
| `private_map_screen.dart` | Without a location: city view, no pin, "Not provided" and a notice. Pin sized and anchored at its tip. |
| `track_report_screen.dart`, `status_update_screen.dart` | "Exact location not provided" instead of a mini map; "View on Map" hidden. |
| `test/report_location_test.dart` | 8 tests. |

The app still requires a pin when a citizen submits a report.

## Verification

- `flutter analyze`: 0 errors, 0 warnings (104 infos). `flutter test`: 19/19. Web build.
- Each fake-pin bug was put back one at a time (10 ways, plus the tile count): the tests failed every time.
- Running web app against the demo backend: 193 public reports, 190 pins, the 3 without a location are not pinned; the tiles and the Reports tab both say 193.
- **Not verified:** Android/iOS builds and a real device.
