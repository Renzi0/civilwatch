# Flutter - compiled at last, times shown 8 hours early, failing smoke test, stale lock and plugin lists

- **Date:** 2026-12-01
- **Commit:** not committed (this copy is a downloaded zip, not a git clone)
- **Type:** fix
- **Areas:** Flutter

## Problem and cause

1. **All times shown 8 hours early.** API timestamps are UTC and were displayed without `toLocal()`.
2. **The smoke test failed.** The splash screen's 3 s `Future.delayed` outlived the screen.
3. **Stale files.** `pubspec.lock` and the desktop plugin lists still named `permission_handler` and `url_launcher`, removed from pubspec in 076-079.
4. Six analyzer warnings (unused imports, unused `_ZoomBtn`).

## Changes

| File | Change |
|---|---|
| `lib/core/utils/helpers.dart` | `AppHelpers.parseServerDate()`; used by the four services. |
| `lib/screens/splash/splash_screen.dart` | Cancellable `Timer`. |
| `pubspec.lock`, `windows/`, `linux/`, `macos/` plugin lists | Regenerated / removed plugins dropped. |
| `test/server_date_test.dart` | New. |

## Verification

`flutter analyze`: 0 errors, 0 warnings (102 infos, mostly Flutter deprecations). `flutter test`: 7/7. `flutter build web`: builds. Run in a copy without the desktop folders, because plugin symlinks need Windows Developer Mode.

**Not verified:** Android/iOS builds (no Android SDK or Xcode), desktop builds, and a real-device run.
