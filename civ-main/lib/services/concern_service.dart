import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';

/// One thing a citizen can report inside a category.
typedef Concern = ({String name, String description});

/// Fetches the concern list managed on the admin Settings page.
/// No auth required — public endpoint.
class ConcernService {
  ConcernService._();
  static final ConcernService instance = ConcernService._();

  /// The active concerns of [category], or null when they could not be loaded
  /// in time (the screen then uses its built-in list).
  Future<List<Concern>?> getConcerns(String category) async {
    try {
      final res = await ApiClient.instance
          .get(ApiConstants.concerns, auth: false)
          .timeout(const Duration(seconds: 6));
      return parse(res, category);
    } catch (_) {
      return null;
    }
  }

  /// Null for an unexpected or empty answer, so the form is never left
  /// without choices.
  static List<Concern>? parse(Map<String, dynamic> res, String category) {
    final data = res['data'];
    final list = data is Map ? data[category] : null;
    if (list is! List) return null;

    final concerns = <Concern>[
      for (final e in list)
        if (e is Map && e['name'] is String && (e['name'] as String).isNotEmpty)
          (
            name: e['name'] as String,
            description: e['description'] is String
                ? e['description'] as String
                : '',
          ),
    ];
    return concerns.isEmpty ? null : concerns;
  }
}
