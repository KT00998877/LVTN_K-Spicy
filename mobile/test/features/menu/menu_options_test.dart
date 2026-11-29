import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/cart/data/cart_repository.dart';
import 'package:micay_app/features/cart/data/pending_checkout_store.dart';
import 'package:micay_app/features/cart/presentation/cart_controller.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/domain/menu_models.dart';
import 'package:micay_app/features/menu/presentation/menu_detail_screen.dart';
import 'package:micay_app/features/menu/presentation/quick_add_sheet.dart';

void main() {
  for (final category in ['mi-cay-han-quoc', 'do-uong']) {
    testWidgets('menu detail options for $category', (tester) async {
      final requests = <String>[];
      final dio = Dio()
        ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
          requests.add(request.path);
          handler.resolve(Response(requestOptions: request, data: {'data': []}));
        }));
      addTearDown(dio.close);
      final item = MenuItem(
        id: 1, name: 'Món thử', slug: 'mon-thu', imageUrl: '',
        price: 30000, spicyLevel: 3, categorySlug: category,
      );
      await tester.pumpWidget(ProviderScope(
        overrides: [
          menuRepositoryProvider.overrideWithValue(MenuRepository(dio)),
          cartControllerProvider.overrideWith((_) =>
              CartController(CartRepository(dio), PendingCheckoutStore(0))),
        ],
        child: MaterialApp(home: MenuDetailScreen(item: item)),
      ));
      await tester.pumpAndSettle();
      final noodle = category == 'mi-cay-han-quoc';
      expect(find.text('Cấp độ cay'), noodle ? findsOneWidget : findsNothing);
      expect(find.text('Topping thêm'), noodle ? findsOneWidget : findsNothing);
      expect(requests.where((path) => path == '/cart/toppings').length,
          noodle ? 1 : 0);
    });

    testWidgets('quick add options for $category', (tester) async {
      final item = MenuItem(
        id: 1, name: 'Món thử', slug: 'mon-thu', imageUrl: '',
        price: 30000, spicyLevel: 3, categorySlug: category,
      );
      await tester.pumpWidget(ProviderScope(
        overrides: [
          toppingsProvider.overrideWith((_) async => []),
          cartControllerProvider.overrideWith((_) =>
              CartController(CartRepository(Dio()), PendingCheckoutStore(0))),
        ],
        child: MaterialApp(home: Scaffold(body: QuickAddSheet(item: item))),
      ));
      await tester.pumpAndSettle();
      final noodle = category == 'mi-cay-han-quoc';
      expect(find.text('Cấp độ cay'), noodle ? findsOneWidget : findsNothing);
      expect(find.text('Topping thêm'), noodle ? findsOneWidget : findsNothing);
    });
  }
}
