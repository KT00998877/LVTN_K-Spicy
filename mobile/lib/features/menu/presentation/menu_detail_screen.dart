import '../../../core/api/api_exception.dart';
import '../../../shared/widgets/backend_image.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/theme.dart';
import '../../../shared/widgets/common_widgets.dart';
import '../../../shared/widgets/food_card.dart';
import '../../cart/presentation/cart_controller.dart';
import '../data/menu_repository.dart';
import '../domain/menu_models.dart';
import 'menu_reviews_screen.dart';
import 'combo_reviews_screen.dart';
import 'favorites_screen.dart';
import 'flash_sale_section.dart';
import '../../../core/utils/money_vnd.dart';
import '../../../core/api/dio_client.dart';

/// ============================================================
/// 🍜 MENU DETAIL — chi tiết 1 món
/// ============================================================
/// Có thể nhận [MenuItem] qua constructor (khi navigate từ list)
/// hoặc tự fetch theo slug nếu cần.
/// ============================================================

class MenuDetailScreen extends ConsumerStatefulWidget {
  const MenuDetailScreen({super.key, required this.item, this.comboId, this.openComboReview = false});

  final MenuItem item;
  final int? comboId;
  final bool openComboReview;

  @override
  ConsumerState<MenuDetailScreen> createState() => _MenuDetailScreenState();
}

class _MenuDetailScreenState extends ConsumerState<MenuDetailScreen> {
  final _note = TextEditingController();
  int _qty = 1;
  int _spicyLevel = 0;
  final Set<int> _selectedToppings = <int>{};
  List<Topping> _toppings = [];
  bool _isLoadingToppings = true;
  bool _isAdding = false;

  @override
  void initState() {
    super.initState();
    _spicyLevel = widget.item.isSpicyNoodle ? widget.item.spicyLevel : 0;
    if (widget.item.isSpicyNoodle) _loadToppings();
    if (widget.openComboReview && widget.comboId != null) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        final combo = widget.item.suggestions
            .where((s) => s.id == widget.comboId && s.comboPrice.isNotEmpty)
            .firstOrNull;
        if (combo != null) ComboReviewsScreen.open(context, combo);
      });
    }
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _loadToppings() async {
    try {
      final list = await ref.read(menuRepositoryProvider).getToppings();
      if (!mounted) return;
      setState(() {
        _toppings = list;
        _isLoadingToppings = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _isLoadingToppings = false);
    }
  }

  double get _toppingPrice => _toppings
      .where((t) => _selectedToppings.contains(t.id))
      .fold<double>(0, (s, t) => s + t.price);

  double get _lineTotal => (widget.item.price + _toppingPrice) * _qty;

  Future<void> _addToCart() async {
    if (_isAdding || !widget.item.isAvailable) return;
    setState(() => _isAdding = true);
    final ok = await ref
        .read(cartControllerProvider.notifier)
        .addItem(
          menuItemId: widget.item.id,
          quantity: _qty,
          spicyLevel: widget.item.isSpicyNoodle ? _spicyLevel : 0,
          toppingIds: widget.item.isSpicyNoodle
              ? _selectedToppings.toList()
              : [],
          note: _note.text.trim(),
        );
    if (!mounted) return;
    setState(() => _isAdding = false);
    if (ok) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('Đã thêm "${widget.item.name}" vào giỏ'),
          backgroundColor: AppColors.spicyRed,
        ),
      );
      Navigator.of(context).pop();
    } else {
      final err = ref.read(cartControllerProvider).errorMessage ?? 'Có lỗi';
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(err)));
    }
  }

  Future<void> _addCombo(MenuSuggestion suggestion) async {
    if (_isAdding || !widget.item.isAvailable) return;
    setState(() => _isAdding = true);
    final ok = await ref
        .read(cartControllerProvider.notifier)
        .addCombo(
          suggestionId: suggestion.id,
          menuItemId: widget.item.id,
          quantity: 1,
          spicyLevel: widget.item.isSpicyNoodle ? _spicyLevel : 0,
          note: _note.text.trim(),
          toppingIds: widget.item.isSpicyNoodle
              ? _selectedToppings.toList()
              : [],
        );
    if (!mounted) return;
    setState(() => _isAdding = false);
    final message = ok
        ? 'Đã thêm combo món và nước vào giỏ'
        : ref.read(cartControllerProvider).errorMessage ??
              'Không thêm được combo';
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
    if (ok) Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    final item = widget.item;
    final combos = item.suggestions.where((s) => s.comboPrice.isNotEmpty);
    final selectedCombo = combos.where((s) => s.id == widget.comboId).firstOrNull;
    final favorites = ref.watch(favoriteItemsProvider).valueOrNull ?? const <MenuItem>[];
    final isFavorite = favorites.any((favorite) => favorite.id == item.id);
    return Scaffold(
      body: CustomScrollView(
        slivers: [
          SliverAppBar(
            expandedHeight: 280,
            pinned: true,
            backgroundColor: AppTheme.background(context),
            foregroundColor: AppTheme.ink(context),
            actions: [
              IconButton(
                tooltip: isFavorite ? 'Bỏ khỏi món yêu thích' : 'Thêm vào món yêu thích',
                icon: Icon(isFavorite ? Icons.favorite_rounded : Icons.favorite_border_rounded),
                onPressed: () async {
                  try {
                    await setFavorite(ref.read(dioProvider), item.id, favorite: !isFavorite);
                    ref.invalidate(favoriteItemsProvider);
                  } catch (_) {
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        const SnackBar(content: Text('Không cập nhật được món yêu thích.')),
                      );
                    }
                  }
                },
              ),
            ],
            flexibleSpace: FlexibleSpaceBar(
              background: BackendImage(
                imageUrl: item.imageUrl,
                fit: BoxFit.cover,
                placeholder: (_, __) => Container(color: AppColors.creamSoft),
                errorWidget: (_, __, ___) =>
                    Container(color: AppColors.creamSoft),
              ),
            ),
          ),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.md),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          selectedCombo?.title ?? item.name,
                          style: Theme.of(context).textTheme.headlineSmall,
                        ),
                      ),
                      if (selectedCombo == null) PriceDisplay(amount: item.price, size: PriceSize.large)
                      else Text(selectedCombo.comboPrice, style: Theme.of(context).textTheme.titleLarge),
                    ],
                  ),
                  if (item.categoryName != null) ...[
                    const SizedBox(height: AppSpacing.xxs),
                    Row(
                      children: [
                        Text(
                          item.categoryName!,
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                        if (item.preparationMinutes != null) ...[
                          const Text(' · '),
                          Text(
                            '${item.preparationMinutes} phút',
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ],
                      ],
                    ),
                  ],
                  if (selectedCombo == null && item.flashSale != null)
                    Text(
                      'Flash Sale · Giá gốc ${MoneyVnd.format(item.flashSale!.originalPrice)}',
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  if (widget.comboId != null && selectedCombo == null)
                    const Text('Combo hiện không khả dụng. Bạn có thể đặt món lẻ.'),
                  if (selectedCombo != null) ...[
                    Text('Gồm ${item.name} và ${selectedCombo.suggestedItemName}'),
                    if (item.isSpicyNoodle)
                      const Text('Độ cay và topping chỉ áp dụng cho phần mì trong combo.'),
                    const SizedBox(height: AppSpacing.sm),
                    SizedBox(width: 80, height: 80, child: BackendImage(imageUrl: selectedCombo.suggestedImageUrl, fit: BoxFit.cover)),
                  ],
                  TextButton.icon(
                    onPressed: () => selectedCombo == null
                        ? MenuReviewsScreen.open(context, item)
                        : ComboReviewsScreen.open(context, selectedCombo),
                    style: TextButton.styleFrom(
                      minimumSize: const Size(48, 48),
                    ),
                    icon: const Icon(Icons.star_outline_rounded),
                    label: const Text('Xem đánh giá'),
                  ),
                  if (item.description != null) ...[
                    const SizedBox(height: AppSpacing.md),
                    Text(
                      item.description!,
                      style: Theme.of(context).textTheme.bodyMedium,
                    ),
                  ],
                  if (combos.isNotEmpty && selectedCombo == null) ...[
                    const SizedBox(height: AppSpacing.lg),
                    Text(
                      'Combo món và nước',
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    for (final suggestion in combos) ...[
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(AppSpacing.sm),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Row(
                                children: [
                                  ClipRRect(
                                    borderRadius: BorderRadius.circular(
                                      AppRadius.sm,
                                    ),
                                    child: SizedBox(
                                      width: 56,
                                      height: 56,
                                      child: BackendImage(
                                        imageUrl: suggestion.suggestedImageUrl,
                                        fit: BoxFit.cover,
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: AppSpacing.sm),
                                  Expanded(
                                    child: Column(
                                      crossAxisAlignment:
                                          CrossAxisAlignment.start,
                                      children: [
                                        Text(
                                          suggestion.title,
                                          style: const TextStyle(
                                            fontWeight: FontWeight.w700,
                                          ),
                                        ),
                                        Text(
                                          suggestion.comboPrice,
                                          style: const TextStyle(
                                            color: AppColors.spicyRed,
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                                ],
                              ),
                              const SizedBox(height: AppSpacing.xs),
                              SizedBox(
                                width: double.infinity,
                                child: OutlinedButton(
                                  onPressed:
                                      _isAdding ||
                                          !ref
                                              .watch(cartControllerProvider)
                                              .canMutate
                                      ? null
                                      : () => _addCombo(suggestion),
                                  child: const Text('Thêm 1 combo vào giỏ'),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                      const SizedBox(height: AppSpacing.xs),
                    ],
                  ],
                  const SizedBox(height: AppSpacing.lg),
                  TextFormField(
                    controller: _note,
                    maxLength: 200,
                    decoration: const InputDecoration(
                      labelText: 'Ghi chú món (tùy chọn)',
                    ),
                  ),
                  if (item.isSpicyNoodle) ...[
                    Text(
                      'Cấp độ cay',
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    SpicySelector(
                      value: _spicyLevel,
                      onChanged: (v) => setState(() => _spicyLevel = v),
                      maxLevel: 7,
                    ),
                    const SizedBox(height: AppSpacing.lg),
                    Text(
                      'Topping thêm',
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    if (_isLoadingToppings)
                      const Padding(
                        padding: EdgeInsets.all(AppSpacing.md),
                        child: Center(child: CircularProgressIndicator()),
                      )
                    else if (_toppings.isEmpty)
                      Text(
                        'Không có topping',
                        style: Theme.of(context).textTheme.bodySmall,
                      )
                    else
                      Wrap(
                        spacing: AppSpacing.xs,
                        runSpacing: AppSpacing.xs,
                        children: _toppings.map((t) {
                          final selected = _selectedToppings.contains(t.id);
                          return FilterChip(
                            label: Text(
                              '${t.name} · ${t.price.toStringAsFixed(0)}đ',
                            ),
                            selected: selected,
                            onSelected: (s) => setState(() {
                              if (s) {
                                _selectedToppings.add(t.id);
                              } else {
                                _selectedToppings.remove(t.id);
                              }
                            }),
                            selectedColor: AppColors.spicyRedSoft,
                            checkmarkColor: AppColors.spicyRed,
                          );
                        }).toList(),
                      ),
                  ],
                  const SizedBox(height: AppSpacing.xxl),
                ],
              ),
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Container(
          margin: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
          padding: const EdgeInsets.all(AppSpacing.md),
          decoration: BoxDecoration(
            color: AppTheme.surface(context),
            boxShadow: const [
              BoxShadow(
                color: Color(0x1A1A1A1A),
                blurRadius: 16,
                offset: Offset(0, -4),
              ),
            ],
          ),
          child: Row(
            children: [
              if (selectedCombo == null) QuantityStepper(
                value: _qty,
                max: 99,
                editable: true,
                onChanged: (v) => setState(() => _qty = v),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: ElevatedButton.icon(
                  onPressed:
                      _isAdding ||
                          !item.isAvailable ||
                          !ref.watch(cartControllerProvider).canMutate
                      ? null
                      : selectedCombo == null ? _addToCart : () => _addCombo(selectedCombo),
                  icon: _isAdding
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(
                            strokeWidth: 2.5,
                            color: Colors.white,
                          ),
                        )
                      : const Icon(Icons.add_shopping_cart_rounded),
                  label: Text(
                    selectedCombo == null
                        ? 'Thêm · ${_lineTotal.toStringAsFixed(0).replaceAllMapped(RegExp(r'(\d)(?=(\d{3})+(?!\d))'), (m) => '${m[1]}.')} đ'
                        : 'Thêm combo · ${selectedCombo.comboPrice}',
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

final menuDetailProvider = FutureProvider.autoDispose.family<MenuItem, String>(
  (ref, slug) {
    ref.watch(flashSaleRevisionProvider);
    return ref.watch(menuRepositoryProvider).getBySlug(slug);
  },
);

class MenuDetailLoader extends ConsumerWidget {
  const MenuDetailLoader({super.key, required this.slug, this.comboId, this.openComboReview = false});
  final String slug;
  final int? comboId;
  final bool openComboReview;
  @override
  Widget build(BuildContext context, WidgetRef ref) => ref
      .watch(menuDetailProvider(slug))
      .when(
        skipLoadingOnReload: true,
        data: (item) => MenuDetailScreen(item: item, comboId: comboId, openComboReview: openComboReview),
        loading: () => Scaffold(
          appBar: AppBar(),
          body: const Center(child: CircularProgressIndicator()),
        ),
        error: (error, _) => Scaffold(
          appBar: AppBar(),
          body: EmptyState(
            icon: '!',
            title: 'Không tải được món',
            subtitle: error is ApiException
                ? error.message
                : 'Vui lòng thử lại.',
            actionLabel: 'Thử lại',
            onAction: () => ref.invalidate(menuDetailProvider(slug)),
          ),
        ),
      );
}
