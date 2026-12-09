import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/cart/data/cart_repository.dart';
import 'package:micay_app/features/cart/data/pending_checkout_store.dart';
import 'package:micay_app/features/cart/domain/cart_models.dart';
import 'package:micay_app/features/cart/presentation/cart_controller.dart';
import 'package:micay_app/features/cart/presentation/checkout_screen.dart';
import 'package:micay_app/features/checkout/data/checkout_repository.dart';
import 'package:micay_app/features/checkout/domain/delivery_point.dart';
import 'package:micay_app/features/voucher/data/voucher_models.dart';
import 'package:micay_app/features/voucher/presentation/voucher_picker_field.dart';
import 'package:micay_app/core/utils/money_vnd.dart';

class _CartController extends CartController {
  _CartController() : super(CartRepository(Dio()), PendingCheckoutStore(0)) {
    state = CartState(cart: Cart(
      id: 1, version: 1, totalItems: 1, totalQuantity: 1,
      subtotal: 100000, comboLines: const [],
      items: [CartItem(
        id: 7, menuItemId: 3, menuItemName: 'Mì cay', menuItemImageUrl: '',
        quantity: 1, spicyLevel: 0, toppings: const [], toppingIds: const [],
        unitPrice: 100000, toppingPrice: 0, subtotal: 100000,
      )],
    ));
  }

  @override
  Future<void> refresh() async {}
}

class _Quotes extends CheckoutRepository {
  _Quotes() : super(Dio());
  final requestedPoints = <int>[];
  final requestedProviders = <String?>[];

  @override
  Future<Map<String, dynamic>> config() async => {
    'latitude': 10.03,
    'longitude': 105.78,
  };

  @override
  Future<CheckoutQuote> quote(Map<String, dynamic> input) async {
    expect(input, containsPair('order_type', 'ONLINE'));
    expect(input, containsPair('delivery_latitude', 10.03));
    expect(input, containsPair('delivery_longitude', 105.78));
    final points = input['points_redeemed'] as int;
    requestedPoints.add(points);
    requestedProviders.add(input['payment_provider'] as String?);
    return CheckoutQuote({
      'total': 100000 - points * 1000,
      'balance': 100, 'max_points': 100,
      'shipping_fee': 0, 'voucher_discount': 0, 'points_discount': points * 1000,
      'paypal_sandbox_amount': '3.80',
    });
  }
}

void main() {
  testWidgets('checkout recalculates total after points change without update button', (tester) async {
    tester.view.physicalSize = const Size(375, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final quotes = _Quotes();
    await tester.pumpWidget(ProviderScope(
      overrides: [
        cartControllerProvider.overrideWith((_) => _CartController()),
        checkoutRepositoryProvider.overrideWithValue(quotes),
        authControllerProvider.overrideWith((_) => AuthController(AuthRepository(Dio()), bootstrap: false)),
      ],
      child: const MaterialApp(home: CheckoutScreen()),
    ));
    await tester.pumpAndSettle();
    expect(find.text('Mang đi'), findsNothing);
    expect(quotes.requestedPoints, isEmpty);
    final mapButton = find.text('Chọn vị trí giao hàng (bắt buộc)');
    await tester.scrollUntilVisible(mapButton, 250, scrollable: find.byType(Scrollable).first);
    await tester.tap(mapButton);
    await tester.pump();
    tester.state<NavigatorState>(find.byType(Navigator)).pop(
      const DeliveryPoint(latitude: 10.03, longitude: 105.78, address: 'Địa chỉ giao hàng'),
    );
    await tester.pumpAndSettle();
    expect(quotes.requestedPoints, [0]);

    await tester.enterText(find.byKey(const ValueKey('checkout-points')), '5');
    await tester.pumpAndSettle();
    expect(quotes.requestedPoints, [0, 5]);
    await tester.scrollUntilVisible(
      find.text('Tổng thanh toán'), 250,
      scrollable: find.byType(Scrollable).first,
    );
    expect(find.text(MoneyVnd.format(95000)), findsWidgets);
    expect(find.text('Cập nhật tổng tiền'), findsNothing);
    await tester.ensureVisible(find.text('PayPal'));
    await tester.tap(find.text('PayPal'));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(
      find.text('PayPal Sandbox: 3.80 USD'), 250,
      scrollable: find.byType(Scrollable).first,
    );
    expect(quotes.requestedProviders.last, 'paypal');
    expect(find.text('PayPal Sandbox: 3.80 USD'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('voucher preview fits beside points on a narrow screen', (tester) async {
    tester.view.physicalSize = const Size(320, 700);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: ListView(children: [
      VoucherPickerField(
        appliedCode: 'GIAMGIA2026',
        preview: const VoucherPreview(
          code: 'GIAMGIA2026', name: 'Ưu đãi cho khách hàng', type: 'FIXED',
          value: 50000, discount: 50000, minOrderSubtotal: 0,
        ),
        subtotal: 100000,
        onChanged: (_) {},
      ),
      const SizedBox(height: 16),
      const TextField(decoration: InputDecoration(labelText: 'Điểm muốn sử dụng')),
    ]))));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.text('Điểm muốn sử dụng'), findsOneWidget);
  });
}
