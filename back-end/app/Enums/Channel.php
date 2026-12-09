<?php

namespace App\Enums;

/**
 * Kênh bán hàng — dùng cho điều kiện promotion và voucher.
 *
 * Kênh bán đang hỗ trợ: ONLINE và DINE_IN.
 *
 *  - ONLINE:   Khách đặt qua web/app, giao tận nơi (delivery).
 * - DINE_IN:  Khách ăn tại bàn nhà hàng.
 */
enum Channel: string
{
    case ONLINE  = 'ONLINE';
    case DINE_IN = 'DINE_IN';

    public function label(): string
    {
        return match ($this) {
            self::ONLINE   => 'Đặt online (giao tận nơi)',
            self::DINE_IN  => 'Ăn tại nhà hàng',
        };
    }

    /** @return list<string> — danh sách value, dùng cho validation. */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}