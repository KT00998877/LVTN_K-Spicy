<?php

namespace App\Services;

use App\Models\{Order, ShipperLocation, User};

/**
 * ShipperDispatchService — tìm shipper gần nhất & gán đơn tự động (Phase 2).
 *
 * Quy tắc BR-SHIP-*:
 *  - BR-SHIP-01: 1 shipper = 1 dòng vị trí, upsert theo user_id.
 *  - BR-SHIP-02: vị trí cũ hơn 30 phút coi như offline.
 *  - BR-SHIP-03: chỉ shipper `is_available` mới được gán đơn tự động.
 *  - BR-SHIP-04: khoảng cách tính bằng Haversine từ vị trí nhà hàng.
 */
class ShipperDispatchService
{
    /** Số shipper gần nhất trả về cho API. */
    public const NEAREST_LIMIT = 5;

    /**
     * Ghi vị trí shipper (upsert).
     */
    public function updateLocation(User $shipper, float $latitude, float $longitude, ?float $accuracy = null, ?bool $isAvailable = null): ShipperLocation
    {
        return ShipperLocation::updateOrCreate(
            ['user_id' => $shipper->id],
            [
                'latitude'     => $latitude,
                'longitude'    => $longitude,
                'accuracy'     => $accuracy,
                'is_available' => $isAvailable ?? true,
                'last_seen_at' => now(),
            ],
        );
    }

    /**
     * Danh sách shipper đang rảnh, sắp xếp theo khoảng cách từ nhà hàng tăng dần.
     *
     * @return \Illuminate\Support\Collection<int, array{user: User, location: ShipperLocation, distance_km: float}>
     */
    public function availableShippers()
    {
        $config = config('checkout');
        $shopLat = (float) $config['latitude'];
        $shopLng = (float) $config['longitude'];

        $locations = ShipperLocation::query()
            ->available()
            ->whereHas('shipper.roles', fn ($query) => $query->where('code', 'SHIPPER'))
            ->with('shipper')
            ->get();

        $result = [];

        foreach ($locations as $location) {
            $shipper = $location->shipper;
            // Shipper bị khoá tài khoản → không nhận đơn.
            if (! $shipper || ! $shipper->is_active) continue;

            $result[] = [
                'user'         => $shipper,
                'location'     => $location,
                'distance_km'  => $this->haversineKm($shopLat, $shopLng, (float) $location->latitude, (float) $location->longitude),
            ];
        }

        usort($result, fn ($a, $b) => $a['distance_km'] <=> $b['distance_km']);

        return collect($result);
    }

    /**
     * Shipper gần nhà hàng nhất (đang rảnh).
     */
    public function nearestAvailable(array $excludedIds = [], ?float $radiusKm = null): ?User
    {
        return $this->availableShippers()->first(fn ($row) =>
            !in_array((int) $row['user']->id, $excludedIds, true)
            && ($radiusKm === null || $row['distance_km'] <= $radiusKm)
        )['user'] ?? null;
    }

    /**
     * Vị trí shipper của 1 đơn (dùng cho khách theo dõi).
     */
    public function locationForOrder(Order $order): ?array
    {
        if (! $order->shipper_id) return null;

        $location = ShipperLocation::where('user_id', $order->shipper_id)->first();
        if (! $location) return null;

        $shipper = User::whereKey($order->shipper_id)->first();

        return [
            'shipper_id'   => (int) $order->shipper_id,
            'shipper_name' => $shipper?->name,
            'latitude'     => (float) $location->latitude,
            'longitude'    => (float) $location->longitude,
            'accuracy'     => $location->accuracy === null ? null : (float) $location->accuracy,
            'is_fresh'     => $location->isFresh(),
            'last_seen_at' => $location->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * Khoảng cách Haversine (km).
     */
    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return round(6371 * 2 * asin(sqrt(min(1, max(0, $a)))), 3);
    }
}
