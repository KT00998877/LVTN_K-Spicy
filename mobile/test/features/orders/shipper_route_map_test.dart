import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';
import 'package:micay_app/core/api/api_exception.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/orders/data/order_repository.dart';
import 'package:micay_app/features/orders/domain/shipper_route.dart';
import 'package:micay_app/features/orders/domain/shipper_tracking.dart';
import 'package:micay_app/features/orders/presentation/shipper_route_map_screen.dart';

const _pollInterval = Duration(seconds: 10);

void main() {
  testWidgets('dời biểu tượng theo GPS và dừng khi đã giao hàng', (
    tester,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(320, 680);
    tester.platformDispatcher.textScaleFactorTestValue = 2;
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);

    final repository = _TrackingRepository();
    await tester.pumpWidget(_app(repository));
    await tester.pumpAndSettle();

    final layer = find.byType(MarkerLayer);
    Iterable<LatLng> positions() =>
        tester.widget<MarkerLayer>(layer).markers.map((marker) => marker.point);
    expect(positions(), hasLength(2));
    expect(find.text('Đang chờ tài xế cập nhật GPS.'), findsOneWidget);

    repository.location = _location(10.034);
    await tester.pump(_pollInterval);
    await tester.pumpAndSettle();
    expect(positions(), contains(const LatLng(10.034, 105.770)));
    expect(
      find.descendant(of: layer, matching: find.byType(CustomPaint)),
      findsOneWidget,
    );
    expect(find.textContaining('650 m'), findsOneWidget);
    expect(find.byTooltip('Về vị trí tài xế'), findsOneWidget);

    final camera = tester
        .widget<FlutterMap>(find.byType(FlutterMap))
        .mapController!;
    final initialCenter = camera.camera.center;
    await tester.drag(find.byType(FlutterMap), const Offset(80, 0));
    await tester.pumpAndSettle();
    final pannedCenter = camera.camera.center;
    expect(pannedCenter, isNot(initialCenter));

    repository.location = _location(10.035);
    await tester.pump(_pollInterval);
    await tester.pumpAndSettle();
    expect(positions(), contains(const LatLng(10.035, 105.770)));
    expect(positions(), isNot(contains(const LatLng(10.034, 105.770))));
    expect(camera.camera.center, pannedCenter);

    await tester.tap(find.byTooltip('Về vị trí tài xế'));
    await tester.pumpAndSettle();
    expect(camera.camera.center, const LatLng(10.035, 105.770));

    repository.locationError = true;
    await tester.pump(_pollInterval);
    await tester.pumpAndSettle();
    expect(positions(), contains(const LatLng(10.035, 105.770)));
    expect(find.text('Vị trí ghi nhận gần nhất'), findsOneWidget);

    repository.locationError = false;
    repository.location = ShipperTracking.fromJson({'status': 'DELIVERED'});
    await tester.pump(_pollInterval);
    await tester.pumpAndSettle();
    expect(positions(), hasLength(2));
    expect(find.text('Đơn đã giao'), findsOneWidget);
    expect(find.byTooltip('Về vị trí tài xế'), findsNothing);
    final calls = repository.locationCalls;
    await tester.pump(_pollInterval);
    expect(repository.locationCalls, calls);
    expect(tester.takeException(), isNull);
  });

  testWidgets('vẫn hiển thị GPS nếu đơn không có dữ liệu tuyến đường', (
    tester,
  ) async {
    final repository = _TrackingRepository(hasRoute: false)
      ..location = _location(10.034);
    await tester.pumpWidget(_app(repository));
    await tester.pumpAndSettle();

    final markers = tester
        .widget<MarkerLayer>(find.byType(MarkerLayer))
        .markers;
    expect(markers.single.point, const LatLng(10.034, 105.770));
    final calls = repository.locationCalls;

    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pump(_pollInterval);
    expect(repository.locationCalls, calls);
    expect(tester.takeException(), isNull);
  });
}

Widget _app(_TrackingRepository repository) => ProviderScope(
  overrides: [
    orderRepositoryProvider.overrideWithValue(repository),
    authControllerProvider.overrideWith(
      (_) => AuthController(AuthRepository(Dio()), bootstrap: false),
    ),
  ],
  child: const MaterialApp(home: ShipperRouteMapScreen(orderId: 7)),
);

ShipperTracking _location(double latitude) => ShipperTracking.fromJson({
  'status': 'DELIVERING',
  'data': {
    'latitude': latitude,
    'longitude': 105.770,
    'shipper_name': 'Tài xế Minh',
    'is_fresh': true,
    'remaining_distance_km': 0.65,
    'last_seen_at': '2026-11-27T10:00:00+07:00',
  },
});

class _TrackingRepository extends OrderRepository {
  _TrackingRepository({this.hasRoute = true}) : super(Dio());

  final bool hasRoute;
  var location = ShipperTracking.fromJson({'status': 'DELIVERING'});
  bool locationError = false;
  int locationCalls = 0;

  @override
  Future<ShipperTracking> getShipperTracking(int id) async {
    expect(id, 7);
    locationCalls++;
    if (locationError) throw const ApiException(message: 'Mất kết nối');
    return location;
  }

  @override
  Future<ShipperRoute> getRoute(int id) async {
    expect(id, 7);
    if (!hasRoute) throw const ApiException(message: 'Thiếu tọa độ đơn hàng');
    return ShipperRoute(
      restaurant: const RouteEndpoint(
        name: 'K-Spicy',
        address: 'Cần Thơ',
        latitude: 10.03,
        longitude: 105.768,
      ),
      customer: const RouteEndpoint(
        name: 'Khách hàng',
        address: 'Điểm giao',
        latitude: 10.04,
        longitude: 105.773,
      ),
      route: const RouteData(polyline: '', distanceKm: 1.5, durationMin: 10),
    );
  }
}
