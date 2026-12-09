<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * ShortageDetectedException — bếp bấm "Bắt đầu nấu" nhưng thiếu nguyên liệu.
 *
 * Giữ món ở trạng thái hiện tại và trả danh sách nguyên liệu thiếu để bếp xử lý.
 */
class ShortageDetectedException extends RuntimeException
{
    /**
     * @param  array<int, array{ingredient_id:int, ingredient:string, unit:string, required:float, available:float, shortage:float}>  $shortages
     */
    public function __construct(public readonly array $shortages)
    {
        parent::__construct('Thiếu nguyên liệu từ các lô có thể sử dụng.');
    }
}
