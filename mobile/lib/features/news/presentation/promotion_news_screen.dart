import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../app/theme.dart';
import '../../../core/api/dio_client.dart';
import '../../../shared/widgets/backend_image.dart';

class PromotionPost {
  const PromotionPost({required this.slug, required this.title, this.excerpt, this.coverImage, this.content});
  final String slug;
  final String title;
  final String? excerpt;
  final String? coverImage;
  final String? content;

  factory PromotionPost.fromJson(Map<String, dynamic> json) => PromotionPost(
    slug: (json['slug'] ?? '').toString(),
    title: (json['title'] ?? '').toString(),
    excerpt: json['excerpt']?.toString(),
    coverImage: json['cover_image']?.toString(),
    content: json['content']?.toString(),
  );
}

final promotionPostsProvider = FutureProvider.autoDispose<List<PromotionPost>>((ref) async {
  final response = await ref.read(dioProvider).publicGet<Map<String, dynamic>>(
    '/news', query: {'section': 'PROMOTION'},
  );
  final rows = response.data?['data'] as List? ?? const [];
  return rows.map((row) => PromotionPost.fromJson(Map<String, dynamic>.from(row as Map))).toList();
});

final promotionPostsPageProvider = FutureProvider.autoDispose.family<({List<PromotionPost> items, int lastPage}), int>((ref, page) async {
  final response = await ref.read(dioProvider).publicGet<Map<String, dynamic>>(
    '/news', query: {'section': 'PROMOTION', 'page': page},
  );
  final data = response.data ?? const <String, dynamic>{};
  final rows = data['data'] as List? ?? const [];
  return (
    items: rows.map((row) => PromotionPost.fromJson(Map<String, dynamic>.from(row as Map))).toList(),
    lastPage: (data['last_page'] as num?)?.toInt() ?? 1,
  );
});

final promotionPostProvider = FutureProvider.autoDispose.family<PromotionPost, String>((ref, slug) async {
  final response = await ref.read(dioProvider).publicGet<Map<String, dynamic>>('/news/${Uri.encodeComponent(slug)}');
  return PromotionPost.fromJson(Map<String, dynamic>.from(response.data!['data'] as Map));
});

class PromotionNewsScreen extends ConsumerStatefulWidget {
  const PromotionNewsScreen({super.key});

  @override
  ConsumerState<PromotionNewsScreen> createState() => _PromotionNewsScreenState();
}

class _PromotionNewsScreenState extends ConsumerState<PromotionNewsScreen> {
  int _page = 1;

  @override
  Widget build(BuildContext context) {
    final posts = ref.watch(promotionPostsPageProvider(_page));
    return Scaffold(
      appBar: AppBar(title: const Text('Blog khuyến mãi')),
      body: posts.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, __) => Center(child: TextButton(
          onPressed: () => ref.invalidate(promotionPostsPageProvider(_page)),
          child: const Text('Không tải được bài viết. Thử lại'),
        )),
        data: (result) => result.items.isEmpty
            ? const Center(child: Text('Chưa có bài viết khuyến mãi.'))
            : RefreshIndicator(
                onRefresh: () async { ref.invalidate(promotionPostsPageProvider(_page)); await ref.read(promotionPostsPageProvider(_page).future); },
                child: ListView.separated(
                  padding: const EdgeInsets.all(AppSpacing.md),
                  itemCount: result.items.length + (result.lastPage > 1 ? 1 : 0),
                  separatorBuilder: (_, __) => const SizedBox(height: AppSpacing.sm),
                  itemBuilder: (_, index) {
                    if (index == result.items.length) {
                      return Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                        TextButton(onPressed: _page > 1 ? () => setState(() => _page--) : null, child: const Text('Trước')),
                        Text('$_page / ${result.lastPage}'),
                        TextButton(onPressed: _page < result.lastPage ? () => setState(() => _page++) : null, child: const Text('Sau')),
                      ]);
                    }
                    final post = result.items[index];
                    return Card(child: InkWell(
                      onTap: () => context.push('/promotion-news/${post.slug}'),
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        if (post.coverImage?.isNotEmpty == true)
                          AspectRatio(aspectRatio: 16 / 9, child: BackendImage(imageUrl: post.coverImage!, fit: BoxFit.cover)),
                        Padding(padding: const EdgeInsets.all(AppSpacing.md), child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(post.title, style: Theme.of(context).textTheme.titleMedium),
                            if (post.excerpt?.isNotEmpty == true) ...[
                              const SizedBox(height: AppSpacing.xs),
                              Text(post.excerpt!, maxLines: 3, overflow: TextOverflow.ellipsis),
                            ],
                          ],
                        )),
                      ]),
                    ));
                  },
                ),
              ),
      ),
    );
  }
}

class PromotionArticleScreen extends ConsumerWidget {
  const PromotionArticleScreen({super.key, required this.slug});
  final String slug;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final article = ref.watch(promotionPostProvider(slug));
    return Scaffold(
      appBar: AppBar(title: const Text('Bài viết khuyến mãi')),
      body: article.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, __) => Center(child: TextButton(
          onPressed: () => ref.invalidate(promotionPostProvider(slug)),
          child: const Text('Không tải được bài viết. Thử lại'),
        )),
        data: (post) => ListView(padding: const EdgeInsets.all(AppSpacing.md), children: [
          if (post.coverImage?.isNotEmpty == true)
            AspectRatio(aspectRatio: 16 / 9, child: BackendImage(imageUrl: post.coverImage!, fit: BoxFit.cover)),
          const SizedBox(height: AppSpacing.md),
          Text(post.title, style: Theme.of(context).textTheme.headlineSmall),
          const SizedBox(height: AppSpacing.md),
          Text(_plainText(post.content ?? post.excerpt ?? ''), style: Theme.of(context).textTheme.bodyLarge),
        ]),
      ),
    );
  }
}

String _plainText(String html) => html
    .replaceAll(RegExp(r'<br\s*/?>|</p>|</li>', caseSensitive: false), '\n')
    .replaceAll(RegExp(r'<[^>]*>'), '')
    .replaceAll('&nbsp;', ' ')
    .replaceAll('&amp;', '&')
    .replaceAll('&lt;', '<')
    .replaceAll('&gt;', '>')
    .replaceAll('&quot;', '"')
    .replaceAll(RegExp(r'\n{3,}'), '\n\n')
    .trim();
