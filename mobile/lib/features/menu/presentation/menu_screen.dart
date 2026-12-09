import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/features/home/presentation/home_controller.dart';
import 'package:micay_app/features/menu/data/menu_repository.dart';
import 'package:micay_app/features/menu/domain/menu_category.dart';
import 'package:micay_app/features/menu/domain/menu_models.dart';
import 'package:micay_app/features/menu/presentation/flash_sale_section.dart';
import 'package:micay_app/features/menu/presentation/menu_reviews_screen.dart';
import 'package:micay_app/features/menu/presentation/quick_add_sheet.dart';
import 'package:micay_app/shared/widgets/common_widgets.dart';
import 'package:micay_app/shared/widgets/food_card.dart';
import 'package:micay_app/shared/widgets/backend_image.dart';

/// ============================================================
/// 🍜 MENU SCREEN — danh sách món có filter category + search
/// ============================================================
/// v2:
///   - Category lấy động từ /api/home/categories (re-use HomeState cache)
///   - Search debounce 300ms (gõ phát là tự load, không cần Enter)
///   - Fallback: nếu Home chưa load thì gọi trực tiếp repo
/// ============================================================

class MenuScreen extends ConsumerStatefulWidget {
  const MenuScreen({
    super.key,
    this.initialCategorySlug,
    this.initialSpicyLevel,
    this.initialSearch = '',
  });

  final String? initialCategorySlug;
  final int? initialSpicyLevel;
  final String initialSearch;

  @override
  ConsumerState<MenuScreen> createState() => _MenuScreenState();
}

class _MenuScreenState extends ConsumerState<MenuScreen> {
  final _searchCtrl = TextEditingController();
  String? _categorySlug; // null = tất cả
  int? _spicyLevel;
  List<MenuItem> _items = [];
  bool _isLoading = true;
  int _fetchRevision = 0;
  String? _errorMessage;

  /// Debounce 300ms cho search realtime.
  Timer? _debounce;

  /// "Tất cả" + danh sách category từ API.
  List<MenuCategory> _categories = const [];

  @override
  void initState() {
    super.initState();
    _categorySlug = widget.initialCategorySlug;
    _spicyLevel = widget.initialSpicyLevel;
    _searchCtrl.text = widget.initialSearch;

    // Lắng nghe thay đổi search ngay khi gõ
    _searchCtrl.addListener(_onSearchChanged);

    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      _loadCategories();
      _fetch();
    });
  }

  @override
  void didUpdateWidget(covariant MenuScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.initialCategorySlug != widget.initialCategorySlug ||
        oldWidget.initialSpicyLevel != widget.initialSpicyLevel) {
      _categorySlug = widget.initialCategorySlug;
      _spicyLevel = widget.initialSpicyLevel;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _fetch();
      });
    }
  }

  void _onSearchChanged() {
    // Cancel timer cũ
    _debounce?.cancel();
    // Schedule lại sau 300ms
    _debounce = Timer(const Duration(milliseconds: 300), () {
      if (!mounted) return;
      _fetch();
    });
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _searchCtrl.removeListener(_onSearchChanged);
    _searchCtrl.dispose();
    super.dispose();
  }

  /// Lấy categories từ HomeState (cache 60s).
  /// Nếu Home chưa load thì trigger load Home rồi mới lấy.
  Future<void> _loadCategories() async {
    final homeState = ref.read(homeControllerProvider);
    if (homeState.categories.isEmpty) {
      // Trigger load Home (cache-friendly)
      await ref.read(homeControllerProvider.notifier).load();
    }
    if (!mounted) return;
    final cats = ref.read(homeControllerProvider).categories;
    setState(() {
      _categories = cats
          .map(
            (hc) => MenuCategory(
              id: hc.id,
              name: hc.name,
              slug: hc.slug,
              description: hc.description,
              itemsCount: hc.itemsCount,
            ),
          )
          .toList();
    });
  }

  Future<void> _fetch({bool quiet = false}) async {
    if (quiet && _isLoading) return;
    final revision = ++_fetchRevision;
    if (!quiet) {
      setState(() {
        _isLoading = true;
        _errorMessage = null;
      });
    }
    try {
      final items = await ref
          .read(menuRepositoryProvider)
          .list(
            categorySlug: _categorySlug,
            search: _searchCtrl.text.trim(),
            spicyLevel: _spicyLevel,
          );
      if (!mounted || revision != _fetchRevision) return;
      setState(() {
        _items = items;
        _isLoading = false;
      });
    } catch (e) {
      if (quiet || !mounted || revision != _fetchRevision) return;
      setState(() {
        _errorMessage = e.toString().replaceFirst('Exception: ', '');
        _isLoading = false;
      });
    }
  }

  void _goToDetail(MenuItem item) {
    context.push('/menu/${item.slug}', extra: item);
  }

  void _quickAdd(MenuItem item) {
    QuickAddSheet.show(context, item);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(flashSaleRevisionProvider, (previous, next) {
      if (next != null && next != previous && (previous != null || next.isNotEmpty)) {
        _fetch(quiet: true);
      }
    });
    return Column(
      children: [
        // ── Thanh search ────────────────────────────────
        Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            AppSpacing.xs,
            AppSpacing.md,
            AppSpacing.sm,
          ),
          child: TextField(
            controller: _searchCtrl,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              hintText: 'Tìm món...',
              prefixIcon: const Icon(Icons.search_rounded),
              suffixIcon: ValueListenableBuilder<TextEditingValue>(
                valueListenable: _searchCtrl,
                builder: (_, value, __) {
                  if (value.text.isEmpty) return const SizedBox.shrink();
                  return IconButton(
                    icon: const Icon(Icons.close_rounded),
                    tooltip: 'Xoá',
                    onPressed: () {
                      _searchCtrl.clear();
                      _fetch();
                    },
                  );
                },
              ),
              contentPadding: const EdgeInsets.symmetric(
                vertical: 0,
                horizontal: AppSpacing.md,
              ),
            ),
          ),
        ),

        // ── Category tabs ──────────────────────────────
        SizedBox(height: 44, child: _buildCategoryTabs()),
        const SizedBox(height: AppSpacing.xs),

        // ── Danh sách món ──────────────────────────────
        if (_isLoading && _items.isNotEmpty) const LinearProgressIndicator(),
        Expanded(child: IgnorePointer(ignoring: _isLoading, child: _buildList())),
      ],
    );
  }

  Widget _buildCategoryTabs() {
    return ListView.separated(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.symmetric(horizontal: AppSpacing.md),
      itemCount: _categories.length + 1,
      separatorBuilder: (_, __) => const SizedBox(width: AppSpacing.xs),
      itemBuilder: (_, i) {
        if (i == 0) {
          return _CategoryChip(
            label: 'Tất cả',
            selected: _categorySlug == null,
            onTap: () {
              setState(() => _categorySlug = null);
              _fetch();
            },
          );
        }
        final c = _categories[i - 1];
        return _CategoryChip(
          label: c.name,
          selected: _categorySlug == c.slug,
          onTap: () {
            setState(() => _categorySlug = c.slug);
            _fetch();
          },
        );
      },
    );
  }

  Widget _buildList() {
    final showFlashSales = _categorySlug == null &&
        _spicyLevel == null && _searchCtrl.text.trim().isEmpty;
    if (_isLoading && _items.isEmpty) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_errorMessage != null) {
      return EmptyState(
        icon: '😢',
        title: 'Đã có lỗi',
        subtitle: _errorMessage,
        actionLabel: 'Thử lại',
        onAction: _fetch,
      );
    }
    if (_items.isEmpty && !showFlashSales) {
      return const EmptyState(
        icon: '🍜',
        title: 'Không tìm thấy món nào',
        subtitle: 'Thử đổi danh mục hoặc từ khoá khác',
      );
    }
    if (_categorySlug == 'combo') {
      return RefreshIndicator(
        onRefresh: _fetch,
        child: ListView.separated(
          padding: const EdgeInsets.all(AppSpacing.md),
          itemCount: _items.length,
          separatorBuilder: (_, __) => const SizedBox(height: AppSpacing.sm),
          itemBuilder: (_, index) {
            final item = _items[index];
            final suggestion = item.suggestions.firstOrNull;
            return Card(
              child: InkWell(
                onTap: () => context.push('/menu/${item.slug}?combo=${suggestion?.id ?? ''}'),
                child: Padding(
                  padding: const EdgeInsets.all(AppSpacing.sm),
                  child: Row(children: [
                    ClipRRect(
                      borderRadius: BorderRadius.circular(AppRadius.sm),
                      child: SizedBox(
                        width: 80,
                        height: 80,
                        child: BackendImage(imageUrl: item.imageUrl, fit: BoxFit.cover),
                      ),
                    ),
                    const SizedBox(width: AppSpacing.sm),
                    Expanded(child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(suggestion?.title ?? item.name,
                          style: Theme.of(context).textTheme.titleMedium),
                        if (suggestion != null) ...[
                          Text('Kèm ${suggestion.suggestedItemName}',
                            style: Theme.of(context).textTheme.bodySmall),
                          Text(suggestion.comboPrice,
                            style: const TextStyle(
                              color: AppColors.spicyRed,
                              fontWeight: FontWeight.w700,
                            )),
                        ],
                      ],
                    )),
                    const Icon(Icons.chevron_right_rounded),
                  ]),
                ),
              ),
            );
          },
        ),
      );
    }
    return RefreshIndicator(
      onRefresh: () async {
        if (showFlashSales) ref.invalidate(flashSaleItemsProvider);
        await _fetch();
      },
      child: CustomScrollView(
        physics: const AlwaysScrollableScrollPhysics(),
        slivers: [
          if (showFlashSales) const SliverToBoxAdapter(child: FlashSaleSection()),
          if (_items.isEmpty)
            const SliverFillRemaining(
              hasScrollBody: false,
              child: EmptyState(
                icon: '🍜',
                title: 'Không tìm thấy món nào',
                subtitle: 'Thử đổi danh mục hoặc từ khoá khác',
              ),
            )
          else
            SliverPadding(
              padding: const EdgeInsets.all(AppSpacing.md),
              sliver: SliverGrid.builder(
                gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
                  crossAxisCount: 2,
                  mainAxisSpacing: AppSpacing.md,
                  crossAxisSpacing: AppSpacing.md,
                  childAspectRatio: 0.68,
                ),
                itemCount: _items.length,
                itemBuilder: (_, i) {
                  final item = _items[i];
                  return FoodCard(
                    item: item,
                    onTap: () => _goToDetail(item),
                    onAddToCart: () => _quickAdd(item),
                    onOpenReviews: () => MenuReviewsScreen.open(context, item),
                  );
                },
              ),
            ),
        ],
      ),
    );
  }
}

class _CategoryChip extends StatelessWidget {
  const _CategoryChip({
    required this.label,
    required this.selected,
    required this.onTap,
  });
  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      onTap: onTap,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 200),
        padding: const EdgeInsets.symmetric(
          horizontal: AppSpacing.md,
          vertical: 0,
        ),
        decoration: BoxDecoration(
          color: selected ? AppColors.spicyRed : AppTheme.surface(context),
          borderRadius: BorderRadius.circular(AppRadius.pill),
          border: Border.all(
            color: selected ? AppColors.spicyRed : AppTheme.border(context),
          ),
        ),
        alignment: Alignment.center,
        child: Row(
          children: [
            Text(
              label,
              style: TextStyle(
                color: selected ? Colors.white : AppTheme.ink(context),
                fontWeight: FontWeight.w600,
                fontSize: 13,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
