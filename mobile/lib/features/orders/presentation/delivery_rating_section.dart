import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import '../../../app/theme.dart';
import '../../../core/api/api_exception.dart';
import '../../../shared/widgets/backend_image.dart';
import '../data/order_repository.dart';
import '../domain/order_models.dart';
import 'order_controller.dart';

class DeliveryRatingSection extends ConsumerWidget {
  const DeliveryRatingSection({super.key, required this.order});
  final OrderDetail order;

  Future<void> _open(BuildContext context, WidgetRef ref) async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (sheetContext) => Padding(
        padding: EdgeInsets.only(
          bottom: MediaQuery.viewInsetsOf(sheetContext).bottom,
        ),
        child: _DeliveryRatingForm(order: order),
      ),
    );
    if (saved != true || !context.mounted) return;
    await ref.read(orderDetailControllerProvider(order.id).notifier).load();
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Đã lưu đánh giá giao hàng.')),
      );
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final rating = order.deliveryRating;
    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: AppTheme.surface(context),
        border: Border.all(color: AppTheme.border(context)),
        borderRadius: BorderRadius.circular(AppRadius.lg),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'Đánh giá dịch vụ giao hàng',
            style: Theme.of(context).textTheme.titleMedium,
          ),
          if (order.shipperName != null)
            Text(
              'Tài xế: ${order.shipperName}',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          const SizedBox(height: AppSpacing.sm),
          if (rating != null) ...[
            Semantics(
              label: '$rating trên 5 sao',
              child: Row(
                children: [
                  for (var i = 1; i <= 5; i++)
                    Icon(
                      i <= rating
                          ? Icons.star_rounded
                          : Icons.star_border_rounded,
                      color: Theme.of(context).colorScheme.primary,
                    ),
                ],
              ),
            ),
            if (order.deliveryComment?.isNotEmpty == true)
              Text(order.deliveryComment!),
            if (order.deliveryRatedAt != null)
              Text(
                'Đánh giá lúc ${MaterialLocalizations.of(context).formatShortDate(order.deliveryRatedAt!)}',
                style: Theme.of(context).textTheme.bodySmall,
              ),
            if (order.deliveryPhotos.isNotEmpty)
              Wrap(
                spacing: AppSpacing.xs,
                runSpacing: AppSpacing.xs,
                children: [
                  for (final photo in order.deliveryPhotos)
                    ClipRRect(
                      borderRadius: BorderRadius.circular(AppRadius.sm),
                      child: BackendImage(
                        imageUrl: photo.url,
                        placeholder: BackendImage.reviewPlaceholder,
                        width: 72,
                        height: 72,
                        fit: BoxFit.cover,
                      ),
                    ),
                ],
              ),
          ] else
            Text(
              'Chia sẻ trải nghiệm giao hàng của bạn.',
              style: Theme.of(context).textTheme.bodyMedium,
            ),
          const SizedBox(height: AppSpacing.sm),
          OutlinedButton.icon(
            onPressed: () => _open(context, ref),
            icon: const Icon(Icons.star_outline_rounded),
            label: Text(rating == null ? 'Đánh giá giao hàng' : 'Sửa đánh giá'),
          ),
        ],
      ),
    );
  }
}

class _DeliveryRatingForm extends ConsumerStatefulWidget {
  const _DeliveryRatingForm({required this.order});
  final OrderDetail order;

  @override
  ConsumerState<_DeliveryRatingForm> createState() =>
      _DeliveryRatingFormState();
}

class _DeliveryRatingFormState extends ConsumerState<_DeliveryRatingForm> {
  late final TextEditingController _comment = TextEditingController(
    text: widget.order.deliveryComment ?? '',
  );
  late int _rating = widget.order.deliveryRating ?? 0;
  late final _keptPhotos = [...widget.order.deliveryPhotos];
  final _photos = <XFile>[];
  bool _saving = false;
  String? _error;
  int get _photoCount => _keptPhotos.length + _photos.length;

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _pickPhotos() async {
    try {
      final picked = await ImagePicker().pickMultiImage(
        imageQuality: 85,
        maxWidth: 1600,
      );
      if (picked.isEmpty || !mounted) return;
      final next = [..._photos];
      for (final photo in picked) {
        final extension = photo.name.split('.').last.toLowerCase();
        if (!['jpg', 'jpeg', 'png', 'webp'].contains(extension)) {
          setState(() => _error = 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.');
          return;
        }
        if (await photo.length() > 4 * 1024 * 1024) {
          setState(() => _error = 'Mỗi ảnh tối đa 4 MB.');
          return;
        }
        if (_keptPhotos.length + next.length >= 5) {
          setState(() => _error = 'Tối đa 5 ảnh cho một đánh giá.');
          return;
        }
        next.add(photo);
      }
      if (mounted) {
        setState(() {
          _photos
            ..clear()
            ..addAll(next);
          _error = null;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() => _error = 'Không chọn được ảnh. Vui lòng thử lại.');
      }
    }
  }

  Future<void> _submit() async {
    if (_rating < 1 || _saving) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref
          .read(orderRepositoryProvider)
          .submitDeliveryRating(
            widget.order.id,
            rating: _rating,
            comment: _comment.text,
            keepPhotoIds: _keptPhotos.map((photo) => photo.id).toList(),
            photos: _photos,
          );
      if (mounted) Navigator.of(context).pop(true);
    } catch (error) {
      if (mounted) {
        setState(
          () => _error = error is ApiException
              ? error.errors?.values
                        .expand((messages) => messages)
                        .firstOrNull ??
                    error.message
              : 'Không gửi được đánh giá. Vui lòng thử lại.',
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return ConstrainedBox(
      constraints: BoxConstraints(
        maxHeight: MediaQuery.sizeOf(context).height * .85,
      ),
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    widget.order.deliveryRating == null
                        ? 'Đánh giá giao hàng'
                        : 'Sửa đánh giá giao hàng',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                ),
                IconButton(
                  tooltip: 'Đóng',
                  onPressed: _saving ? null : () => Navigator.pop(context),
                  icon: const Icon(Icons.close_rounded),
                ),
              ],
            ),
            Text(
              'Chọn số sao cho trải nghiệm giao hàng',
              style: Theme.of(context).textTheme.bodyMedium,
            ),
            Wrap(
              children: [
                for (var value = 1; value <= 5; value++)
                  IconButton(
                    tooltip: '$value sao',
                    onPressed: _saving
                        ? null
                        : () => setState(() => _rating = value),
                    icon: Icon(
                      value <= _rating
                          ? Icons.star_rounded
                          : Icons.star_border_rounded,
                    ),
                    color: Theme.of(context).colorScheme.primary,
                    iconSize: 32,
                  ),
              ],
            ),
            Text(_rating == 0 ? 'Chưa chọn số sao' : '$_rating/5 sao'),
            const SizedBox(height: AppSpacing.md),
            TextField(
              controller: _comment,
              maxLength: 500,
              maxLines: 3,
              enabled: !_saving,
              decoration: const InputDecoration(
                labelText: 'Nhận xét (tùy chọn)',
                hintText: 'Thời gian giao, thái độ tài xế, tình trạng món ăn…',
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            OutlinedButton.icon(
              onPressed: _saving || _photoCount >= 5 ? null : _pickPhotos,
              icon: const Icon(Icons.add_photo_alternate_outlined),
              label: Text('Thêm ảnh ($_photoCount/5)'),
            ),
            if (_photoCount > 0)
              Wrap(
                spacing: AppSpacing.xs,
                children: [
                  for (final (index, photo) in _keptPhotos.indexed)
                    InputChip(
                      avatar: BackendImage(imageUrl: photo.url, fit: BoxFit.cover),
                      label: Text('Ảnh đã lưu ${index + 1}'),
                      deleteButtonTooltipMessage: 'Xóa ảnh đã lưu ${index + 1}',
                      onDeleted: _saving
                          ? null
                          : () => setState(() => _keptPhotos.remove(photo)),
                    ),
                  for (final photo in _photos)
                    InputChip(
                      label: Text(photo.name, overflow: TextOverflow.ellipsis),
                      onDeleted: _saving
                          ? null
                          : () => setState(() => _photos.remove(photo)),
                    ),
                ],
              ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
                child: Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ),
            const SizedBox(height: AppSpacing.md),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                onPressed: _rating > 0 && !_saving ? _submit : null,
                child: Text(_saving ? 'Đang gửi…' : 'Lưu đánh giá'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
