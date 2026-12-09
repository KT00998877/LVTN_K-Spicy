import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../app/theme.dart';
import '../../../shared/widgets/backend_image.dart';
import '../../../shared/widgets/common_widgets.dart';
import '../data/menu_repository.dart';
import '../domain/menu_models.dart';
import '../domain/menu_review_models.dart';
import 'menu_review_sheet.dart';

final _menuReviewsProvider = FutureProvider.autoDispose
    .family<MenuReviewsPage, ({int itemId, int page})>(
      (ref, query) => ref
          .watch(menuRepositoryProvider)
          .listReviews(query.itemId, page: query.page),
    );

class MenuReviewsScreen extends ConsumerStatefulWidget {
  const MenuReviewsScreen({super.key, required this.item});

  final MenuItem item;

  static Future<void> open(BuildContext context, MenuItem item) {
    return Navigator.of(context).push<void>(
      MaterialPageRoute(builder: (_) => MenuReviewsScreen(item: item)),
    );
  }

  @override
  ConsumerState<MenuReviewsScreen> createState() => _MenuReviewsScreenState();
}

class _MenuReviewsScreenState extends ConsumerState<MenuReviewsScreen> {
  int _page = 1;

  @override
  Widget build(BuildContext context) {
    final provider = _menuReviewsProvider((
      itemId: widget.item.id,
      page: _page,
    ));
    final reviews = ref.watch(provider);
    return Scaffold(
      appBar: AppBar(title: const Text('Đánh giá món')),
      body: SafeArea(
        top: false,
        child: reviews.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (_, _) => EmptyState(
            icon: '!',
            title: 'Không tải được đánh giá',
            actionLabel: 'Thử lại',
            onAction: () => ref.invalidate(provider),
          ),
          data: (page) => ListView(
            key: ValueKey(_page),
            padding: const EdgeInsets.all(AppSpacing.md),
            children: [
              Semantics(
                header: true,
                child: Text(
                  widget.item.name,
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
              const SizedBox(height: AppSpacing.xs),
              if (page.summary.count > 0)
                Text(
                  '${page.summary.displayAverage}/5 sao · ${page.summary.count} đánh giá',
                ),
              const SizedBox(height: AppSpacing.md),
                OutlinedButton.icon(
                  onPressed: () async {
                    final saved = await MenuReviewSheet.show(
                      context, widget.item.id, widget.item.name,
                    );
                    if (saved) {
                      ref.invalidate(provider);
                      if (context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          const SnackBar(content: Text('Đã lưu đánh giá món.')),
                        );
                      }
                    }
                  },
                  icon: const Icon(Icons.rate_review_outlined),
                  label: const Text('Viết đánh giá'),
                ),
                const SizedBox(height: AppSpacing.md),
              if (page.items.isEmpty)
                const Center(child: Text('Chưa có đánh giá nào.')),
              for (final review in page.items) _MenuReviewCard(review: review),
              if (_page > 1 || page.meta.hasMore)
                Wrap(
                  alignment: WrapAlignment.center,
                  spacing: AppSpacing.sm,
                  children: [
                    if (_page > 1)
                      TextButton(
                        onPressed: () => setState(() => _page--),
                        child: const Text('Mới hơn'),
                      ),
                    if (page.meta.hasMore)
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
}

class _MenuReviewCard extends StatelessWidget {
  const _MenuReviewCard({required this.review});

  final MenuReview review;

  void _viewPhoto(BuildContext context, String url) {
    showDialog<void>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        scrollable: true,
        title: const Text('Ảnh đánh giá'),
        content: AspectRatio(
          aspectRatio: 1,
          child: BackendImage(imageUrl: url, fit: BoxFit.contain, placeholder: BackendImage.reviewPlaceholder),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext),
            child: const Text('Đóng'),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            spacing: AppSpacing.xs,
            children: [
              Text(
                review.author,
                style: Theme.of(context).textTheme.titleMedium,
              ),
              Wrap(
                spacing: AppSpacing.sm,
                children: [
                  Text(
                    '${review.rating}/5 sao',
                    style: const TextStyle(color: AppColors.warning),
                  ),
                  if (review.createdAt case final createdAt?)
                    Text(
                      DateFormat('dd/MM/yyyy').format(createdAt),
                      style: const TextStyle(color: AppColors.textSecondary),
                    ),
                ],
              ),
              if (review.comment.isNotEmpty) Text(review.comment),
              if (review.managerReply case final reply?)
                if (reply.isNotEmpty)
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(AppSpacing.sm),
                    color: AppColors.creamSoft,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text('Phản hồi từ nhà hàng', style: TextStyle(fontWeight: FontWeight.w700)),
                        Text(reply),
                      ],
                    ),
                  ),
              if (review.photos.isNotEmpty)
                Wrap(
                  spacing: AppSpacing.xs,
                  runSpacing: AppSpacing.xs,
                  children: [
                    for (final (index, photo) in review.photos.indexed)
                      Tooltip(
                        message: 'Mở ảnh đánh giá ${index + 1}',
                        child: InkWell(
                          onTap: () => _viewPhoto(context, photo.url),
                          child: ClipRRect(
                            borderRadius: BorderRadius.circular(AppRadius.sm),
                            child: SizedBox(
                              width: 76,
                              height: 76,
                              child: ExcludeSemantics(
                                child: BackendImage(
                                  imageUrl: photo.url,
                                  placeholder: BackendImage.reviewPlaceholder,
                                  fit: BoxFit.cover,
                                ),
                              ),
                            ),
                          ),
                        ),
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
