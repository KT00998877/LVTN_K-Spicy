<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->foreignId('handover_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handover_at')->nullable();
            $table->text('handover_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handover_by');
            $table->dropColumn(['handover_at', 'handover_note']);
        });
    }
};
