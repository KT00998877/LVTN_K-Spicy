import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/presentation/menu_review_sheet.dart';

void main() {
  testWidgets('completed purchase can submit rating and comment', (tester) async {
    final calls = <RequestOptions>[];
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        calls.add(request);
        handler.resolve(Response(requestOptions: request, data: {
          'data': request.method == 'GET'
              ? {'can_review': true, 'existing_review': null}
              : {'id': 1},
        }));
      }));
    addTearDown(dio.close);
    await tester.pumpWidget(ProviderScope(
      overrides: [menuRepositoryProvider.overrideWithValue(MenuRepository(dio))],
      child: MaterialApp(home: Scaffold(body: Builder(builder: (context) =>
          TextButton(
            onPressed: () => MenuReviewSheet.show(context, 3, 'Mì cay'),
            child: const Text('Đánh giá món'),
          )))),
    ));
    await tester.tap(find.text('Đánh giá món'));
    await tester.pumpAndSettle();
    expect(calls.first.path, '/reviews/menu-item/3/eligibility');
    await tester.tap(find.byTooltip('4 sao'));
    await tester.enterText(find.byType(TextField), 'Ngon');
    await tester.tap(find.text('Gửi đánh giá'));
    await tester.pumpAndSettle();
    expect(calls.last.path, '/reviews');
    final form = calls.last.data as FormData;
    expect(Map.fromEntries(form.fields), {
      'menu_item_id': '3', 'rating': '4', 'comment': 'Ngon',
    });
  });

  testWidgets('ineligible customer cannot submit', (tester) async {
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        handler.resolve(Response(requestOptions: request, data: {
          'data': {'can_review': false, 'existing_review': null},
        }));
      }));
    addTearDown(dio.close);
    await tester.pumpWidget(ProviderScope(
      overrides: [menuRepositoryProvider.overrideWithValue(MenuRepository(dio))],
      child: const MaterialApp(home: Scaffold(body: MenuReviewSheet(menuItemId: 3, name: 'Mì cay'))),
    ));
    await tester.pumpAndSettle();
    expect(find.text('Bạn cần hoàn thành đơn có món này trước khi đánh giá.'), findsOneWidget);
    expect(find.text('Gửi đánh giá'), findsNothing);
  });

  testWidgets('existing review can be edited', (tester) async {
    final calls = <RequestOptions>[];
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        calls.add(request);
        handler.resolve(Response(requestOptions: request, data: {
          'data': request.method == 'GET'
              ? {'can_review': false, 'existing_review': {'id': 9, 'rating': 3, 'comment': 'Ổn'}}
              : {'id': 9},
        }));
      }));
    addTearDown(dio.close);
    await tester.pumpWidget(ProviderScope(
      overrides: [menuRepositoryProvider.overrideWithValue(MenuRepository(dio))],
      child: const MaterialApp(home: Scaffold(body: MenuReviewSheet(menuItemId: 3, name: 'Mì cay'))),
    ));
    await tester.pumpAndSettle();
    expect(find.text('Sửa đánh giá'), findsOneWidget);
    expect(find.text('Ổn'), findsOneWidget);
    await tester.tap(find.byTooltip('5 sao'));
    await tester.tap(find.text('Lưu đánh giá'));
    await tester.pumpAndSettle();
    expect(calls.last.path, '/reviews/9');
    expect(Map.fromEntries((calls.last.data as FormData).fields)['rating'], '5');
  });
}
