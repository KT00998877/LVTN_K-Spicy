import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/theme.dart';
import '../../../core/api/api_exception.dart';
import '../data/menu_repository.dart';

class MenuReviewSheet extends ConsumerStatefulWidget {
  const MenuReviewSheet({super.key, required this.menuItemId, required this.name});

  final int menuItemId;
  final String name;

  static Future<bool> show(BuildContext context, int menuItemId, String name) async {
    return await showModalBottomSheet<bool>(
          context: context,
          isScrollControlled: true,
          useSafeArea: true,
          builder: (sheetContext) => Padding(
            padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(sheetContext).bottom),
            child: MenuReviewSheet(menuItemId: menuItemId, name: name),
          ),
        ) ?? false;
  }

  @override
  ConsumerState<MenuReviewSheet> createState() => _MenuReviewSheetState();
}

class _MenuReviewSheetState extends ConsumerState<MenuReviewSheet> {
  final _comment = TextEditingController();
  int _rating = 0;
  int? _reviewId;
  bool _loading = true;
  bool _saving = false;
  String? _error;
  bool _eligible = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() { _loading = true; _error = null; });
    try {
      final data = await ref.read(menuRepositoryProvider).reviewEligibility(widget.menuItemId);
      if (!mounted) return;
      final existing = data['existing_review'] as Map<String, dynamic>?;
      setState(() {
        _eligible = data['can_review'] == true || existing != null;
        _reviewId = (existing?['id'] as num?)?.toInt();
        _rating = (existing?['rating'] as num?)?.toInt() ?? 0;
        _comment.text = existing?['comment']?.toString() ?? '';
        _loading = false;
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = error is ApiException && error.isUnauthorized
            ? 'Vui lòng đăng nhập để đánh giá món.'
            : error is ApiException ? error.message : 'Không kiểm tra được quyền đánh giá. Vui lòng thử lại.';
      });
    }
  }

  Future<void> _submit() async {
    if (_saving || !_eligible || _rating == 0) return;
    setState(() { _saving = true; _error = null; });
    try {
      await ref.read(menuRepositoryProvider).saveReview(
        menuItemId: widget.menuItemId,
        rating: _rating,
        comment: _comment.text.trim(),
        reviewId: _reviewId,
      );
      if (mounted) Navigator.of(context).pop(true);
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _error = error is ApiException ? error.message : 'Không gửi được đánh giá. Vui lòng thử lại.';
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(AppSpacing.md),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(_reviewId == null ? 'Đánh giá món' : 'Sửa đánh giá',
                style: Theme.of(context).textTheme.titleLarge),
            const SizedBox(height: AppSpacing.xs),
            Text(widget.name),
            if (_loading)
              const Padding(
                padding: EdgeInsets.all(AppSpacing.md),
                child: Center(child: CircularProgressIndicator()),
              )
            else if (_error == null && !_eligible)
              const Padding(
                padding: EdgeInsets.symmetric(vertical: AppSpacing.md),
                child: Text('Bạn cần hoàn thành đơn có món này trước khi đánh giá.'),
              )
            else if (_eligible) ...[
              const SizedBox(height: AppSpacing.md),
              const Text('Số sao', style: TextStyle(fontWeight: FontWeight.w700)),
              Wrap(
                children: [for (var value = 1; value <= 5; value++)
                  IconButton(
                    tooltip: '$value sao',
                    icon: Icon(value <= _rating ? Icons.star_rounded : Icons.star_border_rounded),
                    color: AppColors.warning,
                    isSelected: value == _rating,
                    onPressed: _saving ? null : () => setState(() => _rating = value),
                  )],
              ),
              TextField(
                controller: _comment,
                maxLength: 1000,
                maxLines: 3,
                enabled: !_saving,
                decoration: const InputDecoration(labelText: 'Nhận xét (tùy chọn)'),
              ),
            ],
            if (_error != null) ...[
              const SizedBox(height: AppSpacing.sm),
              Text(_error!, style: const TextStyle(color: AppColors.danger)),
            ],
            const SizedBox(height: AppSpacing.md),
            Row(children: [
              TextButton(onPressed: _saving ? null : () => Navigator.pop(context), child: const Text('Đóng')),
              if (_error != null && !_eligible)
                TextButton(onPressed: _load, child: const Text('Thử lại')),
              const Spacer(),
              if (_eligible)
                FilledButton(
                  onPressed: _rating > 0 && !_saving ? _submit : null,
                  child: Text(_saving ? 'Đang gửi…' : _reviewId == null ? 'Gửi đánh giá' : 'Lưu đánh giá'),
                ),
            ]),
          ],
        ),
      ),
    );
  }
}
