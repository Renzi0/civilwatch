import 'package:flutter_test/flutter_test.dart';

import 'package:civilwatch/core/utils/helpers.dart';

void main() {
  test('API timestamps (UTC) become local times for the same moment', () {
    final parsed = AppHelpers.parseServerDate('2026-11-30T18:30:00+00:00')!;

    expect(parsed.isUtc, isFalse);
    expect(parsed.toUtc(), DateTime.utc(2026, 11, 30, 18, 30));
  });

  test('missing or malformed timestamps give null instead of throwing', () {
    expect(AppHelpers.parseServerDate(null), isNull);
    expect(AppHelpers.parseServerDate(123), isNull);
    expect(AppHelpers.parseServerDate('not a date'), isNull);
  });
}
