import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/auth/data/auth_repository.dart';
import 'package:micay_app/features/auth/presentation/auth_controller.dart';
import 'package:micay_app/features/live_chat/data/live_chat_repository.dart';
import 'package:micay_app/features/live_chat/data/reverb_client.dart';
import 'package:micay_app/features/notifications/presentation/customer_notifications_screen.dart';
import 'package:micay_app/features/orders/data/order_repository.dart';
import 'package:micay_app/features/orders/domain/order_models.dart';
import 'package:micay_app/features/orders/presentation/order_controller.dart';
import 'package:micay_app/features/orders/presentation/order_realtime.dart';

class _Orders extends OrderRepository {
  _Orders() : super(Dio());
  int reads = 0;

  @override
  Future<OrderDetail> getById(int id) async {
    reads++;
    return OrderDetail(
      id: id, code: 'ORD-7', orderType: OrderType.online,
      status: reads == 1 ? OrderStatus.pending : OrderStatus.confirmed,
      subtotal: 100000, discount: 0, totalAmount: 100000, items: const [],
    );
  }
}

class _Reverb extends ReverbClient {
  _Reverb() : super(LiveChatRepository(Dio()));
  final frames = StreamController<Map<String, dynamic>>.broadcast();
  String? subscribedChannel;

  @override
  Stream<Map<String, dynamic>> get events => frames.stream;

  @override
  Future<void> subscribe(String channelName) async {
    subscribedChannel = channelName;
  }
}

void main() {
  testWidgets('only the viewed order refreshes after a customer event', (tester) async {
    final orders = _Orders();
    final reverb = _Reverb();
    addTearDown(reverb.frames.close);
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith((_) =>
          AuthController(AuthRepository(Dio()), bootstrap: false)..debugSetAuthenticated()),
        orderRepositoryProvider.overrideWithValue(orders),
        customerNotificationReverbProvider.overrideWith((_) => reverb),
      ],
      child: MaterialApp(home: Consumer(builder: (context, ref, _) {
        ref.watch(orderRealtimeProvider(7));
        final status = ref.watch(orderDetailControllerProvider(7)).order?.status;
        return Scaffold(body: Text(status?.name ?? 'loading'));
      })),
    ));
    await tester.pumpAndSettle();
    expect(reverb.subscribedChannel, 'customer.1');
    expect(find.text('pending'), findsOneWidget);

    reverb.frames.add({'order_id': 8});
    await tester.pumpAndSettle();
    expect(orders.reads, 1);
    reverb.frames.add({'order_id': 7});
    await tester.pumpAndSettle();
    expect(orders.reads, 2);
    expect(find.text('confirmed'), findsOneWidget);
  });
}
