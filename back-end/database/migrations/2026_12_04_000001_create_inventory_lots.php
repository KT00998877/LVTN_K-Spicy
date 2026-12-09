<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_import_items', function (Blueprint $table) {
            $table->json('lot_splits')->nullable();
            $table->foreignId('receipt_parent_item_id')->nullable()->constrained('stock_import_items')->restrictOnDelete();
        });

        Schema::create('inventory_lots', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_import_item_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->uuid('reconciliation_key')->nullable()->unique();
            $table->string('supplier_lot_code', 60)->nullable();
            $table->date('expiry_date');
            $table->unsignedBigInteger('quantity_remaining');
            $table->dateTime('received_at');
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lock_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['ingredient_id', 'expiry_date', 'locked_at']);
        });

        Schema::create('inventory_lot_movements', function (Blueprint $table) {
            $table->foreignId('inventory_transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_lot_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity');
            $table->primary(['inventory_transaction_id', 'inventory_lot_id'], 'inventory_lot_movement_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_lot_movements');
        Schema::dropIfExists('inventory_lots');
        Schema::table('stock_import_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_parent_item_id');
            $table->dropColumn('lot_splits');
        });
    }
};
