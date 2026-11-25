import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/features/cart/data/cart_repository.dart';
import 'package:micay_app/features/cart/data/pending_checkout_store.dart';
import 'package:micay_app/features/cart/presentation/cart_controller.dart';
import 'package:micay_app/features/home/data/home_repository.dart';
import 'package:micay_app/features/home/presentation/home_controller.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/domain/menu_models.dart';
import 'package:micay_app/features/menu/presentation/menu_detail_screen.dart';
import 'package:micay_app/features/menu/presentation/menu_screen.dart';

const _menu = {
  'id': 1,
  'name': 'Mì cay bò nhỏ',
  'slug': 'mi-cay-bo-nho',
  'image_url': '',
  'price': 69000,
  'category_name': 'Mì cay',
  'rating_summary': {'count': 11, 'average': 4.8},
};

Map<String, dynamic> _page(int page) => {
  'items': [
    {
      'rating': 5,
      'comment': page == 1 ? 'Nước dùng ngon' : 'Món ăn vừa miệng',
      'created_at': '2026-11-25T04:00:00+00:00',
      'user': {'name': 'Khách thử món'},
      'photos': [
        {'id': 21, 'url': 'https://example.test/review.jpg'},
      ],
    },
  ],
  'summary': _menu['rating_summary'],
  'meta': {'current_page': page, 'last_page': 2, 'total': 11},
};

class _HomeController extends HomeController {
  _HomeController() : super(HomeRepository(Dio()));

  @override
  Future<void> load({bool force = false}) async {}
}

void main() {
  testWidgets('mở đánh giá công khai từ Thực đơn, xem ảnh và trang cũ hơn', (
    tester,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(360, 780);
    tester.platformDispatcher.textScaleFactorTestValue = 1.3;
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    final requestedPages = <int>[];
    final dio = Dio()
      ..interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            expect(request.extra['public'], isTrue);
            final Object payload;
            switch (request.path) {
              case '/menu':
                payload = [_menu];
              case '/menu/flash-sales':
                payload = [];
              case '/menu-items/1/reviews':
                final page = request.queryParameters['page'] as int;
                requestedPages.add(page);
                payload = _page(page);
              default:
                fail('Unexpected path ${request.path}');
            }
            handler.resolve(
              Response(requestOptions: request, data: {'data': payload}),
            );
          },
        ),
      );
    addTearDown(dio.close);

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          homeControllerProvider.overrideWith((_) => _HomeController()),
          menuRepositoryProvider.overrideWithValue(MenuRepository(dio)),
        ],
        child: MaterialApp(
          theme: AppTheme.light(),
          home: const Scaffold(body: MenuScreen()),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(requestedPages, isEmpty);
    await tester.tap(find.text('4,8 (11)'));
    await tester.pumpAndSettle();
    expect(find.text('Đánh giá món'), findsOneWidget);
    expect(find.text('4,8/5 sao · 11 đánh giá'), findsOneWidget);
    expect(find.text('Khách thử món'), findsOneWidget);
    expect(find.text('Nước dùng ngon'), findsOneWidget);
    expect(requestedPages, [1]);

    await tester.tap(find.byTooltip('Mở ảnh đánh giá 1'));
    await tester.pumpAndSettle();
    expect(find.text('Ảnh đánh giá'), findsOneWidget);
    await tester.tap(find.text('Đóng'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('Cũ hơn'));
    await tester.pumpAndSettle();
    expect(find.text('Món ăn vừa miệng'), findsOneWidget);
    expect(find.text('Mới hơn'), findsOneWidget);
    expect(requestedPages, [1, 2]);
  });

  testWidgets('chi tiết đánh giá báo rõ khi món chưa có nhận xét', (
    tester,
  ) async {
    final dio = Dio()
      ..interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            handler.resolve(
              Response(
                requestOptions: request,
                data: request.path == '/cart/toppings'
                    ? {'data': []}
                    : {
                        'data': {
                          'items': [],
                          'summary': {'count': 0, 'average': 0},
                          'meta': {
                            'current_page': 1,
                            'last_page': 1,
                            'total': 0,
                          },
                        },
                      },
              ),
            );
          },
        ),
      );
    addTearDown(dio.close);
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          menuRepositoryProvider.overrideWithValue(MenuRepository(dio)),
          cartControllerProvider.overrideWith(
            (_) => CartController(CartRepository(dio), PendingCheckoutStore(0)),
          ),
        ],
        child: MaterialApp(
          home: MenuDetailScreen(
            item: MenuItem.fromJson({..._menu}..remove('rating_summary')),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    final link = find.text('Xem đánh giá');
    await tester.ensureVisible(link);
    await tester.tap(link);
    await tester.pumpAndSettle();
    expect(find.text('Chưa có đánh giá nào.'), findsOneWidget);
  });
}
