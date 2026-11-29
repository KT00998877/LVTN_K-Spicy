import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/features/cart/data/cart_repository.dart';
import 'package:micay_app/features/cart/data/pending_checkout_store.dart';
import 'package:micay_app/features/cart/presentation/cart_controller.dart';
import 'package:micay_app/features/cart/presentation/cart_screen.dart';
import 'package:micay_app/features/cart/presentation/cart_tab_screen.dart';

class _EmptyCartController extends CartController {
  _EmptyCartController() : super(CartRepository(Dio()), PendingCheckoutStore(0));

  @override
  Future<void> refresh() async {}
}

void main() {
  for (final cart in [const CartScreen(), const CartTabScreen()]) {
    testWidgets('${cart.runtimeType} opens menu from empty cart', (tester) async {
      final router = GoRouter(initialLocation: '/cart', routes: [
        GoRoute(path: '/cart', builder: (_, __) => cart),
        GoRoute(path: '/menu', builder: (_, __) => const Scaffold(body: Text('Thực đơn'))),
      ]);
      addTearDown(router.dispose);

      await tester.pumpWidget(ProviderScope(
        overrides: [cartControllerProvider.overrideWith((_) => _EmptyCartController())],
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
}
