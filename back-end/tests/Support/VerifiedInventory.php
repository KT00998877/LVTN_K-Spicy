<?php

namespace Tests\Support;

use App\Models\{Ingredient, InventoryLot};
use App\Services\InventoryLotService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait VerifiedInventory
{
    protected function installLotSchema(): void
    {
        Schema::create('stock_import_items', fn (Blueprint $table) => $table->id());
        (require database_path('migrations/2026_12_04_000001_create_inventory_lots.php'))->up();
    }

    protected function verifyStock(Ingredient $ingredient): ?InventoryLot
    {
        if ($ingredient->quantity_in_stock <= 0) return null;

        return app(InventoryLotService::class)->create($ingredient, (int) $ingredient->quantity_in_stock,
            now(InventoryLot::TIMEZONE)->addMonth()->toDateString());
    }
}
