import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../../core/api/api_exception.dart';
import '../../../core/api/dio_client.dart';
import '../../auth/presentation/auth_controller.dart';
import '../../orders/presentation/order_controller.dart';
import '../data/payment_repository.dart';

/// Khi quay lại ứng dụng, lấy trạng thái thanh toán từ backend.
class PaymentScreen extends ConsumerStatefulWidget {
  const PaymentScreen({super.key, required this.orderId, this.gateway});
  final int orderId;
  final PaymentGateway? gateway;
  @override
  ConsumerState<PaymentScreen> createState() => _PaymentScreenState();
}

class _PaymentScreenState extends ConsumerState<PaymentScreen>
    with WidgetsBindingObserver {
  String? _code;
  String? _error;
  PaymentGateway? _gateway;
  String _status = 'pending';
  bool _busy = false;
  bool _restoring = false;
  bool _checking = false;
  bool _canRetry = false;
  Timer? _timer;
  late final String? _token;
  late final int? _userId;
  String get _storageKey => _gateway!.storageKey(_userId, widget.orderId);
  bool get _current =>
      mounted &&
      _token != null &&
      ref.read(authControllerProvider).token == _token;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    final auth = ref.read(authControllerProvider);
    _token = auth.token;
    _userId = auth.user?.id;
    _gateway = widget.gateway;
    if (_gateway != null) _restore();
  }

  Future<void> _restore() async {
    _restoring = true;
    try {
      _code = await secureStorage.read(key: _storageKey);
      if (!_current) return;
      if (_code == null) {
        await _start();
      } else {
        await _check();
      }
    } catch (e) {
      if (_current) setState(() => _error = _message(e));
    } finally {
      if (_current) setState(() => _restoring = false);
    }
  }

  void _select(PaymentGateway gateway) {
    setState(() => _gateway = gateway);
    _restore();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _check();
  }

  Future<void> _start() async {
    if (!_current || _busy || _checking) return;
    final gateway = _gateway!;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final payment = await ref
          .read(paymentRepositoryProvider)
          .create(widget.orderId, gateway: gateway);
      if (!_current) return;
      _code = payment['payment_code'] as String;
      await secureStorage.write(key: _storageKey, value: _code);
      if (!_current) return;
      setState(() {
        _status = 'pending';
        _canRetry = false;
      });
      _poll();
      final url = Uri.parse(payment['payment_url'] as String);
      if (!(url.scheme == 'https' ||
              gateway == PaymentGateway.paypal && url.scheme == 'http') ||
          !await launchUrl(url, mode: LaunchMode.externalApplication)) {
        throw ApiException(
          message: 'Không mở được ${gateway.label}. Vui lòng thử lại.',
        );
      }
    } catch (e) {
      if (_current) setState(() => _error = _message(e));
    } finally {
      if (_current) setState(() => _busy = false);
    }
  }

  Future<void> _check() async {
    if (!_current || _code == null || _checking || _busy || _status == 'paid') {
      return;
    }
    _checking = true;
    try {
      final result = await ref
          .read(paymentRepositoryProvider)
          .status(_code!, gateway: _gateway!);
      if (!_current) return;
      if (result['order_id'] != widget.orderId) {
        throw const ApiException(message: 'Giao dịch không khớp với đơn hàng.');
      }
      setState(() {
        _status = result['status'] as String;
        _canRetry = result['can_retry'] == true;
        _error = null;
      });
      ref.invalidate(orderDetailControllerProvider(widget.orderId));
      ref.invalidate(orderListControllerProvider);
      _poll();
      // Nếu thanh toán thành công → đưa user qua màn ăn mừng (sẽ tự chuyển tiếp)
      if (_status == 'paid' && mounted) {
        context.go('/orders/${widget.orderId}/success');
      }
    } catch (e) {
      if (_current) {
        setState(() => _error = _message(e));
        _poll();
      }
    } finally {
      _checking = false;
    }
  }

  void _poll() {
    if (_status == 'pending' || _status == 'expired') {
      _timer ??= Timer.periodic(const Duration(seconds: 5), (_) => _check());
    } else {
      _timer?.cancel();
      _timer = null;
    }
  }

  String _message(Object e) => e is ApiException
      ? e.message
      : 'Không kiểm tra được thanh toán. Vui lòng thử lại.';

  @override
  void dispose() {
    _timer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(
        _gateway == null ? 'Thanh toán' : 'Thanh toán ${_gateway!.label}',
      ),
    ),
    body: ListView(
      padding: const EdgeInsets.all(24),
      children: [
        const Icon(Icons.payment, size: 64),
        const SizedBox(height: 24),
        if (_gateway == null)
          for (final gateway in PaymentGateway.values)
            FilledButton(
              onPressed: () => _select(gateway),
              child: Text('Thanh toán qua ${gateway.label}'),
            )
        else ...[
          Text(switch (_status) {
            'paid' => 'Thanh toán thành công',
            'failed' => 'Thanh toán thất bại',
            'cancelled' => 'Bạn đã hủy thanh toán',
            'expired' => 'Phiên thanh toán đã hết hạn',
            'refunded' => 'Thanh toán đã được hoàn tiền',
            _ => 'Đơn đã tạo, đang chờ thanh toán',
          }, style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 12),
          if (_status == 'pending')
            Text(
              'Hoàn tất thanh toán qua ${_gateway!.label} trong trình duyệt rồi quay lại ứng dụng.',
            ),
          if (_error != null) Text(_error!, semanticsLabel: _error),
          if (_busy || _restoring) const LinearProgressIndicator(),
          if (_status == 'pending' || _canRetry)
            FilledButton(
              onPressed: _busy || _restoring ? null : _start,
              child: Text('Mở thanh toán ${_gateway!.label}'),
            ),
          if (_status != 'paid')
            OutlinedButton(
              onPressed: _busy || _restoring || _code == null ? null : _check,
              child: const Text('Kiểm tra thanh toán'),
            ),
        ],
        TextButton(
          onPressed: () => context.go('/orders/${widget.orderId}'),
          child: const Text('Xem chi tiết đơn'),
        ),
      ],
    ),
  );
}
