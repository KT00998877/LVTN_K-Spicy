import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/presentation/auth_controller.dart';
import '../../notifications/presentation/customer_notifications_screen.dart';
import 'order_controller.dart';

final orderRealtimeProvider = Provider.autoDispose.family<void, int>((ref, orderId) {
  final userId = ref.watch(authControllerProvider.select((auth) => auth.user?.id));
  if (userId == null) return;

  final reverb = ref.watch(customerNotificationReverbProvider);
  final subscription = reverb.events.listen((event) {
    if (event['order_id'] == orderId) {
      unawaited(ref.read(orderDetailControllerProvider(orderId).notifier).load());
    }
  });
  unawaited(reverb.subscribe('customer.$userId'));

  // Recheck while the screen is open if the socket is unavailable or an event is missed.
  final timer = Timer.periodic(const Duration(seconds: 30), (_) {
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    if (lifecycle == null || lifecycle == AppLifecycleState.resumed) {
      unawaited(ref.read(orderDetailControllerProvider(orderId).notifier).load());
    }
  });
  ref.onDispose(() {
    timer.cancel();
    unawaited(subscription.cancel());
  });
});
