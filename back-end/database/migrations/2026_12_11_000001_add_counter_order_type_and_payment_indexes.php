<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Đơn tại quầy (thu ngân tạo, không gắn bàn, không qua shipper).
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('order_type', ['DINE_IN', 'TAKEAWAY', 'ONLINE', 'COUNTER'])
                ->default('DINE_IN')
                ->change();
        });

        // Đối soát giao dịch lọc theo thời gian thu + phương thức.
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['processed_at', 'status'], 'payments_processed_status_index');
            $table->index(['method', 'processed_at'], 'payments_method_processed_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_processed_status_index');
            $table->dropIndex('payments_method_processed_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->enum('order_type', ['DINE_IN', 'TAKEAWAY', 'ONLINE'])
                ->default('DINE_IN')
                ->change();
        });
    }
};
