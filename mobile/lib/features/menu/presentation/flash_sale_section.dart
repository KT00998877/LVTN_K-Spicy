import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../app/theme.dart';
import '../../../core/utils/money_vnd.dart';
import '../../../shared/widgets/backend_image.dart';
import '../data/menu_repository.dart';
import '../domain/menu_models.dart';

final flashSaleItemsProvider = FutureProvider.autoDispose<List<FlashSaleItem>>((
  ref,
) {
  final refresh = Timer(const Duration(seconds: 30), ref.invalidateSelf);
  ref.onDispose(refresh.cancel);
  return ref.watch(menuRepositoryProvider).listFlashSales();
});

final flashSaleRevisionProvider = Provider.autoDispose<String?>((ref) {
  final items = ref.watch(flashSaleItemsProvider).valueOrNull;
  return items
      ?.map((item) => '${item.slug}:${item.price}:${item.endsAt}')
      .join('|');
});

final flashSaleClockProvider = StreamProvider.autoDispose<DateTime>((ref) {
  return Stream.periodic(const Duration(seconds: 1), (_) => DateTime.now());
});

class FlashSaleSection extends ConsumerWidget {
  const FlashSaleSection({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final items = ref.watch(flashSaleItemsProvider).valueOrNull;
    if (items == null || items.isEmpty) return const SizedBox.shrink();

    final now = ref.watch(flashSaleClockProvider).valueOrNull ?? DateTime.now();
    final active = items
        .where(
          (item) => !now.isBefore(item.startsAt) && now.isBefore(item.endsAt),
        )
        .toList();
    if (active.isEmpty) return const SizedBox.shrink();

    return Padding(
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.md,
        AppSpacing.sm,
        AppSpacing.md,
        AppSpacing.md,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: AppSpacing.sm,
        children: [
          Semantics(
            header: true,
            child: Text(
              'Flash Sale',
              style: Theme.of(context).textTheme.titleLarge,
            ),
          ),
          for (final item in active) _FlashSaleCard(item: item, now: now),
        ],
      ),
    );
  }
}

class _FlashSaleCard extends StatelessWidget {
  const _FlashSaleCard({required this.item, required this.now});

  final FlashSaleItem item;
  final DateTime now;

  @override
  Widget build(BuildContext context) {
    final remaining = item.endsAt.difference(now);
    final total = item.endsAt.difference(item.startsAt);
    final theme = Theme.of(context).textTheme;

    return Card(
      margin: EdgeInsets.zero,
      color: AppColors.brandDark,
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          spacing: AppSpacing.xs,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              spacing: AppSpacing.sm,
              children: [
                ExcludeSemantics(
                  child: ClipRRect(
                    borderRadius: BorderRadius.circular(AppRadius.md),
                    child: SizedBox(
                      width: 72,
                      height: 72,
                      child: ColoredBox(
                        color: AppColors.charcoal,
                        child: item.imageUrl.isEmpty
                            ? const Icon(
                                Icons.restaurant_menu_rounded,
                                color: AppColors.cream,
                              )
                            : BackendImage(
                                imageUrl: item.imageUrl,
                                fit: BoxFit.cover,
                                errorWidget: (_, _, _) => const Icon(
                                  Icons.restaurant_menu_rounded,
                                  color: AppColors.cream,
                                ),
                              ),
                      ),
                    ),
                  ),
                ),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    spacing: AppSpacing.xxs,
                    children: [
                      Text(
                        item.name,
                        style: theme.titleMedium?.copyWith(color: Colors.white),
                      ),
                      Wrap(
                        spacing: AppSpacing.xs,
                        runSpacing: AppSpacing.xxs,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Text(
                            MoneyVnd.format(item.price),
                            style: theme.titleMedium?.copyWith(
                              color: AppColors.goldenYellow,
                            ),
                          ),
                          Text(
                            MoneyVnd.format(item.originalPrice),
                            semanticsLabel:
                                'Giá gốc ${MoneyVnd.format(item.originalPrice)}',
                            style: const TextStyle(
                              color: AppColors.creamDark,
                              decoration: TextDecoration.lineThrough,
                              decorationColor: AppColors.creamDark,
                            ),
                          ),
                        ],
                      ),
                      Text(
                        'Giảm ${MoneyVnd.format(item.discount)}',
                        style: const TextStyle(color: AppColors.creamDark),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            Text(
              'Còn ${_countdown(remaining)}',
              style: const TextStyle(
                color: Colors.white,
                fontWeight: FontWeight.w700,
              ),
            ),
            LinearProgressIndicator(
              value: (remaining.inMicroseconds / total.inMicroseconds).clamp(
                0.0,
                1.0,
              ),
              minHeight: 6,
              borderRadius: BorderRadius.circular(AppRadius.pill),
              color: AppColors.goldenYellow,
              backgroundColor: AppColors.charcoal,
              semanticsLabel: 'Thời gian Flash Sale còn lại',
            ),
            Align(
              alignment: Alignment.centerRight,
              child: TextButton(
                style: TextButton.styleFrom(
                  foregroundColor: Colors.white,
                  minimumSize: const Size(48, 48),
                ),
                onPressed: () =>
                    context.push('/menu/${Uri.encodeComponent(item.slug)}'),
                child: const Text('Xem món'),
              ),
            ),
          ],
        ),
      ),
    );
  }

  String _countdown(Duration value) {
    final seconds = (value.inMilliseconds + 999) ~/ 1000;
    final days = seconds ~/ 86400;
    String twoDigits(int value) => value.toString().padLeft(2, '0');
    final time =
        '${twoDigits(seconds ~/ 3600 % 24)}:${twoDigits(seconds ~/ 60 % 60)}:${twoDigits(seconds % 60)}';
    return days > 0 ? '$days ngày $time' : time;
  }
}
