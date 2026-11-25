import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/domain/menu_models.dart';
import 'package:micay_app/features/menu/presentation/flash_sale_section.dart';

final _sale = {
  'name': 'Mì cay gà lớn',
  'slug': 'mi-cay-ga-lon',
  'image_url': null,
  'flash_sale': {
    'original_price': 85000,
    'price': 80000,
    'discount': 5000,
    'starts_at': '2026-11-25T15:30:00+07:00',
    'ends_at': '2026-11-25T15:40:00+07:00',
  },
};

void main() {
  test('đọc Flash Sale từ API thực đơn công khai', () async {
    final dio = Dio()
      ..interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            expect(request.path, '/menu/flash-sales');
            expect(request.extra['public'], isTrue);
            handler.resolve(
              Response(
                requestOptions: request,
                data: {
                  'data': [_sale],
                },
              ),
            );
          },
        ),
      );
    addTearDown(dio.close);

    final sales = await MenuRepository(dio).listFlashSales();
    expect(sales.single.price, 80000);
    expect(sales.single.originalPrice, 85000);
    expect(sales.single.endsAt, DateTime.utc(2026, 11, 25, 8, 40));
  });

  testWidgets(
    'Flash Sale hiển thị ở màn hẹp, mở đúng món và tự ẩn khi hết giờ',
    (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(320, 600);
      tester.platformDispatcher.textScaleFactorTestValue = 2;
      addTearDown(tester.view.resetDevicePixelRatio);
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

      final sale = FlashSaleItem.fromJson(_sale);
      final time = StreamController<DateTime>.broadcast();
      addTearDown(time.close);
      final router = GoRouter(
        routes: [
          GoRoute(
            path: '/',
            builder: (_, _) => const Scaffold(
              body: SingleChildScrollView(child: FlashSaleSection()),
            ),
          ),
          GoRoute(
            path: '/menu/:slug',
            builder: (_, state) => Scaffold(
              body: Text('Chi tiết ${state.pathParameters['slug']}'),
            ),
          ),
        ],
      );
      addTearDown(router.dispose);

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            flashSaleItemsProvider.overrideWith((_) async => [sale]),
            flashSaleClockProvider.overrideWith((_) => time.stream),
          ],
          child: MaterialApp.router(routerConfig: router),
        ),
      );
      await tester.pumpAndSettle();

      time.add(sale.startsAt.subtract(const Duration(seconds: 1)));
      await tester.pumpAndSettle();
      expect(find.text('Flash Sale'), findsNothing);

      time.add(sale.startsAt.add(const Duration(minutes: 2)));
      await tester.pumpAndSettle();
      expect(find.text('Flash Sale'), findsOneWidget);
      expect(find.text('80.000 đ'), findsOneWidget);
      expect(find.text('85.000 đ'), findsOneWidget);
      expect(find.text('Còn 00:08:00'), findsOneWidget);
      expect(
        tester
            .widget<LinearProgressIndicator>(
              find.byType(LinearProgressIndicator),
            )
            .value,
        0.8,
      );
      expect(tester.takeException(), isNull);

      final open = find.text('Xem món');
      await tester.ensureVisible(open);
      await tester.tap(open);
      await tester.pumpAndSettle();
      expect(find.text('Chi tiết mi-cay-ga-lon'), findsOneWidget);
      router.pop();
      await tester.pumpAndSettle();

      time.add(sale.endsAt);
      await tester.pumpAndSettle();
      expect(find.text('Flash Sale'), findsNothing);
    },
  );
}
