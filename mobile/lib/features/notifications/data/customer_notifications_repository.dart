import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/dio_client.dart';

class CustomerNotification {
  const CustomerNotification({
    required this.id,
    required this.data,
    required this.isUnread,
    this.createdAt,
  });

  final String id;
  final Map<String, dynamic> data;
  final bool isUnread;
  final DateTime? createdAt;

  String get title => data['name'] as String? ?? 'Thông báo từ K-SPICY';
  String get message => data['message'] as String? ?? '';
  String? get voucherCode => data['voucher_code'] as String?;

  String? get category => switch (data['event']) {
    'FLASH_SALE' => 'Flash Sale',
    'COMBO_PROMOTION' => 'Combo món và nước',
    'PROMO_CAMPAIGN' => 'Ưu đãi từ quán',
    _ when data['reservation_id'] != null => 'Cập nhật đặt bàn',
    _ => null,
  };

  String? get destination {
    if (data['reservation_id'] != null) return '/reservations/me';
    final orderId = int.tryParse('${data['order_id']}');
    if (orderId != null && orderId > 0) return '/orders/$orderId';

    final target = Uri.tryParse('${data['url'] ?? data['landing_url'] ?? ''}');
    if (target?.path == '/thuc-don') {
      final search = target?.queryParameters['search'];
      return Uri(
        path: '/menu',
        queryParameters: {
          if (data['event'] == 'COMBO_PROMOTION') 'category': 'combo',
          if (search != null && search.isNotEmpty) 'search': search,
        },
      ).toString();
    }
    if (target?.path == '/dat-ban') return '/reservation';
    if (target?.path == '/gio-hang' || voucherCode?.isNotEmpty == true) {
      return '/cart';
    }
    return null;
  }

  factory CustomerNotification.fromJson(Map<String, dynamic> json) {
    final rawDate = json['created_at'] as String?;
    // The REST payload stores UTC without an offset. Reverb includes the offset.
    final date = rawDate == null || rawDate.contains('T')
        ? rawDate
        : '${rawDate.replaceFirst(' ', 'T')}Z';
    return CustomerNotification(
      id: json['id'] as String,
      data: Map<String, dynamic>.from(json['data'] as Map? ?? const {}),
      isUnread: json['read_at'] == null,
      createdAt: date == null ? null : DateTime.tryParse(date)?.toLocal(),
    );
  }
}

class CustomerNotificationsPage {
  const CustomerNotificationsPage({
    required this.items,
    required this.unreadCount,
    required this.lastPage,
  });

  final List<CustomerNotification> items;
  final int unreadCount;
  final int lastPage;
}

class CustomerNotificationsRepository {
  CustomerNotificationsRepository(this._dio);

  final Dio _dio;

  Future<CustomerNotificationsPage> fetchPage(int page) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/notifications',
      queryParameters: {'page': page},
    );
    final payload = response.data!;
    final result = payload['data'] as Map;
    return CustomerNotificationsPage(
      items: (result['data'] as List)
          .map(
            (row) => CustomerNotification.fromJson(
              Map<String, dynamic>.from(row as Map),
            ),
          )
          .toList(),
      unreadCount: (payload['unread_count'] as num).toInt(),
      lastPage: (result['last_page'] as num).toInt(),
    );
  }

  Future<void> markRead(String id) async {
    await _dio.patch('/notifications/${Uri.encodeComponent(id)}/read');
  }

  Future<Map<String, dynamic>> authenticateChannel({
    required String socketId,
    required String channelName,
  }) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/broadcasting/auth',
      data: {'socket_id': socketId, 'channel_name': channelName},
    );
    return response.data!;
  }
}

final customerNotificationsRepositoryProvider =
    Provider<CustomerNotificationsRepository>(
      (ref) => CustomerNotificationsRepository(ref.watch(dioProvider)),
    );
