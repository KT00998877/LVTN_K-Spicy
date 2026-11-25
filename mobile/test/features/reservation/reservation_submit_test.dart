import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:micay_app/features/auth/domain/app_user.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/reservation/data/reservation_local_cache.dart';
import 'package:micay_app/features/reservation/data/reservation_repository.dart';
import 'package:micay_app/features/reservation/domain/reservation_models.dart';
import 'package:micay_app/features/reservation/presentation/reservation_booking_screen.dart';
import 'package:micay_app/features/reservation/presentation/reservation_form_controller.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _SuccessfulRepository extends ReservationRepository {
  _SuccessfulRepository() : super(Dio());

  @override
  Future<ReservationOptions> fetchOptions() async =>
      ReservationOptions.fromJson({});

  @override
  Future<List<String>> fetchAvailableTimes(
    String date,
    int guests,
    String location,
  ) async => ['18:00'];

  @override
  Future<ReservationReceipt> create(ReservationForm form) async =>
      ReservationReceipt(
        id: 42,
        customerName: form.customerName,
        guestCount: form.guestCount,
        reservedDate: form.reservedDate,
        reservedTime: form.reservedTime,
        status: ReservationStatus.pending,
      );
}

class _FailingCache extends ReservationLocalCache {
  _FailingCache(super.prefs);

  @override
  Future<void> saveReceipt(ReservationReceipt receipt) async {
    throw StateError('storage unavailable');
  }
}

void main() {
  setUpAll(() => initializeDateFormatting('vi'));

  test('đặt bàn thành công dù lưu lịch sử tại máy thất bại', () async {
    SharedPreferences.setMockInitialValues({});
    final cache = _FailingCache(await SharedPreferences.getInstance());
    final controller = ReservationFormController(_SuccessfulRepository());
    final receipt = await controller.submit(
      form: ReservationForm(
        customerName: 'Nguyễn An',
        customerPhone: '0912345678',
        guestCount: 2,
        reservedDate: DateTime(2026, 11, 2),
        reservedTime: '18:00',
      ),
      cache: cache,
    );

    expect(receipt?.id, 42);
    expect(controller.state.errorMessage, isNull);
    expect(controller.state.isSubmitting, false);
    controller.dispose();
  });

  for (final (size, textScale, action) in [
    (const Size(820, 360), 1.0, 'Đặt thêm bàn khác'),
    (const Size(320, 560), 2.0, 'Về trang chủ'),
  ]) {
    testWidgets('phiếu đặt bàn dùng được ở $size với hệ số chữ $textScale', (
      tester,
    ) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = size;
      tester.view.padding = const FakeViewPadding(top: 20, bottom: 16);
      tester.platformDispatcher.textScaleFactorTestValue = textScale;
      addTearDown(tester.view.resetDevicePixelRatio);
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetPadding);
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      SharedPreferences.setMockInitialValues({});

      final router = GoRouter(
        initialLocation: '/booking',
        routes: [
          GoRoute(
            path: '/',
            builder: (_, _) => const Scaffold(body: Text('Trang chủ')),
            routes: [
              GoRoute(
                path: 'booking',
                builder: (_, _) => const ReservationBookingScreen(),
              ),
            ],
          ),
        ],
      );
      addTearDown(router.dispose);

      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            reservationRepositoryProvider.overrideWithValue(
              _SuccessfulRepository(),
            ),
            currentUserProvider.overrideWithValue(
              AppUser(
                id: 1,
                name: 'Nguyễn Thị Phương Linh',
                email: '',
                role: UserRole.customer,
                phone: '0912345678',
              ),
            ),
          ],
          child: MaterialApp.router(routerConfig: router),
        ),
      );
      await tester.pumpAndSettle();

      final submit = find.text('Gửi yêu cầu đặt bàn');
      await tester.scrollUntilVisible(
        submit,
        160,
        scrollable: find
            .descendant(
              of: find.byType(ListView),
              matching: find.byType(Scrollable),
            )
            .first,
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(submit);
      await tester.pumpAndSettle();
      expect(submit.hitTestable(), findsOneWidget);
      await tester.tap(submit);
      await tester.pumpAndSettle();

      expect(tester.takeException(), isNull);
      expect(find.text('Đã gửi yêu cầu đặt bàn'), findsOneWidget);

      final button = find.text(action);
      await tester.ensureVisible(button);
      await tester.pumpAndSettle();
      expect(button.hitTestable(), findsOneWidget);
      expect(
        tester.getBottomRight(button).dy,
        lessThanOrEqualTo(size.height - 16),
      );
      await tester.tap(button);
      await tester.pumpAndSettle();

      expect(find.byType(BottomSheet), findsNothing);
      expect(
        find.text(action == 'Về trang chủ' ? 'Trang chủ' : 'Đặt bàn'),
        findsOneWidget,
      );
    });
  }
}
