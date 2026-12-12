import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_dotenv/flutter_dotenv.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/app/router.dart';
import 'package:micay_app/core/api/dio_client.dart';
import 'package:micay_app/features/auth/presentation/login_screen.dart';
import 'package:micay_app/features/customer/customer_home_screen.dart';
import 'package:micay_app/features/shipper/shipper_home_screen.dart';

void main() {
  const authError = 'Email/số điện thoại hoặc mật khẩu không chính xác.';

  setUp(() {
    dotenv.testLoad(fileInput: 'BASE_URL=http://example.test/api');
  });

  for (final (role, identifier, destination) in [
    ('CUSTOMER', 'khach@example.test', CustomerHomeScreen),
    ('SHIPPER', '0912345678', ShipperHomeScreen),
    (null, 'khach@example.test', LoginScreen),
  ]) {
    testWidgets(
      'Đăng nhập chung đưa ${role ?? 'tài khoản nhập sai'} tới $destination',
      (tester) async {
        FlutterSecureStorage.setMockInitialValues({});
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(390, 844);
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);

        final attempts = <RequestOptions>[];
        final dio = Dio()
          ..interceptors.add(
            InterceptorsWrapper(
              onRequest: (request, handler) {
                if (request.method == 'POST' &&
                    request.path.endsWith('/login')) {
                  attempts.add(request);
                  if (role != null) {
                    handler.resolve(
                      Response(
                        requestOptions: request,
                        data: {
                          'data': {
                            'user': {
                              'id': 1,
                              'name': 'K-Spicy',
                              'email': identifier,
                            },
                            'roles': [role],
                            'primary_role': role == 'SHIPPER' ? role : null,
                            'token': 'test-token',
                          },
                        },
                      ),
                    );
                    return;
                  }
                }
                handler.reject(
                  DioException.badResponse(
                    statusCode: role == null ? 422 : 503,
                    requestOptions: request,
                    response: Response(
                      requestOptions: request,
                      statusCode: role == null ? 422 : 503,
                      data: role == null ? {'message': authError} : null,
                    ),
                  ),
                );
              },
            ),
          );
        addTearDown(() => dio.close(force: true));
        await tester.pumpWidget(
          ProviderScope(
            overrides: [dioProvider.overrideWithValue(dio)],
            child: Consumer(
              builder: (context, ref, child) =>
                  MaterialApp.router(routerConfig: ref.watch(routerProvider)),
            ),
          ),
        );
        await tester.pumpAndSettle();

        expect(find.text('Khách hàng'), findsNothing);
        expect(find.text('Shipper'), findsNothing);
        expect(find.byType(TextFormField), findsNWidgets(2));
        await tester.enterText(
          find.widgetWithText(TextFormField, 'Email hoặc số điện thoại'),
          ' $identifier ',
        );
        await tester.enterText(
          find.widgetWithText(TextFormField, 'Mật khẩu'),
          'test-password',
        );
        if (role == 'SHIPPER') {
          await tester.testTextInput.receiveAction(TextInputAction.done);
        } else {
          await tester.tap(find.widgetWithText(ElevatedButton, 'Đăng nhập'));
        }
        await tester.pumpAndSettle();

        final request = attempts.single;
        expect(request.path, '/auth/login');
        expect(request.data, {
          'identifier': identifier,
          'password': 'test-password',
        });
        expect(find.byType(destination), findsOneWidget);
        if (role == null) {
          expect(find.text(authError), findsOneWidget);
        }
      },
    );
  }
}
