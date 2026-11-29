import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image_picker/image_picker.dart';
import 'package:micay_app/features/orders/data/order_repository.dart';
import 'package:micay_app/features/orders/domain/order_models.dart';

void main() {
  test('delivery rating is available only after an online order completes', () {
    final completed = OrderDetail.fromJson({
      'id': 7,
      'code': 'A7',
      'order_type': 'ONLINE',
      'status': 'COMPLETED',
      'items': [],
      'delivery_rating': 4,
      'delivery_comment': 'Giao nhanh',
      'delivery_photos': [
        {'id': 3, 'url': 'https://example.com/photo.jpg'},
      ],
    });
    expect(completed.canRateDelivery, isTrue);
    expect(completed.deliveryRating, 4);
    expect(completed.deliveryPhotos.single.id, 3);
    expect(
      OrderDetail.fromJson({
        'id': 8,
        'code': 'A8',
        'order_type': 'TAKEAWAY',
        'status': 'COMPLETED',
        'items': [],
      }).canRateDelivery,
      isFalse,
    );
    expect(
      OrderDetail.fromJson({
        'id': 9,
        'code': 'A9',
        'order_type': 'ONLINE',
        'status': 'DELIVERED',
        'items': [],
      }).canRateDelivery,
      isFalse,
    );
  });

  test(
    'rating request uses the customer order endpoint and multipart fields',
    () async {
      final dio = Dio(BaseOptions(baseUrl: 'https://example.com/api'));
      String? path;
      FormData? payload;
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            path = request.path;
            payload = request.data as FormData;
            handler.resolve(
              Response(
                requestOptions: request,
                statusCode: 200,
                data: {'success': true},
              ),
            );
          },
        ),
      );

      final directory = await Directory.systemTemp.createTemp(
        'delivery-rating-test',
      );
      addTearDown(() => directory.delete(recursive: true));
      final photo = File('${directory.path}/delivery.jpg');
      await photo.writeAsBytes([0xff, 0xd8, 0xff, 0xd9]);

      await OrderRepository(dio).submitDeliveryRating(
        7,
        rating: 5,
        comment: ' Giao đúng giờ ',
        photos: [XFile(photo.path)],
      );

      expect(path, '/orders/me/7/delivery-rating');
      expect(Map.fromEntries(payload!.fields)['rating'], '5');
      expect(Map.fromEntries(payload!.fields)['comment'], 'Giao đúng giờ');
      expect(payload!.files.single.key, 'photos[]');
    },
  );
}
