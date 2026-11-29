import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/orders/data/order_repository.dart';
import 'package:micay_app/features/orders/domain/order_models.dart';
import 'package:micay_app/features/orders/presentation/order_success_screen.dart';

class _Order extends OrderRepository {
  _Order() : super(Dio());

  @override
  Future<OrderDetail> getById(int id) async => OrderDetail(
    id: id, code: 'ORD-7', orderType: OrderType.online,
    status: OrderStatus.pending, subtotal: 100000, discount: 0,
    totalAmount: 100000, items: const [],
  );
}

void main() {
  testWidgets('success receipt uses dark theme text on dark surface', (tester) async {
    final router = GoRouter(initialLocation: '/orders/7/success', routes: [
      GoRoute(path: '/orders/7/success', builder: (_, __) => const OrderSuccessScreen(orderId: 7)),
      GoRoute(path: '/orders/7', builder: (_, __) => const Scaffold()),
      GoRoute(path: '/home', builder: (_, __) => const Scaffold()),
    ]);
    addTearDown(router.dispose);
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith((_) =>
          AuthController(AuthRepository(Dio()), bootstrap: false)..debugSetAuthenticated()),
        orderRepositoryProvider.overrideWithValue(_Order()),
      ],
      child: MaterialApp.router(theme: AppTheme.dark(), routerConfig: router),
    ));
    await tester.pump();
    await tester.pump(const Duration(seconds: 1));

    final totalLabel = tester.widget<Text>(find.text('Tổng thanh toán'));
    expect(totalLabel.style?.color, AppTheme.dark().colorScheme.onSurface);
    expect(tester.takeException(), isNull);
  });
}
