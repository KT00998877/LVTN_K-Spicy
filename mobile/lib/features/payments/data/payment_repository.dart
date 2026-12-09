import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart' show debugPrint;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/api/dio_client.dart';

enum PaymentGateway {
  vnpay('VNPay'),
  paypal('PayPal Sandbox');

  const PaymentGateway(this.label);
  final String label;

  String storageKey(int? userId, int orderId) => '$name:$userId:$orderId';

  static PaymentGateway? fromName(String? name) =>
      values.where((gateway) => gateway.name == name).firstOrNull;
}

class PaymentRepository {
  PaymentRepository(this.dio);
  final Dio dio;

  Future<Map<String, dynamic>> create(
    int orderId, {
    String platform = 'mobile',
    PaymentGateway gateway = PaymentGateway.vnpay,
  }) async {
    try {
      return (await dio.post<Map<String, dynamic>>(
        '/payments/${gateway.name}/create',
        data: {'order_id': orderId, 'platform': platform},
        options: Options(
          headers: {'User-Agent': 'MicayApp/1.0 (Flutter; $platform)'},
        ),
      )).data!;
    } on DioException catch (e) {
      debugPrint('PaymentRepository.create error: ${e.message}');
      throw apiExceptionFromDio(e);
    }
  }

  Future<Map<String, dynamic>> status(
    String code, {
    PaymentGateway gateway = PaymentGateway.vnpay,
    bool cancelled = false,
  }) async {
    try {
      if (gateway == PaymentGateway.paypal) {
        return (await dio.post<Map<String, dynamic>>(
          '/payments/paypal/${Uri.encodeComponent(code)}/resolve',
          data: {if (cancelled) 'cancelled': true},
        )).data!;
      }
      return (await dio.get<Map<String, dynamic>>(
        '/payments/${Uri.encodeComponent(code)}/status',
      )).data!;
    } on DioException catch (e) {
      throw apiExceptionFromDio(e);
    }
  }
}

final paymentRepositoryProvider = Provider(
  (ref) => PaymentRepository(ref.watch(dioProvider)),
);
