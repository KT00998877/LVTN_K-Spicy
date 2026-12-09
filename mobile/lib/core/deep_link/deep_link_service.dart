import 'dart:async';

import 'package:app_links/app_links.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Nhận link thanh toán và đăng nhập khi khởi động hoặc quay lại ứng dụng.
class DeepLinkService {
  DeepLinkService() {
    _init();
  }

  final AppLinks _appLinks = AppLinks();
  final StreamController<Uri> _controller = StreamController<Uri>.broadcast();
  StreamSubscription<Uri>? _subscription;

  /// Cold-start URI (nếu app được mở từ link khi đang đóng).
  Uri? initialUri;

  Stream<Uri> get stream => _controller.stream;

  Future<void> _init() async {
    try {
      initialUri = await _appLinks.getInitialLink();
      if (_controller.isClosed) return;
      // On Android and iOS app_links emits the initial link on this stream too.
      _subscription = _appLinks.uriLinkStream.listen(
        _controller.add,
        onError: (e) {
          debugPrint('DeepLinkService error: $e');
        },
      );
    } catch (e) {
      debugPrint('DeepLinkService init failed: $e');
    }
  }

  void dispose() {
    _subscription?.cancel();
    _controller.close();
  }
}

final deepLinkServiceProvider = Provider<DeepLinkService>((ref) {
  final service = DeepLinkService();
  ref.onDispose(service.dispose);
  return service;
});

/// ============================================================
/// 📦 PAYMENT DEEP LINK PAYLOAD — model cho link thanh toán
/// ============================================================
class PaymentReturnPayload {
  const PaymentReturnPayload({
    required this.paymentCode,
    required this.orderId,
  });

  final String paymentCode;
  final int orderId;

  factory PaymentReturnPayload.fromUri(Uri uri) {
    final code = uri.queryParameters['code'] ?? '';
    final orderId = int.tryParse(uri.queryParameters['order_id'] ?? '') ?? 0;
    return PaymentReturnPayload(paymentCode: code, orderId: orderId);
  }

  bool get isValid => paymentCode.isNotEmpty && orderId > 0;

  static String? routeFor(Uri uri) {
    if (uri.scheme != 'micay' ||
        uri.host != 'payment' ||
        uri.path != '/return') {
      return null;
    }
    final payload = PaymentReturnPayload.fromUri(uri);
    if (!payload.isValid) return null;
    final paypal = uri.queryParameters['provider'] == 'paypal';
    return Uri(
      path: '/payment/return',
      queryParameters: {
        'code': payload.paymentCode,
        'order_id': '${payload.orderId}',
        if (paypal) 'provider': 'paypal',
        if (paypal && uri.queryParameters['cancelled'] == '1') 'cancelled': '1',
      },
    ).toString();
  }
}
