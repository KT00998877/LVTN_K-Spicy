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
  bool _sending = false;
  String? _message;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_sending || !_form.currentState!.validate()) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      final message = await ref.read(authRepositoryProvider).requestPasswordReset(_email.text);
      if (mounted) setState(() => _message = message);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Quên mật khẩu'),
      scrollable: true,
      content: _message != null
          ? Semantics(liveRegion: true, child: Text(_message!))
          : Form(
              key: _form,
              child: TextFormField(
                controller: _email,
                autofocus: true,
                enabled: !_sending,
                keyboardType: TextInputType.emailAddress,
                textInputAction: TextInputAction.send,
                autofillHints: const [AutofillHints.email],
                onFieldSubmitted: (_) => _submit(),
                decoration: InputDecoration(labelText: 'Email tài khoản', errorText: _error),
                validator: (value) => RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$').hasMatch(value?.trim() ?? '')
                    ? null
                    : 'Vui lòng nhập email hợp lệ',
              ),
            ),
      actions: [
        TextButton(
          onPressed: _sending ? null : () => Navigator.of(context).pop(),
          child: Text(_message == null ? 'Hủy' : 'Đóng'),
        ),
        if (_message == null)
          FilledButton(onPressed: _sending ? null : _submit, child: Text(_sending ? 'Đang gửi…' : 'Gửi liên kết')),
      ],
    );
  }
}
