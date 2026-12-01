import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:civilwatch/core/theme/app_theme.dart';
import 'package:civilwatch/screens/report/report_concern.dart';

/// Shows the screen with the server answering [reply].
Future<void> _show(
  WidgetTester tester,
  Future<http.Response> Function(http.Request) reply,
) async {
  tester.view.physicalSize = const Size(1200, 3000);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);

  await http.runWithClient(() async {
    await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light,
      home: const ReportConcernScreen(category: 'Environment'),
    ));
    await tester.pump(const Duration(milliseconds: 100));
    await tester.pump(const Duration(milliseconds: 100));
  }, () => MockClient(reply));
}

void main() {
  testWidgets('shows the categories managed on the Settings page', (t) async {
    await _show(t, (req) async {
      expect(req.url.path, endsWith('/mobile/concerns'));
      return http.Response(
        jsonEncode({
          'success': true,
          'data': {
            'Environment': [
              {'name': 'Fallen Tree', 'description': 'Blocking a road'},
            ],
          },
        }),
        200,
      );
    });

    expect(find.text('Fallen Tree'), findsOneWidget);
    expect(find.text('Illegal Dumping'), findsNothing);
  });

  testWidgets('falls back to the built-in list when the server fails',
      (t) async {
    await _show(t, (_) async => http.Response('oops', 500));

    expect(find.text('Illegal Dumping'), findsOneWidget);
    expect(find.text('Garbage Collection'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsNothing);
  });
}
