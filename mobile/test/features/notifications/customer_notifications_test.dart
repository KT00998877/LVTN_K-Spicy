import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/live_chat/data/live_chat_repository.dart';
import 'package:micay_app/features/live_chat/data/reverb_client.dart';
import 'package:micay_app/features/notifications/data/customer_notifications_repository.dart';
import 'package:micay_app/features/notifications/presentation/customer_notifications_screen.dart';

CustomerNotification _notification({
  required String id,
  required String event,
  Map<String, dynamic> data = const {},
  bool unread = true,
}) => CustomerNotification.fromJson({
  'id': id,
  'data': {'event': event, ...data},
  'read_at': unread ? null : '2026-11-25 04:00:00',
  'created_at': '2026-11-25 04:00:00',
});

class _Repository extends CustomerNotificationsRepository {
  _Repository() : super(Dio());

  bool hasReservation = false;
  final read = <String>[];

  @override
  Future<CustomerNotificationsPage> fetchPage(int page) async =>
      CustomerNotificationsPage(
        items: [
          if (hasReservation)
            _notification(
              id: 'booking',
              event: 'RESERVATION_CONFIRMED',
              unread: !read.contains('booking'),
              data: {
                'reservation_id': 42,
                'name': 'Đặt bàn đã được xác nhận',
                'cta_text': 'Xem đặt bàn',
              },
            ),
          _notification(
            id: 'campaign',
            event: 'PROMO_CAMPAIGN',
            data: {'name': 'Ưu đãi giờ vàng', 'voucher_code': 'GIOVANG'},
          ),
        ],
        unreadCount: hasReservation && !read.contains('booking') ? 2 : 1,
        lastPage: 1,
      );

  @override
  Future<void> markRead(String id) async => read.add(id);
}

class _Reverb extends ReverbClient {
  _Reverb() : super(LiveChatRepository(Dio()));

  final frames = StreamController<Map<String, dynamic>>.broadcast();
  String? channel;

  @override
  Stream<Map<String, dynamic>> get events => frames.stream;

  @override
  Future<void> subscribe(String channelName) async {
    channel = channelName;
  }
}

void main() {
  testWidgets('notification text stays readable in dark mode', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(
          (_) => AuthController(AuthRepository(Dio()), bootstrap: false)
            ..debugSetAuthenticated(),
        ),
        customerNotificationsRepositoryProvider.overrideWithValue(_Repository()),
      ],
      child: MaterialApp(
        theme: AppTheme.dark(),
        home: const CustomerNotificationsScreen(),
      ),
    ));
    await tester.pumpAndSettle();

    final card = tester.widget<Card>(find.byType(Card).first);
    final title = tester.widget<Text>(find.text('Ưu đãi giờ vàng'));
    expect(card.color, isNot(Colors.white));
    expect(title.style?.color, AppTheme.dark().colorScheme.onSurface);
  });

  test('Flash Sale và combo dùng đúng tìm kiếm của thực đơn mobile', () {
    final url = Uri(
      path: '/thuc-don',
      queryParameters: {'search': 'Mì cay bò'},
    );
    final flash = _notification(
      id: 'flash',
      event: 'FLASH_SALE',
      data: {'url': '$url'},
    );
    final combo = _notification(
      id: 'combo',
      event: 'COMBO_PROMOTION',
      data: {'url': '$url'},
    );
    final promo = _notification(
      id: 'promo',
      event: 'PROMO_CAMPAIGN',
      data: {'voucher_code': 'GIOVANG'},
    );

    expect(Uri.parse(flash.destination!).queryParameters, {
      'search': 'Mì cay bò',
    });
    expect(Uri.parse(combo.destination!).queryParameters, {
      'search': 'Mì cay bò',
      'category': 'combo',
    });
    expect(promo.destination, '/cart');
    expect(promo.createdAt?.toUtc(), DateTime.utc(2026, 11, 25, 4));
  });

  testWidgets(
    'chuông cập nhật khi có phản hồi, mở lịch đặt bàn và đánh dấu đã đọc',
    (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(360, 780);
      addTearDown(tester.view.resetDevicePixelRatio);
      addTearDown(tester.view.resetPhysicalSize);
      final repository = _Repository();
      final reverb = _Reverb();
      addTearDown(reverb.frames.close);
      final router = GoRouter(
        routes: [
          GoRoute(
            path: '/',
            builder: (_, _) => const Scaffold(body: CustomerNotificationBell()),
          ),
          GoRoute(
            path: '/notifications',
            builder: (_, _) => const CustomerNotificationsScreen(),
          ),
          GoRoute(
            path: '/reservations/me',
            builder: (_, _) => const Scaffold(body: Text('Lịch đặt bàn')),
          ),
        ],
      );
      addTearDown(router.dispose);

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            authControllerProvider.overrideWith(
              (_) =>
                  AuthController(AuthRepository(Dio()), bootstrap: false)
                    ..debugSetAuthenticated(),
            ),
            customerNotificationsRepositoryProvider.overrideWithValue(
              repository,
            ),
            customerNotificationReverbProvider.overrideWith((_) => reverb),
          ],
          child: MaterialApp.router(routerConfig: router),
        ),
      );
      await tester.pumpAndSettle();
      expect(reverb.channel, 'customer.1');
      expect(find.byTooltip('Thông báo, 1 chưa đọc'), findsOneWidget);

      repository.hasReservation = true;
      reverb.frames.add({
        'id': 'booking',
        'created_at': DateTime.now().toUtc().toIso8601String(),
        'data': {'name': 'Đặt bàn đã được xác nhận'},
      });
      await tester.pumpAndSettle();
      expect(find.byType(SnackBar), findsOneWidget);
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      await tester.tap(find.byTooltip('Thông báo, 2 chưa đọc'));
      await tester.pumpAndSettle();
      expect(find.text('Đặt bàn đã được xác nhận'), findsOneWidget);
      expect(find.text('Mã ưu đãi GIOVANG'), findsOneWidget);
      String? copiedCode;
      final messenger = tester.binding.defaultBinaryMessenger;
      messenger.setMockMethodCallHandler(SystemChannels.platform, (call) async {
        if (call.method == 'Clipboard.setData') {
          copiedCode = (call.arguments as Map)['text'] as String;
        }
        return null;
      });
      addTearDown(
        () => messenger.setMockMethodCallHandler(SystemChannels.platform, null),
      );
      await tester.tap(find.text('Sao chép mã'));
      await tester.pumpAndSettle();
      expect(copiedCode, 'GIOVANG');

      await tester.tap(find.text('Xem đặt bàn'));
      await tester.pumpAndSettle();
      expect(repository.read, ['booking']);
      expect(find.text('Lịch đặt bàn'), findsOneWidget);
      router.pop();
      await tester.pumpAndSettle();
      router.pop();
      await tester.pumpAndSettle();
      expect(find.byTooltip('Thông báo, 1 chưa đọc'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
}
