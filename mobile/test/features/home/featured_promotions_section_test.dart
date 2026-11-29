import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/home/presentation/section_featured_promotions.dart';

void main() {
  testWidgets('chuyển ưu đãi còn hạn và giữ lựa chọn khi làm mới', (
    tester,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(320, 700);
    tester.platformDispatcher.textScaleFactorTestValue = 2;
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

    final now = DateTime.now();
    final first = _promotion(1, now.add(const Duration(days: 1)));
    final second = _promotion(2);
    final expired = _promotion(3, now.subtract(const Duration(days: 1)));
    final promotions = StateProvider((_) => [expired, first, second]);
    final container = ProviderContainer(
      overrides: [
        featuredPromotionsProvider.overrideWith(
          (ref) async => ref.watch(promotions),
        ),
      ],
    );
    addTearDown(container.dispose);

    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: const MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(child: FeaturedPromotionsSection()),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    Future<void> refresh(List<FeaturedPromotion> items) async {
      container.read(promotions.notifier).state = items;
      await tester.pumpAndSettle();
    }

    final previous = find.byTooltip('Ưu đãi trước');
    final next = find.byTooltip('Ưu đãi tiếp theo');
    expect(find.text('1/2'), findsOneWidget);
    expect(find.text('Ưu đãi 1'), findsOneWidget);
    expect(find.text('Ưu đãi 3'), findsNothing);
    expect(tester.getSize(next).height, greaterThanOrEqualTo(48));
    expect(tester.getSize(previous).width, greaterThanOrEqualTo(48));
    expect(tester.takeException(), isNull);

    await refresh([second, expired, first]);
    expect(find.text('Ưu đãi 1'), findsOneWidget);
    expect(find.text('2/2'), findsOneWidget);

    await tester.tap(next);
    await tester.pumpAndSettle();
    expect(find.text('Ưu đãi 2'), findsOneWidget);
    expect(find.text('1/2'), findsOneWidget);

    await tester.tap(previous);
    await tester.pumpAndSettle();
    expect(find.text('Ưu đãi 1'), findsOneWidget);

    await refresh([expired, second]);
    expect(find.text('Ưu đãi 2'), findsOneWidget);
    expect(next, findsNothing);

    await refresh([expired]);
    expect(find.text('ƯU ĐÃI ĐẶC BIỆT'), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('tự ẩn ưu đãi khi hết hạn mà không cần tải lại', (tester) async {
    const timeToExpire = Duration(seconds: 2);
    late DateTime expiresAt;
    var requests = 0;
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          featuredPromotionsProvider.overrideWith((_) async {
            requests++;
            expiresAt = DateTime.now().add(timeToExpire);
            return [_promotion(1, expiresAt)];
          }),
        ],
        child: const MaterialApp(
          home: Scaffold(body: FeaturedPromotionsSection()),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('Ưu đãi 1'), findsOneWidget);

    await tester.runAsync(
      () => Future<void>.delayed(
        expiresAt.difference(DateTime.now()) + const Duration(milliseconds: 10),
      ),
    );
    await tester.pump(timeToExpire);
    await tester.pumpAndSettle();

    expect(find.text('ƯU ĐÃI ĐẶC BIỆT'), findsNothing);
    expect(requests, 1);
  });
}

FeaturedPromotion _promotion(int id, [DateTime? endsAt]) =>
    FeaturedPromotion.fromJson({
      'id': id,
      'name': 'Ưu đãi $id',
      'message': 'Giảm giá cho đơn hàng hôm nay.',
      'voucher_code': 'SPICY$id',
      'ends_at': endsAt?.toIso8601String(),
    });
