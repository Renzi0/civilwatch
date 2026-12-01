import 'package:latlong2/latlong.dart';

class IncidentReport {
  final String id;
  final String referenceNumber;
  final String category;
  final String issue;
  final String description;
  final String barangay;
  final String status;
  final String severity;
  final DateTime submittedAt;
  final DateTime? resolvedAt;
  final String? imageUrl;       // before photo (citizen submitted)
  final String? afterImageUrl;  // after photo (office uploaded on resolve)
  final double? latitude;       // null when the reporter gave no location
  final double? longitude;
  final String? assignedOffice;
  final List<ActivityEntry> activityLog;

  const IncidentReport({
    required this.id,
    required this.referenceNumber,
    required this.category,
    required this.issue,
    required this.description,
    required this.barangay,
    required this.status,
    required this.severity,
    required this.submittedAt,
    this.resolvedAt,
    this.imageUrl,
    this.afterImageUrl,
    required this.latitude,
    required this.longitude,
    this.assignedOffice,
    required this.activityLog,
  });

  /// Where the report is, or null when its location is unknown. Never replace
  /// null with a default point: a made-up pin looks like a real location.
  LatLng? get location {
    final lat = latitude, lng = longitude;
    if (lat == null || lng == null) return null;
    if (!lat.isFinite || !lng.isFinite || lat.abs() > 90 || lng.abs() > 180) {
      return null;
    }
    if (lat == 0 && lng == 0) return null; // "unset" in older data
    return LatLng(lat, lng);
  }

  /// 'Barangay Aplaya, Digos City'. [barangay] is always the plain name.
  String get place => 'Barangay $barangay, Digos City';

  /// The public feed sends 'Barangay X, Digos City', the citizen's own reports
  /// just 'X'; screens add the rest, so it was shown twice.
  static String plainBarangay(String value) => value
      .replaceFirst(RegExp(r'^\s*Barangay\s+', caseSensitive: false), '')
      .replaceFirst(RegExp(r',\s*Digos City\s*$', caseSensitive: false), '')
      .trim();

  /// All possible statuses in order.
  ///
  /// This is the happy path a report walks. Rejected is deliberately absent —
  /// it is an exit from the flow, not a step in it, so a rejected report gets
  /// [statusIndex] == -1 and renders as a rejection rather than a timeline.
  static const List<String> statusOrder = [
    'Submitted',
    'Pending Validation',
    'Approved',
    'Assigned to Office',
    'In Progress',
    'Resolved',
  ];

  int get statusIndex => statusOrder.indexWhere(
        (s) => s.toLowerCase() == status.toLowerCase(),
      );

  bool get isRejected => status.toLowerCase() == 'rejected';

  bool get isPending =>
      status.toLowerCase() == 'pending validation' ||
      status.toLowerCase() == 'submitted';

  bool get isApproved => status.toLowerCase() == 'approved';

  bool get isResolved => status.toLowerCase() == 'resolved';

  IncidentReport copyWith({
    String? status,
    String? assignedOffice,
    DateTime? resolvedAt,
    List<ActivityEntry>? activityLog,
    String? afterImageUrl,
  }) =>
      IncidentReport(
        id: id,
        referenceNumber: referenceNumber,
        category: category,
        issue: issue,
        description: description,
        barangay: barangay,
        status: status ?? this.status,
        severity: severity,
        submittedAt: submittedAt,
        resolvedAt: resolvedAt ?? this.resolvedAt,
        imageUrl: imageUrl,
        afterImageUrl: afterImageUrl ?? this.afterImageUrl,
        latitude: latitude,
        longitude: longitude,
        assignedOffice: assignedOffice ?? this.assignedOffice,
        activityLog: activityLog ?? this.activityLog,
      );
}

class ActivityEntry {
  final String title;
  final String description;
  final DateTime timestamp;
  final String status;

  const ActivityEntry({
    required this.title,
    required this.description,
    required this.timestamp,
    required this.status,
  });
}
