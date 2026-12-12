import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import 'auth_controller.dart';

class ForgotPasswordDialog extends ConsumerStatefulWidget {
  const ForgotPasswordDialog({super.key, required this.email});

  final String email;

  @override
  ConsumerState<ForgotPasswordDialog> createState() => _ForgotPasswordDialogState();
}

class _ForgotPasswordDialogState extends ConsumerState<ForgotPasswordDialog> {
  final _form = GlobalKey<FormState>();
  late final _email = TextEditingController(text: widget.email.trim());
  final _code = TextEditingController();
  final _password = TextEditingController();
  final _confirmation = TextEditingController();
  bool _codeSent = false;
  bool _complete = false;
  bool _sending = false;
  String? _message;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    _code.dispose();
    _password.dispose();
    _confirmation.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_sending || !_form.currentState!.validate()) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      final repository = ref.read(authRepositoryProvider);
      if (_codeSent) {
        final message = await repository.resetPassword(_email.text, _code.text, _password.text, _confirmation.text);
        if (mounted) setState(() { _message = message; _complete = true; });
      } else {
        final message = await repository.requestPasswordReset(_email.text);
        if (mounted) setState(() { _message = message; _codeSent = true; });
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.errors?.values.expand((messages) => messages).firstOrNull ?? error.message);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Quên mật khẩu'),
      scrollable: true,
      content: _complete
          ? Semantics(liveRegion: true, child: Text(_message!))
          : Form(
              key: _form,
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                if (_message != null) Semantics(liveRegion: true, child: Text(_message!)),
                TextFormField(
                controller: _email,
                autofocus: true,
                enabled: !_sending && !_codeSent,
                keyboardType: TextInputType.emailAddress,
                textInputAction: TextInputAction.send,
                autofillHints: const [AutofillHints.email],
                onFieldSubmitted: (_) => _submit(),
                decoration: InputDecoration(labelText: 'Email tài khoản', errorText: _error),
                validator: (value) => RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$').hasMatch(value?.trim() ?? '')
                    ? null
                    : 'Vui lòng nhập email hợp lệ',
              ),
                if (_codeSent) ...[
                  TextFormField(
                    controller: _code,
                    enabled: !_sending,
                    decoration: const InputDecoration(labelText: 'Mã khôi phục từ email'),
                    keyboardType: TextInputType.number,
                    autofillHints: const [AutofillHints.oneTimeCode],
                    validator: (value) => RegExp(r'^\d{6}$').hasMatch(value?.trim() ?? '') ? null : 'Nhập mã 6 chữ số',
                  ),
                  TextFormField(
                    controller: _password,
                    enabled: !_sending,
                    obscureText: true,
                    autofillHints: const [AutofillHints.newPassword],
                    decoration: const InputDecoration(labelText: 'Mật khẩu mới', helperText: 'Tối thiểu 8 ký tự, có chữ hoa, chữ thường, số và ký hiệu', helperMaxLines: 3),
                    validator: (value) => (value ?? '').length >= 8 ? null : 'Mật khẩu phải có ít nhất 8 ký tự',
                  ),
                  TextFormField(
                    controller: _confirmation,
                    enabled: !_sending,
                    obscureText: true,
                    decoration: const InputDecoration(labelText: 'Xác nhận mật khẩu mới'),
                    validator: (value) => value == _password.text ? null : 'Mật khẩu xác nhận không khớp',
                  ),
                  TextButton(onPressed: _sending ? null : () => setState(() { _codeSent = false; _message = null; _error = null; _code.clear(); }), child: const Text('Gửi lại mã hoặc đổi email')),
                ],
                if (_codeSent && _error != null) Semantics(liveRegion: true, child: Text(_error!)),
              ]),
            ),
      actions: [
        TextButton(
          onPressed: _sending ? null : () => Navigator.of(context).pop(),
          child: Text(_complete ? 'Đóng' : 'Hủy'),
        ),
        if (!_complete)
          FilledButton(onPressed: _sending ? null : _submit, child: Text(_sending ? 'Đang xử lý…' : _codeSent ? 'Đặt mật khẩu mới' : 'Gửi mã khôi phục')),
      ],
    );
  }
}
