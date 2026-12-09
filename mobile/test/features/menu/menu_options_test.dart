import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/features/cart/data/cart_repository.dart';
import 'package:micay_app/features/cart/data/pending_checkout_store.dart';
import 'package:micay_app/features/cart/presentation/cart_controller.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/domain/menu_models.dart';
import 'package:micay_app/features/menu/presentation/menu_detail_screen.dart';
import 'package:micay_app/features/menu/presentation/quick_add_sheet.dart';
import 'package:micay_app/shared/widgets/common_widgets.dart';

void main() {
  for (final category in ['mi-cay-han-quoc', 'do-uong']) {
    testWidgets('menu detail options for $category', (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(400, 800);
      addTearDown(tester.view.resetDevicePixelRatio);
      addTearDown(tester.view.resetPhysicalSize);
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
        child: MaterialApp(
          theme: AppTheme.dark(),
          home: MenuDetailScreen(item: item),
        ),
      ));
      await tester.pumpAndSettle();
      final noodle = category == 'mi-cay-han-quoc';
      expect(find.text('Cấp độ cay'), noodle ? findsOneWidget : findsNothing);
      expect(find.text('Cấp 6'), noodle ? findsOneWidget : findsNothing);
      expect(find.text('Cấp 7'), noodle ? findsOneWidget : findsNothing);
      expect(find.text('Topping thêm'), noodle ? findsOneWidget : findsNothing);
      expect(requests.where((path) => path == '/cart/toppings').length,
          noodle ? 1 : 0);

      final stepper = find.byType(QuantityStepper);
      final input = find.descendant(of: stepper, matching: find.byType(TextField));
      final field = tester.widget<TextField>(input);
      final background = tester.widget<Container>(
        find.descendant(of: stepper, matching: find.byType(Container)).first,
      ).decoration! as BoxDecoration;
      final contrast = (field.style!.color!.computeLuminance() + 0.05) /
          (background.color!.computeLuminance() + 0.05);
      expect(contrast, greaterThanOrEqualTo(4.5));

      await tester.enterText(input, '12');
      tester.view.viewInsets = const FakeViewPadding(bottom: 260);
      addTearDown(tester.view.resetViewInsets);
      await tester.pump();
      expect(tester.getBottomRight(input).dy, lessThanOrEqualTo(540));
      expect(find.text('Thêm · 360.000 đ'), findsOneWidget);

      await tester.enterText(input, '200');
      await tester.pump();
      expect(field.controller!.text, '99');
      expect(tester
          .widget<IconButton>(find.descendant(
            of: stepper,
            matching: find.widgetWithIcon(IconButton, Icons.add_rounded),
          ))
          .onPressed, isNull);

      await tester.enterText(input, '');
      await tester.testTextInput.receiveAction(TextInputAction.done);
      await tester.pump();
      expect(field.controller!.text, '99');
      tester.view.resetViewInsets();
      await tester.pump();
      await tester.tap(find.byTooltip('Giảm số lượng'));
      await tester.pump();
      expect(field.controller!.text, '98');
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

      final input = find.descendant(
        of: find.byType(QuantityStepper),
        matching: find.byType(TextField),
      );
      await tester.scrollUntilVisible(
        input,
        100,
        scrollable: find.descendant(
          of: find.byType(QuickAddSheet),
          matching: find.byType(Scrollable),
        ).first,
      );
      await tester.enterText(input, '4');
      await tester.pump();
      expect(find.textContaining('120.000'), findsOneWidget);
    });
  }
}
