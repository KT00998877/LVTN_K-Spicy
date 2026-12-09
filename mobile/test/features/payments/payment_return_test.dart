import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/app/router.dart';
import 'package:micay_app/core/deep_link/deep_link_service.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/domain/app_user.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/payments/data/payment_repository.dart';

class _Auth extends AuthController {
  _Auth() : super(AuthRepository(Dio()), bootstrap: false);

  void restore() {
    state = AuthState(
      status: AuthStatus.authenticated,
      token: 'test-session',
      user: AppUser(
        id: 1,
        name: 'Khách',
        email: 'customer@example.test',
        role: UserRole.customer,
      ),
    );
  }
}

void main() {
  test('payment deep links preserve only the parameters used by the app', () {
    expect(
      PaymentReturnPayload.routeFor(
        Uri.parse('micay://payment/return?code=VNP123&order_id=4&status=paid'),
      ),
      '/payment/return?code=VNP123&order_id=4',
    );
    expect(
      PaymentReturnPayload.routeFor(Uri.parse('micay://auth/google/callback')),
      isNull,
    );
    expect(
      PaymentReturnPayload.routeFor(
        Uri.parse('micay://payment/return?order_id=4'),
      ),
      isNull,
    );
  });

  for (final gateway in PaymentGateway.values) {
    testWidgets('${gateway.label} return waits for auth and checks Laravel', (
      tester,
    ) async {
      final paypal = gateway == PaymentGateway.paypal;
      final auth = _Auth();
      final requests = <RequestOptions>[];
      final dio = Dio()
        ..interceptors.add(
          InterceptorsWrapper(
            onRequest: (request, handler) {
              requests.add(request);
              handler.resolve(
                Response(
                  requestOptions: request,
                  data: {
                    'status': paypal ? 'cancelled' : 'paid',
                    'order_id': 4,
                    'amount': 50000,
                    if (paypal) 'sandbox_amount': '2.00',
                    'can_retry': paypal,
                  },
                ),
              );
            },
          ),
        );
      final container = ProviderContainer(
        overrides: [
          authControllerProvider.overrideWith((_) => auth),
          paymentRepositoryProvider.overrideWithValue(PaymentRepository(dio)),
        ],
      );
      addTearDown(dio.close);
      addTearDown(container.dispose);
      final router = container.read(routerProvider);
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: MaterialApp.router(routerConfig: router),
        ),
      );
      final code = paypal ? 'PPL123' : 'VNP123';
      router.go(
        'micay://payment/return?code=$code&order_id=4'
        '${paypal ? '&provider=paypal&cancelled=1' : ''}&status=paid',
      );
      await tester.pump();
      expect(requests, isEmpty);
      auth.restore();
      await tester.pumpAndSettle();
      expect(requests, hasLength(1));
      expect(
        requests.single.path,
        paypal ? '/payments/paypal/$code/resolve' : '/payments/$code/status',
      );
      expect(requests.single.method, paypal ? 'POST' : 'GET');
      if (paypal) {
        expect(requests.single.data, {'cancelled': true});
        expect(find.text('2.00 USD'), findsOneWidget);
      }
      expect(
        find.text(paypal ? 'Thanh toán đã bị huỷ' : 'Thanh toán thành công'),
        findsOneWidget,
      );
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }
}
