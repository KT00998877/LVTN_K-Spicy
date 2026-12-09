import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../app/theme.dart';

/// ============================================================
/// 🌶 SPICY SELECTOR — segmented control cho cấp độ cay
/// ============================================================
/// Theo rule restaurant-ui.mdc: KHÔNG dùng HTML select,
/// Segmented control.
/// ============================================================

class SpicySelector extends StatelessWidget {
  const SpicySelector({
    super.key,
    required this.value,
    required this.onChanged,
    this.maxLevel = 7,
  });

  /// 0 = không cay, 1..7
  final int value;
  final ValueChanged<int> onChanged;
  final int maxLevel;

  @override
  Widget build(BuildContext context) {
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(
        children: List.generate(maxLevel + 1, (i) {
          final level = i;
          final selected = value == level;
          return Padding(
            padding: const EdgeInsets.only(right: AppSpacing.xs),
            child: Semantics(
              button: true,
              selected: selected,
              child: InkWell(
                borderRadius: BorderRadius.circular(AppRadius.pill),
                onTap: () => onChanged(level),
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 180),
                  constraints: const BoxConstraints(minHeight: 48),
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.sm,
                    vertical: AppSpacing.xs,
                  ),
                  decoration: BoxDecoration(
                    color: selected ? AppColors.spicyRed : AppTheme.surface(context),
                    borderRadius: BorderRadius.circular(AppRadius.pill),
                    border: Border.all(
                      color: selected ? AppColors.spicyRed : AppTheme.border(context),
                      width: 1.5,
                    ),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        level == 0 ? 'Không cay' : 'Cấp $level',
                        style: TextStyle(
                          fontSize: 13,
                          fontWeight: FontWeight.w600,
                          color: selected ? Colors.white : AppTheme.ink(context),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          );
        }),
      ),
    );
  }
}

/// ============================================================
/// 🔢 QUANTITY STEPPER — tăng/giảm số lượng
/// ============================================================
class QuantityStepper extends StatefulWidget {
  const QuantityStepper({
    super.key,
    required this.value,
    required this.onChanged,
    this.min = 1,
    this.max = 99,
    this.editable = false,
  });

  final int value;
  final ValueChanged<int> onChanged;
  final int min;
  final int max;
  final bool editable;

  @override
  State<QuantityStepper> createState() => _QuantityStepperState();
}

class _QuantityStepperState extends State<QuantityStepper> {
  late final _input = TextEditingController(text: '${widget.value}');
  late final _focus = FocusNode()..addListener(_restoreUnfinishedInput);

  @override
  void didUpdateWidget(covariant QuantityStepper oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.value != widget.value) _syncInput();
  }

  @override
  void dispose() {
    _focus.dispose();
    _input.dispose();
    super.dispose();
  }

  void _restoreUnfinishedInput() {
    if (!_focus.hasFocus) _syncInput();
  }

  void _syncInput() {
    final text = '${widget.value}';
    if (_input.text == text) return;
    _input.value = TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: text.length),
    );
  }

  void _change(int delta) {
    final next = (widget.value + delta).clamp(widget.min, widget.max);
    if (next != widget.value) widget.onChanged(next);
  }

  TextEditingValue _limitQuantity(TextEditingValue _, TextEditingValue input) {
    if (input.text.isEmpty) return input;
    final value = int.tryParse(input.text);
    final limited = (value ?? widget.max).clamp(widget.min, widget.max);
    if (value == limited) return input;
    final text = '$limited';
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: text.length),
    );
  }

  @override
  Widget build(BuildContext context) {
    final textStyle = Theme.of(context).textTheme.titleMedium?.copyWith(
      color: AppTheme.ink(context),
    );
    final border = UnderlineInputBorder(
      borderSide: BorderSide(color: AppTheme.mutedText(context)),
    );
    return Container(
      decoration: BoxDecoration(
        color: AppTheme.isDark(context)
            ? Theme.of(context).colorScheme.surfaceContainerHighest
            : AppColors.creamSoft,
        borderRadius: BorderRadius.circular(AppRadius.pill),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          _button(context, Icons.remove_rounded, 'Giảm số lượng', -1,
              enabled: widget.value > widget.min),
          SizedBox(
            width: widget.editable ? 48 : 40,
            child: widget.editable
                ? Semantics(
                    label: 'Số lượng',
                    child: TextField(
                      controller: _input,
                      focusNode: _focus,
                      keyboardType: TextInputType.number,
                      textInputAction: TextInputAction.done,
                      selectAllOnFocus: true,
                      textAlign: TextAlign.center,
                      textAlignVertical: TextAlignVertical.center,
                      style: textStyle,
                      inputFormatters: [
                        FilteringTextInputFormatter.digitsOnly,
                        TextInputFormatter.withFunction(_limitQuantity),
                      ],
                      decoration: InputDecoration(
                        filled: false,
                        isDense: true,
                        constraints: const BoxConstraints(minHeight: 48),
                        contentPadding: const EdgeInsets.symmetric(horizontal: 4),
                        enabledBorder: border,
                        focusedBorder: border.copyWith(
                          borderSide: BorderSide(
                            color: AppTheme.ink(context),
                            width: 2,
                          ),
                        ),
                      ),
                      onChanged: (text) {
                        final value = int.tryParse(text);
                        if (value != null && value != widget.value) {
                          widget.onChanged(value);
                        }
                      },
                    ),
                  )
                : Text('${widget.value}', textAlign: TextAlign.center, style: textStyle),
          ),
          _button(context, Icons.add_rounded, 'Tăng số lượng', 1,
              enabled: widget.value < widget.max),
        ],
      ),
    );
  }

  Widget _button(BuildContext context, IconData icon, String label, int delta,
      {required bool enabled}) {
    return IconButton(
      tooltip: label,
      constraints: const BoxConstraints(minWidth: 48, minHeight: 48),
      color: AppTheme.isDark(context) ? AppTheme.ink(context) : AppColors.spicyRed,
      disabledColor: AppTheme.mutedText(context).withValues(alpha: 0.5),
      iconSize: 20,
      onPressed: enabled ? () => _change(delta) : null,
      icon: Icon(icon),
    );
  }
}

/// ============================================================
/// 🏷 STATUS BADGE — nhãn trạng thái đơn hàng
/// ============================================================
class StatusBadge extends StatelessWidget {
  const StatusBadge({super.key, required this.status});

  /// Order status code (PENDING, CONFIRMED, PREPARING, READY, DELIVERING,
  /// DELIVERED, COMPLETED, CANCELLED)
  final String status;

  @override
  Widget build(BuildContext context) {
    final cfg = _config(status);
    return Container(
      padding: const EdgeInsets.symmetric(
        horizontal: AppSpacing.xs,
        vertical: AppSpacing.xxs,
      ),
      decoration: BoxDecoration(
        color: cfg.bg,
        borderRadius: BorderRadius.circular(AppRadius.pill),
        border: Border.all(color: cfg.fg.withValues(alpha: 0.3)),
      ),
      child: Text(
        cfg.label,
        style: TextStyle(
          fontSize: 11,
          fontWeight: FontWeight.w700,
          color: cfg.fg,
        ),
      ),
    );
  }

  static _BadgeConfig _config(String status) {
    return switch (status.toUpperCase()) {
      'PENDING' => const _BadgeConfig(
          label: 'Chờ xác nhận',
          bg: Color(0xFFFFF7E6),
          fg: AppColors.warning,
        ),
      'CONFIRMED' => const _BadgeConfig(
          label: 'Đã xác nhận',
          bg: Color(0xFFE3F2FD),
          fg: AppColors.info,
        ),
      'PREPARING' => const _BadgeConfig(
          label: 'Đang nấu',
          bg: Color(0xFFFFF1F0),
          fg: AppColors.spicyRed,
        ),
      'READY' || 'READY_NOTIFY_SHIPPER' => const _BadgeConfig(
          label: 'Sẵn sàng',
          bg: Color(0xFFE6F7EE),
          fg: AppColors.success,
        ),
      'DELIVERING' => const _BadgeConfig(
          label: 'Đang giao',
          bg: Color(0xFFE3F2FD),
          fg: AppColors.info,
        ),
      'DELIVERED' => const _BadgeConfig(
          label: 'Chờ khách xác nhận',
          bg: Color(0xFFFFF7E6),
          fg: AppColors.warning,
        ),
      'COMPLETED' => const _BadgeConfig(
          label: 'Hoàn tất',
          bg: Color(0xFFE6F7EE),
          fg: AppColors.success,
        ),
      'CANCELLED' => const _BadgeConfig(
          label: 'Đã hủy',
          bg: Color(0xFFFDEEEE),
          fg: AppColors.danger,
        ),
      _ => _BadgeConfig(
          label: status,
          bg: AppColors.creamSoft,
          fg: AppColors.textSecondary,
        ),
    };
  }
}

class _BadgeConfig {
  const _BadgeConfig({required this.label, required this.bg, required this.fg});
  final String label;
  final Color bg;
  final Color fg;
}

/// ============================================================
// 📭 EMPTY STATE — màn rỗng dùng cho cart, orders, v.v.
// ============================================================
class EmptyState extends StatelessWidget {
  const EmptyState({
    super.key,
    required this.icon,
    required this.title,
    this.subtitle,
    this.actionLabel,
    this.onAction,
  });

  final String icon;
  final String title;
  final String? subtitle;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.xl),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(icon, style: const TextStyle(fontSize: 64)),
            const SizedBox(height: AppSpacing.md),
            Text(
              title,
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.titleLarge,
            ),
            if (subtitle != null) ...[
              const SizedBox(height: AppSpacing.xs),
              Text(
                subtitle!,
                textAlign: TextAlign.center,
                style: Theme.of(context).textTheme.bodyMedium,
              ),
            ],
            if (actionLabel != null && onAction != null) ...[
              const SizedBox(height: AppSpacing.lg),
              ElevatedButton(
                onPressed: onAction,
                child: Text(actionLabel!),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
