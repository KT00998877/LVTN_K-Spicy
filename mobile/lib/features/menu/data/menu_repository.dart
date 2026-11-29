import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/dio_client.dart';
import '../domain/menu_models.dart';
import '../domain/menu_review_models.dart';

/// ============================================================
/// 🍜 MENU REPOSITORY — giao tiếp /api/menu
/// ============================================================
class MenuRepository {
  MenuRepository(this._dio);
  final Dio _dio;

  Future<Map<String, dynamic>> listComboReviews(int comboId) async {
    final response = await _dio.publicGet<Map<String, dynamic>>('/combos/$comboId/reviews');
    return response.data!['data'] as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> comboReviewEligibility(int comboId) async {
    final response = await _dio.get<Map<String, dynamic>>('/combos/$comboId/reviews/eligibility');
    return response.data!['data'] as Map<String, dynamic>;
  }

  Future<void> saveComboReview(int comboId, int rating, String comment) async {
    await _dio.post<void>('/combos/$comboId/reviews', data: {'rating': rating, 'comment': comment});
  }

  /// GET /api/menu/flash-sales
  Future<List<FlashSaleItem>> listFlashSales() async {
    final response = await _dio.publicGet<Map<String, dynamic>>('/menu/flash-sales');
    final rows = response.data?['data'] as List? ?? const [];
    return rows.map((row) => FlashSaleItem.fromJson(row as Map<String, dynamic>)).toList();
  }

  Future<MenuReviewsPage> listReviews(int menuItemId, {int page = 1}) async {
    final response = await _dio.publicGet<Map<String, dynamic>>(
      '/menu-items/$menuItemId/reviews',
      query: {'page': page, 'per_page': 10},
    );
    return MenuReviewsPage.fromJson(response.data!['data'] as Map<String, dynamic>);
  }

  Future<Map<String, dynamic>> reviewEligibility(int menuItemId) async {
    try {
      final response = await _dio.get<Map<String, dynamic>>(
        '/reviews/menu-item/$menuItemId/eligibility',
      );
      return response.data!['data'] as Map<String, dynamic>;
    } on DioException catch (e) {
      throw e.error is ApiException ? e.error! : apiExceptionFromDio(e);
    }
  }

  Future<void> saveReview({
    required int menuItemId,
    required int rating,
    required String comment,
    int? reviewId,
  }) async {
    try {
      final data = FormData.fromMap({
        if (reviewId == null) 'menu_item_id': menuItemId,
        'rating': rating,
        'comment': comment,
      });
      await _dio.post<void>(
        reviewId == null ? '/reviews' : '/reviews/$reviewId',
        data: data,
      );
    } on DioException catch (e) {
      throw e.error is ApiException ? e.error! : apiExceptionFromDio(e);
    }
  }

  /// GET /api/menu
  Future<List<MenuItem>> list({
    String? categorySlug,
    String? search,
    int? spicyLevel,
    String? sort,
  }) async {
    try {
      final res = await _dio.publicGet<Map<String, dynamic>>(
        '/menu',
        query: {
          if (categorySlug != null && categorySlug.isNotEmpty)
            'category': categorySlug,
          if (search != null && search.trim().isNotEmpty)
            'search': search.trim(),
          if (spicyLevel != null) 'spicy_level': spicyLevel,
          if (sort != null) 'sort': sort,
        },
      );
      final data = res.data?['data'] as List? ?? [];
      return data
          .map((e) => MenuItem.fromJson(e as Map<String, dynamic>))
          .toList();
    } on DioException catch (e) {
      throw apiExceptionFromDio(e);
    }
  }

  /// GET /api/menu/{slug}
  Future<MenuItem> getBySlug(String slug) async {
    try {
      final res = await _dio.publicGet<Map<String, dynamic>>('/menu/$slug');
      final data = res.data?['data'] as Map<String, dynamic>?;
      if (data == null) {
        throw const ApiException(message: 'Không tìm thấy món ăn');
      }
      return MenuItem.fromJson(data);
    } on DioException catch (e) {
      throw apiExceptionFromDio(e);
    }
  }

  /// GET /api/cart/toppings
  Future<List<Topping>> getToppings() async {
    try {
      final res = await _dio.get<Map<String, dynamic>>('/cart/toppings');
      final data = res.data?['data'] as List? ?? [];
      return data
          .map((e) => Topping.fromJson(e as Map<String, dynamic>))
          .toList();
    } on DioException catch (e) {
      throw apiExceptionFromDio(e);
    }
  }
}

final menuRepositoryProvider = Provider<MenuRepository>((ref) {
  return MenuRepository(ref.watch(dioProvider));
});
