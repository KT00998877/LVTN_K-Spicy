<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('customer_refused_delivery')->default(false);
        });

        DB::table('orders')->whereIn('order_type', ['ONLINE', 'TAKEAWAY'])
            ->where('status', 'CANCELLED')
            ->where('delivery_issue_status', 'FAILED')
            ->where('delivery_issue', 'Khách hàng từ chối nhận đơn.')
            ->update(['customer_refused_delivery' => true]);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('customer_refused_delivery'));
    }
};
