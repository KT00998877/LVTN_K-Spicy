import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/auth/domain/app_user.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/shipper/data/shipper_repository.dart';
import 'package:micay_app/features/shipper/domain/shipper_models.dart';
import 'package:micay_app/features/shipper/presentation/shipper_controller.dart';
import 'package:micay_app/features/shipper/shipper_home_screen.dart';

void main() {
  testWidgets('assigned order can be declined with a custom reason at phone width', (tester) async {
    final repo = _LayoutRepository();
    await _pumpShipperScreen(tester, repo);

    expect(find.text('Đang giao'), findsWidgets);
    expect(find.text('Nhận đơn'), findsNothing);
    final decline = find.widgetWithText(OutlinedButton, 'Từ chối đơn');
    await tester.scrollUntilVisible(decline, 180, scrollable: find.byType(Scrollable).first);
    await tester.tap(decline);
    await tester.pumpAndSettle();

    expect(find.text('Từ chối giao đơn DH-001'), findsOneWidget);
    final submit = find.descendant(
      of: find.byType(BottomSheet),
      matching: find.byWidgetPredicate((widget) => widget is ElevatedButton),
    );
    expect(tester.widget<ElevatedButton>(submit).onPressed, isNull);
    await tester.tap(find.text('Lý do khác'));
    await tester.pumpAndSettle();
    expect(tester.widget<ElevatedButton>(submit).onPressed, isNull);
    await tester.enterText(find.byType(TextField), 'Không thể đến quán đúng giờ');
    await tester.pumpAndSettle();
    await tester.ensureVisible(submit);
    await tester.tap(submit);
    await tester.pumpAndSettle();

    expect(repo.declinedReason, 'Không thể đến quán đúng giờ');
    expect(find.text('Đã báo quản lý để phân công lại đơn.'), findsOneWidget);
    expect(find.text('DH-001'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('online delivery can report an issue only after confirming arrival', (tester) async {
    await _pumpShipperScreen(tester, _LayoutRepository(delivering: true));
    await tester.tap(find.text('Đang giao').last);
    await tester.pumpAndSettle();

    final arrival = find.text('Đã tới điểm giao').hitTestable();
    await tester.scrollUntilVisible(arrival, 180, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    expect(find.text('Báo sự cố'), findsNothing);

    await tester.tap(arrival);
    await tester.pumpAndSettle();
    expect(find.text('Báo sự cố'), findsOneWidget);
  });
}

Future<void> _pumpShipperScreen(WidgetTester tester, ShipperRepository repo) async {
  tester.view.physicalSize = const Size(390, 844);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);

  await tester.pumpWidget(ProviderScope(overrides: [
    currentUserProvider.overrideWithValue(AppUser(
      id: 1, name: 'Shipper', email: 'shipper@example.test', role: UserRole.shipper)),
    shipperRepositoryProvider.overrideWithValue(repo),
    shipperHomeControllerProvider.overrideWith((ref) => ShipperHomeController(repo)),
  ], child: const MaterialApp(home: ShipperHomeScreen())));
  await tester.pump();
  await tester.pump(const Duration(milliseconds: 100));
}

class _LayoutRepository extends ShipperRepository {
  _LayoutRepository({this.delivering = false}) : super(Dio());
  final bool delivering;
  String? declinedReason;

  DeliveryOrder _order({bool arrived = false}) => DeliveryOrder.fromJson({
    'id': 1, 'code': 'DH-001', 'status': delivering ? 'DELIVERING' : 'READY_NOTIFY_SHIPPER',
    'order_type': 'ONLINE', 'payment_method': 'COD',
    'total_amount': 120000, 'items': [],
    if (delivering) 'picked_up_at': '2026-12-12T05:30:00Z',
    if (arrived) 'arrived_at': '2026-12-12T05:45:00Z',
  });

  @override
  Future<List<DeliveryOrder>> fetchDeliveries() async => [_order()];

  @override
  Future<DeliveryOrder> arrived(int orderId) async => _order(arrived: true);

  @override
  Future<ShipperStats> fetchStats() async => const ShipperStats(
    delivering: 0, awaiting: 0, completedToday: 0, codCollectedToday: 0);

  @override
  Future<bool> declineAssignment(int orderId, String reason) async {
    declinedReason = reason;
    return false;
  }
}
