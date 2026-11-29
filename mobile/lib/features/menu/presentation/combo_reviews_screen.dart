import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../data/menu_repository.dart';
import '../domain/menu_models.dart';

class ComboReviewsScreen extends ConsumerStatefulWidget {
  const ComboReviewsScreen({super.key, required this.combo});
  final MenuSuggestion combo;

  static Future<void> open(BuildContext context, MenuSuggestion combo) =>
      Navigator.of(context).push<void>(MaterialPageRoute(builder: (_) => ComboReviewsScreen(combo: combo)));

  @override
  ConsumerState<ComboReviewsScreen> createState() => _ComboReviewsScreenState();
}

class _ComboReviewsScreenState extends ConsumerState<ComboReviewsScreen> {
  final _comment = TextEditingController();
  Map<String, dynamic>? _data;
  bool _eligible = false;
  bool _loading = true;
  bool _saving = false;
  int _rating = 5;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final repo = ref.read(menuRepositoryProvider);
      final data = await repo.listComboReviews(widget.combo.id);
      Map<String, dynamic>? eligibility;
      try { eligibility = await repo.comboReviewEligibility(widget.combo.id); } catch (_) { /* Guests may view reviews. */ }
      if (!mounted) return;
      final existing = eligibility?['existing_review'] as Map<String, dynamic>?;
      setState(() {
        _data = data;
        _eligible = eligibility?['can_review'] == true;
        _rating = (existing?['rating'] as num?)?.toInt() ?? 5;
        _comment.text = existing?['comment']?.toString() ?? '';
        _loading = false;
        _error = null;
      });
    } catch (_) {
      if (mounted) setState(() { _loading = false; _error = 'Không tải được đánh giá combo.'; });
    }
  }

  Future<void> _save() async {
    setState(() => _saving = true);
    try {
      await ref.read(menuRepositoryProvider).saveComboReview(widget.combo.id, _rating, _comment.text.trim());
      await _load();
    } catch (_) {
      if (mounted) setState(() => _error = 'Không lưu được đánh giá combo. Vui lòng thử lại.');
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final summary = _data?['summary'] as Map<String, dynamic>? ?? const {};
    final reviews = _data?['items'] as List? ?? const [];
    return Scaffold(
      appBar: AppBar(title: const Text('Đánh giá combo')),
      body: _loading ? const Center(child: CircularProgressIndicator()) : ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(widget.combo.title, style: Theme.of(context).textTheme.titleLarge),
          Text('${summary['average'] ?? 0}/5 sao · ${summary['count'] ?? 0} đánh giá'),
          if (_error != null) Text(_error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
          if (_eligible) ...[
            DropdownButtonFormField<int>(
              initialValue: _rating,
              decoration: const InputDecoration(labelText: 'Số sao'),
              items: [for (var n = 1; n <= 5; n++) DropdownMenuItem(value: n, child: Text('$n sao'))],
              onChanged: (value) => setState(() => _rating = value ?? 5),
            ),
            TextField(controller: _comment, maxLength: 1000, maxLines: 3,
              decoration: const InputDecoration(labelText: 'Nhận xét combo')),
            FilledButton(onPressed: _saving ? null : _save, child: Text(_saving ? 'Đang lưu...' : 'Lưu đánh giá combo')),
          ] else const Padding(
            padding: EdgeInsets.symmetric(vertical: 16),
            child: Text('Hoàn thành đơn hàng có combo này để viết đánh giá.'),
          ),
          for (final row in reviews) ...[
            const Divider(),
            Text('${(row['user'] as Map?)?['name'] ?? 'Khách hàng'} · ${row['rating']}/5 sao',
              style: Theme.of(context).textTheme.titleMedium),
            if (row['comment'] != null) Text(row['comment'].toString()),
          ],
        ],
      ),
    );
  }
}
