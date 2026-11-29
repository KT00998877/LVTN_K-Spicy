import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/live_chat/domain/live_chat_models.dart';
import 'package:micay_app/features/live_chat/presentation/live_chat_controller.dart';

void main() {
  const customer = LiveChatMessage(sender: LiveChatSender.customer, content: 'Xin chào');
  const staff = LiveChatMessage(sender: LiveChatSender.staff, content: 'Chào bạn');

  test('waiting indicator follows the latest speaker', () {
    const state = LiveChatState(
      status: LiveChatViewStatus.ready,
      sessionStatus: LiveChatStatus.accepted,
      messages: [customer],
    );
    expect(state.isWaitingForStaffReply, isTrue);
    expect(state.copyWith(messages: [customer, staff]).isWaitingForStaffReply, isFalse);
    expect(state.copyWith(messages: [customer, staff, customer]).isWaitingForStaffReply, isTrue);
    expect(state.copyWith(sessionStatus: LiveChatStatus.closed).isWaitingForStaffReply, isFalse);
  });
}
