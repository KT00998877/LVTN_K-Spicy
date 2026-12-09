<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('users')->where('cod_blocked', true)->whereExists(function ($query): void {
            $query->selectRaw('1')->from('orders as refused')
                ->whereColumn('refused.customer_id', 'users.id')
                ->where('refused.payment_method', 'COD')
                ->where('refused.delivery_issue_status', 'FAILED')
                ->where('refused.delivery_issue', 'Khách hàng từ chối nhận đơn.')
                ->whereNotExists(function ($paid): void {
                    $paid->selectRaw('1')->from('orders as later')
                        ->join('invoices', 'invoices.order_id', '=', 'later.id')
                        ->whereColumn('later.customer_id', 'users.id')
                        ->whereColumn('later.placed_at', '>', 'refused.placed_at')
                        ->where('later.payment_method', 'PREPAID')
                        ->where('invoices.status', 'PAID');
                });
        })->update(['cod_penalty_pending' => true]);
    }

    public function down(): void
    {
        // Existing refusal history must not be erased on rollback.
    }
};
