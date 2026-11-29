import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/theme.dart';
import '../../../core/utils/money_vnd.dart';
import '../domain/cart_models.dart';
import 'cart_controller.dart';

class CartGroup {
  CartGroup(this.items, [this.combo]);
  final List<CartItem> items;
  final CartComboLine? combo;
}

List<CartGroup> cartGroups(Cart cart) {
  final used = <int>{};
  final groups = <CartGroup>[];
  for (final combo in cart.comboLines) {
    final pair = cart.items
        .where(
          (item) =>
              (item.menuItemId == combo.mainId ||
                  item.menuItemId == combo.sideId) &&
              !used.contains(item.id),
        )
        .toList();
    if (!pair.any((item) => item.menuItemId == combo.mainId) ||
        !pair.any((item) => item.menuItemId == combo.sideId)) {
      continue;
    }
    used.addAll(pair.map((item) => item.id));
    groups.add(CartGroup(pair, combo));
  }
  for (final item in cart.items) {
    if (!used.contains(item.id)) groups.add(CartGroup([item]));
  }
  return groups;
}

class CartGroupPanel extends ConsumerWidget {
  const CartGroupPanel({
    super.key,
    required this.group,
    required this.itemBuilder,
  });
  final CartGroup group;
  final Widget Function(CartItem item, bool inCombo) itemBuilder;

  Future<void> _removeCombo(BuildContext context, WidgetRef ref) async {
    final remove = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: const Text('Xóa combo khỏi giỏ?'),
        content: const Text('Món và nước trong combo sẽ được xóa cùng nhau.'),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const Text('Hủy'),
          ),
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: const Text('Xóa combo'),
          ),
        ],
      ),
    );
    if (remove == true) {
      await ref
          .read(cartControllerProvider.notifier)
          .removeCombo(group.items.map((item) => item.id).toList());
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(cartControllerProvider);
    final ids = group.items.map((item) => item.id).toList();
    final checked = ids.every(state.selectedIds.contains);
    final combo = group.combo;
    return Container(
      padding: const EdgeInsets.all(AppSpacing.sm),
      decoration: BoxDecoration(
        color: AppTheme.surface(context),
        border: Border.all(color: AppTheme.border(context)),
        borderRadius: BorderRadius.circular(AppRadius.lg),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          CheckboxListTile(
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            value: checked,
            onChanged: state.canMutate
                ? (value) => ref
                      .read(cartControllerProvider.notifier)
                      .toggleSelection(ids, value ?? false)
                : null,
            title: Text(
              combo == null
                  ? 'Chọn mua món này'
                  : 'Combo: ${combo.title} ×${combo.quantity}',
              style: Theme.of(context).textTheme.titleSmall,
            ),
            subtitle: combo == null
                ? null
                : Text(
                    'Giá combo ${MoneyVnd.format(combo.comboPrice * combo.quantity)} · Tiết kiệm ${MoneyVnd.format(combo.saving)}',
                  ),
          ),
          if (combo != null) ...[
            Text(
              'Món và nước đi cùng combo; không thể đổi số lượng riêng biệt.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
            TextButton.icon(
              onPressed: state.canMutate
                  ? () => _removeCombo(context, ref)
                  : null,
              icon: const Icon(Icons.delete_outline),
              label: const Text('Xóa combo'),
            ),
          ],
          for (final item in group.items) ...[
            itemBuilder(item, combo != null),
            if (item != group.items.last) const SizedBox(height: AppSpacing.xs),
          ],
        ],
      ),
    );
  }
}
