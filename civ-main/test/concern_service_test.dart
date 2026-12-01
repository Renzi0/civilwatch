import 'package:flutter_test/flutter_test.dart';

import 'package:civilwatch/services/concern_service.dart';

void main() {
  test('reads the concerns of the requested category, in order', () {
    final list = ConcernService.parse({
      'data': {
        'Infrastructure': [
          {'name': 'Road Repair', 'description': 'Potholes'},
          {'name': 'Others', 'description': null},
        ],
        'Environment': [
          {'name': 'Illegal Dumping', 'description': ''},
        ],
      },
    }, 'Infrastructure')!;

    expect(list.map((c) => c.name), ['Road Repair', 'Others']);
    expect(list.map((c) => c.description), ['Potholes', '']);
  });

  test('unexpected or empty answers fall back to the built-in list', () {
    for (final res in <Map<String, dynamic>>[
      {},
      {'data': null},
      {'data': []},
      {'data': {'Infrastructure': []}},
      {'data': {'Infrastructure': 'x'}},
      {'data': {'Infrastructure': [{'name': ''}, {'name': 5}, 'x']}},
    ]) {
      expect(ConcernService.parse(res, 'Infrastructure'), isNull, reason: '$res');
    }
  });
}
