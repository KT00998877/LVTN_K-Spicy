import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/features/orders/data/order_repository.dart';
import 'package:micay_app/features/orders/presentation/order_controller.dart';
import 'package:micay_app/features/orders/presentation/orders_list_screen.dart';

void main() {
  testWidgets('empty orders menu button opens the registered menu route', (tester) async {
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        handler.resolve(Response(requestOptions: request, data: {'data': []}));
      }));
    addTearDown(dio.close);
    final router = GoRouter(routes: [
      GoRoute(path: '/orders', builder: (_, __) => const OrdersListScreen()),
      GoRoute(path: '/menu', builder: (_, __) => const Scaffold(body: Text('Thực đơn'))),
    ], initialLocation: '/orders');
    addTearDown(router.dispose);

    await tester.pumpWidget(ProviderScope(
      overrides: [orderListControllerProvider.overrideWith((_) => OrderListController(OrderRepository(dio)))],
      child: MaterialApp.router(routerConfig: router),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Khám phá menu'));
    await tester.pumpAndSettle();

    expect(router.routeInformationProvider.value.uri.path, '/menu');
    expect(find.text('Thực đơn'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
