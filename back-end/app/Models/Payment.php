<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $guarded = ['id'];

    public function scopeSettledGateway(Builder $query): Builder
    {
        return $query->whereIn('payments.provider', ['vnpay', 'paypal'])
            ->where('payments.status', 'SUCCESS')->where('payments.is_simulated', false);
    }

    protected function casts(): array
    {
        return ['raw_response' => 'array', 'expired_at' => 'datetime', 'paid_at' => 'datetime', 'amount' => 'decimal:2'];
    }
}
