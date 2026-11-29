import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../app/theme.dart';
import '../../../shared/widgets/backend_image.dart';
import '../../news/presentation/promotion_news_screen.dart';

class PromotionNewsSection extends ConsumerWidget {
  const PromotionNewsSection({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final posts = ref.watch(promotionPostsProvider);
    return Padding(
      padding: const EdgeInsets.all(AppSpacing.md),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Expanded(child: Text('Blog khuyến mãi', style: Theme.of(context).textTheme.titleLarge)),
          TextButton(onPressed: () => context.push('/promotion-news'), child: const Text('Xem tất cả')),
        ]),
        posts.when(
          loading: () => const Padding(padding: EdgeInsets.all(AppSpacing.md), child: Center(child: CircularProgressIndicator())),
          error: (_, __) => TextButton(
            onPressed: () => ref.invalidate(promotionPostsProvider),
            child: const Text('Không tải được bài viết. Thử lại'),
          ),
          data: (items) => items.isEmpty
              ? const Text('Chưa có bài viết khuyến mãi mới.')
              : Column(children: [
                  for (final post in items.take(3))
                    Card(child: ListTile(
                      onTap: () => context.push('/promotion-news/${post.slug}'),
                      leading: post.coverImage?.isNotEmpty == true
                          ? SizedBox(width: 56, height: 56, child: BackendImage(imageUrl: post.coverImage!, fit: BoxFit.cover))
                          : const Icon(Icons.article_outlined),
                      title: Text(post.title, maxLines: 2, overflow: TextOverflow.ellipsis),
                      subtitle: post.excerpt?.isNotEmpty == true
                          ? Text(post.excerpt!, maxLines: 2, overflow: TextOverflow.ellipsis)
                          : null,
                      trailing: const Icon(Icons.chevron_right_rounded),
                    )),
                ]),
        ),
      ]),
    );
  }
}
