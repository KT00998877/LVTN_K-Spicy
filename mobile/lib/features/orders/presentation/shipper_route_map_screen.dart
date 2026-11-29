import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:latlong2/latlong.dart' show LatLng;

import '../../../app/theme.dart';
import '../../../core/api/api_exception.dart';
import '../../auth/domain/app_user.dart';
import '../../auth/presentation/auth_controller.dart';
import '../../shipper/data/shipper_repository.dart';
import '../data/order_repository.dart';
import '../domain/order_models.dart';
import '../domain/shipper_route.dart';
import '../domain/shipper_tracking.dart';

class ShipperRouteMapScreen extends ConsumerStatefulWidget {
  const ShipperRouteMapScreen({super.key, required this.orderId});
  final int orderId;

  @override
  ConsumerState<ShipperRouteMapScreen> createState() =>
      _ShipperRouteMapScreenState();
}

class _ShipperRouteMapScreenState extends ConsumerState<ShipperRouteMapScreen> {
  final _mapController = MapController();
  late final bool _isShipper;
  Timer? _trackingTimer;
  ShipperRoute? _route;
  ShipperTracking? _tracking;
  String? _error;
  bool _loading = true;
  bool _busy = false;
  bool _trackingBusy = false;
  bool _trackingError = false;
  bool _trackingStopped = false;
  bool _mapReady = false;
  bool _followShipper = true;

  @override
  void initState() {
    super.initState();
    _isShipper =
        ref.read(authControllerProvider).user?.role == UserRole.shipper;
    if (!_isShipper) {
      _trackingTimer = Timer.periodic(const Duration(seconds: 10), (_) {
        final lifecycle = WidgetsBinding.instance.lifecycleState;
        if ((lifecycle == null || lifecycle == AppLifecycleState.resumed) &&
            ModalRoute.isCurrentOf(context) != false) {
          _loadLocation();
        }
      });
    }
    _refresh();
  }

  @override
  void dispose() {
    _trackingTimer?.cancel();
    _mapController.dispose();
    super.dispose();
  }

  Future<void> _refresh() async {
    await Future.wait([_load(), if (!_isShipper) _loadLocation()]);
  }

  Future<void> _load() async {
    if (_busy) return;
    setState(() {
      _busy = true;
      if (_route == null) _loading = true;
      _error = null;
    });
    try {
      final route = _isShipper
          ? await ref.read(shipperRepositoryProvider).fetchRoute(widget.orderId)
          : await ref.read(orderRepositoryProvider).getRoute(widget.orderId);
      if (!mounted) return;
      setState(() {
        _route = route;
        _loading = false;
        _busy = false;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _error = e.message;
        _loading = false;
        _busy = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _error = 'Không tải được đường đi. Vui lòng thử lại.';
        _loading = false;
        _busy = false;
      });
    }
  }

  Future<void> _loadLocation() async {
    if (_trackingBusy || _trackingStopped) return;
    _trackingBusy = true;
    try {
      final tracking = await ref
          .read(orderRepositoryProvider)
          .getShipperTracking(widget.orderId);
      if (!mounted) return;

      final point = tracking.position;
      final moved = point != null && point != _tracking?.position;
      setState(() {
        _tracking = tracking;
        _trackingError = false;
        if (point == null && _route == null) _mapReady = false;
      });
      if (tracking.hasEnded) _stopTracking();
      if (moved && _followShipper) _centerOnShipper();
    } catch (error) {
      if (!mounted) return;
      final accessLost =
          error is ApiException &&
          (error.isUnauthorized ||
              error.isForbidden ||
              error.statusCode == 404);
      setState(() {
        _trackingError = true;
        if (accessLost) {
          _tracking = null;
          if (_route == null) _mapReady = false;
        }
      });
      if (accessLost) _stopTracking();
    } finally {
      _trackingBusy = false;
    }
  }

  void _stopTracking() {
    _trackingStopped = true;
    _trackingTimer?.cancel();
  }

  void _centerOnShipper() {
    final point = _tracking?.position;
    if (point == null || !_mapReady) return;
    _followShipper = true;
    _mapController.move(point, _mapController.camera.zoom);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppTheme.background(context),
      appBar: AppBar(
        title: Text(_isShipper ? 'Đường đi giao hàng' : 'Theo dõi tài xế'),
        actions: [
          IconButton(
            tooltip: 'Tải lại',
            icon: _busy
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2.5),
                  )
                : const Icon(Icons.refresh_rounded),
            onPressed: _busy ? null : _refresh,
          ),
        ],
      ),
      body: _buildBody(),
    );
  }

  Widget _buildBody() {
    final route = _route;
    final position = _tracking?.position;
    if (_loading && position == null) {
      return const Center(
        child: SizedBox(
          width: 32,
          height: 32,
          child: CircularProgressIndicator(strokeWidth: 3),
        ),
      );
    }
    return SafeArea(
      top: false,
      child: Column(
        children: [
          if (!_isShipper) _trackingSummary(),
          if (_isShipper && route != null) _routeSummary(route),
          Expanded(
            child: route == null && position == null
                ? _errorState(_error ?? 'Chưa có dữ liệu bản đồ.')
                : _buildMap(route, position),
          ),
          if (route != null)
            Padding(
              padding: const EdgeInsets.all(AppSpacing.sm),
              child: _customerCard(route),
            ),
        ],
      ),
    );
  }

  Widget _buildMap(ShipperRoute? route, LatLng? position) {
    final polyline = route?.polylinePoints ?? const <LatLng>[];
    final points = {
      if (route != null) ...[
        route.restaurant.position,
        route.customer.position,
      ],
      ...polyline,
      if (position != null) position,
    };

    return Stack(
      children: [
        FlutterMap(
          mapController: _mapController,
          options: MapOptions(
            initialCenter: position ?? points.first,
            initialZoom: 15,
            maxZoom: 19,
            initialCameraFit: points.length > 1
                ? CameraFit.bounds(
                    bounds: LatLngBounds.fromPoints(points.toList()),
                    padding: const EdgeInsets.all(48),
                    maxZoom: 16,
                  )
                : null,
            onMapReady: () => _mapReady = true,
            onPositionChanged: (_, byGesture) {
              if (byGesture) _followShipper = false;
            },
            interactionOptions: const InteractionOptions(
              flags: InteractiveFlag.all & ~InteractiveFlag.rotate,
            ),
          ),
          children: [
            TileLayer(
              urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
              userAgentPackageName: 'vn.micay.app',
              maxZoom: 19,
            ),
            if (polyline.length >= 2)
              PolylineLayer(
                polylines: [
                  Polyline(
                    points: polyline,
                    strokeWidth: 4.5,
                    color: AppColors.spicyRed,
                  ),
                ],
              ),
            MarkerLayer(
              markers: [
                if (route != null) ...[
                  Marker(
                    point: route.restaurant.position,
                    width: 44,
                    height: 44,
                    child: const _PinIcon(
                      color: AppColors.spicyRed,
                      icon: Icon(
                        Icons.storefront_rounded,
                        color: Colors.white,
                        size: 18,
                      ),
                      label: 'Quán',
                    ),
                  ),
                  Marker(
                    point: route.customer.position,
                    width: 44,
                    height: 44,
                    child: const _PinIcon(
                      color: AppColors.goldenYellow,
                      icon: Icon(
                        Icons.home_rounded,
                        color: AppColors.charcoal,
                        size: 18,
                      ),
                      label: 'Điểm giao hàng',
                    ),
                  ),
                ],
                if (position != null)
                  Marker(
                    point: position,
                    width: 52,
                    height: 52,
                    child: _PinIcon(
                      color: _tracking?.isFresh == true && !_trackingError
                          ? AppColors.brandDark
                          : AppColors.textMuted,
                      icon: const CustomPaint(
                        size: Size.square(30),
                        painter: _ShipperRiderPainter(),
                      ),
                      label: 'Vị trí tài xế',
                      size: 48,
                    ),
                  ),
              ],
            ),
            const RichAttributionWidget(
              alignment: AttributionAlignment.bottomLeft,
              attributions: [
                TextSourceAttribution('© OpenStreetMap contributors'),
              ],
            ),
          ],
        ),
        if (position != null)
          Positioned(
            top: AppSpacing.sm,
            right: AppSpacing.sm,
            child: IconButton.filled(
              tooltip: 'Về vị trí tài xế',
              onPressed: _centerOnShipper,
              style: IconButton.styleFrom(
                backgroundColor: AppTheme.surface(context),
                foregroundColor: AppColors.brandDark,
                minimumSize: const Size.square(AppSpacing.xxl),
              ),
              icon: const Icon(Icons.my_location_rounded),
            ),
          ),
      ],
    );
  }

  Widget _routeSummary(ShipperRoute route) {
    final km = route.route.distanceKm;
    final mins = route.route.durationMin;
    return _summary(
      '${km.toStringAsFixed(1)} km · Khoảng $mins phút',
      'Tuyến từ quán đến điểm giao hàng.',
    );
  }

  Widget _trackingSummary() {
    final tracking = _tracking;
    if (tracking?.hasEnded == true) {
      final title = tracking!.status == OrderStatus.cancelled
          ? 'Đơn đã hủy'
          : 'Đơn đã giao';
      return _summary(title, 'Đã dừng chia sẻ vị trí.');
    }
    if (tracking?.position == null) {
      final message = _trackingError
          ? 'Không lấy được vị trí. Bạn có thể tải lại.'
          : tracking == null
          ? 'Đang lấy vị trí tài xế…'
          : tracking.status == OrderStatus.readyNotifyShipper
          ? 'Vị trí sẽ hiển thị khi đơn bắt đầu giao.'
          : 'Đang chờ tài xế cập nhật GPS.';
      return _summary('Vị trí tài xế', message);
    }

    final isFresh = tracking!.isFresh && !_trackingError;
    final seenAt = tracking.lastSeenAt;
    final updated = seenAt == null
        ? null
        : DateFormat('HH:mm · dd/MM').format(seenAt.toLocal());
    final km = tracking.remainingDistanceKm;
    return _summary(
      isFresh
          ? (tracking.name ?? 'Tài xế đang giao')
          : 'Vị trí ghi nhận gần nhất',
      [
        if (isFresh && km != null)
          'Cách điểm giao khoảng ${km < 1 ? '${(km * 1000).round()} m' : '${km.toStringAsFixed(1)} km'}',
        if (updated != null) 'Cập nhật lúc $updated',
        if (!isFresh) 'Đang chờ cập nhật GPS.',
      ].join('\n'),
    );
  }

  Widget _summary(String title, String detail) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(
        horizontal: AppSpacing.md,
        vertical: AppSpacing.sm,
      ),
      decoration: BoxDecoration(
        color: AppColors.creamSoft,
        border: Border(bottom: BorderSide(color: AppColors.border)),
      ),
      child: Row(
        children: [
          const Icon(Icons.delivery_dining_rounded, color: AppColors.spicyRed),
          const SizedBox(width: AppSpacing.xs),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  title,
                  style: const TextStyle(
                    fontSize: 14,
                    fontWeight: FontWeight.w900,
                    letterSpacing: -0.2,
                    color: AppColors.textPrimary,
                  ),
                ),
                if (detail.isNotEmpty) ...[
                  const SizedBox(height: 2),
                  Text(
                    detail,
                    style: const TextStyle(
                      fontSize: 12,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _customerCard(ShipperRoute route) => Container(
    padding: const EdgeInsets.all(AppSpacing.sm),
    decoration: BoxDecoration(
      color: AppTheme.surface(context),
      borderRadius: BorderRadius.circular(AppRadius.lg),
      border: Border.all(color: AppColors.border),
      boxShadow: AppShadow.floating,
    ),
    child: Row(
      children: [
        const CircleAvatar(
          radius: 22,
          backgroundColor: AppColors.creamSoft,
          child: Icon(Icons.person_rounded, color: AppColors.spicyRed),
        ),
        const SizedBox(width: AppSpacing.xs),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                route.customer.name,
                style: const TextStyle(
                  fontWeight: FontWeight.w900,
                  fontSize: 14,
                  color: AppColors.textPrimary,
                ),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              const SizedBox(height: 2),
              Text(
                route.customer.address,
                style: const TextStyle(
                  fontSize: 11.5,
                  color: AppColors.textMuted,
                ),
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
            ],
          ),
        ),
      ],
    ),
  );

  Widget _errorState(String message) => Center(
    child: Padding(
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.map_outlined, size: 56, color: AppColors.textMuted),
          const SizedBox(height: AppSpacing.sm),
          Text(
            message,
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          OutlinedButton.icon(
            onPressed: _refresh,
            icon: const Icon(Icons.refresh_rounded),
            label: const Text('Thử lại'),
          ),
        ],
      ),
    ),
  );
}

/// ============================================================
/// Pin icon trên map — marker tuỳ biến
/// ============================================================
class _PinIcon extends StatelessWidget {
  const _PinIcon({
    required this.color,
    required this.icon,
    required this.label,
    this.size = 36,
  });

  final Color color;
  final Widget icon;
  final String label;
  final double size;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: label,
      image: true,
      child: Center(
        child: Container(
          width: size,
          height: size,
          decoration: BoxDecoration(
            color: color,
            shape: BoxShape.circle,
            border: Border.all(color: Colors.white, width: 3),
            boxShadow: AppShadow.floating,
          ),
          alignment: Alignment.center,
          child: icon,
        ),
      ),
    );
  }
}

class _ShipperRiderPainter extends CustomPainter {
  const _ShipperRiderPainter();

  @override
  void paint(Canvas canvas, Size size) {
    canvas.save();
    canvas.scale(size.width / 24, size.height / 24);
    final outline = Paint()
      ..color = Colors.white
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.8
      ..strokeCap = StrokeCap.round
      ..strokeJoin = StrokeJoin.round;

    canvas.drawCircle(const Offset(5, 18.5), 2.2, outline);
    canvas.drawCircle(const Offset(19, 18.5), 2.2, outline);
    final bike = Path()
      ..moveTo(3, 15.7)
      ..lineTo(4.5, 13.2)
      ..lineTo(8.6, 13.2)
      ..lineTo(10.4, 17.5)
      ..lineTo(15, 17.5)
      ..lineTo(17.7, 11)
      ..lineTo(19.1, 16.3);
    canvas.drawPath(bike, outline);

    canvas.drawCircle(
      const Offset(11, 5.2),
      2.2,
      Paint()..color = Colors.white,
    );
    final rider = Path()
      ..moveTo(13.3, 15.8)
      ..lineTo(12.4, 13.7)
      ..lineTo(9.2, 12.7)
      ..lineTo(10.9, 8.5)
      ..lineTo(14.3, 10.5)
      ..lineTo(18.8, 10.5);
    canvas.drawPath(rider, outline..strokeWidth = 2.2);
    canvas.restore();
  }

  @override
  bool shouldRepaint(_ShipperRiderPainter oldDelegate) => false;
}
