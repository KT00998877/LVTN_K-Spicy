import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../app/theme.dart';
import '../../../core/api/dio_client.dart';
import '../../../shared/widgets/backend_image.dart';
import '../domain/menu_models.dart';

final favoriteItemsProvider = FutureProvider.autoDispose<List<MenuItem>>((ref) async {
  final response = await ref.read(dioProvider).get<Map<String, dynamic>>('/favorites');
  final rows = response.data?['data'] as List? ?? const [];
  return rows.map((row) => MenuItem.fromJson(Map<String, dynamic>.from(row as Map))).toList();
});

Future<void> setFavorite(Dio dio, int itemId, {required bool favorite}) async {
  if (favorite) {
    await dio.put<void>('/favorites/$itemId');
  } else {
    await dio.delete<void>('/favorites/$itemId');
  }
}

class FavoritesScreen extends ConsumerWidget {
  const FavoritesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final favorites = ref.watch(favoriteItemsProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Món yêu thích')),
      body: favorites.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, __) => Center(child: TextButton(
          onPressed: () => ref.invalidate(favoriteItemsProvider),
          child: const Text('Không tải được món yêu thích. Thử lại'),
        )),
        data: (items) => items.isEmpty
            ? Center(child: Column(mainAxisSize: MainAxisSize.min, children: [
                Icon(Icons.favorite_border, size: 48, color: AppTheme.mutedText(context)),
                const SizedBox(height: 12),
                const Text('Bạn chưa lưu món yêu thích nào.'),
                TextButton(onPressed: () => context.push('/menu'), child: const Text('Khám phá thực đơn')),
              ]))
            : RefreshIndicator(
                onRefresh: () async { ref.invalidate(favoriteItemsProvider); await ref.read(favoriteItemsProvider.future); },
                child: ListView.separated(
                  padding: const EdgeInsets.all(AppSpacing.md),
                  itemCount: items.length,
                  separatorBuilder: (_, __) => const SizedBox(height: AppSpacing.sm),
                  itemBuilder: (_, index) {
                    final item = items[index];
                    return Card(child: ListTile(
                      onTap: () => context.push('/menu/${item.slug}'),
                      leading: SizedBox(width: 56, height: 56, child: BackendImage(imageUrl: item.imageUrl, fit: BoxFit.cover)),
                      title: Text(item.name),
                      subtitle: Text(item.priceFormatted ?? '${item.price.toStringAsFixed(0)} đ'),
                      trailing: IconButton(
                        tooltip: 'Bỏ ${item.name} khỏi yêu thích',
                        icon: const Icon(Icons.favorite_rounded, color: AppColors.spicyRed),
                        onPressed: () async {
                          try {
                            await setFavorite(ref.read(dioProvider), item.id, favorite: false);
                            ref.invalidate(favoriteItemsProvider);
                          } catch (_) {
                            if (context.mounted) {
                              ScaffoldMessenger.of(context).showSnackBar(
                                const SnackBar(content: Text('Không bỏ được món yêu thích. Vui lòng thử lại.')),
                              );
                            }
                          }
                        },
                      ),
                    ));
                  },
                ),
              ),
      ),
    );
  }
}
