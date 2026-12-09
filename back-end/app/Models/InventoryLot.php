<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class InventoryLot extends Model
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';
    public const WARNING_DAYS = 3;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'quantity_remaining' => 'integer',
            'received_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }

    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    public function scopeUsable(Builder $query, string $date): Builder
    {
        return $query->whereDate('expiry_date', '>', $date)->whereNull('locked_at')->where('quantity_remaining', '>', 0);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function stockImportItem(): BelongsTo
    {
        return $this->belongsTo(StockImportItem::class);
    }

    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(InventoryTransaction::class, 'inventory_lot_movements')->withPivot('quantity');
    }
}
