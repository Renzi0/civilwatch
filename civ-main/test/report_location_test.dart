import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:civilwatch/core/state/app_state.dart';
import 'package:civilwatch/core/theme/app_theme.dart';
import 'package:civilwatch/models/report.dart';
import 'package:civilwatch/screens/community_map/community_map_screen.dart';
import 'package:civilwatch/screens/map_preview/private_map_screen.dart';
import 'package:civilwatch/screens/track_report/status_update_screen.dart';
import 'package:civilwatch/screens/track_report/track_report_screen.dart';
import 'package:civilwatch/services/report_service.dart';

IncidentReport _report(double? lat, double? lng) => IncidentReport(
      id: '1',
      referenceNumber: 'CW-2026-00001',
      category: 'Infrastructure',
      issue: 'Road Repair',
      description: '',
      barangay: 'Aplaya',
      status: 'Approved',
      severity: 'Moderate',
      submittedAt: DateTime(2026, 12),
      latitude: lat,
      longitude: lng,
      activityLog: const [],
    );

/// What the server sends for one report per given coordinate pair.
MockClient _server(List<(Object?, Object?)> coordinates) =>
    MockClient((_) async => http.Response(
          jsonEncode({
            'success': true,
            'data': [
              for (final (i, (lat, lng)) in coordinates.indexed)
                {
                  'id': '${i + 1}',
                  'referenceNumber': 'CW-2026-0000${i + 1}',
                  'category': 'Infrastructure',
                  'issue': 'Road Repair',
                  'barangay': 'Aplaya',
                  'status': 'Approved',
                  'submittedAt': '2026-11-30T10:00:00+00:00',
                  'latitude': lat,
                  'longitude': lng,
                },
            ],
          }),
          200,
        ));

Future<void> _show(WidgetTester tester, Widget screen) async {
  tester.view.physicalSize = const Size(1200, 3000);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: AppTheme.light, home: screen));
  await tester.pump(const Duration(milliseconds: 500));
}

int _markers(WidgetTester tester) => tester
    .widgetList<MarkerLayer>(find.byType(MarkerLayer))
    .fold(0, (n, layer) => n + layer.markers.length);

Future<void> _load(WidgetTester tester, List<(Object?, Object?)> coordinates) =>
    tester.runAsync(() => http.runWithClient(
          () => AppState().refreshCommunityReports(),
          () => _server(coordinates),
        ));

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  test('location is null unless both coordinates are real', () {
    for (final (lat, lng) in <(double?, double?)>[
      (null, null),
      (6.7, null),
      (null, 125.3),
      (0, 0),
      (91, 125.3),
      (6.7, 181),
      (double.nan, 125.3),
      (6.7, double.infinity),
    ]) {
      expect(_report(lat, lng).location, isNull, reason: '$lat, $lng');
    }
    final location = _report(6.75, 125.36).location!;
    expect((location.latitude, location.longitude), (6.75, 125.36));
  });

  test('copyWith keeps a missing location missing', () {
    expect(_report(null, null).copyWith(status: 'Resolved').location, isNull);
  });

  test('a report without coordinates is parsed without inventing any',
      () async {
    final result = await http.runWithClient(
      () => ReportService.instance.getCommunityReports(),
      () => _server([(null, null), (6, 125), (6, null), (null, 125)]),
    );

    expect(result.error, isNull);
    expect(result.reports.map((r) => r.latitude), [null, 6.0, 6.0, null]);
    expect(result.reports.map((r) => r.longitude), [null, 125.0, null, 125.0]);
    expect(result.reports.map((r) => r.location == null),
        [true, false, true, true]);
  });

  testWidgets('community map pins only reports with a location', (t) async {
    await _load(t, [(null, null), (6.75, 125.36), (0, 0)]);
    await _show(t, const CommunityMapScreen());

    expect(_markers(t), 1);
    // The Total and Infrastructure tiles still count all three reports.
    expect(find.text('3'), findsNWidgets(2));
    await t.pumpWidget(const SizedBox());
  });

  testWidgets('full map: no pin and no coordinates without a location',
      (t) async {
    await _load(t, [(null, null), (6.75, 125.36)]);

    await _show(t, const PrivateMapScreen(reportData: {'reportId': '1'}));
    expect(_markers(t), 0);
    expect(find.text('Not provided'), findsOneWidget);
    expect(find.textContaining('exact location was not provided'),
        findsOneWidget);
    expect(find.textContaining('6.7498'), findsNothing);

    await t.pumpWidget(const SizedBox());
    await _show(t, const PrivateMapScreen(reportData: {'reportId': '2'}));
    expect(_markers(t), 1);
    expect(find.text('6.7500, 125.3600'), findsOneWidget);
    expect(find.text('Not provided'), findsNothing);
    await t.pumpWidget(const SizedBox());
  });

  testWidgets('track screen: message instead of a map without a location',
      (t) async {
    await _load(t, [(null, null), (6.75, 125.36)]);

    await _show(t, const TrackReportScreen(
        reportData: {'reportId': '1', 'readOnly': true}));
    expect(find.text('Exact location not provided'), findsOneWidget);
    expect(find.byType(FlutterMap), findsNothing);
    expect(find.text('View on Map'), findsNothing);

    await t.pumpWidget(const SizedBox());
    await _show(t, const TrackReportScreen(
        reportData: {'reportId': '2', 'readOnly': true}));
    expect(find.byType(FlutterMap), findsOneWidget);
    expect(_markers(t), 1);
    expect(find.text('Exact location not provided'), findsNothing);
    await t.pumpWidget(const SizedBox());
  });

  testWidgets('status screen: map button only with a location', (t) async {
    await _load(t, [(null, null), (6.75, 125.36)]);

    await _show(t, const StatusUpdateScreen(reportData: {'reportId': '1'}));
    expect(find.text('View on Map'), findsNothing);

    await t.pumpWidget(const SizedBox());
    await _show(t, const StatusUpdateScreen(reportData: {'reportId': '2'}));
    expect(find.text('View on Map'), findsOneWidget);
    await t.pumpWidget(const SizedBox());
  });

  test('the barangay is shown once, whichever way the server sends it', () {
    for (final sent in [
      'Igpit',
      'Barangay Igpit, Digos City',
      'Barangay Igpit',
      'Igpit, Digos City',
    ]) {
      expect(IncidentReport.plainBarangay(sent), 'Igpit', reason: sent);
    }
    expect(IncidentReport.plainBarangay('Zone 1 (Pob.)'), 'Zone 1 (Pob.)');
    expect(_report(null, null).place, 'Barangay Aplaya, Digos City');
  });
}
