import 'package:latlong2/latlong.dart';

import 'order_models.dart';

class ShipperTracking {
  const ShipperTracking({
    required this.status,
    this.position,
    this.name,
    this.lastSeenAt,
    this.remainingDistanceKm,
    this.isFresh = false,
  });

  final OrderStatus status;
  final LatLng? position;
  final String? name;
  final DateTime? lastSeenAt;
  final double? remainingDistanceKm;
  final bool isFresh;

  bool get hasEnded => switch (status) {
    OrderStatus.delivered ||
    OrderStatus.completed ||
    OrderStatus.cancelled => true,
    _ => false,
  };

  factory ShipperTracking.fromJson(Map<String, dynamic> json) {
    final data = json['data'] as Map?;
    final status = OrderStatus.fromApi(
      (json['status'] ?? data?['status'])?.toString(),
    );
    final latitude = (data?['latitude'] as num?)?.toDouble();
    final longitude = (data?['longitude'] as num?)?.toDouble();
    if (status != OrderStatus.delivering ||
        latitude == null ||
        longitude == null ||
        !latitude.isFinite ||
        !longitude.isFinite ||
        latitude.abs() > 90 ||
        longitude.abs() > 180) {
      return ShipperTracking(status: status);
    }

    return ShipperTracking(
      status: status,
      position: LatLng(latitude, longitude),
      name: data?['shipper_name']?.toString(),
      lastSeenAt: DateTime.tryParse(data?['last_seen_at']?.toString() ?? ''),
      remainingDistanceKm: (data?['remaining_distance_km'] as num?)?.toDouble(),
      isFresh: data?['is_fresh'] == true,
    );
  }
}
