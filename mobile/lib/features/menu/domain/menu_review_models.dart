import '../../account/domain/review_models.dart';

class MenuRatingSummary {
  const MenuRatingSummary({required this.count, required this.average});

  final int count;
  final double average;

  String get displayAverage =>
      average.toStringAsFixed(1).replaceFirst('.', ',');

  factory MenuRatingSummary.fromJson(Map<String, dynamic> json) =>
      MenuRatingSummary(
        count: (json['count'] as num?)?.toInt() ?? 0,
        average: (json['average'] as num?)?.toDouble() ?? 0,
      );
}

class MenuReview {
  const MenuReview({
    required this.author,
    required this.rating,
    required this.comment,
    required this.createdAt,
    required this.photos,
    this.managerReply,
  });

  final String author;
  final int rating;
  final String comment;
  final DateTime? createdAt;
  final List<ReviewPhoto> photos;
  final String? managerReply;

  factory MenuReview.fromJson(Map<String, dynamic> json) {
    final name = (json['user'] as Map?)?['name']?.toString().trim();
    return MenuReview(
      author: name == null || name.isEmpty ? 'Khách hàng' : name,
      rating: (json['rating'] as num).toInt(),
      comment: json['comment']?.toString().trim() ?? '',
      createdAt: DateTime.tryParse(
        json['created_at']?.toString() ?? '',
      )?.toLocal(),
      photos: (json['photos'] as List? ?? const [])
          .map((photo) => ReviewPhoto.fromJson(photo as Map<String, dynamic>))
          .where((photo) => photo.url.isNotEmpty)
          .toList(),
      managerReply: json['manager_reply']?.toString(),
    );
  }
}

class MenuReviewsPage {
  const MenuReviewsPage({
    required this.items,
    required this.summary,
    required this.meta,
  });

  final List<MenuReview> items;
  final MenuRatingSummary summary;
  final PageMeta meta;

  factory MenuReviewsPage.fromJson(Map<String, dynamic> json) =>
      MenuReviewsPage(
        items: (json['items'] as List)
            .map((item) => MenuReview.fromJson(item as Map<String, dynamic>))
            .toList(),
        summary: MenuRatingSummary.fromJson(
          json['summary'] as Map<String, dynamic>,
        ),
        meta: PageMeta.fromJson(json['meta'] as Map<String, dynamic>),
      );
}
