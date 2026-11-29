import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../app/theme.dart';
import '../../../shared/widgets/common_widgets.dart';
import '../../auth/presentation/auth_controller.dart';
import '../../live_chat/data/reverb_client.dart';
import '../data/customer_notifications_repository.dart';

final customerNotificationsPageProvider = FutureProvider.autoDispose
    .family<CustomerNotificationsPage, int>((ref, page) {
      ref.watch(authControllerProvider.select((auth) => auth.user?.id));
      return ref.watch(customerNotificationsRepositoryProvider).fetchPage(page);
    });

final customerNotificationReverbProvider = Provider.autoDispose<ReverbClient>((
  ref,
) {
  ref.watch(authControllerProvider.select((auth) => auth.user?.id));
  final repository = ref.watch(customerNotificationsRepositoryProvider);
  final reverb = ReverbClient.withChannelAuth(
    repository.authenticateChannel,
    eventPrefix: 'customer',
  );
  ref.onDispose(() => unawaited(reverb.dispose()));
  return reverb;
});

final _latestNotification = StateProvider.autoDispose<CustomerNotification?>(
  (_) => null,
);

final _customerNotificationUpdates = Provider.autoDispose<void>((ref) {
  final userId = ref.watch(
    authControllerProvider.select((auth) => auth.user?.id),
  );
  if (userId == null) return;
  final reverb = ref.watch(customerNotificationReverbProvider);
  final startedAt = DateTime.fromMillisecondsSinceEpoch(
    DateTime.now().millisecondsSinceEpoch ~/ 1000 * 1000,
  );
  final announced = <String>{};
  final subscription = reverb.events.listen((event) {
    if (event['id'] is String &&
        event['data'] is Map &&
        event['read_at'] == null) {
      final item = CustomerNotification.fromJson(event);
      if (item.createdAt?.isBefore(startedAt) == false &&
          announced.add(item.id)) {
        ref.read(_latestNotification.notifier).state = item;
      }
    }
    ref.invalidate(customerNotificationsPageProvider);
  });
  ref.onDispose(() => unawaited(subscription.cancel()));
  unawaited(reverb.subscribe('customer.$userId'));
});

class CustomerNotificationBell extends ConsumerStatefulWidget {
  const CustomerNotificationBell({super.key});

  @override
  ConsumerState<CustomerNotificationBell> createState() =>
      _CustomerNotificationBellState();
}

class _CustomerNotificationBellState
    extends ConsumerState<CustomerNotificationBell> {
  late final AppLifecycleListener _lifecycle;
  Timer? _poll;
  bool _active = true;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onStateChange: (state) {
        final active = state == AppLifecycleState.resumed;
        if (active == _active) return;
        setState(() => _active = active);
        if (active) {
          ref.invalidate(customerNotificationsPageProvider);
          _startPolling();
        } else {
          _poll?.cancel();
        }
      },
    );
    _startPolling();
  }

  void _startPolling() {
    _poll = Timer.periodic(const Duration(seconds: 30), (_) {
      if (!ref.read(customerNotificationsPageProvider(1)).isLoading) {
        ref.invalidate(customerNotificationsPageProvider(1));
      }
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (_active) {
      ref.watch(_customerNotificationUpdates);
      ref.listen(_latestNotification, (_, item) {
        if (item == null || ModalRoute.of(context)?.isCurrent != true) return;
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(item.title),
            action: SnackBarAction(
              label: 'Xem',
              onPressed: () {
                if (mounted && ModalRoute.of(context)?.isCurrent == true) {
                  context.push('/notifications');
                }
              },
            ),
          ),
        );
      });
    }
    final count =
        ref
            .watch(customerNotificationsPageProvider(1))
            .valueOrNull
            ?.unreadCount ??
        0;
    return IconButton(
      tooltip: count > 0 ? 'Thông báo, $count chưa đọc' : 'Thông báo',
      constraints: const BoxConstraints(minWidth: 48, minHeight: 48),
      icon: ExcludeSemantics(
        child: Badge.count(
          count: count,
          isLabelVisible: count > 0,
          backgroundColor: AppColors.spicyRed,
          child: const Icon(Icons.notifications_none_rounded),
        ),
      ),
      onPressed: () => context.push('/notifications'),
    );
  }
}

class CustomerNotificationsScreen extends ConsumerStatefulWidget {
  const CustomerNotificationsScreen({super.key});

  @override
  ConsumerState<CustomerNotificationsScreen> createState() =>
      _CustomerNotificationsScreenState();
}

class _CustomerNotificationsScreenState
    extends ConsumerState<CustomerNotificationsScreen> {
  int _page = 1;
  bool _opening = false;

  Future<void> _open(CustomerNotification item) async {
    if (_opening) return;
    setState(() => _opening = true);
    try {
      if (item.isUnread) {
        await ref
            .read(customerNotificationsRepositoryProvider)
            .markRead(item.id);
        if (!mounted) return;
        ref.invalidate(customerNotificationsPageProvider);
      }
      final destination = item.destination;
      if (mounted && destination != null) await context.push(destination);
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Chưa mở được thông báo. Vui lòng thử lại.'),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _opening = false);
    }
  }

  Future<void> _copyCode(String code) async {
    var message = 'Đã sao chép mã $code';
    try {
      await Clipboard.setData(ClipboardData(text: code));
    } catch (_) {
      message = 'Chưa sao chép được. Bạn có thể nhập mã $code khi thanh toán.';
    }
    if (!mounted) return;
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) {
    final notifications = ref.watch(customerNotificationsPageProvider(_page));
    return Scaffold(
      appBar: AppBar(title: const Text('Thông báo')),
      body: notifications.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) => EmptyState(
          icon: '🔔',
          title: 'Chưa tải được thông báo',
          actionLabel: 'Thử lại',
          onAction: () =>
              ref.invalidate(customerNotificationsPageProvider(_page)),
        ),
        data: (page) => RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(customerNotificationsPageProvider);
            try {
              await ref.read(customerNotificationsPageProvider(_page).future);
            } catch (_) {
              // The current page shows the retry action on a load error.
            }
          },
          child: ListView(
            key: ValueKey(_page),
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.all(AppSpacing.md),
            children: [
              if (page.items.isEmpty)
                const EmptyState(icon: '🔔', title: 'Bạn chưa có thông báo'),
              for (final item in page.items) _notification(item),
              if (_page > 1 || _page < page.lastPage)
                Wrap(
                  alignment: WrapAlignment.center,
                  spacing: AppSpacing.sm,
                  children: [
                    if (_page > 1)
                      TextButton(
                        onPressed: () => setState(() => _page--),
                        child: const Text('Mới hơn'),
                      ),
                    if (_page < page.lastPage)
                      TextButton(
                        onPressed: () => setState(() => _page++),
                        child: const Text('Cũ hơn'),
                      ),
                  ],
                ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _notification(CustomerNotification item) {
    final code = item.voucherCode;
    final destination = item.destination;
    final actionLabel = switch (destination) {
      null => 'Đánh dấu đã đọc',
      '/cart' => 'Mở giỏ hàng',
      _ => item.data['cta_text'] as String? ?? 'Xem chi tiết',
    };
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Card(
        color: item.isUnread
            ? Color.alphaBlend(
                AppColors.spicyRed.withValues(alpha: AppTheme.isDark(context) ? 0.16 : 0.08),
                AppTheme.surface(context),
              )
            : Theme.of(context).cardTheme.color,
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (item.category != null &&
                  !item.title.startsWith(item.category!))
                Text(
                  item.category!,
                  style: Theme.of(context).textTheme.labelMedium,
                ),
              Text(item.title, style: Theme.of(context).textTheme.titleMedium),
              if (item.message.isNotEmpty) ...[
                const SizedBox(height: AppSpacing.xxs),
                Text(item.message),
              ],
              if (code != null && code.isNotEmpty) Text('Mã ưu đãi $code'),
              if (item.createdAt case final createdAt?)
                Text(
                  DateFormat('HH:mm dd/MM/yyyy').format(createdAt),
                  style: TextStyle(color: AppTheme.mutedText(context)),
                ),
              if (item.isUnread) const Text('Chưa đọc'),
              Wrap(
                spacing: AppSpacing.xs,
                children: [
                  if (code != null && code.isNotEmpty)
                    TextButton(
                      onPressed: () => _copyCode(code),
                      child: const Text('Sao chép mã'),
                    ),
                  if (destination != null || item.isUnread)
                    TextButton(
                      onPressed: _opening ? null : () => _open(item),
                      child: Text(actionLabel),
                    ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
